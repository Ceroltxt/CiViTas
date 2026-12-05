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

    $workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->withHeader('X-Workspace-Id', (string) $workspace->id);
});

function actingAsAdmin(): Funcionario
{
    $admin = Funcionario::query()->where('email', 'admin@civitas.test')->firstOrFail();
    Sanctum::actingAs($admin);

    return $admin;
}

test('admin can fetch gestores list for allocation dropdown', function () {
    actingAsAdmin();

    $response = $this->getJson(route('api.gestores'));

    $response->assertOk();
    $gestores = $response->json();
    $list = is_array($gestores) && isset($gestores['data']) ? $gestores['data'] : $gestores;

    expect(count($list))->toBeGreaterThan(0);
});

test('admin can create a new team and allocate a gestor in database', function () {
    actingAsAdmin();

    $gestor = Funcionario::query()->where('email', 'gestor@civitas.test')->firstOrFail();
    $colaborador = Funcionario::query()->where('email', 'ana@civitas.test')->firstOrFail();

    $response = $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe de Infraestrutura',
        'matricula_gestor' => $gestor->matricula_funcionario,
        'membros' => [$colaborador->matricula_funcionario],
    ]);

    $response->assertCreated();

    $name = $response->json('name') ?? $response->json('data.name');
    expect($name)->toBe('Equipe de Infraestrutura');

    $this->assertDatabaseHas('equipe', [
        'nome' => 'Equipe de Infraestrutura',
        'matricula_gestor' => $gestor->matricula_funcionario,
    ]);
});

test('admin can delete a team from database', function () {
    actingAsAdmin();

    $team = Equipe::query()->firstOrFail();
    $team = $team->replicate();
    $team->nome = 'Equipe sem tarefas';
    $team->save();

    $teamId = $team->ID_equipe;

    $response = $this->deleteJson(route('api.teams.destroy', ['team' => $teamId]));

    $response->assertOk();

    $this->assertDatabaseMissing('equipe', [
        'ID_equipe' => $teamId,
    ]);
});

test('admin cannot delete a team with linked tasks', function () {
    actingAsAdmin();

    $task = Tarefa::query()
        ->whereNotNull('ID_equipe')
        ->firstOrFail();

    $team = Equipe::query()->findOrFail($task->ID_equipe);

    $this->deleteJson(route('api.teams.destroy', [
        'team' => $team->ID_equipe,
    ]))->assertStatus(409);

    $this->assertDatabaseHas('equipe', [
        'ID_equipe' => $team->ID_equipe,
    ]);

    $this->assertDatabaseHas('tarefa', [
        'ID_tarefa' => $task->ID_tarefa,
        'ID_equipe' => $team->ID_equipe,
    ]);
});

function teamAuthorizationScenario($test): array
{
    $admin = actingAsAdmin();

    $gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $colaborador = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $test->postJson(route('api.projects.store'), [
        'nome' => 'Projeto de autorização de equipes',
        'gestores' => [$gestor->getKey()],
    ])->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto de autorização de equipes')
        ->firstOrFail();

    $test->postJson(route('api.projects.store'), [
        'nome' => 'Projeto fora da gestão',
        'gestores' => [$admin->getKey()],
    ])->assertCreated();

    $otherProject = Projeto::query()
        ->where('nome', 'Projeto fora da gestão')
        ->firstOrFail();

    $team = Equipe::query()->create([
        'nome' => 'Equipe de autorização',
        'matricula_gestor' => $admin->getKey(),
        'workspace_id' => $workspace->id,
        'pontos_totais' => 0,
    ]);

    $team->projetos()->attach($project->getKey());

    $otherTeam = Equipe::query()->create([
        'nome' => 'Equipe fora da gestão',
        'matricula_gestor' => $admin->getKey(),
        'workspace_id' => $workspace->id,
        'pontos_totais' => 0,
    ]);

    $otherTeam->projetos()->attach($otherProject->getKey());

    return compact(
        'admin',
        'gestor',
        'colaborador',
        'workspace',
        'project',
        'otherProject',
        'team',
        'otherTeam'
    );
}

