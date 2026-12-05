<?php

namespace App\Application\Identity\Auth;

use App\Models\Identity\Funcionario;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginAction
{
    /**
     * @return array{token: string, funcionario: Funcionario}
     */
    public function execute(
        string $email,
        string $password,
        string $deviceName = 'api'
    ): array {
        $normalizedEmail = mb_strtolower(trim($email));

        $funcionario = Funcionario::query()
            ->where('email', $normalizedEmail)
            ->first();

        if ($funcionario === null || ! Hash::check($password, $funcionario->senha)) {
            throw ValidationException::withMessages([
                'email' => ['Credenciais inválidas.'],
            ]);
        }

        if (! $funcionario->hasVerifiedEmail()) {
            throw new HttpResponseException(
                response()->json([
                    'message' => 'Confirme seu e-mail antes de realizar o login.',
                    'code' => 'EMAIL_NOT_VERIFIED',
                ], 403)
            );
        }

        $token = $funcionario->createToken($deviceName)->plainTextToken;

        return [
            'token' => $token,
            'funcionario' => $funcionario->load(['departamento', 'cargo']),
        ];
    }
}
