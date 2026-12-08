<?php

use App\Application\Notification\NotificationService;
use App\Models\Identity\Funcionario;
use App\Models\Notification\Notificacao;
use App\Models\Project\Projeto;
use App\Models\Task\StatusTarefa;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use App\Models\Workspace\WorkspaceInvite;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->workspaceA = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->workspaceB = Workspace::query()->create([
        'nome' => 'Workspace de Notificações B',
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

    $this->notifications = app(NotificationService::class);
});

function createTestNotification(
    NotificationService $service,
    Workspace $workspace,
    Funcionario $recipient,
    string $eventKey,
): ?Notificacao {
    return $service->send(
        $workspace->id,
        $recipient->getKey(),
        'task_assigned',
        'Nova tarefa atribuída',
        'Você recebeu uma nova tarefa.',
        $eventKey,
        ['task_id' => 123],
    );
}

test('notification is created for a workspace member', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'task:assigned:1',
    );

    expect($notification)->not->toBeNull()
        ->and($notification->read_at)->toBeNull()
        ->and($notification->dados)->toBe(['task_id' => 123]);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'event_key' => 'task:assigned:1',
    ]);
});

test('notification cannot be sent to a non member', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->colaborador,
        'external:1',
    );

    expect($notification)->toBeNull();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('repeated events do not create duplicate notifications', function () {
    $first = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'duplicate:1',
    );

    $second = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'duplicate:1',
    );

    expect($second->id)->toBe($first->id);

    $this->assertDatabaseCount('notificacoes', 1);
});

test('same event can notify multiple recipients without duplicates', function () {
    $this->notifications->sendToMany(
        $this->workspaceA->id,
        [
            $this->admin->getKey(),
            $this->colaborador->getKey(),
            $this->admin->getKey(),
        ],
        'task_assigned',
        'Nova tarefa',
        'Uma tarefa foi atribuída.',
        'multiple:1',
    );

    $this->assertDatabaseCount('notificacoes', 2);
});

test('repeated event preserves the original read date', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'read:duplicate:1',
    );

    $this->notifications->markAsRead(
        $this->admin,
        $this->workspaceA->id,
        $notification->id,
    );

    $original = $notification->fresh()->read_at->toISOString();

    $this->travel(5)->minutes();

    $repeated = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'read:duplicate:1',
    );

    expect($repeated->read_at->toISOString())->toBe($original);

    $this->assertDatabaseCount('notificacoes', 1);
});

test('notification list is scoped to recipient and workspace', function () {
    $own = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'own:1',
    );

    $other = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->colaborador,
        'other:1',
    );

    $external = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'external:2',
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $own->id)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.unread_count', 1)
        ->assertJsonMissing(['id' => (string) $other->id])
        ->assertJsonMissing(['id' => (string) $external->id])
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'type',
                    'icon',
                    'iconColor',
                    'title',
                    'description',
                    'time',
                    'unread',
                    'readAt',
                    'createdAt',
                ],
            ],
            'meta' => [
                'current_page',
                'last_page',
                'per_page',
                'total',
                'unread_count',
            ],
        ]);
});

test('notifications are paginated and ordered newest first', function () {
    $created = [];

    foreach (range(1, 3) as $number) {
        $created[] = createTestNotification(
            $this->notifications,
            $this->workspaceA,
            $this->admin,
            'pagination:'.$number,
        );
    }

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->getJson('/api/notifications?per_page=2&page=1')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', (string) $created[2]->id)
        ->assertJsonPath('data.1.id', (string) $created[1]->id)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.unread_count', 3);

    $this->getJson('/api/notifications?per_page=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $created[0]->id);
});

test('unread counter excludes read notifications', function () {
    $read = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'counter:read',
    );

    createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'counter:unread',
    );

    $this->notifications->markAsRead(
        $this->admin,
        $this->workspaceA->id,
        $read->id,
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->getJson('/api/notifications/unread-count')
        ->assertOk()
        ->assertJsonPath('unread_count', 1);
});

