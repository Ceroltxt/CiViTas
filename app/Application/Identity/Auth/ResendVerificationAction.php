<?php

namespace App\Application\Identity\Auth;

use App\Mail\Identity\WelcomeMail;
use App\Models\Identity\Funcionario;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ResendVerificationAction
{
    public function execute(string $email): void
    {
        $normalizedEmail = mb_strtolower(trim($email));

        $funcionario = Funcionario::query()
            ->where('email', $normalizedEmail)
            ->first();

        if ($funcionario === null || $funcionario->hasVerifiedEmail()) {
            return;
        }

        try {
            Mail::to($funcionario->email)
                ->send(new WelcomeMail($funcionario));
        } catch (Throwable $e) {
            Log::error('Falha no reenvio do e-mail de confirmação.', [
                'matricula' => $funcionario->getKey(),
                'exception' => $e::class,
            ]);
        }
    }
}
