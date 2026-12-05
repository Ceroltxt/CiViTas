<?php

use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createWorkspaceTestUser(bool $verified = true): Funcionario
{
    $funcionario = Funcionario::query()->create([
        'nome' => 'Usuario',
        'sobrenome' => 'Teste',
        'data_nascimento' => '2000-01-01',
        'email' => fake()->unique()->safeEmail(),
        'CPF' => null,
        'pontos_totais' => 0,
        'senha' => 'secret-password',
        'ID_cargo' => null,
    ]);

    if ($verified) {
        $funcionario->markEmailAsVerified();
    }

    return $funcionario;
}

test('unauthenticated user cannot create workspace', function () {
    $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Workspace Teste',
    ])->assertUnauthorized();

    $this->assertDatabaseCount('workspaces', 0);
});

test('unverified user cannot create workspace', function () {
    Sanctum::actingAs(createWorkspaceTestUser(false));

    $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Workspace Teste',
    ])->assertForbidden();

    $this->assertDatabaseCount('workspaces', 0);
});

test('verified user without workspace can create one', function () {
    $funcionario = createWorkspaceTestUser();

    Sanctum::actingAs($funcionario);

    expect($funcionario->workspaces()->count())->toBe(0);

    $response = $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Meu Workspace',
    ])->assertCreated()
        ->assertJsonPath('nome', 'Meu Workspace')
        ->assertJsonPath('role', 'admin')
        ->assertJsonStructure(['id', 'nome', 'role']);

    $this->assertDatabaseHas('workspaces', [
        'id' => $response->json('id'),
        'nome' => 'Meu Workspace',
    ]);

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $response->json('id'),
        'matricula_funcionario' => $funcionario->getKey(),
        'role' => 'admin',
    ]);
});

test('workspace creation does not change global cargo', function () {
    $funcionario = createWorkspaceTestUser();
    $originalCargo = $funcionario->ID_cargo;

    Sanctum::actingAs($funcionario);

    $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Novo Workspace',
    ])->assertCreated();

    expect($funcionario->fresh()->ID_cargo)->toBe($originalCargo);
});

test('workspace role cannot be controlled by request payload', function () {
    $funcionario = createWorkspaceTestUser();
    $other = createWorkspaceTestUser();

    Sanctum::actingAs($funcionario);

    $response = $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Workspace Seguro',
        'role' => 'colaborador',
        'matricula_funcionario' => $other->getKey(),
    ])->assertCreated()
        ->assertJsonPath('role', 'admin');

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $response->json('id'),
        'matricula_funcionario' => $funcionario->getKey(),
        'role' => 'admin',
    ]);

    $this->assertDatabaseMissing('workspace_funcionario', [
        'workspace_id' => $response->json('id'),
        'matricula_funcionario' => $other->getKey(),
    ]);
});

test('workspace name is trimmed before saving', function () {
    Sanctum::actingAs(createWorkspaceTestUser());

    $this->postJson(route('api.workspaces.store'), [
        'nome' => '   Minha Empresa   ',
    ])->assertCreated()
        ->assertJsonPath('nome', 'Minha Empresa');

    $this->assertDatabaseHas('workspaces', [
        'nome' => 'Minha Empresa',
    ]);
});

test('invalid workspace names are rejected', function ($payload) {
    Sanctum::actingAs(createWorkspaceTestUser());

    $this->postJson(route('api.workspaces.store'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['nome']);

    $this->assertDatabaseCount('workspaces', 0);
})->with([
    'missing name' => [[]],
    'null name' => [['nome' => null]],
    'empty name' => [['nome' => '']],
    'whitespace name' => [['nome' => '   ']],
    'short name' => [['nome' => 'AB']],
    'long name' => [['nome' => str_repeat('A', 101)]],
    'numeric name' => [['nome' => 123]],
    'array name' => [['nome' => ['Teste']]],
]);

test('user can list workspaces without selecting one', function () {
    Sanctum::actingAs(createWorkspaceTestUser());

    $this->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertExactJson([]);
});

test('workspace listing only returns user memberships', function () {
    $funcionario = createWorkspaceTestUser();
    $other = createWorkspaceTestUser();

    $ownWorkspace = Workspace::create([
        'nome' => 'Meu Workspace',
    ]);

    $otherWorkspace = Workspace::create([
        'nome' => 'Outro Workspace',
    ]);

    $ownWorkspace->usuarios()->attach(
        $funcionario->getKey(),
        ['role' => 'admin']
    );

    $otherWorkspace->usuarios()->attach(
        $other->getKey(),
        ['role' => 'admin']
    );

    Sanctum::actingAs($funcionario);

    $this->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $ownWorkspace->id)
        ->assertJsonPath('0.role', 'admin');
});

test('different workspaces can have the same name', function () {
    Sanctum::actingAs(createWorkspaceTestUser());

    $first = $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Minha Empresa',
    ])->assertCreated();

    $second = $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Minha Empresa',
    ])->assertCreated();

    expect($first->json('id'))->not->toBe($second->json('id'));

    $this->assertDatabaseCount('workspaces', 2);
});

test('newly created workspace appears in user listing', function () {
    Sanctum::actingAs(createWorkspaceTestUser());

    $created = $this->postJson(route('api.workspaces.store'), [
        'nome' => 'Novo Workspace',
    ])->assertCreated();

    $this->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $created->json('id'))
        ->assertJsonPath('0.nome', 'Novo Workspace')
        ->assertJsonPath('0.role', 'admin');
});
