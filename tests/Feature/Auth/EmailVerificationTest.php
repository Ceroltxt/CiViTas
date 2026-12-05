<?php

use App\Mail\Identity\WelcomeMail;
use App\Models\Identity\Funcionario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->funcionario = Funcionario::query()
        ->where('email', 'ana@civitas.test')
        ->firstOrFail();

    $this->funcionario->forceFill([
        'email_verified_at' => null,
    ])->save();
});

function generateVerificationUrl(
    Funcionario $funcionario,
    int $minutes = 60,
    ?string $hash = null
): string {
    return URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes($minutes),
        [
            'id' => $funcionario->getKey(),
            'hash' => $hash ?? sha1(
                $funcionario->getEmailForVerification()
            ),
        ]
    );
}

test('verification email renders successfully', function () {
    $this->freezeTime();

    $mail = new WelcomeMail($this->funcionario);

    $mail->assertHasSubject('Confirme seu e-mail — CiViTas');

    $mail->assertSeeInHtml('Confirmar meu e-mail');

    $mail->assertSeeInHtml('60 minutos');

    $mail->assertSeeInHtml(
        generateVerificationUrl($this->funcionario)
    );
});

test('get request displays confirmation page without verifying email', function () {
    Event::fake([Verified::class]);

    $url = generateVerificationUrl($this->funcionario);

    $this->get($url)
        ->assertOk()
        ->assertViewIs('identity.verify-email')
        ->assertViewHas('alreadyVerified', false)
        ->assertSee('Confirmar meu e-mail')
        ->assertSee('method="POST"', false)
        ->assertSee('name="_token"', false)
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();

    Event::assertNotDispatched(Verified::class);
});

test('head request does not verify email automatically', function () {
    Event::fake([Verified::class]);

    $url = generateVerificationUrl($this->funcionario);

    $this->call('HEAD', $url)->assertOk();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();

    Event::assertNotDispatched(Verified::class);
});

test('funcionario can verify email using a valid signed post request', function () {
    Event::fake([Verified::class]);

    $url = generateVerificationUrl($this->funcionario);

    $this->get($url)->assertOk();

    $this->post($url)->assertRedirect(
        rtrim(config('app.frontend_url'), '/')
        .'/login?verified=1'
    );

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeTrue();

    Event::assertDispatchedTimes(Verified::class, 1);
});

test('expired verification link is rejected', function (string $method) {
    $url = generateVerificationUrl($this->funcionario, -1);

    $this->call($method, $url)->assertForbidden();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();
})->with(['GET', 'POST']);

test('tampered verification link is rejected', function (string $method) {
    $url = generateVerificationUrl($this->funcionario);

    $url .= '&tampered=1';

    $this->call($method, $url)->assertForbidden();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();
})->with(['GET', 'POST']);

test('verification link with incorrect email hash is rejected', function (string $method) {
    $url = generateVerificationUrl(
        $this->funcionario,
        60,
        sha1('incorrect@example.com')
    );

    $this->call($method, $url)->assertForbidden();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();
})->with(['GET', 'POST']);

test('unsigned verification requests are rejected', function (string $method) {
    $url = route('verification.verify', [
        'id' => $this->funcionario->getKey(),
        'hash' => sha1(
            $this->funcionario->getEmailForVerification()
        ),
    ]);

    $this->call($method, $url)->assertForbidden();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeFalse();
})->with(['GET', 'POST']);

test('email verification cannot be repeated with duplicate effects', function () {
    Event::fake([Verified::class]);

    $url = generateVerificationUrl($this->funcionario);

    $this->post($url)->assertRedirect();

    $verifiedAt = $this->funcionario->fresh()->email_verified_at;

    expect($verifiedAt)->not()->toBeNull();

    $this->travel(1)->minutes();

    $this->post($url)->assertRedirect();

    expect(
        $this->funcionario->fresh()->email_verified_at->equalTo($verifiedAt)
    )->toBeTrue();

    Event::assertDispatchedTimes(Verified::class, 1);
});

test('verified funcionario sees already confirmed page', function () {
    $this->funcionario->markEmailAsVerified();

    $url = generateVerificationUrl($this->funcionario);

    $this->get($url)
        ->assertOk()
        ->assertViewIs('identity.verify-email')
        ->assertViewHas('alreadyVerified', true)
        ->assertSee('E-mail já confirmado')
        ->assertDontSee('Confirmar meu e-mail');
});

test('verification redirects to configured frontend', function () {
    config([
        'app.frontend_url' => 'https://frontend.example.com',
    ]);

    $url = generateVerificationUrl($this->funcionario);

    $this->post($url)->assertRedirect(
        'https://frontend.example.com/login?verified=1'
    );
});

test('funcionario can login only after explicit email confirmation', function () {
    $credentials = [
        'email' => $this->funcionario->email,
        'password' => 'secret-password',
    ];

    $this->postJson(route('api.auth.login'), $credentials)
        ->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

    expect($this->funcionario->tokens()->count())->toBe(0);

    $url = generateVerificationUrl($this->funcionario);

    $this->get($url)->assertOk();

    $this->postJson(route('api.auth.login'), $credentials)
        ->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

    $this->post($url)->assertRedirect();

    expect(
        $this->funcionario->fresh()->hasVerifiedEmail()
    )->toBeTrue();

    $this->postJson(route('api.auth.login'), $credentials)
        ->assertOk()
        ->assertJsonStructure([
            'token',
            'token_type',
            'funcionario',
        ])
        ->assertJsonPath('funcionario.email_verified', true);

    expect($this->funcionario->tokens()->count())->toBe(1);
});
