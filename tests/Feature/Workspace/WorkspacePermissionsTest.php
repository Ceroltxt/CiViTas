<?php

use App\Domain\Authorization\AppProfile;
use App\Domain\Authorization\Permissions;
use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use App\Support\Frontend\AppRoleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function workspacePermissionUser(): Funcionario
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

function workspaceWithRole(
    Funcionario $user,
    string $role
): Workspace {
    $workspace = Workspace::create([
        'nome' => fake()->company(),
    ]);

    $workspace->usuarios()->attach(
        $user->getKey(),
        ['role' => $role]
    );

    return $workspace;
}

test('workspace routes require explicit workspace header', function () {
    $user = workspacePermissionUser();

    workspaceWithRole($user, 'admin');

    Sanctum::actingAs($user);

    $this->getJson(route('api.navigation'))
        ->assertForbidden()
        ->assertJsonPath('code', 'WORKSPACE_REQUIRED');
});

test('invalid workspace headers are rejected', function ($header) {
    $user = workspacePermissionUser();

    workspaceWithRole($user, 'admin');

    Sanctum::actingAs($user);

    $this->withHeader('X-Workspace-Id', $header)
        ->getJson(route('api.navigation'))
        ->assertForbidden()
        ->assertJsonPath('code', 'WORKSPACE_REQUIRED');
})->with(['abc', '0', '-1', '1.5']);

test('user cannot select another users workspace', function () {
    $user = workspacePermissionUser();
    $other = workspacePermissionUser();

    workspaceWithRole($user, 'admin');

    $workspace = workspaceWithRole($other, 'admin');

    Sanctum::actingAs($user);

    $this->withHeader('X-Workspace-Id', (string) $workspace->id)
        ->getJson(route('api.navigation'))
        ->assertForbidden()
        ->assertJsonPath('code', 'WORKSPACE_ACCESS_DENIED');
});

test('workspace membership with invalid role is rejected', function () {
    $user = workspacePermissionUser();

    $workspace = workspaceWithRole($user, 'invalid');

    Sanctum::actingAs($user);

    $this->withHeader('X-Workspace-Id', (string) $workspace->id)
        ->getJson(route('api.navigation'))
        ->assertForbidden()
        ->assertJsonPath('code', 'WORKSPACE_ACCESS_DENIED');
});

test('user permissions change according to selected workspace', function () {
    $user = workspacePermissionUser();

    $admin = workspaceWithRole($user, 'admin');
    $gestor = workspaceWithRole($user, 'gestor');
    $colaborador = workspaceWithRole($user, 'colaborador');

    try {
        app()->instance('workspace_id', $admin->id);

        expect($user->workspaceRole())->toBe(AppProfile::Admin)
            ->and($user->hasPermission(Permissions::ACCESS_MANAGE))
            ->toBeTrue();

        app()->instance('workspace_id', $gestor->id);

        expect($user->workspaceRole())->toBe(AppProfile::Gestor)
            ->and($user->hasPermission(Permissions::TASKS_ASSIGN))
            ->toBeTrue()
            ->and($user->hasPermission(Permissions::ACCESS_MANAGE))
            ->toBeFalse();

        app()->instance('workspace_id', $colaborador->id);

        expect($user->workspaceRole())->toBe(AppProfile::Colaborador)
            ->and($user->hasPermission(Permissions::TASKS_ASSIGN))
            ->toBeFalse()
            ->and($user->hasPermission(Permissions::ACCESS_MANAGE))
            ->toBeFalse();
    } finally {
        app()->forgetInstance('workspace_id');
    }
});

test('another employee does not inherit authenticated admin permissions', function () {
    $admin = workspacePermissionUser();
    $member = workspacePermissionUser();
    $outsider = workspacePermissionUser();

    $workspace = workspaceWithRole($admin, 'admin');

    $workspace->usuarios()->attach(
        $member->getKey(),
        ['role' => 'colaborador']
    );

    app()->instance('workspace_id', $workspace->id);
    app()->instance('workspace_role', 'admin');

    try {
        expect($admin->hasPermission(Permissions::ACCESS_MANAGE))
            ->toBeTrue()
            ->and($member->workspaceRole())
            ->toBe(AppProfile::Colaborador)
            ->and($member->hasPermission(Permissions::ACCESS_MANAGE))
            ->toBeFalse()
            ->and($outsider->workspaceRole())
            ->toBeNull()
            ->and($outsider->permissionSlugs()->isEmpty())
            ->toBeTrue();
    } finally {
        app()->forgetInstance('workspace_id');
        app()->forgetInstance('workspace_role');
    }
});

test('frontend role resolver respects selected workspace', function () {
    $user = workspacePermissionUser();

    $admin = workspaceWithRole($user, 'admin');
    $gestor = workspaceWithRole($user, 'gestor');

    try {
        app()->instance('workspace_id', $admin->id);

        expect(AppRoleResolver::appRoleKey($user))->toBe('admin')
            ->and(AppRoleResolver::resolveFromFuncionario($user))
            ->toBe('Administrador');

        app()->instance('workspace_id', $gestor->id);

        expect(AppRoleResolver::appRoleKey($user))->toBe('gestor')
            ->and(AppRoleResolver::resolveFromFuncionario($user))
            ->toBe('Gestor');
    } finally {
        app()->forgetInstance('workspace_id');
    }
});

test('workspace context is cleared after request', function () {
    $user = workspacePermissionUser();

    $workspace = workspaceWithRole($user, 'admin');

    Sanctum::actingAs($user);

    $this->withHeader('X-Workspace-Id', (string) $workspace->id)
        ->getJson(route('api.navigation'))
        ->assertOk();

    expect(app()->bound('workspace_id'))->toBeFalse()
        ->and(app()->bound('workspace_role'))->toBeFalse();
});

test('global workspace listing does not require workspace header', function () {
    $user = workspacePermissionUser();

    workspaceWithRole($user, 'admin');

    Sanctum::actingAs($user);

    $this->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertJsonCount(1);
});

test('temporary public endpoints are no longer available', function () {
    $this->getJson('/api/temp-users')->assertNotFound();

    $this->postJson('/api/teams-test', [])->assertNotFound();
});
