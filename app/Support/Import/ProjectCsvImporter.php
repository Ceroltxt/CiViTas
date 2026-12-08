<?php

namespace App\Support\Import;

use App\Application\Notification\NotificationService;
use App\Models\Project\Projeto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ProjectCsvImporter
{
    private const MAX_ROWS = 500;

    private const REQUIRED_HEADERS = [
        'nome',
    ];

    private const OPTIONAL_HEADERS = [
        'descricao',
        'meta',
        'prioridade',
        'data_inicio',
        'data_previsao_fim',
        'data_conclusao',
        'matricula_gestor',
        'status',
    ];

    public function preview(UploadedFile $file, int $workspaceId): array
    {
        $parsed = $this->readCsv($file);

        if (! empty($parsed['errors'])) {
            return [
                'valid' => false,
                'total_rows' => 0,
                'valid_rows' => 0,
                'invalid_rows' => 0,
                'rows' => [],
                'errors' => $parsed['errors'],
            ];
        }

        $rows = [];
        $validRows = 0;
        $invalidRows = 0;

        foreach ($parsed['rows'] as $index => $data) {
            $line = $index + 2;
            $errors = $this->validateRow($data, $workspaceId);
            $valid = empty($errors);

            if ($valid) {
                $validRows++;
            } else {
                $invalidRows++;
            }

            $rows[] = [
                'row' => $line,
                'nome' => $data['nome'] ?: null,
                'valid' => $valid,
                'errors' => $errors,
            ];
        }

        if (count($parsed['rows']) > self::MAX_ROWS) {
            return [
                'valid' => false,
                'total_rows' => count($parsed['rows']),
                'valid_rows' => 0,
                'invalid_rows' => count($parsed['rows']),
                'rows' => [],
                'errors' => [
                    'O arquivo ultrapassa o limite de ' . self::MAX_ROWS . ' projetos.',
                ],
            ];
        }

        return [
            'valid' => $invalidRows === 0 && $validRows > 0,
            'total_rows' => count($rows),
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
            'rows' => $rows,
            'errors' => [],
        ];
    }

    public function import(
        UploadedFile $file,
        int $workspaceId,
        int $adminMatricula
    ): array {
        $parsed = $this->readCsv($file);

        if (! empty($parsed['errors'])) {
            throw new \InvalidArgumentException(
                implode(' ', $parsed['errors'])
            );
        }

        if (count($parsed['rows']) > self::MAX_ROWS) {
            throw new \InvalidArgumentException(
                'O arquivo ultrapassa o limite de ' . self::MAX_ROWS . ' projetos.'
            );
        }

        if (empty($parsed['rows'])) {
            throw new \InvalidArgumentException(
                'O arquivo não contém projetos para importar.'
            );
        }

        foreach ($parsed['rows'] as $index => $data) {
            $errors = $this->validateRow($data, $workspaceId);

            if (! empty($errors)) {
                throw new \InvalidArgumentException(
                    'A linha ' . ($index + 2) .
                    ' possui dados inválidos: ' . implode(' ', $errors)
                );
            }
        }

        return DB::transaction(function () use (
            $parsed,
            $workspaceId,
            $adminMatricula
        ) {
            $projectIds = [];

            foreach ($parsed['rows'] as $data) {
                $project = Projeto::create([
                    'nome' => trim($data['nome']),
                    'descricao' => $this->nullableValue($data['descricao'] ?? null),
                    'meta' => $this->nullableValue($data['meta'] ?? null),
                    'prioridade' => strtolower(trim($data['prioridade'] ?? 'media')),
                    'data_inicio' => $this->nullableValue($data['data_inicio'] ?? null),
                    'data_previsao_fim' => $this->nullableValue($data['data_previsao_fim'] ?? null),
                    'data_conclusao' => $this->nullableValue($data['data_conclusao'] ?? null),
                    'ativo' => $this->resolveStatus($data['status'] ?? 'ativo'),
                    'ID_matricula_admin' => $adminMatricula,
                    'workspace_id' => $workspaceId,
                    'matricula_gestor' => $this->nullableValue($data['matricula_gestor'] ?? null),
                ]);

                $this->notifyManagerAssignment($project);

                $projectIds[] = $project->getKey();
            }

            return [
                'imported_rows' => count($projectIds),
                'project_ids' => $projectIds,
                'message' => count($projectIds) . ' projeto(s) importado(s) com sucesso.',
            ];
        });
    }

    private function readCsv(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            return [
                'rows' => [],
                'errors' => ['Não foi possível ler o arquivo CSV.'],
            ];
        }

        try {
            $headers = fgetcsv($handle, 0, ';');

            if (! $headers) {
                return [
                    'rows' => [],
                    'errors' => ['O arquivo CSV está vazio ou possui cabeçalho inválido.'],
                ];
            }

            $headers = array_map(function ($header) {
                $header = trim((string) $header);
                $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);

                return strtolower($header);
            }, $headers);

            foreach (self::REQUIRED_HEADERS as $requiredHeader) {
                if (! in_array($requiredHeader, $headers, true)) {
                    return [
                        'rows' => [],
                        'errors' => [
                            "A coluna obrigatória '{$requiredHeader}' não foi encontrada.",
                        ],
                    ];
                }
            }

            $rows = [];

            while (($values = fgetcsv($handle, 0, ';')) !== false) {
                if ($values === [null] || $values === []) {
                    continue;
                }

                $hasContent = collect($values)->contains(
                    fn ($value) => trim((string) $value) !== ''
                );

                if (! $hasContent) {
                    continue;
                }

                $data = [];

                foreach ($headers as $position => $header) {
                    $value = trim((string) ($values[$position] ?? ''));
                    $data[$header] = $value === '' ? null : $value;
                }

                $rows[] = $data;
            }

            return [
                'rows' => $rows,
                'errors' => [],
            ];
        } finally {
            fclose($handle);
        }
    }

    private function validateRow(array $data, int $workspaceId): array
    {
        $errors = [];

        $validator = Validator::make(
            $data,
            [
                'nome' => ['required', 'string', 'max:200'],
                'descricao' => ['nullable', 'string', 'max:2000'],
                'meta' => ['nullable', 'string', 'max:500'],
                'prioridade' => ['nullable', 'in:alta,media,baixa'],
                'data_inicio' => ['nullable', 'date'],
                'data_previsao_fim' => ['nullable', 'date'],
                'data_conclusao' => ['nullable', 'date'],
                'matricula_gestor' => ['nullable', 'integer'],
                'status' => ['nullable', 'in:ativo,concluido,concluído'],
            ],
            [
                'nome.required' => 'O nome do projeto é obrigatório.',
                'nome.max' => 'O nome do projeto deve ter no máximo 200 caracteres.',
                'descricao.max' => 'A descrição deve ter no máximo 2000 caracteres.',
                'meta.max' => 'A meta deve ter no máximo 500 caracteres.',
                'prioridade.in' => 'A prioridade deve ser alta, media ou baixa.',
                'data_inicio.date' => 'A data de início é inválida.',
                'data_previsao_fim.date' => 'A data prevista de término é inválida.',
                'data_conclusao.date' => 'A data de conclusão é inválida.',
                'matricula_gestor.integer' => 'A matrícula do gestor deve ser numérica.',
                'status.in' => 'O status deve ser ativo ou concluido.',
            ]
        );

        if ($validator->fails()) {
            $errors = array_merge($errors, $validator->errors()->all());
        }

        $gestor = trim((string) ($data['matricula_gestor'] ?? ''));

        if ($gestor !== '' && ctype_digit($gestor)) {
            $gestorPertenceAoWorkspace = DB::table('workspace_funcionario')
                ->where('workspace_id', $workspaceId)
                ->where('matricula_funcionario', (int) $gestor)
                ->whereIn('role', ['gestor', 'admin'])
                ->exists();

            if (! $gestorPertenceAoWorkspace) {
                $errors[] = 'O gestor informado não pertence ao workspace ativo ou não possui papel de gestor/administrador.';
            }
        }

        return array_values(array_unique($errors));
    }

    private function nullableValue(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function resolveStatus(?string $status): bool
    {
        $status = strtolower(trim((string) $status));

        return ! in_array($status, ['concluido', 'concluído'], true);
    }

    private function notifyManagerAssignment(Projeto $project): void
    {
        if (! $project->matricula_gestor) {
            return;
        }

        $membership = DB::table('workspace_funcionario')
            ->where('workspace_id', $project->workspace_id)
            ->where('matricula_funcionario', $project->matricula_gestor)
            ->first();

        if (! $membership || ! in_array($membership->role, ['admin', 'gestor'], true)) {
            return;
        }

        $eventId = (string) Str::uuid();

        app(NotificationService::class)->send(
            (int) $project->workspace_id,
            (int) $project->matricula_gestor,
            'project_manager_assigned',
            'Novo projeto sob sua responsabilidade',
            "Você foi designado como gestor do projeto {$project->nome}.",
            "project:{$project->getKey()}:manager:{$eventId}",
            ['project_id' => $project->getKey()]
        );
    }
}