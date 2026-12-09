<?php

namespace App\Support\Import;

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\HistoricoTarefa;
use App\Models\Task\StatusTarefa;
use App\Models\Task\Subtarefa;
use App\Models\Task\Tarefa;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ClickUpCsvImporter
{
    private const MAX_ROWS = 500;

    private const REQUIRED_HEADERS = [
        'Task ID',
        'Task Name',
        'List Name',
    ];

    public function preview(UploadedFile $file): array
    {
        $result = $this->inspect($file);

        unset($result['_validated_rows']);

        return $result;
    }

    public function confirm(
        UploadedFile $file,
        Funcionario $funcionario
    ): array {
        $inspection = $this->inspect($file);

        if (! $inspection['valid']) {
            unset($inspection['_validated_rows']);

            return $inspection;
        }

        $workspaceId = (int) app('workspace_id');
        $rows = $inspection['_validated_rows'];

        $projectIds = [];
        $taskIds = [];
        $subtaskCount = 0;

        DB::transaction(function () use (
            $rows,
            $workspaceId,
            $funcionario,
            &$projectIds,
            &$taskIds,
            &$subtaskCount
        ) {
            $projectsByKey = [];
            $tasksByClickUpId = [];

            /*
             * Cada combinação de espaço, pasta e lista identifica
             * uma lista do ClickUp. O nome visível do projeto é o
             * nome da lista.
             */
            foreach ($rows as $row) {
                if ($row['parent_id'] !== null) {
                    continue;
                }

                $projectKey = $row['project_key'];

                if (! isset($projectsByKey[$projectKey])) {
                    $project = Projeto::create([
                        'workspace_id' => $workspaceId,
                        'nome' => $row['list_name'],
                        'descricao' => null,
                        'meta' => null,
                        'prioridade' => 'media',
                        'data_inicio' => null,
                        'data_previsao_fim' => null,
                        'data_conclusao' => null,
                        'ativo' => true,
                        'ID_matricula_admin' => $funcionario->matricula_funcionario,
                        'matricula_gestor' => null,
                    ]);

                    $projectsByKey[$projectKey] = $project;
                    $projectIds[] = $project->ID_projeto;
                }
            }

            /*
             * Primeiro criamos todas as tarefas principais.
             * Assim, uma subtarefa pode aparecer antes da tarefa
             * principal no arquivo sem quebrar a importação.
             */
            foreach ($rows as $row) {
                if ($row['parent_id'] !== null) {
                    continue;
                }

                $project = $projectsByKey[$row['project_key']];
                $statusId = $this->statusId($row['status']);

                $task = Tarefa::create([
                    'workspace_id' => $workspaceId,
                    'nome' => $row['name'],
                    'descricao' => $row['description'],
                    'pontos_base' => $this->pointsForPriority($row['priority']),
                    'prioridade' => $row['priority'],
                    'data_inicio' => $row['start_date'],
                    'data_prazo' => $row['due_date'],
                    'data_conclusao' => $row['status'] === 'concluido' ? now() : null,
                    'pessoal' => false,
                    'matricula_gestor' => $funcionario->matricula_funcionario,
                    'ID_projeto' => $project->ID_projeto,
                    'ID_equipe' => null,
                    'ID_status_tarefa' => $statusId,
                ]);

                $tasksByClickUpId[$row['clickup_id']] = $task;
                $taskIds[] = $task->ID_tarefa;

                HistoricoTarefa::create([
                    'acao' => 'Tarefa importada do ClickUp',
                    'detalhes' => 'Tarefa criada durante a importação de uma lista do ClickUp.',
                    'ID_tarefa' => $task->ID_tarefa,
                    'matricula_funcionario' => $funcionario->matricula_funcionario,
                ]);
            }

            /*
             * Por último, criamos as subtarefas vinculadas às
             * tarefas principais correspondentes.
             */
            foreach ($rows as $row) {
                if ($row['parent_id'] === null) {
                    continue;
                }

                $parentTask = $tasksByClickUpId[$row['parent_id']] ?? null;

                if (! $parentTask) {
                    throw new RuntimeException(
                        'Não foi possível localizar a tarefa principal de uma subtarefa.'
                    );
                }

                Subtarefa::create([
                    'nome' => $row['name'],
                    'concluida' => $row['is_completed'],
                    'data_prazo' => $row['due_date'],
                    'ID_tarefa' => $parentTask->ID_tarefa,
                    'matricula_colaborador' => null,
                ]);

                $subtaskCount++;
            }
        });

        return [
            'valid' => true,
            'imported_projects' => count($projectIds),
            'imported_tasks' => count($taskIds),
            'imported_subtasks' => $subtaskCount,
            'project_ids' => $projectIds,
            'task_ids' => $taskIds,
            'warnings' => $inspection['warnings'],
        ];
    }

    private function inspect(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            return $this->failure('Não foi possível ler o arquivo enviado.');
        }

        try {
            $headers = fgetcsv($handle, 0, ',', '"', '');

            if (! is_array($headers)) {
                return $this->failure('O arquivo CSV está vazio.');
            }

            $headers = array_map(
                fn ($header) => trim(
                    preg_replace('/^\xEF\xBB\xBF/', '', (string) $header)
                ),
                $headers
            );

            $headerIndexes = [];

            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }

                if (isset($headerIndexes[$header])) {
                    return $this->failure(
                        "O arquivo contém a coluna duplicada: {$header}."
                    );
                }

                $headerIndexes[$header] = $index;
            }

            foreach (self::REQUIRED_HEADERS as $requiredHeader) {
                if (! array_key_exists($requiredHeader, $headerIndexes)) {
                    return $this->failure(
                        "Coluna obrigatória ausente: {$requiredHeader}."
                    );
                }
            }

            $rawRows = [];
            $line = 1;

            while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $line++;

                if ($values === [null] || $values === []) {
                    continue;
                }

                $record = [];

                foreach ($headerIndexes as $header => $index) {
                    $record[$header] = trim((string) ($values[$index] ?? ''));
                }

                if (
                    ($record['Task ID'] ?? '') === ''
                    && ($record['Task Name'] ?? '') === ''
                ) {
                    continue;
                }

                $record['_line'] = $line;
                $rawRows[] = $record;

                if (count($rawRows) > self::MAX_ROWS) {
                    return $this->failure(
                        'O arquivo ultrapassa o limite de 500 registros.'
                    );
                }
            }

            if ($rawRows === []) {
                return $this->failure('O arquivo não contém tarefas para importar.');
            }

            return $this->validateRows($rawRows);
        } finally {
            fclose($handle);
        }
    }

    private function validateRows(array $rawRows): array
    {
        $errors = [];
        $warnings = [];
        $validatedRows = [];
        $idCounts = [];

        // Conta todas as ocorrências para invalidar IDs duplicados.
        foreach ($rawRows as $record) {
            $id = trim($record['Task ID'] ?? '');

            if ($id !== '') {
                $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
            }
        }

        foreach ($rawRows as $record) {
            $clickupId = trim($record['Task ID'] ?? '');
            $name = trim($record['Task Name'] ?? '');
            $listName = trim($record['List Name'] ?? '');
            $parentId = trim($record['Parent ID'] ?? '');

            $rowErrors = [];

            if ($clickupId === '') {
                $rowErrors[] = 'A tarefa não possui Task ID.';
            } elseif (($idCounts[$clickupId] ?? 0) > 1) {
                $rowErrors[] = 'O arquivo contém um Task ID duplicado.';
            }

            if ($name === '') {
                $rowErrors[] = 'O nome da tarefa está vazio.';
            }

            if ($listName === '') {
                $rowErrors[] = 'A tarefa não possui List Name.';
            }

            $status = $this->mapStatus($record['Status'] ?? '');

            if ($status === null) {
                if (trim($record['Status'] ?? '') === '') {
                    $status = 'a-fazer';
                    $warnings[] = "Linha {$record['_line']}: status vazio; será usado a-fazer.";
                } else {
                    $rowErrors[] = 'Status do ClickUp não reconhecido: '
                        .$record['Status'].'.';
                }
            }

            $priority = $this->mapPriority($record['Priority'] ?? '');

            if ($priority === null) {
                $priority = 'media';
                $warnings[] = "Linha {$record['_line']}: prioridade vazia ou não reconhecida; será usada média.";
            }

            $assignees = trim($record['Assignees'] ?? '');

            if ($assignees !== '' && $assignees !== '[]') {
                $warnings[] = "Linha {$record['_line']}: responsáveis do ClickUp não serão associados automaticamente.";
            }

            $spaceName = trim($record['Space Name'] ?? '');
            $folderName = trim($record['Folder Name/Path'] ?? '');

            $projectKey = implode('|', [
                $spaceName,
                $folderName,
                $listName,
            ]);

            $dueDate = $this->parseClickUpDate(
                $record['Due Date'] ?? '',
                $record['Due Date Text'] ?? ''
            );

            $startDate = $this->parseClickUpDate(
                $record['Start Date'] ?? '',
                $record['Start Date Text'] ?? ''
            );

            $validatedRows[] = [
                'line' => $record['_line'],
                'clickup_id' => $clickupId,
                'parent_id' => $parentId !== '' ? $parentId : null,
                'name' => $name,
                'description' => $record['Task Content'] ?? '',
                'list_name' => $listName,
                'project_key' => $projectKey,
                'status' => $status,
                'priority' => $priority,
                'start_date' => $startDate,
                'due_date' => $dueDate,
                'is_completed' => in_array(
                    $status,
                    ['concluido'],
                    true
                ),
            ];

            if ($rowErrors !== []) {
                $errors[] = [
                    'line' => $record['_line'],
                    'name' => $name,
                    'valid' => false,
                    'errors' => $rowErrors,
                ];
            }
        }

        // Identifica somente tarefas principais que passaram
        // por todas as validações anteriores.
        $invalidLines = array_fill_keys(
            array_column($errors, 'line'),
            true
        );

        $mainTasks = [];

        foreach ($validatedRows as $row) {
            if (
                $row['parent_id'] === null
                && ! isset($invalidLines[$row['line']])
                && $row['clickup_id'] !== ''
            ) {
                $mainTasks[$row['clickup_id']] = $row;
            }
        }

        // Uma subtarefa só pode ser importada se sua tarefa
        // principal também estiver válida e pertencer à mesma lista.
        foreach ($validatedRows as $row) {
            if ($row['parent_id'] === null) {
                continue;
            }

            $parent = $mainTasks[$row['parent_id']] ?? null;
            $rowErrors = [];

            if (! $parent) {
                $rowErrors[] = 'A tarefa principal não foi encontrada ou possui erros de validação.';
            } elseif ($parent['project_key'] !== $row['project_key']) {
                $rowErrors[] = 'A subtarefa e sua tarefa principal pertencem a listas diferentes.';
            }

            if ($rowErrors !== []) {
                $errors[] = [
                    'line' => $row['line'],
                    'name' => $row['name'],
                    'valid' => false,
                    'errors' => $rowErrors,
                ];
            }
        }

        $invalidLines = array_values(array_unique(
            array_column($errors, 'line')
        ));

        $invalidLineLookup = array_fill_keys($invalidLines, true);

        $validRows = array_values(array_filter(
            $validatedRows,
            fn ($row) => ! isset($invalidLineLookup[$row['line']])
        ));

        $projectKeys = [];
        $taskCount = 0;
        $subtaskCount = 0;

        foreach ($validRows as $row) {
            $projectKeys[$row['project_key']] = true;

            if ($row['parent_id'] === null) {
                $taskCount++;
            } else {
                $subtaskCount++;
            }
        }

        $totalRows = count($rawRows);
        $invalidCount = count($invalidLines);

        return [
            'valid' => $invalidCount === 0,
            'total_rows' => $totalRows,
            'valid_rows' => $totalRows - $invalidCount,
            'invalid_rows' => $invalidCount,
            'projects_count' => count($projectKeys),
            'tasks_count' => $taskCount,
            'subtasks_count' => $subtaskCount,
            'rows' => $errors,
            'warnings' => array_values(array_unique($warnings)),
            '_validated_rows' => $validatedRows,
        ];
    }

    private function mapStatus(string $status): ?string
    {
        $normalized = mb_strtolower(trim($status));

        $normalized = str_replace(
            ['á', 'à', 'ã', 'â', 'é', 'ê', 'í', 'ó', 'ô', 'õ', 'ú', 'ç'],
            ['a', 'a', 'a', 'a', 'e', 'e', 'i', 'o', 'o', 'o', 'u', 'c'],
            $normalized
        );

        return match ($normalized) {
            'to do', 'todo', 'open', 'a fazer', 'a-fazer' => 'a-fazer',
            'in progress', 'in-progress', 'doing', 'em andamento', 'em-andamento' => 'em-andamento',
            'review', 'in review', 'in-review', 'em revisao', 'em-revisao' => 'em-revisao',
            'validate', 'validar' => 'validar',
            'blocked', 'bloqueado' => 'bloqueado',
            'complete', 'completed', 'done', 'concluido' => 'concluido',
            'closed', 'fechada' => 'fechada',
            'paused', 'on hold', 'pausado' => 'pausado',
            'cancelled', 'canceled', 'cancelado' => 'cancelado',
            default => null,
        };
    }

    private function mapPriority(string $priority): ?string
    {
        $normalized = mb_strtolower(trim($priority));

        return match ($normalized) {
            '1', 'urgent', 'urgente', '2', 'high', 'alta' => 'alta',
            '3', 'normal', 'medium', 'media', 'média' => 'media',
            '4', 'low', 'baixa' => 'baixa',
            default => null,
        };
    }

    private function pointsForPriority(string $priority): int
    {
        return match ($priority) {
            'alta' => 200,
            'baixa' => 50,
            default => 100,
        };
    }

    private function statusId(string $status): int
    {
        $statusRecord = StatusTarefa::query()
            ->where('nome_status', $status)
            ->first();

        if (! $statusRecord) {
            throw new RuntimeException(
                "O status '{$status}' não existe no CiViTas."
            );
        }

        return (int) $statusRecord->ID_status_tarefa;
    }

    private function parseClickUpDate(
        string $timestamp,
        string $fallback
    ): ?string {
        $timestamp = trim($timestamp);
        $fallback = trim($fallback);

        if ($timestamp !== '' && is_numeric($timestamp)) {
            try {
                $milliseconds = (int) $timestamp;
                $seconds = (int) floor($milliseconds / 1000);

                return (new DateTimeImmutable('@'.$seconds))
                    ->setTimezone(new DateTimeZone(config('app.timezone')))
                    ->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        if ($fallback !== '') {
            try {
                return (new DateTimeImmutable($fallback))
                    ->setTimezone(new DateTimeZone(config('app.timezone')))
                    ->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function failure(string $message): array
    {
        return [
            'valid' => false,
            'total_rows' => 0,
            'valid_rows' => 0,
            'invalid_rows' => 0,
            'projects_count' => 0,
            'tasks_count' => 0,
            'subtasks_count' => 0,
            'rows' => [],
            'warnings' => [],
            'message' => $message,
        ];
    }
}
