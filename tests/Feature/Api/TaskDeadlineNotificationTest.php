<?php

use App\Application\Notification\TaskDeadlineNotificationService;
use App\Models\Identity\Funcionario;
use App\Models\Notification\Notificacao;
use App\Models\Task\StatusTarefa;
use App\Models\Task\Tarefa;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->travelTo(
        Carbon::parse(
            '2026-12-05 12:00:00',
            'UTC',
        )
    );

    $this->workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->colaborador = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->task = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $closedStatus = StatusTarefa::query()
        ->where('nome_status', 'fechada')
        ->firstOrFail();

    Tarefa::query()
        ->where('ID_tarefa', '!=', $this->task->getKey())
        ->update([
            'ID_status_tarefa' => $closedStatus->getKey(),
        ]);

    $this->task->colaboradores()->sync([
        $this->colaborador->getKey(),
    ]);

    $this->task->data_conclusao = null;
    $this->task->data_fechamento_automatico = null;
    $this->task->save();

    configureDeadlineTask(
        $this->task,
        now()->addDay()->toDateString(),
    );
});

afterEach(function () {
    $this->travelBack();
});

function configureDeadlineTask(
    Tarefa $task,
    ?string $deadline,
    string $status = 'a-fazer',
): void {
    $task->data_prazo = $deadline;

    $task->ID_status_tarefa = StatusTarefa::query()
        ->where('nome_status', $status)
        ->firstOrFail()
        ->getKey();

    $task->save();
}

function runDeadlineNotifications(): int
{
    return Artisan::call('tasks:notify-deadlines');
}

test('deadline tomorrow generates upcoming notification', function () {
    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspace->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_deadline_soon',
        'read_at' => null,
    ]);

    $notification = Notificacao::query()->firstOrFail();

    expect($notification->dados['deadline'])
        ->toBe('2026-12-06');

    expect((int) $notification->dados['task_id'])
        ->toBe((int) $this->task->getKey());
});

test('deadline today generates upcoming notification', function () {
    configureDeadlineTask(
        $this->task,
        now()->toDateString(),
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'tipo' => 'task_deadline_soon',
    ]);
});

test('past deadline generates overdue notification', function () {
    configureDeadlineTask(
        $this->task,
        now()->subDay()->toDateString(),
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'tipo' => 'task_overdue',
    ]);
});

test('distant deadline does not generate notification', function () {
    configureDeadlineTask(
        $this->task,
        now()->addDays(2)->toDateString(),
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('task without deadline does not notify', function () {
    configureDeadlineTask($this->task, null);

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('terminal task status does not generate deadline notification', function (
    string $status,
) {
    configureDeadlineTask(
        $this->task,
        now()->subDay()->toDateString(),
        $status,
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
})->with([
    'concluido',
    'fechada',
    'cancelado',
]);

test('active task status generates deadline notification', function (
    string $status,
) {
    configureDeadlineTask(
        $this->task,
        now()->addDay()->toDateString(),
        $status,
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);
})->with([
    'a-fazer',
    'em-andamento',
    'em-revisao',
    'pausado',
    'bloqueado',
    'atrasado',
]);

test('completed task date prevents deadline notification', function () {
    $this->task->data_conclusao = now()->toDateString();
    $this->task->save();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('repeated deadline checks do not duplicate notifications', function () {
    expect(runDeadlineNotifications())->toBe(0);
    expect(runDeadlineNotifications())->toBe(0);
    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);
});

test('upcoming notification is followed by overdue notification', function () {
    expect(runDeadlineNotifications())->toBe(0);

    $this->travel(1)->days();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    $this->travel(1)->days();

    expect(runDeadlineNotifications())->toBe(0);
    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    $this->assertDatabaseHas('notificacoes', [
        'tipo' => 'task_deadline_soon',
    ]);

    $this->assertDatabaseHas('notificacoes', [
        'tipo' => 'task_overdue',
    ]);
});

test('changed deadline allows new notification', function () {
    expect(runDeadlineNotifications())->toBe(0);

    configureDeadlineTask(
        $this->task,
        now()->toDateString(),
    );

    expect(runDeadlineNotifications())->toBe(0);
    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    expect(
        Notificacao::query()
            ->pluck('event_key')
            ->unique()
            ->count()
    )->toBe(2);
});

test('deadline notification reaches all current assignees', function () {
    $this->task->colaboradores()->sync([
        $this->colaborador->getKey(),
        $this->admin->getKey(),
    ]);

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    foreach ([$this->admin, $this->colaborador] as $recipient) {
        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspace->id,
            'matricula_funcionario' => $recipient->getKey(),
            'tipo' => 'task_deadline_soon',
        ]);
    }
});

test('removed assignee does not receive future deadline notification', function () {
    expect(runDeadlineNotifications())->toBe(0);

    $this->task->colaboradores()->sync([
        $this->admin->getKey(),
    ]);

    $this->travel(2)->days();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    $this->assertDatabaseMissing('notificacoes', [
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_overdue',
    ]);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => 'task_overdue',
    ]);
});

test('former workspace member does not receive deadline notification', function () {
    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspace->id)
        ->where(
            'matricula_funcionario',
            $this->colaborador->getKey(),
        )
        ->delete();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('task without assignees does not notify', function () {
    $this->task->colaboradores()->detach();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('personal task generates deadline notification', function () {
    $this->task->pessoal = DB::connection()->getDriverName() === 'pgsql'
        ? DB::raw('true')
        : true;

    $this->task->ID_projeto = null;
    $this->task->ID_equipe = null;
    $this->task->matricula_gestor = $this->colaborador->getKey();
    $this->task->save();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_deadline_soon',
    ]);
});

test('deadline processing preserves read notification', function () {
    expect(runDeadlineNotifications())->toBe(0);

    $notification = Notificacao::query()->firstOrFail();

    $notification->update([
        'read_at' => now(),
    ]);

    $originalReadAt = $notification->fresh()->read_at;

    $this->travel(10)->minutes();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);

    expect(
        $notification->fresh()->read_at->equalTo($originalReadAt)
    )->toBeTrue();
});

test('deadline processing does not modify task status or points', function () {
    $statusBefore = (int) $this->task->ID_status_tarefa;
    $pointsBefore = (int) $this->colaborador->pontos_totais;
    $historyBefore = $this->task->historico()->count();
    $pointRecordsBefore = $this->task->pontos()->count();

    expect(runDeadlineNotifications())->toBe(0);

    expect((int) $this->task->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($pointsBefore);

    expect($this->task->historico()->count())
        ->toBe($historyBefore);

    expect($this->task->pontos()->count())
        ->toBe($pointRecordsBefore);
});

test('deadline processing isolates multiple workspaces', function () {
    $workspaceB = Workspace::query()->create([
        'nome' => 'Workspace de Prazos B',
    ]);

    $workspaceB->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin'],
    );

    $taskB = $this->task->replicate();

    $taskB->workspace_id = $workspaceB->id;
    $taskB->nome = 'Tarefa exclusiva do workspace B';
    $taskB->ID_projeto = null;
    $taskB->ID_equipe = null;
    $taskB->matricula_gestor = $this->admin->getKey();

    $taskB->save();

    $taskB->colaboradores()->sync([
        $this->admin->getKey(),
    ]);

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspace->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_deadline_soon',
    ]);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $workspaceB->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => 'task_deadline_soon',
    ]);

    $this->assertDatabaseMissing('notificacoes', [
        'workspace_id' => $workspaceB->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
    ]);

    $this->assertDatabaseMissing('notificacoes', [
        'workspace_id' => $this->workspace->id,
        'matricula_funcionario' => $this->admin->getKey(),
    ]);
});

