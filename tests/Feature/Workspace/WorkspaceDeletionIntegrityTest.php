<?php

use App\Application\Gamification\TaskPointsService;
use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->workspaceA = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->workspaceB = Workspace::query()->create([
        'nome' => 'Workspace Preservado',
    ]);

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->colaborador = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->workspaceB->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    $this->workspaceB->usuarios()->attach(
        $this->colaborador->getKey(),
        ['role' => 'colaborador']
    );

    $this->tarefaA = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $this->projetoB = Projeto::query()
        ->whereKey($this->tarefaA->ID_projeto)
        ->firstOrFail()
        ->replicate();

    $this->projetoB->workspace_id = $this->workspaceB->id;
    $this->projetoB->nome = 'Projeto Preservado';
    $this->projetoB->save();

    $this->equipeB = Equipe::query()
        ->whereKey($this->tarefaA->ID_equipe)
        ->firstOrFail()
        ->replicate();

    $this->equipeB->workspace_id = $this->workspaceB->id;
    $this->equipeB->nome = 'Equipe Preservada';
    $this->equipeB->save();

    $this->equipeB->membros()->attach(
        $this->colaborador->getKey()
    );

    $this->projetoB->equipes()->attach(
        $this->equipeB->getKey()
    );

    $this->tarefaB = $this->tarefaA->replicate();
    $this->tarefaB->workspace_id = $this->workspaceB->id;
    $this->tarefaB->nome = 'Tarefa Preservada';
    $this->tarefaB->ID_projeto = $this->projetoB->getKey();
    $this->tarefaB->ID_equipe = $this->equipeB->getKey();
    $this->tarefaB->save();

    $this->tarefaB->colaboradores()->attach(
        $this->colaborador->getKey()
    );

    Sanctum::actingAs($this->admin);
});

test('workspace deletion removes its domain data and preserves other workspace', function () {
    $workspaceId = $this->workspaceA->id;

    $taskIds = Tarefa::query()
        ->where('workspace_id', $workspaceId)
        ->pluck('ID_tarefa')
        ->all();

    expect($taskIds)->not->toBeEmpty();

    $this->assertDatabaseHas('subtarefa', [
        'ID_tarefa' => $this->tarefaA->getKey(),
    ]);

    $this->assertDatabaseHas('historico_tarefa', [
        'ID_tarefa' => $this->tarefaA->getKey(),
    ]);

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $workspaceId,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    foreach ([
        'projeto',
        'equipe',
        'tarefa',
        'pontos_usuario',
        'workspace_funcionario',
        'workspace_invites',
    ] as $table) {
        $this->assertDatabaseMissing($table, [
            'workspace_id' => $workspaceId,
        ]);
    }

    foreach ($taskIds as $taskId) {
        foreach ([
            'subtarefa',
            'historico_tarefa',
            'tarefa_funcionario',
            'anexo',
        ] as $table) {
            $this->assertDatabaseMissing($table, [
                'ID_tarefa' => $taskId,
            ]);
        }
    }

    $this->assertDatabaseMissing('workspaces', [
        'id' => $workspaceId,
    ]);

    expect($this->workspaceB->fresh())->not->toBeNull();
    expect($this->projetoB->fresh())->not->toBeNull();
    expect($this->equipeB->fresh())->not->toBeNull();
    expect($this->tarefaB->fresh())->not->toBeNull();
    expect($this->colaborador->fresh())->not->toBeNull();

    $this->assertDatabaseHas('projeto_equipe', [
        'ID_projeto' => $this->projetoB->getKey(),
        'ID_equipe' => $this->equipeB->getKey(),
    ]);

    expect(
        $this->tarefaB->fresh()
            ->colaboradores()
            ->get()
            ->modelKeys()
    )->toContain($this->colaborador->getKey());
});

test('workspace deletion removes only its earned points', function () {
    $initialPoints = (int) $this->colaborador->pontos_totais;

    foreach ([$this->tarefaA, $this->tarefaB] as $task) {
        $task->data_prazo = '2026-10-20';
        $task->data_conclusao = '2026-10-19';
        $task->save();

        app(TaskPointsService::class)
            ->awardForCompletion($task->fresh());
    }

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 4);

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspaceA->id,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 2);

    $this->assertDatabaseMissing('pontos_usuario', [
        'workspace_id' => $this->workspaceA->id,
    ]);

    $this->assertDatabaseHas('pontos_usuario', [
        'workspace_id' => $this->workspaceB->id,
        'ID_tarefa' => $this->tarefaB->getKey(),
        'matricula_funcionario' => $this->colaborador->getKey(),
        'pontos' => 2,
    ]);
});

test('workspace deletion reverses only its reopening penalties', function () {
    $initialPoints = (int) $this->colaborador->pontos_totais;

    foreach ([$this->tarefaA, $this->tarefaB] as $task) {
        $task->data_conclusao = null;
        $task->foi_reaberta = true;
        $task->quantidade_reaberturas = 1;
        $task->save();

        app(TaskPointsService::class)
            ->penalizeReopening($task->fresh(), 1);
    }

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints - 4);

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspaceA->id,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints - 2);

    $this->assertDatabaseMissing('pontos_usuario', [
        'workspace_id' => $this->workspaceA->id,
    ]);

    $this->assertDatabaseHas('pontos_usuario', [
        'workspace_id' => $this->workspaceB->id,
        'ID_tarefa' => $this->tarefaB->getKey(),
        'pontos' => -2,
    ]);
});

test('project deletion preserves earned points and workspace', function () {
    $initialPoints = (int) $this->colaborador->pontos_totais;

    $this->tarefaA->data_prazo = '2026-10-20';
    $this->tarefaA->data_conclusao = '2026-10-19';
    $this->tarefaA->save();

    app(TaskPointsService::class)
        ->awardForCompletion($this->tarefaA->fresh());

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 2);

    $projectId = $this->tarefaA->ID_projeto;
    $teamId = $this->tarefaA->ID_equipe;

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $this->deleteJson(route('api.projects.destroy', [
        'project' => $projectId,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    $this->assertDatabaseMissing('projeto', [
        'ID_projeto' => $projectId,
    ]);

    $this->assertDatabaseMissing('tarefa', [
        'ID_tarefa' => $this->tarefaA->getKey(),
    ]);

    $this->assertDatabaseHas('equipe', [
        'ID_equipe' => $teamId,
    ]);

    $this->assertDatabaseHas('pontos_usuario', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'ID_tarefa' => null,
        'pontos' => 2,
        'chave_idempotencia' => "conclusao:{$this->tarefaA->getKey()}:{$this->colaborador->getKey()}",
    ]);

    expect((int) $this->colaborador->fresh()->pontos_totais)
        ->toBe($initialPoints + 2);

    expect($this->workspaceA->fresh())->not->toBeNull();
});

test('workspace deletion rejects inconsistent cross workspace links', function () {
    DB::table('tarefa')
        ->where('ID_tarefa', $this->tarefaB->getKey())
        ->update([
            'ID_projeto' => $this->tarefaA->ID_projeto,
        ]);

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspaceA->id,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertStatus(409);

    expect($this->workspaceA->fresh())->not->toBeNull();
    expect($this->workspaceB->fresh())->not->toBeNull();
    expect($this->tarefaA->fresh())->not->toBeNull();
    expect($this->tarefaB->fresh())->not->toBeNull();

    $this->assertDatabaseHas('projeto', [
        'ID_projeto' => $this->tarefaA->ID_projeto,
    ]);
});
