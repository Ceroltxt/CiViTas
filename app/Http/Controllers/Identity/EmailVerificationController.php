<?php

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class EmailVerificationController extends Controller
{
    public function show(
        Request $request,
        string $id,
        string $hash
    ): Response {
        $funcionario = Funcionario::query()->findOrFail($id);

        $this->validateEmailHash($funcionario, $hash);

        return response()
            ->view('identity.verify-email', [
                'verificationUrl' => $request->fullUrl(),
                'alreadyVerified' => $funcionario->hasVerifiedEmail(),
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function verify(string $id, string $hash): RedirectResponse
    {
        DB::transaction(function () use ($id, $hash): void {
            $funcionario = Funcionario::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $this->validateEmailHash($funcionario, $hash);

            if (! $funcionario->hasVerifiedEmail()) {
                abort_unless($funcionario->markEmailAsVerified(), 500);

                DB::afterCommit(function () use ($funcionario): void {
                    event(new Verified($funcionario));
                });
            }
        });

        return redirect()
            ->away(
                rtrim(config('app.frontend_url'), '/')
                .'/login?verified=1'
            )
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function validateEmailHash(
        Funcionario $funcionario,
        string $hash
    ): void {
        abort_unless(
            hash_equals(
                sha1($funcionario->getEmailForVerification()),
                $hash
            ),
            403
        );
    }
}
