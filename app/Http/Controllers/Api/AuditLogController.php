<?php

namespace App\Http\Controllers\Api;

use App\Application\AuditLog\AuditLogService;
use App\Http\Controllers\Controller;
use App\Http\Resources\Frontend\AuditLogResource;
use App\Models\Identity\Funcionario;
use App\Models\Task\HistoricoTarefa;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    private function sanitizeCsvCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^(?:[\x00-\x20]*[=+\-@]|\t|\r|\n)/', $value)) {
            return "'".$value;
        }

        return $value;
    }

    private function authorizeAuditAccess(): void
    {
        abort_unless(
            app()->bound('workspace_role')
                && in_array(app('workspace_role'), ['admin', 'gestor'], true),
            403
        );
    }

    /**
     * Regras compartilhadas pelos filtros da listagem e exportação.
     *
     * @return array<string, array<int, string>>
     */
    private function filterRules(): array
    {
        return [
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:start_date',
            ],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'team_id' => ['nullable', 'integer', 'min:1'],
            'manager_id' => ['nullable', 'integer', 'min:1'],
            'task_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Lista os registros de auditoria.
     */
    public function index(
        Request $request,
        AuditLogService $auditLogs,
    ): AnonymousResourceCollection {
        $this->authorizeAuditAccess();

        $filters = $request->validate([
            ...$this->filterRules(),
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $logs = $auditLogs->logs(
            $funcionario,
            $filters,
            (int) ($filters['limit'] ?? 100),
        );

        return AuditLogResource::collection($logs);
    }

    /**
     * Retorna as opções disponíveis para os filtros.
     */
    public function filters(
        Request $request,
        AuditLogService $auditLogs,
    ) {
        $this->authorizeAuditAccess();

        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        return response()->json(
            $auditLogs->filterOptions($funcionario),
        );
    }

    /**
     * Exporta o histórico com os mesmos filtros da listagem.
     */
    public function export(
        Request $request,
        AuditLogService $auditLogs,
    ): StreamedResponse {
        $this->authorizeAuditAccess();

        $filters = $request->validate($this->filterRules());

        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        $query = $auditLogs->historyQuery(
            $funcionario,
            $filters,
        );

        $filename = 'historico-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(
            function () use ($query): void {
                $output = fopen('php://output', 'w');

                if ($output === false) {
                    return;
                }

                // BOM para compatibilidade com caracteres acentuados no Excel.
                fwrite($output, "\xEF\xBB\xBF");

                fputcsv($output, [
                    'ID',
                    'Data',
                    'Usuário',
                    'Ação',
                    'Detalhes',
                    'Tarefa',
                    'Projeto',
                    'Equipe',
                    'Gestor',
                    'Status',
                ], ';', '"', '');

                $query->orderBy('created_at')
                    ->orderBy('ID_historico')
                    ->chunk(500, function ($logs) use ($output): void {
                        foreach ($logs as $log) {
                            /** @var HistoricoTarefa $log */
                            $task = $log->tarefa;

                            $user = $log->funcionario
                                ? trim(
                                    $log->funcionario->nome.' '.
                                    $log->funcionario->sobrenome,
                                )
                                : 'Sistema';

                            $manager = $task?->gestor
                                ? trim(
                                    $task->gestor->nome.' '.
                                    $task->gestor->sobrenome,
                                )
                                : '';

                            fputcsv($output, array_map($this->sanitizeCsvCell(...), [
                                $log->ID_historico,
                                $log->created_at?->format('Y-m-d H:i:s') ?? '',
                                $user,
                                $log->acao,
                                $log->detalhes ?? '',
                                $task?->nome ?? '',
                                $task?->projeto?->nome ?? '',
                                $task?->equipe?->nome ?? '',
                                $manager,
                                $task?->status?->nome_status ?? '',
                            ]), ';', '"', '');
                        }
                    });

                fclose($output);
            },
            $filename,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ],
        );
    }
}
