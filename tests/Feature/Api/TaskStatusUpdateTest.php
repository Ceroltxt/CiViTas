<?php

use App\Application\Gamification\TaskPointsService;
use App\Models\Identity\Funcionario;
use App\Models\Task\HistoricoTarefa;
use App\Models\Task\StatusTarefa;
use App\Models\Task\Tarefa;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->withHeader('X-Workspace-Id', (string) $workspace->id);
});

function actingAsColaboradorForTask(): Funcionario
{
    $funcionario = Funcionario::query()->where('email', 'ana@civitas.test')->firstOrFail();
    Sanctum::actingAs($funcionario);

    return $funcionario;
}

test('assigned colaborador can update task status to em-andamento', function () {
    $funcionario = actingAsColaboradorForTask();

    $tarefa = Tarefa::query()->where('nome', 'Fiscalizar obra da Nova Praça Central')->firstOrFail();

    $response = $this->patchJson(route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]), [
        'status' => 'em-andamento',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'em-andamento');

    $statusEmAndamento = StatusTarefa::query()->where('nome_status', 'em-andamento')->firstOrFail();
    expect($tarefa->fresh()->ID_status_tarefa)->toBe($statusEmAndamento->ID_status_tarefa);

    // Verificação da gravação no histórico de tarefas
    expect(HistoricoTarefa::query()->where('ID_tarefa', $tarefa->ID_tarefa)->exists())->toBeTrue();
});

test('colaborador attempting concluido moves task to em-revisao', function () {
    actingAsColaboradorForTask();

    $tarefa = Tarefa::query()->where('nome', 'Fiscalizar obra da Nova Praça Central')->firstOrFail();

    $response = $this->patchJson(route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]), [
        'status' => 'concluido',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'em-revisao');

    $statusEmRevisao = StatusTarefa::query()->where('nome_status', 'em-revisao')->firstOrFail();
    expect($tarefa->fresh()->ID_status_tarefa)->toBe($statusEmRevisao->ID_status_tarefa);
});

test('gestor can conclude task directly setting completion date', function () {
    $gestor = Funcionario::query()->where('email', 'gestor@civitas.test')->firstOrFail();
    Sanctum::actingAs($gestor);

    $tarefa = Tarefa::query()->where('nome', 'Fiscalizar obra da Nova Praça Central')->firstOrFail();

    $response = $this->patchJson(route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]), [
        'status' => 'concluido',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'concluido');

    expect($tarefa->fresh()->data_conclusao)->not()->toBeNull();
});

test('updating task to invalid status returns validation error', function () {
    actingAsColaboradorForTask();

    $tarefa = Tarefa::query()->where('nome', 'Fiscalizar obra da Nova Praça Central')->firstOrFail();

    $response = $this->patchJson(route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]), [
        'status' => 'status-inexistente-invalido',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
});

test('unauthenticated request to update task status is rejected', function () {
    $tarefa = Tarefa::query()->firstOrFail();

    $this->patchJson(route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]), [
        'status' => 'concluido',
    ])->assertUnauthorized();
});

test('gestor reabre tarefa fechada e aplica penalidade aos colaboradores', function () {
    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($gestor);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $tarefa->pessoal = false;
    $tarefa->data_conclusao = null;
    $tarefa->foi_reaberta = false;
    $tarefa->quantidade_reaberturas = 0;
    $tarefa->save();

    $colaborador = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $pontosIniciais = (int) $colaborador->pontos_totais;

    $fechar = $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        ['status' => 'fechada']
    );

    $fechar->assertOk()
        ->assertJsonPath('status', 'fechada');

    $reabrir = $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        ['status' => 'em-andamento']
    );

    $reabrir->assertOk()
        ->assertJsonPath('status', 'em-andamento');

    expect((int) $colaborador->fresh()->pontos_totais)
        ->toBe($pontosIniciais - 2);

    expect((int) $tarefa->fresh()->quantidade_reaberturas)
        ->toBe(1);
});

