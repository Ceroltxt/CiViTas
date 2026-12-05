<?php

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\HistoricoTarefa;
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

function seedAuditIsolationRecords($scenario): void
{
    $taskA = Tarefa::query()
        ->where('workspace_id', $scenario->workspaceA->id)
        ->where('pessoal', false)
        ->firstOrFail();

    foreach ([
        [$taskA, 'Registro permitido A'],
        [$scenario->tarefaB, 'Registro privado B'],
    ] as [$task, $details]) {
        HistoricoTarefa::query()->create([
            'acao' => 'Teste de auditoria',
            'detalhes' => $details,
            'ID_tarefa' => $task->getKey(),
            'matricula_funcionario' => $scenario->admin->getKey(),
        ]);
    }
}

test('audit logs respect workspace isolation', function () {
    seedAuditIsolationRecords($this);

    $this->getJson('/api/audit-logs')
        ->assertOk()
        ->assertSee('Registro permitido A')
        ->assertDontSee('Registro privado B');
});

test('audit filter options respect workspace isolation', function () {
    $this->getJson('/api/audit-logs/filters')
        ->assertOk()
        ->assertJsonStructure([
            'projects',
            'teams',
            'managers',
            'tasks',
        ])
        ->assertDontSee('Projeto Privado B')
        ->assertDontSee('Equipe Privada B')
        ->assertDontSee('Tarefa Privada B');
});

test('audit CSV export respects workspace isolation', function () {
    seedAuditIsolationRecords($this);

    $response = $this->get('/api/audit-logs/export');

    $response->assertOk();

    expect($response->streamedContent())
        ->toContain('Registro permitido A')
        ->not->toContain('Registro privado B');
});

test('audit access respects workspace role', function ($role, $expectedStatus) {
    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspaceA->id)
        ->where('matricula_funcionario', $this->admin->getKey())
        ->update(['role' => $role]);

    foreach ([
        '/api/audit-logs',
        '/api/audit-logs/filters',
        '/api/audit-logs/export',
    ] as $endpoint) {
        $this->getJson($endpoint)
            ->assertStatus($expectedStatus);
    }
})->with([
    'admin' => ['admin', 200],
    'gestor' => ['gestor', 200],
    'colaborador' => ['colaborador', 403],
]);

test('audit CSV neutralizes spreadsheet formulas', function () {
    $task = Tarefa::query()
        ->where('workspace_id', $this->workspaceA->id)
        ->where('pessoal', false)
        ->firstOrFail();

    $values = [
        '=1+1',
        '+1+1',
        '-1+1',
        '@SUM(1)',
        ' =1+1',
        'Texto normal',
    ];

    foreach ($values as $value) {
        HistoricoTarefa::query()->create([
            'acao' => 'Teste CSV',
            'detalhes' => $value,
            'ID_tarefa' => $task->getKey(),
            'matricula_funcionario' => $this->admin->getKey(),
        ]);
    }

    $response = $this->get('/api/audit-logs/export');
    $response->assertOk();

    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $response->streamedContent());
    rewind($stream);

    $details = [];

    while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        if (($row[3] ?? '') === 'Teste CSV') {
            $details[] = $row[4];
        }
    }

    fclose($stream);

    foreach ($values as $value) {
        $expected = $value === 'Texto normal'
            ? $value
            : "'".$value;

        expect($details)->toContain($expected);

        $this->assertDatabaseHas('historico_tarefa', [
            'ID_tarefa' => $task->getKey(),
            'detalhes' => $value,
        ]);
    }
});

test('audit logs respect manager task scope', function () {
    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $base = Tarefa::query()
        ->where('workspace_id', $this->workspaceA->id)
        ->where('pessoal', false)
        ->firstOrFail();

    foreach ([
        [$gestor->getKey(), 'Auditoria permitida gestor'],
        [$this->admin->getKey(), 'Auditoria restrita gestor'],
    ] as [$owner, $details]) {
        $task = $base->replicate();
        $task->nome = $details;
        $task->ID_projeto = null;
        $task->ID_equipe = null;
        $task->matricula_gestor = $owner;
        $task->save();

        HistoricoTarefa::query()->create([
            'acao' => 'Teste escopo gestor',
            'detalhes' => $details,
            'ID_tarefa' => $task->getKey(),
            'matricula_funcionario' => $owner,
        ]);
    }

    Sanctum::actingAs($gestor);

    $this->getJson('/api/audit-logs')
        ->assertOk()
        ->assertSee('Auditoria permitida gestor')
        ->assertDontSee('Auditoria restrita gestor');

    $this->getJson('/api/audit-logs/filters')
        ->assertOk()
        ->assertSee('Auditoria permitida gestor')
        ->assertDontSee('Auditoria restrita gestor');

    $response = $this->get('/api/audit-logs/export');
    $response->assertOk();

    expect($response->streamedContent())
        ->toContain('Auditoria permitida gestor')
        ->not->toContain('Auditoria restrita gestor');
});