test('manager can create team in assigned project', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe criada pelo gestor',
        'matricula_gestor' => $s['gestor']->getKey(),
        'ID_projeto' => $s['project']->getKey(),
        'membros' => [$s['colaborador']->getKey()],
    ])->assertCreated();

    $team = Equipe::query()
        ->where('nome', 'Equipe criada pelo gestor')
        ->firstOrFail();

    expect((int) $team->matricula_gestor)
        ->toBe((int) $s['gestor']->getKey());

    expect($team->projetos()->whereKey($s['project']->getKey())->exists())
        ->toBeTrue();

    expect($team->membros()->whereKey($s['colaborador']->getKey())->exists())
        ->toBeTrue();
});

test('manager can view assigned project team without membership', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    expect($s['team']->membros()->whereKey($s['gestor']->getKey())->exists())
        ->toBeFalse();

    $this->getJson(route('api.teams.members', [
        'team' => $s['team']->getKey(),
    ]))->assertOk();

    $response = $this->getJson(route('api.teams'))->assertOk();

    $list = collect($response->json('data') ?? $response->json());

    expect($list->contains(
        fn ($team) => (string) $team['id'] === (string) $s['team']->getKey()
    ))->toBeTrue();

    expect($list->contains(
        fn ($team) => (string) $team['id'] === (string) $s['otherTeam']->getKey()
    ))->toBeFalse();
});

test('manager can add and remove members in assigned project team', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->postJson(route('api.teams.members.add', [
        'team' => $s['team']->getKey(),
    ]), [
        'matricula_funcionario' => $s['colaborador']->getKey(),
    ])->assertSuccessful();

    expect($s['team']->membros()->whereKey($s['colaborador']->getKey())->exists())
        ->toBeTrue();

    $this->deleteJson(route('api.teams.members.remove', [
        'team' => $s['team']->getKey(),
        'funcionario' => $s['colaborador']->getKey(),
    ]))->assertSuccessful();

    expect($s['team']->membros()->whereKey($s['colaborador']->getKey())->exists())
        ->toBeFalse();
});

test('manager cannot create team in unrelated project', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe não autorizada',
        'matricula_gestor' => $s['gestor']->getKey(),
        'ID_projeto' => $s['otherProject']->getKey(),
    ])->assertForbidden();

    $this->assertDatabaseMissing('equipe', [
        'nome' => 'Equipe não autorizada',
    ]);
});

test('manager cannot create team without assigned project', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe sem projeto',
        'matricula_gestor' => $s['gestor']->getKey(),
    ])->assertForbidden();

    $this->assertDatabaseMissing('equipe', [
        'nome' => 'Equipe sem projeto',
    ]);
});

test('manager cannot assign another manager when creating team', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe com gestor indevido',
        'matricula_gestor' => $s['admin']->getKey(),
        'ID_projeto' => $s['project']->getKey(),
    ])->assertForbidden();

    $this->assertDatabaseMissing('equipe', [
        'nome' => 'Equipe com gestor indevido',
    ]);
});

test('manager cannot change team manager', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->putJson(route('api.teams.update', [
        'team' => $s['team']->getKey(),
    ]), [
        'matricula_gestor' => $s['gestor']->getKey(),
    ])->assertForbidden();

    expect((int) $s['team']->fresh()->matricula_gestor)
        ->toBe((int) $s['admin']->getKey());
});

test('manager cannot transfer or detach assigned project team', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    foreach ([$s['otherProject']->getKey(), null] as $projectId) {
        $this->putJson(route('api.teams.update', [
            'team' => $s['team']->getKey(),
        ]), [
            'ID_projeto' => $projectId,
        ])->assertForbidden();
    }

    expect($s['team']->projetos()->count())->toBe(1);

    expect($s['team']->projetos()->whereKey($s['project']->getKey())->exists())
        ->toBeTrue();
});

test('manager can update team name without changing allocation', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->putJson(route('api.teams.update', [
        'team' => $s['team']->getKey(),
    ]), [
        'nome' => 'Equipe renomeada',
        'matricula_gestor' => $s['admin']->getKey(),
        'ID_projeto' => $s['project']->getKey(),
    ])->assertOk();

    expect($s['team']->fresh()->nome)->toBe('Equipe renomeada');
});

