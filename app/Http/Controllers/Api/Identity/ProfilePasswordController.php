<?php

namespace App\Http\Controllers\Api\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ProfilePasswordController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
                'different:current_password',
                function ($attribute, $value, $fail) {
                    if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                        $fail('A nova senha deve ter ate 72 bytes e nao conter caracteres nulos.');
                    }
                },
            ],
        ], [
            'current_password.required' => 'Informe a senha atual.',
            'password.required' => 'Informe a nova senha.',
            'password.min' => 'A nova senha deve ter no minimo 8 caracteres.',
            'password.confirmed' => 'A confirmacao de senha nao confere.',
            'password.different' => 'A nova senha deve ser diferente da atual.',
        ]);

        /** @var Funcionario $user */
        $user = $request->user();
        $currentToken = $user->currentAccessToken();

        abort_unless($currentToken instanceof PersonalAccessToken, 401);

        DB::transaction(function () use ($user, $currentToken, $validated): void {
            $funcionario = Funcionario::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $funcionario->tokens()->whereKey($currentToken->getKey())->exists(),
                401
            );

            if (! Hash::check($validated['current_password'], $funcionario->senha)) {
                throw ValidationException::withMessages([
                    'current_password' => ['A senha atual esta incorreta.'],
                ]);
            }

            $funcionario->senha = Hash::make($validated['password']);
            $funcionario->saveOrFail();

            DB::table('password_reset_tokens')
                ->where('email', $funcionario->email)
                ->delete();

            $funcionario->tokens()
                ->where('id', '!=', $currentToken->getKey())
                ->delete();
        });

        return response()->json([
            'message' => 'Senha alterada com sucesso.',
        ])->header('Cache-Control', 'private, no-store');
    }
}