test('deadline processing rejects inconsistent external assignee', function () {
    $workspaceB = Workspace::query()->create([
        'nome' => 'Workspace Externo de Prazos',
    ]);

    $workspaceB->usuarios()->attach(
        $this->colaborador->getKey(),
        ['role' => 'colaborador'],
    );

    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspace->id)
        ->where(
            'matricula_funcionario',
            $this->colaborador->getKey(),
        )
        ->delete();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('deadline notifications respect transaction rollback', function () {
    $statusBefore = (int) $this->task->ID_status_tarefa;
    $pointsBefore = (int) $this->colaborador->pontos_totais;

    expect(function () {
        DB::transaction(function () {
            app(
                TaskDeadlineNotificationService::class
            )->process();

            $this->assertDatabaseCount('notificacoes', 1);

            throw new RuntimeException('rollback-deadline-test');
        });
    })->toThrow(
        RuntimeException::class,
        'rollback-deadline-test',
    );

    $this->assertDatabaseCount('notificacoes', 0);

    expect((int) $this->task->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($pointsBefore);

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 1);
});

test('restoring original deadline does not duplicate notification', function () {
    $originalDeadline = $this->task->data_prazo->toDateString();

    expect(runDeadlineNotifications())->toBe(0);

    configureDeadlineTask(
        $this->task,
        now()->toDateString(),
    );

    expect(runDeadlineNotifications())->toBe(0);

    configureDeadlineTask(
        $this->task,
        $originalDeadline,
    );

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);
});

test('new assignee receives existing deadline warning once', function () {
    expect(runDeadlineNotifications())->toBe(0);

    $this->task->colaboradores()->syncWithoutDetaching([
        $this->admin->getKey(),
    ]);

    expect(runDeadlineNotifications())->toBe(0);
    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 2);

    foreach ([$this->admin, $this->colaborador] as $recipient) {
        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspace->id,
            'matricula_funcionario' => $recipient->getKey(),
            'tipo' => 'task_deadline_soon',
        ]);
    }
});

test('automatically closed task does not receive overdue warning', function () {
    $this->task->data_fechamento_automatico = now()->subMinute();
    $this->task->save();

    expect(Artisan::call('tasks:close-expired'))->toBe(0);

    expect($this->task->fresh()->status->nome_status)
        ->toBe('fechada');

    $this->travel(2)->days();

    expect(runDeadlineNotifications())->toBe(0);

    $this->assertDatabaseCount('notificacoes', 0);
});