test('manager cannot delete assigned project team', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->deleteJson(route('api.teams.destroy', [
        'team' => $s['team']->getKey(),
    ]))->assertForbidden();

    $this->assertDatabaseHas('equipe', [
        'ID_equipe' => $s['team']->getKey(),
    ]);
});

test('manager cannot manage unrelated team', function () {
    $s = teamAuthorizationScenario($this);

    Sanctum::actingAs($s['gestor']);

    $this->getJson(route('api.teams.members', [
        'team' => $s['otherTeam']->getKey(),
    ]))->assertForbidden();

    $this->postJson(route('api.teams.members.add', [
        'team' => $s['otherTeam']->getKey(),
    ]), [
        'matricula_funcionario' => $s['colaborador']->getKey(),
    ])->assertForbidden();

    $this->putJson(route('api.teams.update', [
        'team' => $s['otherTeam']->getKey(),
    ]), [
        'nome' => 'Alteração indevida',
    ])->assertForbidden();
});

test('collaborator can view own team but not unrelated team', function () {
    $s = teamAuthorizationScenario($this);

    $s['team']->membros()->attach($s['colaborador']->getKey());

    Sanctum::actingAs($s['colaborador']);

    $this->getJson(route('api.teams.members', [
        'team' => $s['team']->getKey(),
    ]))->assertOk();

    $this->getJson(route('api.teams.members', [
        'team' => $s['otherTeam']->getKey(),
    ]))->assertForbidden();

    $response = $this->getJson(route('api.teams'))->assertOk();

    $list = collect($response->json('data') ?? $response->json());

    expect($list->contains(
        fn ($team) => (string) $team['id'] === (string) $s['team']->getKey()
    ))->toBeTrue();

    expect($list->contains(
        fn ($team) => (string) $team['id'] === (string) $s['otherTeam']->getKey()
    ))->toBeFalse();
});

test('collaborator cannot manage own team', function () {
    $s = teamAuthorizationScenario($this);

    $s['team']->membros()->attach($s['colaborador']->getKey());

    Sanctum::actingAs($s['colaborador']);

    $this->putJson(route('api.teams.update', [
        'team' => $s['team']->getKey(),
    ]), [
        'nome' => 'Alteração não permitida',
    ])->assertForbidden();

    $this->postJson(route('api.teams.members.add', [
        'team' => $s['team']->getKey(),
    ]), [
        'matricula_funcionario' => $s['gestor']->getKey(),
    ])->assertForbidden();

    $this->deleteJson(route('api.teams.members.remove', [
        'team' => $s['team']->getKey(),
        'funcionario' => $s['colaborador']->getKey(),
    ]))->assertForbidden();

    expect($s['team']->membros()->whereKey($s['colaborador']->getKey())->exists())
        ->toBeTrue();
});

test('team access remains isolated between workspaces', function () {
    $s = teamAuthorizationScenario($this);

    $workspace = Workspace::query()->create([
        'nome' => 'Workspace isolado para equipes',
    ]);

    $workspace->usuarios()->attach($s['gestor']->getKey(), [
        'role' => 'admin',
    ]);

    Sanctum::actingAs($s['gestor']);

    $this->withHeader('X-Workspace-Id', (string) $workspace->id);

    $response = $this->getJson(route('api.teams.members', [
        'team' => $s['team']->getKey(),
    ]));

    expect($response->status())->toBeIn([403, 404]);

    $response = $this->getJson(route('api.teams'))->assertOk();

    $list = collect($response->json('data') ?? $response->json());

    expect($list)->toBeEmpty();
});

test('admin retains permission to change team allocation', function () {
    $s = teamAuthorizationScenario($this);

    $this->putJson(route('api.teams.update', [
        'team' => $s['team']->getKey(),
    ]), [
        'matricula_gestor' => $s['gestor']->getKey(),
        'ID_projeto' => $s['otherProject']->getKey(),
    ])->assertOk();

    expect((int) $s['team']->fresh()->matricula_gestor)
        ->toBe((int) $s['gestor']->getKey());

    expect($s['team']->projetos()->whereKey($s['otherProject']->getKey())->exists())
        ->toBeTrue();

    expect($s['team']->projetos()->whereKey($s['project']->getKey())->exists())
        ->toBeFalse();
});
