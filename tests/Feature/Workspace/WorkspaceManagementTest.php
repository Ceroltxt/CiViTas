<?php

use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createWorkspaceManagementUser(): Funcionario
{
    $user = Funcionario::query()->create([
        'nome' => 'Usuario',
        'sobrenome' => 'Teste',
        'data_nascimento' => '2000-01-01',
        'email' => fake()->unique()->safeEmail(),
        'CPF' => null,
        'pontos_totais' => 0,
        'senha' => 'secret-password',
        'ID_cargo' => null,
    ]);

    $user->markEmailAsVerified();

    return $user;
}

beforeEach(function () {
    $this->admin = createWorkspaceManagementUser();

    $this->workspace = Workspace::query()->create([
        'nome' => 'Workspace Original',
    ]);

    $this->workspace->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    Sanctum::actingAs($this->admin);
});

test('admin can rename workspace without selecting it', function () {
    $this->patchJson(route('api.workspaces.update', [
        'workspace' => $this->workspace->id,
    ]), [
        'nome' => '   Workspace Atualizado   ',
    ])->assertOk()
        ->assertJsonPath('nome', 'Workspace Atualizado')
        ->assertJsonPath('role', 'admin');

    expect($this->workspace->fresh()->nome)
        ->toBe('Workspace Atualizado');
});

test('invalid workspace names cannot be saved', function ($payload) {
    $this->patchJson(route('api.workspaces.update', [
        'workspace' => $this->workspace->id,
    ]), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['nome']);

    expect($this->workspace->fresh()->nome)
        ->toBe('Workspace Original');
})->with([
    'missing' => [[]],
    'empty' => [['nome' => '']],
    'null' => [['nome' => null]],
    'short' => [['nome' => 'AB']],
    'long' => [['nome' => str_repeat('A', 101)]],
    'numeric' => [['nome' => 123]],
    'array' => [['nome' => ['Teste']]],
]);

test('non administrators cannot rename or delete workspace', function ($role) {
    $user = createWorkspaceManagementUser();

    if ($role !== 'external') {
        $this->workspace->usuarios()->attach(
            $user->getKey(),
            ['role' => $role]
        );
    }

    Sanctum::actingAs($user);

    $this->patchJson(route('api.workspaces.update', [
        'workspace' => $this->workspace->id,
    ]), [
        'nome' => 'Alteracao indevida',
    ])->assertForbidden();

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspace->id,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertForbidden();

    expect($this->workspace->fresh()->nome)
        ->toBe('Workspace Original');
})->with([
    'gestor',
    'colaborador',
    'external',
]);

test('workspace deletion requires valid confirmation', function ($payload) {
    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspace->id,
    ]), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['confirmation']);

    expect($this->workspace->fresh())->not->toBeNull();
})->with([
    'missing' => [[]],
    'incorrect' => [['confirmation' => 'CANCELAR']],
    'empty' => [['confirmation' => '']],
]);

test('admin can delete workspace without deleting user accounts', function () {
    $member = createWorkspaceManagementUser();

    $this->workspace->usuarios()->attach(
        $member->getKey(),
        ['role' => 'colaborador']
    );

    $workspaceId = $this->workspace->id;

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $workspaceId,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    $this->assertDatabaseMissing('workspaces', [
        'id' => $workspaceId,
    ]);

    $this->assertDatabaseMissing('workspace_funcionario', [
        'workspace_id' => $workspaceId,
    ]);

    expect($this->admin->fresh())->not->toBeNull();
    expect($member->fresh())->not->toBeNull();
});

test('deleting workspace preserves other workspaces and memberships', function () {
    $other = Workspace::query()->create([
        'nome' => 'Workspace Preservado',
    ]);

    $other->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    $this->withHeader('X-Workspace-Id', (string) $other->id);

    $this->deleteJson(route('api.workspaces.destroy', [
        'workspace' => $this->workspace->id,
    ]), [
        'confirmation' => 'EXCLUIR',
    ])->assertOk();

    $this->assertDatabaseMissing('workspaces', [
        'id' => $this->workspace->id,
    ]);

    $this->assertDatabaseHas('workspaces', [
        'id' => $other->id,
        'nome' => 'Workspace Preservado',
    ]);

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $other->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'role' => 'admin',
    ]);

    $this->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.nome', 'Workspace Preservado');
});
