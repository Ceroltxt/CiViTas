<?php

use App\Models\Identity\Funcionario;
use App\Models\Organization\Cargo;
use App\Models\Organization\Departamento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createFuncionarioForAuth(bool $verified = true): Funcionario
{
    $departamento = Departamento::query()->create([
        'nome_departamento' => 'Engenharia',
    ]);

    $cargo = Cargo::query()->create([
        'nome_cargo' => 'Desenvolvedor',
    ]);

    $funcionario = Funcionario::query()->create([
        'nome' => 'Ana',
        'sobrenome' => 'Silva',
        'data_nascimento' => '1995-04-12',
        'email' => 'ana@civitas.test',
        'CPF' => '12345678901',
        'pontos_totais' => 10,
        'senha' => 'secret-password',
        'ID_departamento' => $departamento->getKey(),
        'ID_cargo' => $cargo->getKey(),
    ]);

    if ($verified) {
        $funcionario->markEmailAsVerified();
    }

    return $funcionario;
}

test('funcionario can login', function () {
    $funcionario = createFuncionarioForAuth();

    $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas.test',
        'password' => 'secret-password',
    ])->assertOk()
        ->assertJsonStructure(['token', 'token_type', 'funcionario'])
        ->assertJsonPath('funcionario.email_verified', true);

    expect($funcionario->tokens()->count())->toBe(1);
});

test('funcionario cannot login using email without .test suffix', function () {
    createFuncionarioForAuth();

    $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas',
        'password' => 'secret-password',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('funcionario can login using uppercase email', function () {
    createFuncionarioForAuth();

    $this->postJson(route('api.auth.login'), [
        'email' => 'ANA@CIVITAS.TEST',
        'password' => 'secret-password',
    ])->assertOk()
        ->assertJsonStructure(['token', 'token_type', 'funcionario']);
});

test('authenticated funcionario can fetch profile', function () {
    Sanctum::actingAs(createFuncionarioForAuth());

    $this->getJson(route('api.auth.me'))
        ->assertOk()
        ->assertJsonPath('email', 'ana@civitas.test')
        ->assertJsonPath('email_verified', true);
});

test('unverified funcionario cannot login or receive a token', function () {
    $funcionario = createFuncionarioForAuth(false);

    $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas.test',
        'password' => 'secret-password',
    ])->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED')
        ->assertJsonMissingPath('token');

    expect($funcionario->tokens()->count())->toBe(0);
});

test('unverified funcionario with incorrect password receives invalid credentials', function () {
    $funcionario = createFuncionarioForAuth(false);

    $this->postJson(route('api.auth.login'), [
        'email' => 'ana@civitas.test',
        'password' => 'wrong-password',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonMissingPath('code')
        ->assertJsonMissingPath('token');

    expect($funcionario->tokens()->count())->toBe(0);
});

test('unverified funcionario cannot fetch profile using an existing token', function () {
    $funcionario = createFuncionarioForAuth(false);

    $token = $funcionario->createToken('old-device')->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.auth.me'))
        ->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
});

test('unverified funcionario cannot access workspaces using an existing token', function () {
    $funcionario = createFuncionarioForAuth(false);

    $token = $funcionario->createToken('old-device')->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.workspaces.index'))
        ->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
});

test('unverified funcionario can logout and revoke an existing token', function () {
    $funcionario = createFuncionarioForAuth(false);

    $token = $funcionario->createToken('old-device')->plainTextToken;

    $this->withToken($token)
        ->postJson(route('api.auth.logout'))
        ->assertSuccessful();

    expect($funcionario->tokens()->count())->toBe(0);
});

test('unauthenticated funcionario cannot fetch profile', function () {
    $this->getJson(route('api.auth.me'))
        ->assertUnauthorized();
});

test('unauthenticated funcionario cannot access workspaces', function () {
    $this->getJson(route('api.workspaces.index'))
        ->assertUnauthorized();
});

test('verified funcionario can access workspaces using a valid token', function () {
    $funcionario = createFuncionarioForAuth();

    $token = $funcionario->createToken('test-device')->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.workspaces.index'))
        ->assertOk()
        ->assertExactJson([]);
});