test('colaborador nao pode reabrir tarefa fechada', function () {
    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $tarefa->data_conclusao = null;
    $tarefa->save();

    $fechada = StatusTarefa::query()
        ->where('nome_status', 'fechada')
        ->firstOrFail();

    $tarefa->ID_status_tarefa = $fechada->ID_status_tarefa;
    $tarefa->save();

    actingAsColaboradorForTask();

    $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        ['status' => 'em-andamento']
    )->assertForbidden();

    expect((int) $tarefa->fresh()->quantidade_reaberturas)->toBe(0);
});

test('rollback mantem tarefa fechada se a penalidade falhar', function () {
    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($gestor);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $fechada = StatusTarefa::query()
        ->where('nome_status', 'fechada')
        ->firstOrFail();

    $tarefa->pessoal = false;
    $tarefa->data_conclusao = null;
    $tarefa->ID_status_tarefa = $fechada->ID_status_tarefa;
    $tarefa->foi_reaberta = false;
    $tarefa->quantidade_reaberturas = 0;
    $tarefa->save();

    $historicosAntes = HistoricoTarefa::query()
        ->where('ID_tarefa', $tarefa->ID_tarefa)
        ->count();

    $taskPoints = Mockery::mock(
        TaskPointsService::class
    );

    $taskPoints->shouldReceive('penalizeReopening')
        ->once()
        ->andThrow(new RuntimeException('Falha simulada na penalidade'));

    $this->app->instance(
        TaskPointsService::class,
        $taskPoints
    );

    try {
        $this->patchJson(
            route('api.tasks.update-status', [
                'task' => $tarefa->ID_tarefa,
            ]),
            ['status' => 'em-andamento']
        );
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())
            ->toBe('Falha simulada na penalidade');
    }

    $tarefaDepois = $tarefa->fresh();

    expect($tarefaDepois->status->nome_status)->toBe('fechada');
    expect((int) $tarefaDepois->quantidade_reaberturas)->toBe(0);
    expect((bool) $tarefaDepois->foi_reaberta)->toBeFalse();

    expect(
        HistoricoTarefa::query()
            ->where('ID_tarefa', $tarefa->ID_tarefa)
            ->count()
    )->toBe($historicosAntes);

    $this->assertDatabaseCount('notificacoes', 0);
});

test('admin can approve task in review without duplicating points', function () {
    $colaborador = actingAsColaboradorForTask();

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $tarefa->data_prazo = now()->addDays(5)->toDateString();
    $tarefa->data_conclusao = null;
    $tarefa->save();

    $initialPoints = (int) $colaborador->pontos_totais;

    $url = route('api.tasks.update-status', [
        'task' => $tarefa->ID_tarefa,
    ]);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk()
        ->assertJsonPath('status', 'em-revisao');

    expect((int) $colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints);

    $admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($admin);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk()
        ->assertJsonPath('status', 'concluido');

    expect($tarefa->fresh()->data_conclusao)
        ->not()->toBeNull();

    expect((int) $colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 2);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk();

    expect((int) $colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 2);

    expect(
        DB::table('pontos_usuario')
            ->where(
                'chave_idempotencia',
                "conclusao:{$tarefa->ID_tarefa}:{$colaborador->matricula_funcionario}"
            )
            ->count()
    )->toBe(1);
});

test('admin cannot approve task from another workspace', function () {
    $admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($admin);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $otherWorkspace = Workspace::query()->create([
        'nome' => 'Outro Workspace',
    ]);

    $otherWorkspace->usuarios()->attach(
        $admin->matricula_funcionario,
        ['role' => 'admin']
    );

    $statusBefore = $tarefa->ID_status_tarefa;

    $this->withHeader(
        'X-Workspace-Id',
        (string) $otherWorkspace->id
    )->patchJson(
        route('api.tasks.update-status', [
            'task' => $tarefa->ID_tarefa,
        ]),
        ['status' => 'concluido']
    )->assertForbidden();

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});

