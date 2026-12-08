<?php

namespace App\Application\Notification;

use App\Models\Identity\Funcionario;
use App\Models\Task\Tarefa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class TaskNotificationService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function statusChanged(
        Tarefa $task,
        ?string $previousStatus,
        string $currentStatus,
    ): void {
        if ($task->pessoal || $previousStatus === $currentStatus) {
            return;
        }

        if ($currentStatus === 'em-revisao') {
            $this->notifyStatusEvent(
                $task,
                $this->reviewRecipients($task),
                'task_review_requested',
                'Tarefa aguardando revisão',
                "A tarefa {$task->nome} foi enviada para revisão.",
            );

            return;
        }

        if ($currentStatus === 'concluido') {
            $this->notifyStatusEvent(
                $task,
                $this->assigneeIds($task),
                'task_approved',
                'Tarefa aprovada',
                "A tarefa {$task->nome} foi aprovada.",
            );

            return;
        }

        if (
            $previousStatus === 'fechada'
            && in_array($currentStatus, ['a-fazer', 'em-andamento'], true)
        ) {
            $this->notifyStatusEvent(
                $task,
                $this->assigneeIds($task),
                'task_reopened',
                'Tarefa reaberta',
                "A tarefa {$task->nome} foi reaberta e precisa de sua atenção.",
            );
        }
    }

    private function assigneeIds(Tarefa $task): array
    {
        return $task->colaboradores()
            ->pluck('funcionario.matricula_funcionario')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function reviewRecipients(Tarefa $task): array
    {
        $workspaceId = (int) $task->workspace_id;

        $projectManager = $task->projeto()
            ->where('workspace_id', $workspaceId)
            ->value('matricula_gestor');

        $teamManager = $task->equipe()
            ->where('workspace_id', $workspaceId)
            ->value('matricula_gestor');

        $candidates = array_unique(array_filter([
            $projectManager,
            $teamManager,
            $task->matricula_gestor,
        ]));

        foreach ($candidates as $candidate) {
            $eligible = DB::table('workspace_funcionario')
                ->where('workspace_id', $workspaceId)
                ->where('matricula_funcionario', $candidate)
                ->whereIn('role', ['admin', 'gestor'])
                ->exists();

            if (! $eligible) {
                continue;
            }

            $recipient = Funcionario::query()->find($candidate);

            if (
                $recipient
                && Gate::forUser($recipient)->allows('view', $task)
                && Gate::forUser($recipient)->allows('updateStatus', $task)
            ) {
                return [(int) $candidate];
            }
        }

        return DB::table('workspace_funcionario')
            ->where('workspace_id', $workspaceId)
            ->where('role', 'admin')
            ->pluck('matricula_funcionario')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function notifyStatusEvent(
        Tarefa $task,
        array $recipientIds,
        string $type,
        string $title,
        string $description,
    ): void {
        if ($recipientIds === []) {
            return;
        }

        $eventId = (string) Str::uuid();

        $this->notifications->sendToMany(
            (int) $task->workspace_id,
            $recipientIds,
            $type,
            $title,
            $description,
            "task:{$task->getKey()}:{$type}:{$eventId}",
            [
                'task_id' => $task->getKey(),
            ],
        );
    }

    public function assigned(
        Tarefa $task,
        array $recipientIds,
    ): void {
        if ($recipientIds === [] || $task->pessoal) {
            return;
        }

        $eventId = (string) Str::uuid();

        $this->notifications->sendToMany(
            (int) $task->workspace_id,
            $recipientIds,
            'task_assigned',
            'Nova tarefa atribuída',
            "Você recebeu a tarefa {$task->nome}.",
            "task:{$task->getKey()}:assigned:{$eventId}",
            [
                'task_id' => $task->getKey(),
            ],
        );
    }
}
