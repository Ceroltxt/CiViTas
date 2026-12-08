<?php

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use App\Models\Workspace\WorkspaceInvite;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();

    $this->seed(DatabaseSeeder::class);

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->recipient = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->otherUser = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $this->workspace = Workspace::create([
        'nome' => 'Workspace de convites',
    ]);

    $this->workspace->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    Sanctum::actingAs($this->admin);

    $this->headers = [
        'X-Workspace-Id' => (string) $this->workspace->getKey(),
    ];
});

function createPendingWorkspaceInvite($test): WorkspaceInvite
{
    return WorkspaceInvite::create([
        'workspace_id' => $test->workspace->getKey(),
        'email' => $test->recipient->email,
        'role' => 'gestor',
        'token' => hash('sha256', Str::random(64)),
        'expires_at' => now()->addDays(7),
        'invited_by' => $test->admin->getKey(),
    ]);
}

it('creates an invitation without exposing its token', function () {
    $response = $this->postJson('/api/invites', [
        'email' => $this->recipient->email,
        'role' => 'gestor',
    ], $this->headers);

    $response->assertCreated()
        ->assertJsonMissingPath('invite.token');

    $invite = WorkspaceInvite::query()
        ->where('workspace_id', $this->workspace->getKey())
        ->firstOrFail();

    expect($invite->token)->toHaveLength(64);

    $this->assertDatabaseHas('workspace_invites', [
        'workspace_id' => $this->workspace->getKey(),
        'email' => $this->recipient->email,
        'role' => 'gestor',
        'invited_by' => $this->admin->getKey(),
    ]);
});

it('rejects duplicate pending invitations', function () {
    createPendingWorkspaceInvite($this);

    $this->postJson('/api/invites', [
        'email' => $this->recipient->email,
        'role' => 'colaborador',
    ], $this->headers)->assertConflict();
});

it('rejects invitations for existing members', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    $this->postJson('/api/invites', [
        'email' => $this->recipient->email,
        'role' => 'admin',
    ], $this->headers)->assertConflict();
});

it('rejects invalid invitation data', function () {
    $this->postJson('/api/invites', [
        'email' => 'invalid-email',
        'role' => 'invalid-role',
    ], $this->headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'role']);
});

it('prevents non administrators from inviting users', function () {
    $this->workspace->usuarios()->attach(
        $this->otherUser->getKey(),
        ['role' => 'gestor']
    );

    Sanctum::actingAs($this->otherUser);

    $this->postJson('/api/invites', [
        'email' => $this->recipient->email,
        'role' => 'colaborador',
    ], $this->headers)->assertForbidden();
});

it('lists received invitations without an active workspace', function () {
    $invite = createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->recipient);

    $this->getJson('/api/invites/received')
        ->assertOk()
        ->assertJsonFragment(['id' => $invite->getKey()])
        ->assertJsonMissingPath('0.token');
});

it('does not expose invitations to other recipients', function () {
    createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->otherUser);

    $this->getJson('/api/invites/received')
        ->assertOk()
        ->assertExactJson([]);
});

it('accepts an invitation and creates workspace membership', function () {
    $invite = createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertOk();

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
        'role' => 'gestor',
    ]);

    expect($invite->fresh()->accepted_at)->not->toBeNull();
});

it('prevents another user from accepting an invitation', function () {
    $invite = createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->otherUser);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertNotFound();

    expect($invite->fresh()->accepted_at)->toBeNull();
});

it('prevents accepting the same invitation twice', function () {
    $invite = createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertOk();

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertConflict();
});

it('preserves an existing membership role', function () {
    $invite = createPendingWorkspaceInvite($this);

    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertOk();

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
        'role' => 'colaborador',
    ]);
});

it('declines an invitation without creating membership', function () {
    $invite = createPendingWorkspaceInvite($this);

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/decline")
        ->assertOk();

    expect($invite->fresh()->declined_at)->not->toBeNull();

    $this->assertDatabaseMissing('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
    ]);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertConflict();
});

it('rejects expired invitations', function () {
    $invite = createPendingWorkspaceInvite($this);

    $invite->update(['expires_at' => now()->subDay()]);

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertConflict();
});

