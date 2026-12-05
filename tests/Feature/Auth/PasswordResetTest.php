<?php

use App\Application\Identity\Auth\PasswordResetAction;
use App\Mail\Identity\ResetPasswordMail;
use App\Models\Identity\Funcionario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('forgot password sends reset email with token when user exists', function () {
    Mail::fake();

    $funcionario = Funcionario::query()->where('email', 'ana@civitas.test')->firstOrFail();

    $response = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['message']);

    $record = DB::table('password_reset_tokens')->where('email', 'ana@civitas.test')->first();
    expect($record)->not()->toBeNull();

    Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($record) {
        return $mail->hasTo('ana@civitas.test')
            && Hash::check($mail->token, $record->token);
    });
});

test('forgot password returns 200 without sending email when user does not exist', function () {
    Mail::fake();

    $response = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'inexistente@gmail.com',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['message']);

    Mail::assertNothingSent();

    $record = DB::table('password_reset_tokens')->where('email', 'inexistente@gmail.com')->first();
    expect($record)->toBeNull();
});

test('reset password successfully updates password, deletes token and revokes tokens', function () {
    $funcionario = Funcionario::query()->where('email', 'ana@civitas.test')->firstOrFail();

    // Cria um token Sanctum ativo
    $activeToken = $funcionario->createToken('test-device')->plainTextToken;
    expect($funcionario->tokens()->count())->toBe(1);

    // Insere o token de redefinição
    $plainToken = 'test-token-abcdef123456';
    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make($plainToken),
        'created_at' => now(),
    ]);

    $response = $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => $plainToken,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['message']);

    // Token de redefinição foi removido
    $record = DB::table('password_reset_tokens')->where('email', 'ana@civitas.test')->first();
    expect($record)->toBeNull();

    // Sessões / Tokens Sanctum anteriores foram revogados
    expect($funcionario->fresh()->tokens()->count())->toBe(0);

    // Login com a senha antiga deve falhar
    $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas.test',
        'password' => 'secret-password',
    ])->assertStatus(422);

    // Login com a nova senha deve ter sucesso
    $loginResponse = $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas.test',
        'password' => 'nova-senha-segura-123',
    ]);
    $loginResponse->assertOk()
        ->assertJsonStructure(['token', 'funcionario']);
});

test('reset password fails with invalid token', function () {
    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make('token-correto'),
        'created_at' => now(),
    ]);

    $response = $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => 'token-errado-invalido',
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['token']);
});

test('reset password fails with expired token', function () {
    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make('token-expirado'),
        'created_at' => now()->subMinutes(61),
    ]);

    $response = $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => 'token-expirado',
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['token']);

    // Confirma que o token expirado foi limpo do banco
    expect(DB::table('password_reset_tokens')->where('email', 'ana@civitas.test')->first())->toBeNull();
});

test('reset password requires password confirmation', function () {
    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make('token-valido'),
        'created_at' => now(),
    ]);

    $response = $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => 'token-valido',
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'confirmacao-diferente-123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['password']);
});

test('forgot password normalizes email addresses', function () {
    Mail::fake();

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => ' ANA@CIVITAS.TEST ',
    ])->assertOk();

    Mail::assertSent(
        ResetPasswordMail::class,
        fn (ResetPasswordMail $mail) => $mail->hasTo('ana@civitas.test')
    );

    $this->assertDatabaseHas('password_reset_tokens', [
        'email' => 'ana@civitas.test',
    ]);
});

test('forgot password returns the same response for existing and unknown accounts', function () {
    Mail::fake();

    $existing = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ])->assertOk();

    $unknown = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'unknown@example.com',
    ])->assertOk();

    expect($existing->json())->toBe($unknown->json());

    Mail::assertSentCount(1);
});

test('forgot password handles mail delivery failures without exposing the account', function () {
    Log::spy();

    Mail::shouldReceive('to')
        ->once()
        ->with('ana@civitas.test')
        ->andThrow(new RuntimeException('Simulated mail failure'));

    $existing = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ])->assertOk();

    $unknown = $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'unknown@example.com',
    ])->assertOk();

    expect($existing->json())->toBe($unknown->json());

    Log::shouldHaveReceived('error')
        ->with(
            'Falha no envio do e-mail de recuperação de senha.',
            Mockery::on(fn (array $context) => isset($context['matricula_funcionario'])
                && $context['exception_type'] === RuntimeException::class
                && ! isset($context['token'])
                && ! isset($context['email'])
            )
        )
        ->once();
});

test('password reset token cannot be reused', function () {
    $token = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make($token),
        'created_at' => now(),
    ]);

    $payload = [
        'email' => 'ana@civitas.test',
        'token' => $token,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ];

    $this->postJson(route('api.auth.reset-password'), $payload)
        ->assertOk();

    $payload['password'] = 'outra-senha-segura-123';
    $payload['password_confirmation'] = 'outra-senha-segura-123';

    $this->postJson(route('api.auth.reset-password'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    $funcionario = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    expect(Hash::check('nova-senha-segura-123', $funcionario->senha))
        ->toBeTrue();
});