test('gestor outside task scope cannot approve task', function () {
    $gestor = Funcionario::query()
        ->where('email', 'juliana@civitas.test')
        ->firstOrFail();

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    DB::table('workspace_funcionario')
        ->where('workspace_id', $tarefa->workspace_id)
        ->where('matricula_funcionario', $gestor->matricula_funcionario)
        ->update(['role' => 'gestor']);

    Sanctum::actingAs($gestor);

    $statusBefore = $tarefa->ID_status_tarefa;

    $this->patchJson(
        route('api.tasks.update-status', [
            'task' => $tarefa->ID_tarefa,
        ]),
        ['status' => 'concluido']
    )->assertForbidden();

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});

test('project kanban allows workspace admin', function () {
    $admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($admin);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    expect($tarefa->projeto)->not()->toBeNull();

    $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        [
            'status' => 'em-revisao',
            'context' => 'project-kanban',
        ]
    )->assertOk()
        ->assertJsonPath('status', 'em-revisao');

    expect($tarefa->fresh()->status->nome_status)
        ->toBe('em-revisao');
});

test('project kanban allows assigned project gestor', function () {
    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($gestor);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $projeto = $tarefa->projeto;
    expect($projeto)->not()->toBeNull();

    $projeto->matricula_gestor = $gestor->matricula_funcionario;
    $projeto->save();

    $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        [
            'status' => 'em-revisao',
            'context' => 'project-kanban',
        ]
    )->assertOk()
        ->assertJsonPath('status', 'em-revisao');

    expect($tarefa->fresh()->status->nome_status)
        ->toBe('em-revisao');
});

test('project kanban rejects assigned colaborador', function () {
    actingAsColaboradorForTask();

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $statusBefore = $tarefa->ID_status_tarefa;

    $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        [
            'status' => 'em-revisao',
            'context' => 'project-kanban',
        ]
    )->assertForbidden();

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});

test('project kanban rejects gestor who only manages the task', function () {
    $gestor = Funcionario::query()
        ->where('email', 'juliana@civitas.test')
        ->firstOrFail();

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    DB::table('workspace_funcionario')
        ->where('workspace_id', $tarefa->workspace_id)
        ->where('matricula_funcionario', $gestor->matricula_funcionario)
        ->update(['role' => 'gestor']);

    $projeto = $tarefa->projeto;
    expect($projeto)->not()->toBeNull();

    $responsavel = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $projeto->matricula_gestor = $responsavel->matricula_funcionario;
    $projeto->save();

    $tarefa->matricula_gestor = $gestor->matricula_funcionario;
    $tarefa->save();

    Sanctum::actingAs($gestor);

    $statusBefore = $tarefa->ID_status_tarefa;

    $this->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        [
            'status' => 'em-revisao',
            'context' => 'project-kanban',
        ]
    )->assertForbidden();

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});

test('project kanban rejects unsupported destinations', function () {
    $admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($admin);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $statusBefore = $tarefa->ID_status_tarefa;

    foreach (['validar', 'atrasado'] as $status) {
        $this->patchJson(
            route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
            [
                'status' => $status,
                'context' => 'project-kanban',
            ]
        )->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});

test('project kanban rejects admin from another workspace', function () {
    $admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($admin);

    $tarefa = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $workspace = Workspace::query()->create([
        'nome' => 'Workspace Kanban Isolado',
    ]);

    $workspace->usuarios()->attach(
        $admin->matricula_funcionario,
        ['role' => 'admin']
    );

    $statusBefore = $tarefa->ID_status_tarefa;

    $this->withHeader(
        'X-Workspace-Id',
        (string) $workspace->id
    )->patchJson(
        route('api.tasks.update-status', ['task' => $tarefa->ID_tarefa]),
        [
            'status' => 'em-revisao',
            'context' => 'project-kanban',
        ]
    )->assertForbidden();

    expect($tarefa->fresh()->ID_status_tarefa)
        ->toBe($statusBefore);
});
