<?php

namespace App\Application\Identity\Auth;

use App\Mail\Identity\ResetPasswordMail;
use App\Models\Identity\Funcionario;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordResetAction
{
    /**
     * Envia o link de redefinição caso o usuário exista.
     */
    public function sendResetLink(string $email): void
    {
        $normalizedEmail = mb_strtolower(trim($email));

        $resetData = DB::transaction(function () use ($normalizedEmail): ?array {
            $funcionario = Funcionario::query()
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if ($funcionario === null) {
                return null;
            }

            $plainToken = Str::random(64);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $normalizedEmail],
                [
                    'token' => Hash::make($plainToken),
                    'created_at' => now(),
                ]
            );

            return [
                'funcionario' => $funcionario,
                'token' => $plainToken,
            ];
        });

        if ($resetData === null) {
            return;
        }

        try {
            Mail::to($resetData['funcionario']->email)->send(
                new ResetPasswordMail(
                    $resetData['funcionario'],
                    $resetData['token']
                )
            );
        } catch (Throwable $exception) {
            Log::error('Falha no envio do e-mail de recuperação de senha.', [
                'matricula_funcionario' => $resetData['funcionario']->getKey(),
                'exception_type' => get_class($exception),
            ]);
        }
    }

    /**
     * Redefine a senha e revoga os tokens anteriores atomicamente.
     */
    public function resetPassword(
        string $email,
        string $token,
        string $newPassword
    ): void {
        $normalizedEmail = mb_strtolower(trim($email));

        $error = DB::transaction(function () use (
            $normalizedEmail,
            $token,
            $newPassword
        ): ?array {
            $funcionario = Funcionario::query()
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if ($funcionario === null) {
                return [
                    'email' => [
                        'Este token de redefinição de senha é inválido ou já foi utilizado.',
                    ],
                ];
            }

            $record = DB::table('password_reset_tokens')
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return [
                    'email' => [
                        'Este token de redefinição de senha é inválido ou já foi utilizado.',
                    ],
                ];
            }

            if (
                $record->created_at === null
                || Carbon::parse($record->created_at)
                    ->addMinutes(60)
                    ->lte(now())
            ) {
                DB::table('password_reset_tokens')
                    ->where('email', $normalizedEmail)
                    ->delete();

                return [
                    'token' => [
                        'Este link de redefinição expirou. Por favor, solicite um novo.',
                    ],
                ];
            }

            if (! Hash::check($token, $record->token)) {
                return [
                    'token' => [
                        'O token de redefinição informado é inválido.',
                    ],
                ];
            }

            $funcionario->senha = $newPassword;

            if (! $funcionario->saveOrFail()) {
                throw new \RuntimeException(
                    'Não foi possível atualizar a senha do funcionário.'
                );
            }

            DB::table('password_reset_tokens')
                ->where('email', $normalizedEmail)
                ->delete();

            $funcionario->tokens()->delete();

            return null;
        });

        if ($error !== null) {
            throw ValidationException::withMessages($error);
        }
    }
}