test('recipient can mark notification as read idempotently', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'mark:1',
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->patchJson('/api/notifications/'.$notification->id.'/read')
        ->assertOk()
        ->assertJsonPath('data.unread', false)
        ->assertJsonPath('unread_count', 0);

    $original = $notification->fresh()->read_at->toISOString();

    $this->travel(5)->minutes();

    $this->patchJson('/api/notifications/'.$notification->id.'/read')
        ->assertOk()
        ->assertJsonPath('data.readAt', $original);

    expect($notification->fresh()->read_at->toISOString())
        ->toBe($original);
});

test('mark all only updates own notifications in active workspace', function () {
    $own = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->admin,
        'all:own',
    );

    $other = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->colaborador,
        'all:other',
    );

    $external = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'all:external',
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->patchJson('/api/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('unread_count', 0);

    expect($own->fresh()->read_at)->not->toBeNull()
        ->and($other->fresh()->read_at)->toBeNull()
        ->and($external->fresh()->read_at)->toBeNull();

    $this->patchJson('/api/notifications/read-all')
        ->assertOk()
        ->assertJsonPath('updated', 0);
});

test('admin cannot mark another recipient notification as read', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceA,
        $this->colaborador,
        'forbidden:recipient',
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->patchJson('/api/notifications/'.$notification->id.'/read')
        ->assertNotFound();

    expect($notification->fresh()->read_at)->toBeNull();
});

test('notification cannot be marked as read from another workspace', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'forbidden:workspace',
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->patchJson('/api/notifications/'.$notification->id.'/read')
        ->assertNotFound();

    expect($notification->fresh()->read_at)->toBeNull();
});

test('notification endpoints require authentication', function () {
    $this->getJson('/api/notifications')->assertUnauthorized();

    $this->getJson('/api/notifications/unread-count')
        ->assertUnauthorized();

    $this->patchJson('/api/notifications/read-all')
        ->assertUnauthorized();

    $this->patchJson('/api/notifications/1/read')
        ->assertUnauthorized();
});

test('notification endpoints require verified email', function () {
    $this->admin->forceFill([
        'email_verified_at' => null,
    ])->save();

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->getJson('/api/notifications')
        ->assertForbidden();
});

test('notification endpoints require a valid workspace', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/notifications')->assertForbidden();

    $this->withHeader('X-Workspace-Id', 'invalid')
        ->getJson('/api/notifications')
        ->assertForbidden();
});

test('non member cannot access workspace notifications', function () {
    Sanctum::actingAs($this->colaborador);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceB->id)
        ->getJson('/api/notifications')
        ->assertForbidden();
});

test('removed workspace member loses access to notifications', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'removed:1',
    );

    $this->workspaceB->usuarios()->detach($this->admin->getKey());

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceB->id)
        ->getJson('/api/notifications')
        ->assertForbidden();

    expect(
        $this->notifications->unreadCount(
            $this->admin,
            $this->workspaceB->id,
        )
    )->toBe(0);

    expect($notification->fresh())->not->toBeNull();
});

test('notification pagination rejects invalid parameters', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceA->id)
        ->getJson('/api/notifications?per_page=101')
        ->assertUnprocessable();

    $this->getJson('/api/notifications?page=0')
        ->assertUnprocessable();
});

test('notifications are accessible to all workspace roles', function (string $role) {
    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspaceB->id)
        ->where('matricula_funcionario', $this->admin->getKey())
        ->update(['role' => $role]);

    createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'role:'.$role,
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader('X-Workspace-Id', (string) $this->workspaceB->id)
        ->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.unread_count', 1);
})->with(['admin', 'gestor', 'colaborador']);

test('workspace deletion cascades to notifications', function () {
    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $this->admin,
        'cascade:workspace',
    );

    $this->workspaceB->delete();

    $this->assertDatabaseMissing('notificacoes', [
        'id' => $notification->id,
    ]);
});

