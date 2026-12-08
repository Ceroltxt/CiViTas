<?php

namespace App\Support\Export;

use App\Models\Project\Projeto;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectBackupCsvExporter
{
    private const HEADERS = [
        'tipo_registro',
        'projeto_chave',
        'equipe_chave',
        'tarefa_chave',
        'nome',
        'descricao',
        'meta',
        'prioridade',
        'ativo',
        'data_inicio',
        'data_previsao_fim',
        'data_prazo',
        'data_conclusao',
        'gestor_email',
        'pontos_base',
        'tipo',
        'complexidade',
        'categoria',
        'programa',
        'status_nome',
        'concluida',
        'colaborador_email',
    ];

    public function download(): StreamedResponse
    {
        abort_unless(
            app()->bound('workspace_id'),
            403,
            'Workspace ativo não identificado.'
        );

        $workspaceId = (int) app('workspace_id');

        return response()->streamDownload(
            WorkspaceExportContext::wrap(
                function ($gate) use ($workspaceId): void {
                    $output = fopen('php://output', 'w');

                    if ($output === false) {
                        throw new \RuntimeException(
                            'Não foi possível iniciar a exportação.'
                        );
                    }

                    fwrite($output, "\xEF\xBB\xBF");

                    fputcsv($output, self::HEADERS, ';', '"', '');

                    $projects = Projeto::query()
                        ->where('workspace_id', $workspaceId)
                        ->with([
                            'gestor',
                            'equipes.gestor',
                            'tarefas' => function ($query) use ($workspaceId) {
                                $query
                                    ->where('workspace_id', $workspaceId)
                                    ->where('pessoal', false)
                                    ->with([
                                        'gestor',
                                        'equipe.gestor',
                                        'status',
                                        'colaboradores',
                                        'subtarefas.colaborador',
                                    ]);
                            },
                        ])
                        ->orderBy('ID_projeto')
                        ->get();

                    $projectCounter = 0;
                    $taskCounter = 0;

                    foreach ($projects as $project) {
                        if (! $gate->allows('view', $project)) {
                            continue;
                        }

                        $projectCounter++;
                        $projectKey = 'P'.$projectCounter;

                        $this->writeRow($output, [
                            'tipo_registro' => 'projeto',
                            'projeto_chave' => $projectKey,
                            'nome' => $project->nome,
                            'descricao' => $project->descricao,
                            'meta' => $project->meta,
                            'prioridade' => $project->prioridade,
                            'ativo' => $project->ativo ? '1' : '0',
                            'data_inicio' => $this->formatDate(
                                $project->data_inicio
                            ),
                            'data_previsao_fim' => $this->formatDate(
                                $project->data_previsao_fim
                            ),
                            'data_conclusao' => $this->formatDate(
                                $project->data_conclusao
                            ),
                            'gestor_email' => $project->gestor?->email,
                        ]);

                        $teams = collect();

                        foreach ($project->equipes as $team) {
                            if ((int) $team->workspace_id === $workspaceId) {
                                $teams->put($team->ID_equipe, $team);
                            }
                        }

                        foreach ($project->tarefas as $task) {
                            if (
                                $task->equipe !== null
                                && (int) $task->equipe->workspace_id === $workspaceId
                            ) {
                                $teams->put(
                                    $task->equipe->ID_equipe,
                                    $task->equipe
                                );
                            }
                        }

                        $teamKeys = [];
                        $teamCounter = 0;

                        foreach ($teams as $team) {
                            $teamCounter++;
                            $teamKey = 'E'.$teamCounter;

                            $teamKeys[$team->ID_equipe] = $teamKey;

                            $this->writeRow($output, [
                                'tipo_registro' => 'equipe',
                                'projeto_chave' => $projectKey,
                                'equipe_chave' => $teamKey,
                                'nome' => $team->nome,
                                'gestor_email' => $team->gestor?->email,
                            ]);
                        }

                        foreach ($project->tarefas as $task) {
                            if (! $gate->allows('view', $task)) {
                                continue;
                            }

                            $taskCounter++;
                            $taskKey = 'T'.$taskCounter;

                            $teamKey = $task->ID_equipe !== null
                                ? ($teamKeys[$task->ID_equipe] ?? '')
                                : '';

                            $this->writeRow($output, [
                                'tipo_registro' => 'tarefa',
                                'projeto_chave' => $projectKey,
                                'equipe_chave' => $teamKey,
                                'tarefa_chave' => $taskKey,
                                'nome' => $task->nome,
                                'descricao' => $task->descricao,
                                'prioridade' => $task->prioridade,
                                'data_inicio' => $this->formatDate(
                                    $task->data_inicio
                                ),
                                'data_prazo' => $this->formatDate(
                                    $task->data_prazo
                                ),
                                'data_conclusao' => $this->formatDate(
                                    $task->data_conclusao
                                ),
                                'gestor_email' => $task->gestor?->email,
                                'pontos_base' => $task->pontos_base,
                                'tipo' => $task->tipo,
                                'complexidade' => $task->complexidade,
                                'categoria' => $task->categoria,
                                'programa' => $task->programa,
                                'status_nome' => $task->status?->nome_status,
                            ]);

                            foreach ($task->colaboradores as $collaborator) {
                                $this->writeRow($output, [
                                    'tipo_registro' => 'colaborador_tarefa',
                                    'tarefa_chave' => $taskKey,
                                    'colaborador_email' => $collaborator->email,
                                ]);
                            }

                            foreach ($task->subtarefas as $subtask) {
                                $this->writeRow($output, [
                                    'tipo_registro' => 'subtarefa',
                                    'tarefa_chave' => $taskKey,
                                    'nome' => $subtask->nome,
                                    'data_prazo' => $this->formatDate(
                                        $subtask->data_prazo
                                    ),
                                    'concluida' => $subtask->concluida ? '1' : '0',
                                    'colaborador_email' => $subtask->colaborador?->email,
                                ]);
                            }
                        }
                    }

                    fclose($output);
                }
            ),
            'backup-projetos-'.now()->format('Y-m-d-His').'.csv',
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store, no-cache',
            ]
        );
    }

    /**
     * @param  resource  $output
     * @param  array<string, mixed>  $values
     */
    private function writeRow($output, array $values): void
    {
        $row = [];

        foreach (self::HEADERS as $header) {
            $value = $values[$header] ?? '';

            $row[] = is_bool($value)
                ? ($value ? '1' : '0')
                : (string) $value;
        }

        fputcsv($output, $row, ';', '"', '');
    }

    private function formatDate(mixed $date): string
    {
        if ($date === null) {
            return '';
        }

        return $date->format('Y-m-d');
    }
}
