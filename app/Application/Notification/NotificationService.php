<?php

namespace App\Application\Notification;

use App\Models\Identity\Funcionario;
use App\Models\Notification\Notificacao;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class NotificationService
{
    public function send(
        int $workspaceId,
        int $recipientId,
        string $type,
        string $title,
        string $description,
        string $eventKey,
        array $data = [],
    ): ?Notificacao {
        return DB::transaction(function () use (
            $workspaceId,
            $recipientId,
            $type,
            $title,
            $description,
            $eventKey,
            $data,
        ) {
            $membership = DB::table('workspace_funcionario')
                ->where('workspace_id', $workspaceId)
                ->where('matricula_funcionario', $recipientId)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                return null;
            }

            $identity = [
                'workspace_id' => $workspaceId,
                'matricula_funcionario' => $recipientId,
                'event_key' => $eventKey,
            ];

            return Notificacao::query()->firstOrCreate(
                $identity,
                [
                    'tipo' => $type,
                    'titulo' => $title,
                    'descricao' => $description,
                    'dados' => $data,
                ]
            );
        });
    }

    public function sendToMany(
        int $workspaceId,
        iterable $recipientIds,
        string $type,
        string $title,
        string $description,
        string $eventKey,
        array $data = [],
    ): void {
        $recipients = collect($recipientIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->sort()
            ->values();

        foreach ($recipients as $recipientId) {
            $this->send(
                $workspaceId,
                $recipientId,
                $type,
                $title,
                $description,
                $eventKey,
                $data,
            );
        }
    }

    private function recipientQuery(
        Funcionario $funcionario,
        int $workspaceId,
    ): Builder {
        return Notificacao::query()
            ->where('workspace_id', $workspaceId)
            ->where('matricula_funcionario', $funcionario->getKey())
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('workspace_funcionario')
                    ->whereColumn(
                        'workspace_funcionario.workspace_id',
                        'notificacoes.workspace_id'
                    )
                    ->whereColumn(
                        'workspace_funcionario.matricula_funcionario',
                        'notificacoes.matricula_funcionario'
                    );
            });
    }

    public function paginate(
        Funcionario $funcionario,
        int $workspaceId,
        int $perPage = 20,
    ): LengthAwarePaginator {
        return $this->recipientQuery($funcionario, $workspaceId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    public function unreadCount(
        Funcionario $funcionario,
        int $workspaceId,
    ): int {
        return $this->recipientQuery($funcionario, $workspaceId)
            ->whereNull('read_at')
            ->count();
    }

    public function markAsRead(
        Funcionario $funcionario,
        int $workspaceId,
        int $notificationId,
    ): Notificacao {
        return DB::transaction(function () use (
            $funcionario,
            $workspaceId,
            $notificationId,
        ) {
            $notification = $this->recipientQuery(
                $funcionario,
                $workspaceId,
            )
                ->lockForUpdate()
                ->findOrFail($notificationId);

            if ($notification->read_at === null) {
                $notification->update([
                    'read_at' => now(),
                ]);
            }

            return $notification;
        });
    }

    public function markAllAsRead(
        Funcionario $funcionario,
        int $workspaceId,
    ): int {
        return $this->recipientQuery($funcionario, $workspaceId)
            ->whereNull('read_at')
            ->update([
                'read_at' => now(),
            ]);
    }
}