test('recipient deletion cascades to notifications', function () {
    $recipient = $this->colaborador->replicate([
        'CPF',
    ]);

    $recipient->email = 'notification-recipient@civitas.test';
    $recipient->CPF = null;
    $recipient->save();

    $this->workspaceB->usuarios()->attach(
        $recipient->getKey(),
        ['role' => 'colaborador'],
    );

    $notification = createTestNotification(
        $this->notifications,
        $this->workspaceB,
        $recipient,
        'cascade:recipient',
    );

    $recipient->delete();

    $this->assertDatabaseMissing('notificacoes', [
        'id' => $notification->id,
    ]);
});

function createNotificationTestInvite(
    Workspace $workspace,
    Funcionario $inviter,
    Funcionario $recipient,
): WorkspaceInvite {
    return WorkspaceInvite::query()->create([
        'workspace_id' => $workspace->id,
        'email' => $recipient->email,
        'role' => 'colaborador',
        'token' => hash('sha256', Str::random(64)),
        'expires_at' => now()->addDays(7),
        'invited_by' => $inviter->getKey(),
    ]);
}

test('invite response creates notification for inviting administrator', function (
    string $action,
    string $type,
    string $title,
) {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    Sanctum::actingAs($this->colaborador);

    $this->postJson(
        '/api/invites/'.$invite->id.'/'.$action
    )->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceB->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => $type,
        'titulo' => $title,
        'event_key' => "workspace-invite:{$invite->id}:response",
        'read_at' => null,
    ]);

    $notification = Notificacao::query()->firstOrFail();

    expect($notification->descricao)
        ->toContain($this->workspaceB->nome)
        ->toContain($this->colaborador->nome);

    $this->postJson(
        '/api/invites/'.$invite->id.'/'.$action
    )->assertConflict();

    $this->assertDatabaseCount('notificacoes', 1);

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceB->id
    )
        ->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', $type)
        ->assertJsonPath('meta.unread_count', 1);
})->with([
    ['accept', 'workspace_invite_accepted', 'Convite aceito'],
    ['decline', 'workspace_invite_declined', 'Convite recusado'],
]);

test('expired invite does not generate notification', function () {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    $invite->update([
        'expires_at' => now()->subMinute(),
    ]);

    Sanctum::actingAs($this->colaborador);

    $this->postJson(
        '/api/invites/'.$invite->id.'/accept'
    )->assertConflict();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('unauthorized invite response does not generate notification', function () {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    Sanctum::actingAs($this->admin);

    $this->postJson(
        '/api/invites/'.$invite->id.'/accept'
    )->assertNotFound();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('invite response does not notify former workspace member', function () {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    $this->workspaceB->usuarios()->detach(
        $this->admin->getKey()
    );

    Sanctum::actingAs($this->colaborador);

    $this->postJson(
        '/api/invites/'.$invite->id.'/accept'
    )->assertOk();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($invite->fresh()->accepted_at)->not->toBeNull();
});

test('invite response does not notify inviter who lost admin role', function () {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspaceB->id)
        ->where('matricula_funcionario', $this->admin->getKey())
        ->update(['role' => 'colaborador']);

    Sanctum::actingAs($this->colaborador);

    $this->postJson(
        '/api/invites/'.$invite->id.'/decline'
    )->assertOk();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($invite->fresh()->declined_at)->not->toBeNull();
});

test('legacy invite without inviter can still be accepted', function () {
    $invite = createNotificationTestInvite(
        $this->workspaceB,
        $this->admin,
        $this->colaborador,
    );

    $invite->update(['invited_by' => null]);

    Sanctum::actingAs($this->colaborador);

    $this->postJson(
        '/api/invites/'.$invite->id.'/accept'
    )->assertOk();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($invite->fresh()->accepted_at)->not->toBeNull();
});

test('project creation notifies assigned manager', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto com notificação',
            'gestores' => [$manager->getKey()],
        ])
        ->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto com notificação')
        ->firstOrFail();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'project_manager_assigned',
        'titulo' => 'Novo projeto sob sua responsabilidade',
        'read_at' => null,
    ]);

    $notification = Notificacao::query()->firstOrFail();

    expect($notification->descricao)
        ->toContain($project->nome);

    expect((int) $notification->dados['project_id'])
        ->toBe((int) $project->getKey());

    Sanctum::actingAs($manager);

    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath(
            'data.0.type',
            'project_manager_assigned'
        );
});

