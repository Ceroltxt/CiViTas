<?php

namespace App\Http\Resources\Frontend;

use App\Models\Task\HistoricoTarefa;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin HistoricoTarefa */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $task = $this->tarefa;
        $manager = $task?->gestor;

        return [
            'id' => (string) $this->ID_historico,
            'date' => $this->created_at?->format('d/m/Y H:i:s') ?? '',
            'user' => $this->funcionario
                ? trim(
                    $this->funcionario->nome.' '.
                    $this->funcionario->sobrenome,
                )
                : 'Sistema',
            'action' => $this->acao,
            'details' => $this->detalhes ?? '',

            'task_id' => $task
                ? (string) $task->ID_tarefa
                : null,
            'task' => $task?->nome ?? '',

            'project_id' => $task?->ID_projeto !== null
                ? (string) $task->ID_projeto
                : null,
            'project' => $task?->projeto?->nome ?? '',

            'team_id' => $task?->ID_equipe !== null
                ? (string) $task->ID_equipe
                : null,
            'team' => $task?->equipe?->nome ?? '',

            'manager_id' => $manager?->matricula_funcionario !== null
                ? (string) $manager->matricula_funcionario
                : null,
            'manager' => $manager
                ? trim($manager->nome.' '.$manager->sobrenome)
                : '',

            'status' => $task?->status?->nome_status ?? '',
        ];
    }
}
