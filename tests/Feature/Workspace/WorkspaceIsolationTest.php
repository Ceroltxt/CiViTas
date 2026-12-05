<?php

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->workspaceA = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->workspaceB = Workspace::query()->create([
        'nome' => 'Workspace Isolado',
    ]);

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->projetoB = Projeto::query()->firstOrFail()->replicate();
    $this->projetoB->workspace_id = $this->workspaceB->id;
    $this->projetoB->nome = 'Projeto Privado B';
    $this->projetoB->save();

    $this->equipeB = Equipe::query()->firstOrFail()->replicate();
    $this->equipeB->workspace_id = $this->workspaceB->id;
    $this->equipeB->nome = 'Equipe Privada B';
    $this->equipeB->save();

    $this->projetoB->equipes()->attach(
        $this->equipeB->getKey()
    );

    $this->tarefaB = Tarefa::query()
        ->where('pessoal', false)
        ->firstOrFail()
        ->replicate();

    $this->tarefaB->workspace_id = $this->workspaceB->id;
    $this->tarefaB->nome = 'Tarefa Privada B';
    $this->tarefaB->ID_projeto = $this->projetoB->getKey();
    $this->tarefaB->ID_equipe = $this->equipeB->getKey();
    $this->tarefaB->save();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );
});

test('admin cannot see projects from another workspace', function () {
    $this->getJson('/api/projects')
        ->assertOk()
        ->assertDontSee('Projeto Privado B');
});

test('admin cannot see teams from another workspace', function () {
    $this->getJson('/api/teams')
        ->assertOk()
        ->assertDontSee('Equipe Privada B');
});

test('admin cannot see tasks from another workspace', function () {
    $this->getJson('/api/tasks')
        ->assertOk()
        ->assertDontSee('Tarefa Privada B');
});

test('admin cannot access task details from another workspace', function () {
    $this->getJson('/api/tasks/'.$this->tarefaB->getKey())
        ->assertForbidden();
});

test('admin cannot update projects from another workspace', function () {
    $this->putJson(
        '/api/projects/'.$this->projetoB->getKey(),
        ['nome' => 'Projeto Alterado']
    )->assertForbidden();

    expect($this->projetoB->fresh()->nome)
        ->toBe('Projeto Privado B');
});

test('admin cannot delete projects from another workspace', function () {
    $this->deleteJson(
        '/api/projects/'.$this->projetoB->getKey()
    )->assertForbidden();

    expect($this->projetoB->fresh())->not->toBeNull();
});

test('admin cannot delete teams from another workspace', function () {
    $this->deleteJson(
        '/api/teams/'.$this->equipeB->getKey()
    )->assertForbidden();

    expect($this->equipeB->fresh())->not->toBeNull();
});

test('admin cannot delete tasks from another workspace', function () {
    $this->deleteJson(
        '/api/tasks/'.$this->tarefaB->getKey()
    )->assertForbidden();

    expect($this->tarefaB->fresh())->not->toBeNull();
});

test('admin cannot create tasks in another workspace project', function () {
    $this->postJson('/api/tasks', [
        'nome' => 'Tentativa de tarefa externa',
        'prioridade' => 'alta',
        'data_prazo' => now()->addDays(5)->format('Y-m-d'),
        'ID_projeto' => $this->projetoB->getKey(),
        'ID_equipe' => $this->equipeB->getKey(),
    ])->assertUnprocessable();

    $this->assertDatabaseMissing('tarefa', [
        'nome' => 'Tentativa de tarefa externa',
    ]);
});

test('admin cannot transfer tasks to another workspace', function () {
    $tarefa = Tarefa::query()
        ->where('workspace_id', $this->workspaceA->id)
        ->where('pessoal', false)
        ->firstOrFail();

    $projetoOriginal = $tarefa->ID_projeto;
    $equipeOriginal = $tarefa->ID_equipe;

    $this->putJson('/api/tasks/'.$tarefa->getKey(), [
        'ID_projeto' => $this->projetoB->getKey(),
        'ID_equipe' => $this->equipeB->getKey(),
    ])->assertUnprocessable();

    $tarefa->refresh();

    expect($tarefa->ID_projeto)->toBe($projetoOriginal)
        ->and($tarefa->ID_equipe)->toBe($equipeOriginal);
});