test('project without manager does not generate notification', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto sem notificação',
        ])
        ->assertCreated();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('project assignment only notifies when manager changes', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto para designação',
        ])
        ->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto para designação')
        ->firstOrFail();

    $url = '/api/projects/'.$project->getKey();

    $this->putJson($url, [
        'gestores' => [$manager->getKey()],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'gestores' => [$manager->getKey()],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'nome' => 'Projeto atualizado',
        'meta' => 'Nova meta',
        'prioridade' => 'alta',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'gestores' => [],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'gestores' => [$manager->getKey()],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    expect(
        Notificacao::query()
            ->pluck('event_key')
            ->unique()
            ->count()
    )->toBe(2);
});

test('changing project manager notifies the new manager', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto com troca de gestor',
            'gestores' => [$manager->getKey()],
        ])
        ->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto com troca de gestor')
        ->firstOrFail();

    $this->putJson('/api/projects/'.$project->getKey(), [
        'gestores' => [$this->admin->getKey()],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => 'project_manager_assigned',
    ]);

    expect(
        Notificacao::query()
            ->where('matricula_funcionario', $manager->getKey())
            ->count()
    )->toBe(1);
});

test('external manager assignment does not generate notification', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceB->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto com gestor externo',
            'gestores' => [$manager->getKey()],
        ])
        ->assertUnprocessable();

    $this->assertDatabaseCount('notificacoes', 0);

    $this->assertDatabaseMissing('projeto', [
        'nome' => 'Projeto com gestor externo',
    ]);
});

test('unauthorized project manager change does not generate notification', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson('/api/projects', [
            'nome' => 'Projeto com gestor protegido',
            'gestores' => [$manager->getKey()],
        ])
        ->assertCreated();

    $project = Projeto::query()
        ->where('nome', 'Projeto com gestor protegido')
        ->firstOrFail();

    $this->assertDatabaseCount('notificacoes', 1);

    Sanctum::actingAs($manager);

    $this->putJson('/api/projects/'.$project->getKey(), [
        'gestores' => [$this->admin->getKey()],
    ])->assertForbidden();

    $this->assertDatabaseCount('notificacoes', 1);

    expect((int) $project->fresh()->matricula_gestor)
        ->toBe((int) $manager->getKey());
});

function createNotificationTestTeam(
    Workspace $workspace,
    Funcionario $manager,
): Equipe {
    return Equipe::query()->create([
        'nome' => 'Equipe de notificações',
        'matricula_gestor' => $manager->getKey(),
        'workspace_id' => $workspace->id,
        'pontos_totais' => 0,
    ]);
}

test('team creation notifies initial members', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(route('api.teams.store'), [
            'nome' => 'Equipe com notificações',
            'matricula_gestor' => $manager->getKey(),
            'membros' => [
                $this->colaborador->getKey(),
                $this->admin->getKey(),
            ],
        ])
        ->assertCreated();

    $team = Equipe::query()
        ->where('nome', 'Equipe com notificações')
        ->firstOrFail();

    $this->assertDatabaseCount('notificacoes', 2);

    foreach ([$this->colaborador, $this->admin] as $member) {
        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspaceA->id,
            'matricula_funcionario' => $member->getKey(),
            'tipo' => 'team_member_added',
            'read_at' => null,
        ]);
    }

    $this->assertDatabaseMissing('notificacoes', [
        'matricula_funcionario' => $manager->getKey(),
    ]);

    $notification = Notificacao::query()->firstOrFail();

    expect($notification->descricao)
        ->toContain($team->nome);

    expect((int) $notification->dados['team_id'])
        ->toBe((int) $team->getKey());

    Sanctum::actingAs($this->colaborador);

    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'team_member_added');
});

