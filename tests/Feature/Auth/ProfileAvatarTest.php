<?php

use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->member = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->admin->markEmailAsVerified();
    $this->member->markEmailAsVerified();

    $this->workspace = Workspace::create([
        'nome' => 'Workspace de avatares',
    ]);

    $this->workspace->usuarios()->attach(
        $this->admin->getKey(),
        ['role' => 'admin']
    );

    $this->workspace->usuarios()->attach(
        $this->member->getKey(),
        ['role' => 'colaborador']
    );

    $this->headers = [
        'X-Workspace-Id' => (string) $this->workspace->getKey(),
    ];
});

it('requires authentication for avatar endpoints', function () {
    $this->getJson('/api/auth/avatar')->assertUnauthorized();

    $this->postJson('/api/auth/avatar')->assertUnauthorized();

    $this->deleteJson('/api/auth/avatar')->assertUnauthorized();
});

it('requires a verified email', function () {
    $this->member->forceFill([
        'email_verified_at' => null,
    ])->save();

    Sanctum::actingAs($this->member);

    $this->getJson('/api/auth/avatar')->assertForbidden();

    $this->postJson('/api/auth/avatar')->assertForbidden();

    $this->deleteJson('/api/auth/avatar')->assertForbidden();
});

it('returns null when no avatar exists', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/auth/avatar')
        ->assertOk()
        ->assertJsonPath('avatar', null);
});

it('uploads and resizes a profile avatar', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('foto.jpg', 800, 400),
    ])->assertOk();

    $avatar = $response->json('avatar');

    expect($avatar)->toStartWith('data:image/png;base64,');

    $binary = base64_decode(
        substr($avatar, strlen('data:image/png;base64,')),
        true
    );

    $info = getimagesizefromstring($binary);

    expect($info[0])->toBe(256)
        ->and($info[1])->toBe(128)
        ->and($info[2])->toBe(IMAGETYPE_PNG);

    $this->assertDatabaseHas('funcionario_avatars', [
        'matricula_funcionario' => $this->admin->getKey(),
        'mime_type' => 'image/png',
    ]);

    $this->getJson('/api/auth/avatar')
        ->assertOk()
        ->assertJsonPath('avatar', $avatar);

    $this->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('avatar', $avatar);
});

it('replaces an avatar without creating duplicates', function () {
    Sanctum::actingAs($this->admin);

    $first = $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('primeira.png', 100, 100),
    ])->assertOk()->json('avatar');

    $second = $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('segunda.jpg', 200, 100),
    ])->assertOk()->json('avatar');

    expect($second)->not->toBe($first);

    expect(DB::table('funcionario_avatars')
        ->where('matricula_funcionario', $this->admin->getKey())
        ->count())->toBe(1);
});

it('removes the profile avatar', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('foto.png'),
    ])->assertOk();

    $this->deleteJson('/api/auth/avatar')
        ->assertOk()
        ->assertJsonPath('avatar', null);

    $this->assertDatabaseMissing('funcionario_avatars', [
        'matricula_funcionario' => $this->admin->getKey(),
    ]);

    $this->getJson('/api/auth/avatar')
        ->assertOk()
        ->assertJsonPath('avatar', null);
});

it('rejects invalid and oversized files', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->create(
            'arquivo.txt', 10, 'text/plain'
        ),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('avatar');

    $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('grande.jpg')->size(2049),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('avatar');

    $this->assertDatabaseCount('funcionario_avatars', 0);
});

it('does not allow changing another account avatar', function () {
    Sanctum::actingAs($this->member);

    $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('foto.png'),
        'matricula_funcionario' => $this->admin->getKey(),
    ])->assertOk();

    $this->assertDatabaseHas('funcionario_avatars', [
        'matricula_funcionario' => $this->member->getKey(),
    ]);

    $this->assertDatabaseMissing('funcionario_avatars', [
        'matricula_funcionario' => $this->admin->getKey(),
    ]);
});

it('shows member avatars only to authorized workspace admins', function () {
    Sanctum::actingAs($this->member);

    $avatar = $this->postJson('/api/auth/avatar', [
        'avatar' => UploadedFile::fake()->image('foto.png'),
    ])->assertOk()->json('avatar');

    $this->getJson('/api/workspace/members', $this->headers)
        ->assertForbidden();

    Sanctum::actingAs($this->admin);

    $response = $this->getJson(
        '/api/workspace/members',
        $this->headers
    )->assertOk();

    $members = collect($response->json())->keyBy('id');

    expect($members->get($this->member->getKey())['avatar'])
        ->toBe($avatar);

    expect($members->get($this->admin->getKey())['avatar'])
        ->toBeNull();

    $otherWorkspace = Workspace::create([
        'nome' => 'Workspace isolado',
    ]);

    $this->getJson('/api/workspace/members', [
        'X-Workspace-Id' => (string) $otherWorkspace->getKey(),
    ])->assertForbidden();
});
