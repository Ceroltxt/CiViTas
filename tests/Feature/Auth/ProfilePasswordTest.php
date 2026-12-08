<?php

use App\Models\Identity\Funcionario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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

    $this->member->senha = 'senha-antiga-teste-123';
    $this->member->save();

    $this->payload = [
        'current_password' => 'senha-antiga-teste-123',
        'password' => 'senha-nova-teste-456',
        'password_confirmation' => 'senha-nova-teste-456',
    ];
});

it('requires authentication', function () {
    $this->patchJson('/api/auth/password', $this->payload)
        ->assertUnauthorized();
});

it('requires verified email', function () {
    $this->member->forceFill([
        'email_verified_at' => null,
    ])->save();

    $token = $this->member->createToken('test')->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/auth/password', $this->payload)
        ->assertForbidden();
});

it('changes only the authenticated user password', function () {
    $token = $this->member->createToken('current')->plainTextToken;

    $before = $this->member->getAttributes();
    $adminBefore = $this->admin->getAttributes();

    $this->withToken($token)
        ->patchJson('/api/auth/password', array_merge(
            $this->payload,
            ['matricula' => $this->admin->getKey()]
        ))
        ->assertOk()
        ->assertJsonStructure(['message']);

    $after = $this->member->fresh()->getAttributes();

    expect(Hash::check($this->payload['password'], $after['senha']))
        ->toBeTrue();

    expect($after['senha'])
        ->not()->toBe($this->payload['password']);

    foreach ($before as $field => $value) {
        if (! in_array($field, ['senha', 'updated_at'], true)) {
            expect($after[$field])->toBe($value);
        }
    }

    expect($this->admin->fresh()->getAttributes())
        ->toBe($adminBefore);
});

it('rejects an incorrect current password', function () {
    $token = $this->member->createToken('current')->plainTextToken;
    $before = $this->member->fresh()->senha;

    $this->withToken($token)
        ->patchJson('/api/auth/password', array_merge(
            $this->payload,
            ['current_password' => 'senha-incorreta']
        ))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('current_password');

    expect($this->member->fresh()->senha)->toBe($before);
});

it('rejects invalid new passwords', function () {
    $token = $this->member->createToken('current')->plainTextToken;
    $before = $this->member->fresh()->senha;

    foreach ([
        ['password' => '123', 'password_confirmation' => '123'],
        ['password_confirmation' => 'diferente'],
        [
            'password' => $this->payload['current_password'],
            'password_confirmation' => $this->payload['current_password'],
        ],
    ] as $invalid) {
        $this->withToken($token)
            ->patchJson('/api/auth/password', array_merge(
                $this->payload,
                $invalid
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    expect($this->member->fresh()->senha)->toBe($before);
});

it('preserves current token and revokes other sessions and reset tokens', function () {
    $current = $this->member->createToken('current');
    $other = $this->member->createToken('other');
    $adminToken = $this->admin->createToken('admin');

    DB::table('password_reset_tokens')->insert([
        'email' => $this->member->email,
        'token' => Hash::make('test-reset-token'),
        'created_at' => now(),
    ]);

    $this->withToken($current->plainTextToken)
        ->patchJson('/api/auth/password', $this->payload)
        ->assertOk();

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $current->accessToken->getKey(),
    ]);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $other->accessToken->getKey(),
    ]);

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $adminToken->accessToken->getKey(),
    ]);

    $this->assertDatabaseMissing('password_reset_tokens', [
        'email' => $this->member->email,
    ]);
});

it('accepts the new password and rejects the old password at login', function () {
    $token = $this->member->createToken('current')->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/auth/password', $this->payload)
        ->assertOk();

    $this->app['auth']->forgetGuards();

    $this->postJson('/api/auth/login', [
        'email' => $this->member->email,
        'password' => $this->payload['current_password'],
    ])->assertStatus(422);

    $this->postJson('/api/auth/login', [
        'email' => $this->member->email,
        'password' => $this->payload['password'],
    ])->assertOk()
        ->assertJsonStructure(['token', 'funcionario']);
});

it('rejects passwords exceeding the bcrypt byte limit', function () {
    $token = $this->member->createToken('current')->plainTextToken;
    $before = $this->member->fresh()->senha;

    foreach ([
        str_repeat('a', 73),
        str_repeat("\u{00E1}", 37),
        "senha-invalida\0teste",
    ] as $password) {
        $this->withToken($token)
            ->patchJson('/api/auth/password', array_merge(
                $this->payload,
                [
                    'password' => $password,
                    'password_confirmation' => $password,
                ]
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    expect($this->member->fresh()->senha)->toBe($before);
});

it('preserves spaces in passwords', function () {
    $token = $this->member->createToken('current')->plainTextToken;
    $password = '  senha-nova-teste  ';

    $this->withToken($token)
        ->patchJson('/api/auth/password', array_merge(
            $this->payload,
            [
                'password' => $password,
                'password_confirmation' => $password,
            ]
        ))
        ->assertOk();

    expect(Hash::check($password, $this->member->fresh()->senha))
        ->toBeTrue();

    expect(Hash::check(trim($password), $this->member->fresh()->senha))
        ->toBeFalse();
});