test('team without members does not generate notification', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(route('api.teams.store'), [
            'nome' => 'Equipe sem membros',
            'matricula_gestor' => $this->admin->getKey(),
        ])
        ->assertCreated();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('team update notifies only newly attached members', function () {
    $team = createNotificationTestTeam(
        $this->workspaceA,
        $this->admin,
    );

    $team->membros()->attach(
        $this->admin->getKey()
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $url = route('api.teams.update', [
        'team' => $team->getKey(),
    ]);

    $members = [
        $this->admin->getKey(),
        $this->colaborador->getKey(),
    ];

    $this->putJson($url, [
        'membros' => $members,
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'team_member_added',
    ]);

    $this->putJson($url, [
        'membros' => $members,
    ])->assertOk();

    $this->putJson($url, [
        'nome' => 'Equipe renomeada',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'membros' => [],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->putJson($url, [
        'membros' => [$this->colaborador->getKey()],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);
});

test('adding team member is idempotent until membership is removed', function () {
    $team = createNotificationTestTeam(
        $this->workspaceA,
        $this->admin,
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $addUrl = route('api.teams.members.add', [
        'team' => $team->getKey(),
    ]);

    $payload = [
        'matricula_funcionario' => $this->colaborador->getKey(),
    ];

    $this->postJson($addUrl, $payload)->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->postJson($addUrl, $payload)->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->deleteJson(route('api.teams.members.remove', [
        'team' => $team->getKey(),
        'funcionario' => $this->colaborador->getKey(),
    ]))->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->postJson($addUrl, $payload)->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    expect(
        Notificacao::query()
            ->pluck('event_key')
            ->unique()
            ->count()
    )->toBe(2);
});

test('manager can notify newly added team member', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $team = createNotificationTestTeam(
        $this->workspaceA,
        $manager,
    );

    Sanctum::actingAs($manager);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(route('api.teams.members.add', [
            'team' => $team->getKey(),
        ]), [
            'matricula_funcionario' => $this->colaborador->getKey(),
        ])
        ->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'team_member_added',
    ]);
});

test('unauthorized team membership change does not notify', function () {
    $team = createNotificationTestTeam(
        $this->workspaceA,
        $this->admin,
    );

    $team->membros()->attach(
        $this->colaborador->getKey()
    );

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(route('api.teams.members.add', [
            'team' => $team->getKey(),
        ]), [
            'matricula_funcionario' => $this->admin->getKey(),
        ])
        ->assertForbidden();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($team->membros()->count())->toBe(1);
});

test('external workspace member cannot receive team notification', function () {
    $team = createNotificationTestTeam(
        $this->workspaceB,
        $this->admin,
    );

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceB->id
    );

    $this->postJson(route('api.teams.members.add', [
        'team' => $team->getKey(),
    ]), [
        'matricula_funcionario' => $this->colaborador->getKey(),
    ])->assertUnprocessable();

    $this->putJson(route('api.teams.update', [
        'team' => $team->getKey(),
    ]), [
        'membros' => [$this->colaborador->getKey()],
    ])->assertUnprocessable();

    $this->postJson(route('api.teams.store'), [
        'nome' => 'Equipe com membro externo',
        'matricula_gestor' => $this->admin->getKey(),
        'membros' => [$this->colaborador->getKey()],
    ])->assertUnprocessable();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($team->membros()->count())->toBe(0);
});

function notificationTaskPayload(
    array $recipientIds,
): array {
    $project = Projeto::query()
        ->where('nome', 'Nova Praça Central')
        ->firstOrFail();

    return [
        'nome' => 'Tarefa de notificações',
        'descricao' => 'Descrição de teste',
        'prioridade' => 'alta',
        'data_prazo' => now()->addDays(5)->toDateString(),
        'ID_projeto' => $project->getKey(),
        'matricula_colaborador' => $recipientIds,
    ];
}

test('task creation notifies all assigned recipients', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(
            route('api.tasks.store'),
            notificationTaskPayload([
                $this->admin->getKey(),
                $this->colaborador->getKey(),
            ])
        )
        ->assertCreated();

    $task = Tarefa::query()
        ->where('nome', 'Tarefa de notificações')
        ->firstOrFail();

    $this->assertDatabaseCount('notificacoes', 2);

    foreach ([$this->admin, $this->colaborador] as $recipient) {
        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspaceA->id,
            'matricula_funcionario' => $recipient->getKey(),
            'tipo' => 'task_assigned',
            'read_at' => null,
        ]);
    }

    $notification = Notificacao::query()->firstOrFail();

    expect($notification->descricao)
        ->toContain($task->nome);

    expect((int) $notification->dados['task_id'])
        ->toBe((int) $task->getKey());

    Sanctum::actingAs($this->colaborador);

    $this->getJson('/api/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'task_assigned');
});

