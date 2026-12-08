<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        [$icon, $iconColor] = match ($this->tipo) {
            'workspace_invite_accepted',
            'workspace_invite_declined',
            'team_member_added' => [
                'i-heroicons-user-plus',
                'text-violet-600 bg-violet-100 dark:text-violet-200 dark:bg-violet-950',
            ],

            'project_manager_assigned' => [
                'i-heroicons-folder',
                'text-blue-600 bg-blue-100 dark:text-blue-200 dark:bg-blue-950',
            ],

            'task_review_requested' => [
                'i-heroicons-eye',
                'text-indigo-600 bg-indigo-100 dark:text-indigo-200 dark:bg-indigo-950',
            ],

            'task_approved' => [
                'i-heroicons-check-circle',
                'text-green-600 bg-green-100 dark:text-green-200 dark:bg-green-950',
            ],

            'task_reopened',
            'task_overdue',
            'points_deducted' => [
                'i-heroicons-exclamation-triangle',
                'text-rose-600 bg-rose-100 dark:text-rose-200 dark:bg-rose-950',
            ],

            'task_deadline_soon' => [
                'i-heroicons-clock',
                'text-amber-600 bg-amber-100 dark:text-amber-200 dark:bg-amber-950',
            ],

            'points_earned' => [
                'i-heroicons-trophy',
                'text-green-600 bg-green-100 dark:text-green-200 dark:bg-green-950',
            ],

            default => [
                'i-heroicons-clipboard-document',
                'text-pink-600 bg-pink-100 dark:text-pink-200 dark:bg-pink-950',
            ],
        };

        return [
            'id' => (string) $this->id,
            'type' => $this->tipo,
            'icon' => $icon,
            'iconColor' => $iconColor,
            'title' => $this->titulo,
            'description' => $this->descricao,
            'time' => $this->created_at?->locale('pt_BR')->diffForHumans() ?? '',
            'unread' => $this->read_at === null,
            'readAt' => $this->read_at?->toISOString(),
            'createdAt' => $this->created_at?->toISOString(),
        ];
    }
}
