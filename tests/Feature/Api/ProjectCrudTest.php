<?php

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->withHeader('X-Workspace-Id', (string) $workspace->id);
});

function actingAsAdminProject(): Funcionario
{
    $admin = Funcionario::query()->where('email', 'admin@civitas.test')->firstOrFail();
    Sanctum::actingAs($admin);

    return $admin;
}

test('admin can create a new project in database', function () {
    actingAsAdminProject();

    $response = $this->postJson(route('api.projects.store'), [
        'gestores' => [Funcionario::query()->where('email', 'gestor@civitas.test')->firstOrFail()->getKey()],
        'nome' => 'Projeto Novo Centro Urbano',
        'descricao' => 'Revitalização do centro da cidade com novos espaços públicos',
        'prioridade' => 'alta',
        'data_inicio' => now()->format('Y-m-d'),
        'data_previsao_fim' => now()->addMonths(6)->format('Y-m-d'),
    ]);

    $response->assertCreated();

    $this->assertDatabaseHas('projeto', [
        'nome' => 'Projeto Novo Centro Urbano',
        'prioridade' => 'alta',
    ]);
});

test('admin can update project details', function () {
    actingAsAdminProject();

    $project = Projeto::query()->firstOrFail();

    $response = $this->putJson(route('api.projects.update', ['project' => $project->ID_projeto]), [
        'nome' => 'Projeto Nome Atualizado',
        'prioridade' => 'baixa',
    ]);

    $response->assertOk();

    $this->assertDatabaseHas('projeto', [
        'ID_projeto' => $project->ID_projeto,
        'nome' => 'Projeto Nome Atualizado',
        'prioridade' => 'baixa',
    ]);
});

test('admin can delete a project from database', function () {
    actingAsAdminProject();

    $project = Projeto::query()->firstOrFail();
    $project = $project->replicate();
    $project->nome = 'Projeto sem tarefas';
    $project->save();

    $projectId = $project->ID_projeto;

    $response = $this->deleteJson(
        route('api.projects.destroy', ['project' => $projectId]),
        ['confirmation' => 'EXCLUIR']
    );

    $response->assertOk();

    $this->assertDatabaseMissing('projeto', [
        'ID_projeto' => $projectId,
    ]);
});

test('admin can delete a project with linked tasks', function () {
    actingAsAdminProject();

    $project = Projeto::query()->whereHas('tarefas')->firstOrFail();

    $taskIds = $project->tarefas()->pluck('ID_tarefa')->all();

    expect($taskIds)->not->toBeEmpty();

    $this->deleteJson(route('api.projects.destroy', [
        'project' => $project->ID_projeto,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    $this->assertDatabaseMissing('projeto', [
        'ID_projeto' => $project->ID_projeto,
    ]);

    foreach ($taskIds as $taskId) {
        $this->assertDatabaseMissing('tarefa', [
            'ID_tarefa' => $taskId,
        ]);
    }
});

test('admin cannot delete a project without confirmation', function () {
    actingAsAdminProject();

    $project = Projeto::query()->whereHas('tarefas')->firstOrFail();

    $this->deleteJson(route('api.projects.destroy', [
        'project' => $project->ID_projeto,
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['confirmation']);

    $this->assertDatabaseHas('projeto', [
        'ID_projeto' => $project->ID_projeto,
    ]);

    expect($project->tarefas()->exists())->toBeTrue();
});

test('admin cannot delete a project with incorrect confirmation', function () {
    actingAsAdminProject();

    $project = Projeto::query()->whereHas('tarefas')->firstOrFail();

    $this->deleteJson(route('api.projects.destroy', [
        'project' => $project->ID_projeto,
    ]), [
        'confirmation' => 'CANCELAR',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['confirmation']);

    $this->assertDatabaseHas('projeto', [
        'ID_projeto' => $project->ID_projeto,
    ]);

    expect($project->tarefas()->exists())->toBeTrue();
});

test('admin can create a project without a manager', function () {
    actingAsAdminProject();

    foreach ([
        ['nome' => 'Projeto sem gestor'],
        ['nome' => 'Projeto com lista vazia', 'gestores' => []],
    ] as $payload) {
        $this->postJson(route('api.projects.store'), $payload)
            ->assertCreated();

        $this->assertDatabaseHas('projeto', [
            'nome' => $payload['nome'],
            'matricula_gestor' => null,
        ]);
    }
});

test('admin can assign and remove a project manager', function () {
    actingAsAdminProject();

    $this->postJson(route('api.projects.store'), [
        'nome' => 'Projeto para atribuição posterior',
    ])->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto para atribuição posterior')
        ->firstOrFail();

    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $route = route('api.projects.update', [
        'project' => $project->getKey(),
    ]);

    $this->putJson($route, [
        'gestores' => [$gestor->getKey()],
    ])->assertOk();

    expect((int) $project->fresh()->matricula_gestor)
        ->toBe((int) $gestor->getKey());

    $this->putJson($route, [
        'nome' => 'Projeto atualizado',
    ])->assertOk();

    expect((int) $project->fresh()->matricula_gestor)
        ->toBe((int) $gestor->getKey());

    $this->putJson($route, [
        'gestores' => [],
    ])->assertOk();

    expect($project->fresh()->matricula_gestor)->toBeNull();
});

test('admin cannot assign a manager from another workspace', function () {
    $admin = actingAsAdminProject();

    $workspace = Workspace::query()->create([
        'nome' => 'Workspace sem gestores',
    ]);

    $workspace->usuarios()->attach($admin->getKey(), [
        'role' => 'admin',
    ]);

    $this->withHeader('X-Workspace-Id', (string) $workspace->id);

    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $this->postJson(route('api.projects.store'), [
        'nome' => 'Projeto inválido',
        'gestores' => [$gestor->getKey()],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('gestores.0');

    $this->postJson(route('api.projects.store'), [
        'nome' => 'Projeto isolado sem gestor',
    ])->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto isolado sem gestor')
        ->firstOrFail();

    $this->putJson(route('api.projects.update', [
        'project' => $project->getKey(),
    ]), [
        'gestores' => [$gestor->getKey()],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('gestores.0');

    expect($project->fresh()->matricula_gestor)->toBeNull();
});

test('manager cannot change the manager responsible for a project', function () {
    actingAsAdminProject();

    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $this->postJson(route('api.projects.store'), [
        'nome' => 'Projeto com gestor responsável',
        'gestores' => [$gestor->getKey()],
    ])->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto com gestor responsável')
        ->firstOrFail();

    Sanctum::actingAs($gestor);

    $this->putJson(route('api.projects.update', [
        'project' => $project->getKey(),
    ]), [
        'gestores' => [],
    ])->assertForbidden();

    expect((int) $project->fresh()->matricula_gestor)
        ->toBe((int) $gestor->getKey());
});