test('task update only notifies newly assigned recipients', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $this->postJson(
        route('api.tasks.store'),
        notificationTaskPayload([
            $this->admin->getKey(),
        ])
    )->assertCreated();

    $task = Tarefa::query()
        ->where('nome', 'Tarefa de notificações')
        ->firstOrFail();

    $url = route('api.tasks.update', [
        'task' => $task->getKey(),
    ]);

    $this->assertDatabaseCount('notificacoes', 1);

    $recipients = [
        $this->admin->getKey(),
        $this->colaborador->getKey(),
    ];

    $this->putJson($url, [
        'matricula_colaborador' => $recipients,
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->putJson($url, [
        'matricula_colaborador' => $recipients,
    ])->assertOk();

    $this->putJson($url, [
        'nome' => 'Tarefa renomeada',
        'descricao' => 'Nova descrição',
        'prioridade' => 'media',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->putJson($url, [
        'matricula_colaborador' => [
            $this->admin->getKey(),
        ],
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->putJson($url, [
        'matricula_colaborador' => $recipients,
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 3);

    expect(
        Notificacao::query()
            ->where(
                'matricula_funcionario',
                $this->colaborador->getKey()
            )
            ->count()
    )->toBe(2);
});

test('personal task creation and update do not notify', function () {
    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $this->postJson(route('api.tasks.store'), [
        'nome' => 'Minha tarefa pessoal',
        'prioridade' => 'media',
        'data_prazo' => now()->addDays(5)->toDateString(),
    ])->assertCreated();

    $task = Tarefa::query()
        ->where('nome', 'Minha tarefa pessoal')
        ->firstOrFail();

    expect($task->pessoal)->toBeTrue();

    $this->putJson(route('api.tasks.update', [
        'task' => $task->getKey(),
    ]), [
        'nome' => 'Minha tarefa pessoal atualizada',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 0);
});

test('task without explicit assignee notifies its default assignee', function () {
    Sanctum::actingAs($this->admin);

    $payload = notificationTaskPayload([]);

    unset($payload['matricula_colaborador']);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(route('api.tasks.store'), $payload)
        ->assertCreated();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => 'task_assigned',
    ]);
});

test('manager task assignment generates notification', function () {
    $manager = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    Sanctum::actingAs($manager);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )
        ->postJson(
            route('api.tasks.store'),
            notificationTaskPayload([
                $this->colaborador->getKey(),
            ])
        )
        ->assertCreated();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_assigned',
    ]);
});

test('unauthorized task reassignment does not notify', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $this->postJson(
        route('api.tasks.store'),
        notificationTaskPayload([
            $this->colaborador->getKey(),
        ])
    )->assertCreated();

    $task = Tarefa::query()
        ->where('nome', 'Tarefa de notificações')
        ->firstOrFail();

    Sanctum::actingAs($this->colaborador);

    $this->putJson(route('api.tasks.update', [
        'task' => $task->getKey(),
    ]), [
        'matricula_colaborador' => [
            $this->admin->getKey(),
        ],
    ])->assertForbidden();

    $this->assertDatabaseCount('notificacoes', 1);

    expect($task->colaboradores()->count())->toBe(1);
});

test('external workspace task assignee is rejected without notification', function () {
    Sanctum::actingAs($this->admin);

    $project = Projeto::query()->create([
        'nome' => 'Projeto de notificações B',
        'workspace_id' => $this->workspaceB->id,
        'matricula_gestor' => $this->admin->getKey(),
        'matricula_criador' => $this->admin->getKey(),
        'ativo' => true,
    ]);

    $payload = notificationTaskPayload([
        $this->colaborador->getKey(),
    ]);

    $payload['ID_projeto'] = $project->getKey();

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceB->id
    )
        ->postJson(route('api.tasks.store'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'matricula_colaborador.0',
        ]);

    $this->assertDatabaseCount('notificacoes', 0);

    $this->assertDatabaseMissing('tarefa', [
        'nome' => 'Tarefa de notificações',
        'workspace_id' => $this->workspaceB->id,
    ]);
});

