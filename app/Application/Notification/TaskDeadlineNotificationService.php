<?php

namespace App\Application\Notification;

use App\Models\Task\Tarefa;
use Illuminate\Support\Facades\DB;

class TaskDeadlineNotificationService
{
    private const EXCLUDED_STATUSES = [
        'concluido',
        'fechada',
        'cancelado',
    ];

    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function process(): int
    {
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        $processed = 0;

        Tarefa::query()
            ->whereNotNull('data_prazo')
            ->whereDate('data_prazo', '<=', $tomorrow)
            ->whereNull('data_conclusao')
            ->whereDoesntHave('status', function ($query): void {
                $query->whereIn(
                    'nome_status',
                    self::EXCLUDED_STATUSES,
                );
            })
            ->select('ID_tarefa')
            ->chunkById(
                100,
                function ($tasks) use (
                    $today,
                    $tomorrow,
                    &$processed,
                ): void {
                    foreach ($tasks as $candidate) {
                        $eligible = DB::transaction(function () use (
                            $candidate,
                            $today,
                            $tomorrow,
                        ): bool {
                            $task = Tarefa::query()
                                ->lockForUpdate()
                                ->find($candidate->getKey());

                            if (! $task) {
                                return false;
                            }

                            return $this->processTask(
                                $task,
                                $today,
                                $tomorrow,
                            );
                        });

                        if ($eligible) {
                            $processed++;
                        }
                    }
                },
                'ID_tarefa',
            );

        return $processed;
    }

    private function processTask(
        Tarefa $task,
        string $today,
        string $tomorrow,
    ): bool {
        if (
            ! $task->data_prazo
            || $task->data_conclusao !== null
            || in_array(
                $task->status?->nome_status,
                self::EXCLUDED_STATUSES,
                true,
            )
        ) {
            return false;
        }

        $deadline = $task->data_prazo->toDateString();

        if ($deadline > $tomorrow) {
            return false;
        }

        $recipientIds = $task->colaboradores()
            ->pluck('funcionario.matricula_funcionario')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($recipientIds === []) {
            return false;
        }

        $formattedDeadline = $task->data_prazo->format('d/m/Y');

        if ($deadline < $today) {
            $type = 'task_overdue';
            $title = 'Prazo vencido';
            $description = "O prazo da tarefa {$task->nome} terminou em {$formattedDeadline} e ela ainda não foi concluída.";
        } else {
            $type = 'task_deadline_soon';
            $title = 'Prazo próximo';
            $description = "A tarefa {$task->nome} tem prazo até {$formattedDeadline}. Confira seu andamento.";
        }

        $this->notifications->sendToMany(
            (int) $task->workspace_id,
            $recipientIds,
            $type,
            $title,
            $description,
            "task:{$task->getKey()}:{$type}:{$deadline}",
            [
                'task_id' => $task->getKey(),
                'deadline' => $deadline,
            ],
        );

        return true;
    }
}
