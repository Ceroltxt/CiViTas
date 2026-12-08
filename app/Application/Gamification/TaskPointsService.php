<?php

namespace App\Application\Gamification;

use App\Application\Notification\NotificationService;
use App\Models\Gamification\PontosUsuario;
use App\Models\Task\Tarefa;
use Illuminate\Support\Facades\DB;

class TaskPointsService
{
    /**
     * Registra a pontuação da conclusão para todos os colaboradores.
     * Deve ser chamado quando o gestor aprovar a tarefa.
     */
    public function awardForCompletion(Tarefa $task): void
    {
        if (
            $task->pessoal ||
            ! $task->data_conclusao ||
            $task->foi_reaberta
        ) {
            return;
        }
        $task->loadMissing('colaboradores');

        $prazo = $task->data_prazo?->toDateString();
        $conclusao = $task->data_conclusao->toDateString();

        $pontos = match (true) {
            $prazo === null => 0,
            $conclusao < $prazo => 2,
            $conclusao === $prazo => 1,
            default => 0,
        };

        foreach ($task->colaboradores as $colaborador) {
            $chave = "conclusao:{$task->ID_tarefa}:{$colaborador->matricula_funcionario}";

            DB::transaction(function () use (
                $colaborador,
                $task,
                $pontos,
                $chave
            ): void {
                $registro = PontosUsuario::query()->firstOrCreate(
                    ['chave_idempotencia' => $chave],
                    [
                        'pontos' => $pontos,
                        'acao' => 'Conclusão de tarefa',
                        'data' => now(),
                        'matricula_funcionario' => $colaborador->matricula_funcionario,
                        'ID_tarefa' => $task->ID_tarefa,
                        'workspace_id' => $task->workspace_id,
                    ]
                );

                if ($registro->wasRecentlyCreated && $pontos !== 0) {
                    $colaborador->newQuery()
                        ->where(
                            'matricula_funcionario',
                            $colaborador->matricula_funcionario
                        )
                        ->increment('pontos_totais', $pontos);

                    $this->notifyPoints(
                        $task,
                        $registro,
                        $chave,
                    );
                }
            });
        }
    }

    /**
     * Aplica -2 pontos por reabertura válida a cada colaborador.
     * Cada número de reabertura representa um evento independente.
     */
    public function penalizeReopening(
        Tarefa $task,
        int $numeroReabertura
    ): void {
        if (
            $task->pessoal ||
            ! $task->foi_reaberta ||
            $numeroReabertura < 1
        ) {
            return;
        }

        DB::transaction(function () use (
            $task,
            $numeroReabertura
        ): void {
            $tarefaAtualizada = Tarefa::query()
                ->where('ID_tarefa', $task->ID_tarefa)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $tarefaAtualizada->pessoal ||
                ! $tarefaAtualizada->foi_reaberta ||
                (int) $tarefaAtualizada->quantidade_reaberturas
                    < $numeroReabertura
            ) {
                return;
            }

            $tarefaAtualizada->load('colaboradores');

            foreach ($tarefaAtualizada->colaboradores as $colaborador) {
                $chave = sprintf(
                    'reabertura:%s:%s:%s',
                    $tarefaAtualizada->ID_tarefa,
                    $numeroReabertura,
                    $colaborador->matricula_funcionario
                );

                $registro = PontosUsuario::query()->firstOrCreate(
                    ['chave_idempotencia' => $chave],
                    [
                        'pontos' => -2,
                        'acao' => 'Penalidade por reabertura de tarefa',
                        'data' => now(),
                        'matricula_funcionario' => $colaborador->matricula_funcionario,
                        'ID_tarefa' => $tarefaAtualizada->ID_tarefa,
                        'workspace_id' => $tarefaAtualizada->workspace_id,
                    ]
                );

                if ($registro->wasRecentlyCreated) {
                    $colaborador->newQuery()
                        ->where(
                            'matricula_funcionario',
                            $colaborador->matricula_funcionario
                        )
                        ->decrement('pontos_totais', 2);

                    $this->notifyPoints(
                        $tarefaAtualizada,
                        $registro,
                        $chave,
                    );
                }
            }

            $tarefaAtualizada->penalidade_reabertura_aplicada = true;
            $tarefaAtualizada->save();
        });
    }

    private function notifyPoints(
        Tarefa $task,
        PontosUsuario $registro,
        string $eventKey,
    ): void {
        $points = (int) $registro->pontos;

        if ($points === 0 || $task->pessoal) {
            return;
        }

        if ($points > 0) {
            $unit = $points === 1 ? 'ponto' : 'pontos';

            $title = "Você ganhou {$points} {$unit}!";

            $reason = $points === 2
                ? 'antes do prazo'
                : 'no prazo';

            $description = "A tarefa {$task->nome} foi concluída {$reason}.";

            $type = 'points_earned';
        } else {
            $amount = abs($points);

            $title = 'Pontuação descontada';

            $description = "Foram descontados {$amount} pontos devido à reabertura da tarefa {$task->nome}.";

            $type = 'points_deducted';
        }

        app(NotificationService::class)->send(
            (int) $registro->workspace_id,
            (int) $registro->matricula_funcionario,
            $type,
            $title,
            $description,
            "points:{$eventKey}",
            [
                'task_id' => $task->getKey(),
                'points' => $points,
            ],
        );
    }
}