it('allows administrators to revoke invitations', function () {
    $invite = createPendingWorkspaceInvite($this);

    $this->deleteJson(
        "/api/invites/{$invite->id}",
        [],
        $this->headers
    )->assertOk();

    expect($invite->fresh()->revoked_at)->not->toBeNull();

    Sanctum::actingAs($this->recipient);

    $this->postJson("/api/invites/{$invite->id}/accept")
        ->assertConflict();
});

it('isolates administrative invitation listings by workspace', function () {
    $invite = createPendingWorkspaceInvite($this);

    $otherWorkspace = Workspace::create([
        'nome' => 'Outro workspace',
    ]);

    $otherWorkspace->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    $headers = [
        'X-Workspace-Id' => (string) $otherWorkspace->getKey(),
    ];

    $this->getJson('/api/invites', $headers)
        ->assertOk()
        ->assertExactJson([]);

    $this->deleteJson(
        "/api/invites/{$invite->id}",
        [],
        $headers
    )->assertNotFound();

    expect($invite->fresh()->revoked_at)->toBeNull();
});

it('requires authentication to access received invitations', function () {
    auth()->forgetGuards();

    $this->getJson('/api/invites/received')
        ->assertUnauthorized();
});

it('lists only members of the selected workspace', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'gestor']
    );

    $otherWorkspace = Workspace::create([
        'nome' => 'Workspace isolado',
    ]);

    $otherWorkspace->usuarios()->attach(
        $this->otherUser->getKey(),
        ['role' => 'admin']
    );

    $this->getJson('/api/workspace/members', $this->headers)
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonFragment([
            'email' => $this->recipient->email,
            'role' => 'gestor',
        ])
        ->assertJsonMissing([
            'email' => $this->otherUser->email,
        ]);
});

it('prevents managers from listing administrative members', function () {
    $this->workspace->usuarios()->attach(
        $this->otherUser->getKey(),
        ['role' => 'gestor']
    );

    Sanctum::actingAs($this->otherUser);

    $this->getJson('/api/workspace/members', $this->headers)
        ->assertForbidden();
});

it('prevents outsiders from listing workspace members', function () {
    Sanctum::actingAs($this->otherUser);

    $this->getJson('/api/workspace/members', $this->headers)
        ->assertForbidden();
});

it('does not expose sensitive employee fields', function () {
    $this->getJson('/api/workspace/members', $this->headers)
        ->assertOk()
        ->assertJsonMissingPath('0.senha')
        ->assertJsonMissingPath('0.password')
        ->assertJsonMissingPath('0.CPF')
        ->assertJsonMissingPath('0.remember_token');
});

it('removes a workspace member without deleting the account', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    $points = $this->recipient->pontos_totais;

    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertOk();

    $this->assertDatabaseMissing('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
    ]);

    $this->assertDatabaseHas('funcionario', [
        'matricula_funcionario' => $this->recipient->getKey(),
        'pontos_totais' => $points,
    ]);
});

it('prevents administrators from removing their own access', function () {
    $this->deleteJson(
        '/api/workspace/members/'.$this->admin->getKey(),
        [],
        $this->headers
    )->assertUnprocessable();

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->admin->getKey(),
        'role' => 'admin',
    ]);
});

it('prevents managers from removing workspace members', function () {
    $this->workspace->usuarios()->attach(
        $this->otherUser->getKey(),
        ['role' => 'gestor']
    );

    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    Sanctum::actingAs($this->otherUser);

    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertForbidden();

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
    ]);
});

it('prevents collaborators from removing workspace members', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    Sanctum::actingAs($this->recipient);

    $this->deleteJson(
        '/api/workspace/members/'.$this->admin->getKey(),
        [],
        $this->headers
    )->assertForbidden();
});

it('does not remove users who are not members of the active workspace', function () {
    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertNotFound();
});

it('preserves memberships in other workspaces when removing access', function () {
    $otherWorkspace = Workspace::create([
        'nome' => 'Outro workspace',
    ]);

    $otherWorkspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'admin']
    );

    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertOk();

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $otherWorkspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
        'role' => 'admin',
    ]);

    $this->assertDatabaseMissing('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $this->recipient->getKey(),
    ]);
});

it('denies workspace access after membership removal', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertOk();

    Sanctum::actingAs($this->recipient);

    $this->getJson(
        '/api/notifications',
        $this->headers
    )->assertForbidden();

    $this->getJson(
        '/api/projects',
        $this->headers
    )->assertForbidden();
});

