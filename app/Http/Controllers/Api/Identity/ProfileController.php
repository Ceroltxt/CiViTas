<?php

namespace App\Http\Controllers\Api\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'sobrenome' => ['present', 'nullable', 'string', 'max:100'],
        ]);

        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $funcionario->nome = trim($validated['nome']);
        $funcionario->sobrenome = trim($validated['sobrenome'] ?? '');
        $funcionario->save();

        return response()->json([
            'message' => 'Nome atualizado com sucesso.',
            'nome' => $funcionario->nome,
            'sobrenome' => $funcionario->sobrenome,
        ])->header('Cache-Control', 'private, no-store');
    }
}