function notificationStatusTask(
    string $status = 'em-andamento',
): Tarefa {
    $task = Tarefa::query()
        ->where('nome', 'Fiscalizar obra da Nova Praça Central')
        ->firstOrFail();

    $task->ID_status_tarefa = StatusTarefa::query()
        ->where('nome_status', $status)
        ->firstOrFail()
        ->getKey();

    $task->data_prazo = now()->addDays(5)->toDateString();
    $task->data_conclusao = null;
    $task->pessoal = false;
    $task->foi_reaberta = false;
    $task->quantidade_reaberturas = 0;
    $task->save();

    return $task;
}

function notificationStatusManager(): Funcionario
{
    return Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();
}

test('task review notifies current project manager', function () {
    $task = notificationStatusTask();
    $manager = notificationStatusManager();

    $task->projeto->update([
        'matricula_gestor' => $manager->getKey(),
    ]);

    $task->matricula_gestor = $this->admin->getKey();
    $task->save();

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $url = route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk()
        ->assertJsonPath('status', 'em-revisao');

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'task_review_requested',
    ]);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);
});

test('task review falls back to team manager', function () {
    $task = notificationStatusTask();
    $manager = notificationStatusManager();

    $team = createNotificationTestTeam(
        $this->workspaceA,
        $manager,
    );

    $task->projeto->update([
        'matricula_gestor' => null,
    ]);

    $task->ID_equipe = $team->getKey();
    $task->matricula_gestor = $this->admin->getKey();
    $task->save();

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'em-revisao',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'task_review_requested',
    ]);
});

test('task review falls back to task manager', function () {
    $task = notificationStatusTask();
    $manager = notificationStatusManager();

    $task->projeto->update([
        'matricula_gestor' => null,
    ]);

    $task->ID_equipe = null;
    $task->matricula_gestor = $manager->getKey();
    $task->save();

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'em-revisao',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'task_review_requested',
    ]);
});

test('task review falls back to workspace administrators', function () {
    $task = notificationStatusTask();
    $manager = notificationStatusManager();

    $task->projeto->update([
        'matricula_gestor' => $manager->getKey(),
    ]);

    $task->ID_equipe = null;
    $task->matricula_gestor = $manager->getKey();
    $task->save();

    DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspaceA->id)
        ->where('matricula_funcionario', $manager->getKey())
        ->update(['role' => 'colaborador']);

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'em-revisao',
    ])->assertOk();

    $this->assertDatabaseHas('notificacoes', [
        'workspace_id' => $this->workspaceA->id,
        'matricula_funcionario' => $this->admin->getKey(),
        'tipo' => 'task_review_requested',
    ]);

    $this->assertDatabaseMissing('notificacoes', [
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'task_review_requested',
    ]);
});

