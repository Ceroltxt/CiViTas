<?php

namespace App\Http\Controllers\Api;

use App\Domain\Authorization\AppProfile;
use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkspaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $funcionario = $request->user();

        abort_unless($funcionario instanceof Funcionario, 403);

        $workspaces = $funcionario->workspaces()
            ->orderBy('workspaces.nome')
            ->get()
            ->map(fn (Workspace $workspace) => [
                'id' => $workspace->id,
                'nome' => $workspace->nome,
                'role' => $workspace->pivot->role,
            ]);

        return response()->json($workspaces);
    }

    public function update(Request $request, Workspace $workspace): JsonResponse
    {
        $funcionario = $request->user();

        abort_unless($funcionario instanceof Funcionario, 403);

        $updated = DB::transaction(function () use ($request, $workspace, $funcionario) {
            $workspace = Workspace::query()
                ->whereKey($workspace->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $membership = DB::table('workspace_funcionario')
                ->where('workspace_id', $workspace->getKey())
                ->where('matricula_funcionario', $funcionario->getKey())
                ->lockForUpdate()
                ->first();

            abort_unless(
                $membership && $membership->role === AppProfile::Admin->value,
                403,
                'Voce nao possui permissao para editar este workspace.'
            );

            if (is_string($request->input('nome'))) {
                $request->merge([
                    'nome' => trim($request->input('nome')),
                ]);
            }

            $validated = $request->validate([
                'nome' => ['required', 'string', 'min:3', 'max:100'],
            ]);

            $workspace->update([
                'nome' => $validated['nome'],
            ]);

            return $workspace;
        });

        return response()->json([
            'id' => $updated->id,
            'nome' => $updated->nome,
            'role' => AppProfile::Admin->value,
        ]);
    }

    public function destroy(Request $request, Workspace $workspace): JsonResponse
    {
        $funcionario = $request->user();

        abort_unless($funcionario instanceof Funcionario, 403);

        DB::transaction(function () use ($request, $workspace, $funcionario) {
            $workspace = Workspace::query()
                ->whereKey($workspace->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $workspaceId = $workspace->getKey();

            $membership = DB::table('workspace_funcionario')
                ->where('workspace_id', $workspaceId)
                ->where('matricula_funcionario', $funcionario->getKey())
                ->lockForUpdate()
                ->first();

            abort_unless(
                $membership && $membership->role === AppProfile::Admin->value,
                403,
                'Você não possui permissão para excluir este workspace.'
            );

            $request->validate([
                'confirmation' => ['required', 'string', 'in:EXCLUIR'],
            ]);

            // Impedir exclusão caso existam vínculos entre workspaces.

            $relations = [
                ['tarefa', 'ID_projeto', 'projeto', 'ID_projeto'],
                ['tarefa', 'ID_equipe', 'equipe', 'ID_equipe'],
                ['pontos_usuario', 'ID_tarefa', 'tarefa', 'ID_tarefa'],
            ];

            foreach ($relations as [$source, $foreignKey, $target, $targetKey]) {
                $inconsistent = DB::table("$source as s")
                    ->join("$target as t", "s.$foreignKey", '=', "t.$targetKey")
                    ->whereColumn('s.workspace_id', '<>', 't.workspace_id')
                    ->where(function ($query) use ($workspaceId) {
                        $query->where('s.workspace_id', $workspaceId)
                            ->orWhere('t.workspace_id', $workspaceId);
                    })
                    ->exists();

                abort_if(
                    $inconsistent,
                    409,
                    'Existem vínculos inconsistentes entre workspaces.'
                );
            }

            $inconsistentProjects = DB::table('projeto_equipe as pe')
                ->join('projeto as p', 'pe.ID_projeto', '=', 'p.ID_projeto')
                ->join('equipe as e', 'pe.ID_equipe', '=', 'e.ID_equipe')
                ->whereColumn('p.workspace_id', '<>', 'e.workspace_id')
                ->where(function ($query) use ($workspaceId) {
                    $query->where('p.workspace_id', $workspaceId)
                        ->orWhere('e.workspace_id', $workspaceId);
                })
                ->exists();

            abort_if(
                $inconsistentProjects,
                409,
                'Existem projetos vinculados a equipes de outro workspace.'
            );

            // Remover somente a contribuição deste workspace
            // da pontuação global dos funcionários.

            $points = DB::table('pontos_usuario')
                ->where('workspace_id', $workspaceId)
                ->select('matricula_funcionario')
                ->selectRaw('SUM(pontos) as total')
                ->groupBy('matricula_funcionario')
                ->orderBy('matricula_funcionario')
                ->get();

            foreach ($points as $point) {
                $total = (int) $point->total;

                $query = DB::table('funcionario')
                    ->where(
                        'matricula_funcionario',
                        $point->matricula_funcionario
                    );

                if ($total > 0) {
                    $query->decrement('pontos_totais', $total);
                } elseif ($total < 0) {
                    $query->increment('pontos_totais', abs($total));
                }
            }

            DB::table('pontos_usuario')
                ->where('workspace_id', $workspaceId)
                ->delete();

            DB::table('tarefa')
                ->where('workspace_id', $workspaceId)
                ->delete();

            DB::table('projeto')
                ->where('workspace_id', $workspaceId)
                ->delete();

            // Equipes, convites e membros são removidos
            // pelas chaves estrangeiras em cascata.

            $workspace->delete();
        });

        return response()->json([
            'message' => 'Workspace excluído com sucesso.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $funcionario = $request->user();

        abort_unless($funcionario instanceof Funcionario, 403);

        if (is_string($request->input('nome'))) {
            $request->merge([
                'nome' => trim($request->input('nome')),
            ]);
        }

        $validated = $request->validate([
            'nome' => ['required', 'string', 'min:3', 'max:100'],
        ], [
            'nome.required' => 'Informe o nome do workspace.',
            'nome.string' => 'O nome deve ser um texto.',
            'nome.min' => 'O nome deve ter pelo menos 3 caracteres.',
            'nome.max' => 'O nome deve ter no máximo 100 caracteres.',
        ]);

        $workspace = DB::transaction(function () use ($validated, $funcionario) {
            $workspace = Workspace::create([
                'nome' => $validated['nome'],
            ]);

            $workspace->usuarios()->attach(
                $funcionario->getKey(),
                ['role' => AppProfile::Admin->value]
            );

            return $workspace;
        });

        return response()->json([
            'id' => $workspace->id,
            'nome' => $workspace->nome,
            'role' => AppProfile::Admin->value,
        ], 201);
    }
}
