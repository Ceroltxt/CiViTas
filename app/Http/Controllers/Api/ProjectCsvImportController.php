<?php

namespace App\Http\Controllers\Api;

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Support\Import\ProjectCsvImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class ProjectCsvImportController
{
    public function __construct(
        private readonly ProjectCsvImporter $importer
    ) {}

    public function preview(Request $request): JsonResponse
    {
        $this->authorizeImport($request);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $workspaceId = (int) app('workspace_id');

        $result = $this->importer->preview(
            $validated['file'],
            $workspaceId
        );

        return response()->json(
            $result,
            $result['valid'] ? 200 : 422
        );
    }

    public function confirm(Request $request): JsonResponse
    {
        $this->authorizeImport($request);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        /** @var Funcionario $user */
        $user = $request->user();

        try {
            $result = $this->importer->import(
                $validated['file'],
                (int) app('workspace_id'),
                (int) $user->matricula_funcionario
            );

            return response()->json([
                'valid' => true,
                ...$result,
            ], 201);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'valid' => false,
                'errors' => [$exception->getMessage()],
            ], 422);
        }
    }

    private function authorizeImport(Request $request): void
    {
        if (! $request->user() instanceof Funcionario) {
            abort(403, 'Usuário não autorizado.');
        }

        if (! app()->bound('workspace_id')) {
            abort(403, 'Nenhum workspace ativo foi selecionado.');
        }

        Gate::authorize('create', Projeto::class);
    }
}