test('task approval notifies all assignees without duplication', function () {
    $task = notificationStatusTask('em-revisao');

    $task->colaboradores()->sync([
        $this->colaborador->getKey(),
        $this->admin->getKey(),
    ]);

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $url = route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]);

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk()
        ->assertJsonPath('status', 'concluido');

    $this->assertDatabaseCount('notificacoes', 4);

    foreach ([$this->admin, $this->colaborador] as $recipient) {
        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspaceA->id,
            'matricula_funcionario' => $recipient->getKey(),
            'tipo' => 'task_approved',
        ]);

        $this->assertDatabaseHas('notificacoes', [
            'workspace_id' => $this->workspaceA->id,
            'matricula_funcionario' => $recipient->getKey(),
            'tipo' => 'points_earned',
        ]);
    }

    $this->patchJson($url, [
        'status' => 'concluido',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 4);
});

test('task reopening notifies assignees once per reopening', function () {
    $task = notificationStatusTask('fechada');
    $manager = notificationStatusManager();

    $task->colaboradores()->sync([
        $this->colaborador->getKey(),
    ]);

    Sanctum::actingAs($manager);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $url = route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]);

    $this->patchJson($url, [
        'status' => 'em-andamento',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $this->colaborador->getKey(),
        'tipo' => 'task_reopened',
    ]);

    $this->patchJson($url, [
        'status' => 'em-andamento',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->patchJson($url, [
        'status' => 'fechada',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 2);

    $this->patchJson($url, [
        'status' => 'a-fazer',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 4);

    expect((int) $task->fresh()->quantidade_reaberturas)
        ->toBe(2);

    expect(
        Notificacao::query()
            ->where('workspace_id', $this->workspaceA->id)
            ->where('matricula_funcionario', $this->colaborador->getKey())
            ->where('tipo', 'task_reopened')
            ->count()
    )->toBe(2);

    expect(
        Notificacao::query()
            ->where('workspace_id', $this->workspaceA->id)
            ->where('matricula_funcionario', $this->colaborador->getKey())
            ->where('tipo', 'points_deducted')
            ->count()
    )->toBe(2);
});

test('project kanban review generates notification', function () {
    $task = notificationStatusTask();
    $manager = notificationStatusManager();

    $task->projeto->update([
        'matricula_gestor' => $manager->getKey(),
    ]);

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'em-revisao',
        'context' => 'project-kanban',
    ])->assertOk();

    $this->assertDatabaseCount('notificacoes', 1);

    $this->assertDatabaseHas('notificacoes', [
        'matricula_funcionario' => $manager->getKey(),
        'tipo' => 'task_review_requested',
    ]);
});

test('personal task completion does not generate status notification', function () {
    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    );

    $this->postJson(route('api.tasks.store'), [
        'nome' => 'Tarefa pessoal de status',
        'prioridade' => 'media',
        'data_prazo' => now()->addDays(5)->toDateString(),
    ])->assertCreated();

    $task = Tarefa::query()
        ->where('nome', 'Tarefa pessoal de status')
        ->firstOrFail();

    $this->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'concluido',
    ])->assertOk()
        ->assertJsonPath('status', 'concluido');

    $this->assertDatabaseCount('notificacoes', 0);
});

test('cross workspace status change does not notify', function () {
    $task = notificationStatusTask('em-revisao');

    Sanctum::actingAs($this->admin);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceB->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'concluido',
    ])->assertForbidden();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($task->fresh()->status->nome_status)
        ->toBe('em-revisao');
});

test('unauthorized reopening does not generate notification', function () {
    $task = notificationStatusTask('fechada');

    Sanctum::actingAs($this->colaborador);

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspaceA->id
    )->patchJson(route('api.tasks.update-status', [
        'task' => $task->getKey(),
    ]), [
        'status' => 'em-andamento',
    ])->assertForbidden();

    $this->assertDatabaseCount('notificacoes', 0);

    expect($task->fresh()->status->nome_status)
        ->toBe('fechada');
});
