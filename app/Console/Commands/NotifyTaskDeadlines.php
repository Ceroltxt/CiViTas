<?php

namespace App\Console\Commands;

use App\Application\Notification\TaskDeadlineNotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tasks:notify-deadlines')]
#[Description('Verifica tarefas com prazos próximos ou vencidos.')]
class NotifyTaskDeadlines extends Command
{
    public function handle(
        TaskDeadlineNotificationService $service,
    ): int {
        $processed = $service->process();

        $this->info(
            "Tarefas elegíveis verificadas: {$processed}"
        );

        return self::SUCCESS;
    }
}
