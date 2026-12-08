<?php

use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->member = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->admin = Funcionario::query()
        ->where('email', 'admin@civitas.test')
        ->firstOrFail();

    $this->member->markEmailAsVerified();
});

it('requires authentication to update profile', function () {
    $this->patchJson('/api/auth/profile', [
        'nome' => 'Novo',
        'sobrenome' => 'Nome',
    ])->assertUnauthorized();
});

it('requires verified email to update profile', function () {
    $this->member->forceFill([
        'email_verified_at' => null,
    ])->save();

    Sanctum::actingAs($this->member);

    $this->patchJson('/api/auth/profile', [
        'nome' => 'Novo',
        'sobrenome' => 'Nome',
    ])->assertForbidden();
});

it('updates and persists only the authenticated user name', function () {
    Sanctum::actingAs($this->member);

    $before = $this->member->getAttributes();
    $adminBefore = $this->admin->getAttributes();

    $this->patchJson('/api/auth/profile', [
        'nome' => '  Ana Maria  ',
        'sobrenome' => '  Silva  ',
        'matricula' => $this->admin->getKey(),
        'email' => 'alterado@example.test',
        'ID_cargo' => $this->admin->ID_cargo,
        'pontos_totais' => 9999,
    ])->assertOk()
        ->assertJsonPath('nome', 'Ana Maria')
        ->assertJsonPath('sobrenome', 'Silva');

    $after = $this->member->fresh()->getAttributes();

    foreach ($before as $field => $value) {
        if (! in_array($field, ['nome', 'sobrenome', 'updated_at'], true)) {
            expect($after[$field])->toBe($value);
        }
    }

    expect($this->admin->fresh()->getAttributes())
        ->toBe($adminBefore);

    $this->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('nome', 'Ana Maria')
        ->assertJsonPath('sobrenome', 'Silva');
});

it('allows an empty surname', function () {
    Sanctum::actingAs($this->member);

    $this->patchJson('/api/auth/profile', [
        'nome' => 'Ana',
        'sobrenome' => null,
    ])->assertOk()
        ->assertJsonPath('sobrenome', '');

    expect($this->member->fresh()->sobrenome)->toBe('');
});

it('rejects invalid names', function () {
    Sanctum::actingAs($this->member);

    foreach (['', '   ', str_repeat('a', 101), []] as $name) {
        $this->patchJson('/api/auth/profile', [
            'nome' => $name,
            'sobrenome' => '',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('nome');
    }

    $this->patchJson('/api/auth/profile', [
        'nome' => 'Ana',
        'sobrenome' => str_repeat('a', 101),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('sobrenome');
});

it('refreshes ranking names without changing cached scores', function () {
    Sanctum::actingAs($this->member);

    $workspace = Workspace::create([
        'nome' => 'Workspace teste de nome',
    ]);

    $workspace->usuarios()->attach(
        $this->member->getKey(),
        ['role' => 'colaborador']
    );

    $headers = [
        'X-Workspace-Id' => (string) $workspace->getKey(),
    ];

    $url = route('api.dashboard.ranking');
    $key = 'dashboard_ranking_ws_'.$workspace->getKey().'_'.now()->format('Y-m');

    $before = $this->getJson($url, $headers)
        ->assertOk()
        ->json();

    expect($before)->toHaveCount(1);
    expect(Cache::has($key))->toBeTrue();

    $this->patchJson('/api/auth/profile', [
        'nome' => 'Ana Maria',
        'sobrenome' => 'Silva',
    ])->assertOk();

    expect(Cache::has($key))->toBeTrue();

    $this->getJson($url, $headers)
        ->assertOk()
        ->assertJsonPath('0.user.name', 'Ana Maria Silva')
        ->assertJsonPath('0.user.id', $before[0]['user']['id'])
        ->assertJsonPath('0.position', $before[0]['position'])
        ->assertJsonPath('0.stars', $before[0]['stars']);
});