it('allows a removed member to receive a new invitation', function () {
    $this->workspace->usuarios()->attach(
        $this->recipient->getKey(),
        ['role' => 'colaborador']
    );

    $this->deleteJson(
        '/api/workspace/members/'.$this->recipient->getKey(),
        [],
        $this->headers
    )->assertOk();

    $this->postJson('/api/invites', [
        'email' => $this->recipient->email,
        'role' => 'colaborador',
    ], $this->headers)->assertCreated();
});

it('blocks removal of members responsible for projects', function () {
    $id = $this->otherUser->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'gestor']);

    $project = Projeto::query()->firstOrFail();

    $project->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $id,
    ])->save();

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertConflict()
        ->assertJsonPath('message', 'Transfira os projetos sob responsabilidade deste membro antes de remover seu acesso.');

    $this->assertDatabaseHas('workspace_funcionario', [
        'workspace_id' => $this->workspace->getKey(),
        'matricula_funcionario' => $id,
    ]);
});

it('blocks removal of members responsible for teams', function () {
    $id = $this->otherUser->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'gestor']);

    $team = Equipe::query()->firstOrFail();

    $team->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $id,
    ])->save();

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertConflict()
        ->assertJsonPath('message', 'Transfira as equipes sob responsabilidade deste membro antes de remover seu acesso.');
});

it('blocks removal of members managing unfinished tasks', function () {
    $id = $this->otherUser->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'gestor']);

    $task = Tarefa::query()->firstOrFail();

    $task->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $id,
        'data_conclusao' => null,
        'ID_projeto' => null,
        'ID_equipe' => null,
    ])->save();

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertConflict()
        ->assertJsonPath('message', 'Transfira as tarefas sob responsabilidade deste membro antes de remover seu acesso.');
});

it('blocks removal of members assigned to unfinished tasks', function () {
    $id = $this->recipient->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'colaborador']);

    $task = Tarefa::query()->firstOrFail();

    $task->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $this->admin->getKey(),
        'data_conclusao' => null,
        'ID_projeto' => null,
        'ID_equipe' => null,
    ])->save();

    DB::table('tarefa_funcionario')
        ->insertOrIgnore([
            'ID_tarefa' => $task->getKey(),
            'matricula_colaborador' => $id,
        ]);

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertConflict()
        ->assertJsonPath('message', 'Reatribua as tarefas pendentes deste membro antes de remover seu acesso.');
});

it('removes team memberships while preserving completed task assignments', function () {
    $id = $this->recipient->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'colaborador']);

    $team = Equipe::query()->firstOrFail();

    $team->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $this->admin->getKey(),
    ])->save();

    $team->membros()->syncWithoutDetaching([$id]);

    $task = Tarefa::query()->firstOrFail();

    $task->forceFill([
        'workspace_id' => $this->workspace->getKey(),
        'matricula_gestor' => $this->admin->getKey(),
        'data_conclusao' => now(),
        'ID_projeto' => null,
        'ID_equipe' => $team->getKey(),
    ])->save();

    DB::table('tarefa_funcionario')
        ->insertOrIgnore([
            'ID_tarefa' => $task->getKey(),
            'matricula_colaborador' => $id,
        ]);

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertOk();

    $this->assertDatabaseMissing('equipe_funcionario', [
        'ID_equipe' => $team->getKey(),
        'matricula_funcionario' => $id,
    ]);

    $this->assertDatabaseHas('tarefa_funcionario', [
        'ID_tarefa' => $task->getKey(),
        'matricula_colaborador' => $id,
    ]);

    $this->assertDatabaseHas('tarefa', [
        'ID_tarefa' => $task->getKey(),
        'workspace_id' => $this->workspace->getKey(),
    ]);
});

it('revokes pending invitations when removing a member', function () {
    $id = $this->recipient->getKey();

    $this->workspace->usuarios()->attach($id, ['role' => 'colaborador']);

    $invite = createPendingWorkspaceInvite($this);

    $this->deleteJson(
        '/api/workspace/members/'.$id,
        [],
        $this->headers
    )->assertOk();

    expect($invite->fresh()->revoked_at)->not->toBeNull();

    Sanctum::actingAs($this->recipient);

    $this->postJson(
        '/api/invites/'.$invite->getKey().'/accept'
    )->assertConflict();
});