test('requesting a new reset link invalidates the previous token', function () {
    Mail::fake();

    $oldToken = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make($oldToken),
        'created_at' => now(),
    ]);

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ])->assertOk();

    $record = DB::table('password_reset_tokens')
        ->where('email', 'ana@civitas.test')
        ->first();

    expect(Hash::check($oldToken, $record->token))->toBeFalse();

    Mail::assertSent(
        ResetPasswordMail::class,
        fn (ResetPasswordMail $mail) => Hash::check($mail->token, $record->token)
    );

    $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => $oldToken,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);
});

test('password reset token expires at exactly sixty minutes', function () {
    $this->freezeTime();

    $token = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make($token),
        'created_at' => now()->subMinutes(60),
    ]);

    $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => $token,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);

    $this->assertDatabaseMissing('password_reset_tokens', [
        'email' => 'ana@civitas.test',
    ]);
});

test('password reset token with null creation date is rejected and removed', function () {
    $token = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => 'ana@civitas.test',
        'token' => Hash::make($token),
        'created_at' => null,
    ]);

    $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => $token,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);

    $this->assertDatabaseMissing('password_reset_tokens', [
        'email' => 'ana@civitas.test',
    ]);
});

test('password reset preserves password and tokens when saving fails', function () {
    $funcionario = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $originalPassword = $funcionario->senha;

    $funcionario->createToken('test-device');

    $token = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => $funcionario->email,
        'token' => Hash::make($token),
        'created_at' => now(),
    ]);

    Funcionario::updated(function (Funcionario $model) {
        if ($model->wasChanged('senha')) {
            throw new RuntimeException('Simulated database failure');
        }
    });

    try {
        expect(fn () => app(PasswordResetAction::class)->resetPassword(
            $funcionario->email,
            $token,
            'nova-senha-segura-123'
        ))->toThrow(RuntimeException::class, 'Simulated database failure');

        expect($funcionario->fresh()->senha)->toBe($originalPassword);

        expect($funcionario->tokens()->count())->toBe(1);

        $record = DB::table('password_reset_tokens')
            ->where('email', $funcionario->email)
            ->first();

        expect($record)->not()->toBeNull();

        expect(Hash::check($token, $record->token))->toBeTrue();
    } finally {
        Funcionario::flushEventListeners();
    }
});

test('password reset does not automatically verify email ownership', function () {
    $funcionario = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $funcionario->forceFill([
        'email_verified_at' => null,
    ])->save();

    $token = Str::random(64);

    DB::table('password_reset_tokens')->insert([
        'email' => $funcionario->email,
        'token' => Hash::make($token),
        'created_at' => now(),
    ]);

    $this->postJson(route('api.auth.reset-password'), [
        'email' => $funcionario->email,
        'token' => $token,
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertOk();

    expect($funcionario->fresh()->hasVerifiedEmail())->toBeFalse();

    $this->postJson(route('api.auth.login'), [
        'email' => $funcionario->email,
        'password' => 'nova-senha-segura-123',
    ])->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
});

test('forgot password limits requests for the same normalized email', function () {
    Mail::fake();

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ])->assertOk();

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => ' ANA@CIVITAS.TEST ',
    ])->assertStatus(429);

    Mail::assertSentCount(1);
});

test('forgot password limits requests by ip address', function () {
    Mail::fake();

    for ($i = 1; $i <= 5; $i++) {
        $this->postJson(route('api.auth.forgot-password'), [
            'email' => "unknown{$i}@example.com",
        ])->assertOk();
    }

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'another@example.com',
    ])->assertStatus(429);

    Mail::assertNothingSent();
});

test('forgot password limits hourly requests for the same email', function () {
    Mail::fake();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('api.auth.forgot-password'), [
            'email' => 'ana@civitas.test',
        ])->assertOk();

        $this->travel(61)->seconds();
    }

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'ana@civitas.test',
    ])->assertStatus(429);

    Mail::assertSentCount(5);
});

test('password reset submission limits attempts for the same email', function () {
    $payload = [
        'email' => 'ana@civitas.test',
        'token' => 'invalid-token',
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ];

    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('api.auth.reset-password'), $payload)
            ->assertUnprocessable();
    }

    $this->postJson(route('api.auth.reset-password'), $payload)
        ->assertStatus(429);
});

test('password reset submission limits attempts by ip address', function () {
    for ($i = 1; $i <= 10; $i++) {
        $this->postJson(route('api.auth.reset-password'), [
            'email' => "unknown{$i}@example.com",
            'token' => 'invalid-token',
            'password' => 'nova-senha-segura-123',
            'password_confirmation' => 'nova-senha-segura-123',
        ])->assertUnprocessable();
    }

    $this->postJson(route('api.auth.reset-password'), [
        'email' => 'another@example.com',
        'token' => 'invalid-token',
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertStatus(429);
});

test('forgot password rejects invalid email addresses', function () {
    Mail::fake();

    $this->postJson(route('api.auth.forgot-password'), [
        'email' => 'invalid-email',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    Mail::assertNothingSent();
});

test('password reset rejects tokens exceeding the maximum length', function () {
    $this->postJson(route('api.auth.reset-password'), [
        'email' => 'ana@civitas.test',
        'token' => Str::random(65),
        'password' => 'nova-senha-segura-123',
        'password_confirmation' => 'nova-senha-segura-123',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);
});
