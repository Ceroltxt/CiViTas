<?php

use App\Mail\Identity\WelcomeMail;
use App\Models\Identity\Funcionario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    Mail::fake();

    $this->funcionario = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->funcionario->forceFill([
        'email_verified_at' => null,
    ])->save();
});

test('unverified funcionario can request a new verification email', function () {
    $this->postJson(route('api.auth.resend-verification'), [
        'email' => $this->funcionario->email,
    ])->assertOk()
        ->assertJsonStructure(['message']);

    Mail::assertSentCount(1);

    Mail::assertSent(WelcomeMail::class, function (WelcomeMail $mail) {
        return $mail->hasTo($this->funcionario->email)
            && $mail->funcionario->getKey() === $this->funcionario->getKey();
    });

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();
});

test('verified funcionario does not receive another verification email', function () {
    $this->funcionario->markEmailAsVerified();

    $this->postJson(route('api.auth.resend-verification'), [
        'email' => $this->funcionario->email,
    ])->assertOk()
        ->assertJsonStructure(['message']);

    Mail::assertNothingSent();
});

test('unknown email receives a generic response without sending mail', function () {
    $this->postJson(route('api.auth.resend-verification'), [
        'email' => 'unknown@example.com',
    ])->assertOk()
        ->assertJsonStructure(['message']);

    Mail::assertNothingSent();
});

test('resend verification normalizes email addresses', function () {
    $this->postJson(route('api.auth.resend-verification'), [
        'email' => '  ANA@CIVITAS.TEST  ',
    ])->assertOk();

    Mail::assertSentCount(1);

    Mail::assertSent(WelcomeMail::class, function (WelcomeMail $mail) {
        return $mail->hasTo('ana@civitas.test');
    });
});

test('resend verification rejects invalid email addresses', function () {
    $this->postJson(route('api.auth.resend-verification'), [
        'email' => 'invalid-email',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    Mail::assertNothingSent();
});

test('resend verification returns the same response for existing and unknown emails', function () {
    $existing = $this->postJson(route('api.auth.resend-verification'), [
        'email' => $this->funcionario->email,
    ])->assertOk();

    $unknown = $this->postJson(route('api.auth.resend-verification'), [
        'email' => 'unknown@example.com',
    ])->assertOk();

    expect($existing->json())->toBe($unknown->json());

    Mail::assertSentCount(1);
});

test('resend verification limits requests for the same email', function () {
    $this->postJson(route('api.auth.resend-verification'), [
        'email' => $this->funcionario->email,
    ])->assertOk();

    $this->postJson(route('api.auth.resend-verification'), [
        'email' => 'ANA@CIVITAS.TEST',
    ])->assertStatus(429);

    Mail::assertSentCount(1);
});

test('resend verification limits requests by ip address', function () {
    for ($i = 1; $i <= 5; $i++) {
        $this->postJson(route('api.auth.resend-verification'), [
            'email' => "unknown{$i}@example.com",
        ])->assertOk();
    }

    $this->postJson(route('api.auth.resend-verification'), [
        'email' => 'another@example.com',
    ])->assertStatus(429);

    Mail::assertNothingSent();
});

test('resend verification limits hourly requests for the same email', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('api.auth.resend-verification'), [
            'email' => $this->funcionario->email,
        ])->assertOk();

        $this->travel(61)->seconds();
    }

    $this->postJson(route('api.auth.resend-verification'), [
        'email' => $this->funcionario->email,
    ])->assertStatus(429);

    Mail::assertSentCount(5);
});
