<?php

namespace App\Support\Frontend;

use App\Models\Identity\Funcionario;
use App\Models\Task\Tarefa;
use Illuminate\Database\Eloquent\Builder;

class TaskQueryBuilder
{
    /**
     * @return Builder<Tarefa>
     */
    public static function forFuncionario(Funcionario $funcionario): Builder
    {
        $matricula = $funcionario->matricula_funcionario;
        $workspaceId = app()->bound('workspace_id')
            ? app('workspace_id')
            : null;

        $role = $funcionario->workspaceRole();

        $query = Tarefa::query();

        if (! $workspaceId || $role === null) {
            return $query->whereRaw('1 = 0');
        }

        $query->with([
            'status',
            'projeto.tarefas.status',
            'equipe',
            'colaboradores.cargo',
            'subtarefas.colaborador',
            'historico.funcionario',
        ]);

        $query->where('tarefa.workspace_id', $workspaceId);

        // Tarefas pessoais são exclusivas do criador.
        $query->where(function (Builder $q) use ($matricula) {
            $q->where('pessoal', false)
                ->orWhere(function (Builder $personal) use ($matricula) {
                    $personal->where('pessoal', true)
                        ->where('matricula_gestor', $matricula);
                });
        });

        if ($role->value === 'admin') {
            return $query;
        }

        $query->where(function (Builder $q) use ($matricula, $workspaceId) {
            $q->where('matricula_gestor', $matricula)
                ->orWhereHas(
                    'colaboradores',
                    fn (Builder $sq) => $sq->where(
                        'funcionario.matricula_funcionario',
                        $matricula
                    )
                )
                ->orWhereHas(
                    'projeto',
                    function (Builder $project) use ($matricula, $workspaceId) {
                        $project->where('workspace_id', $workspaceId)
                            ->where(function (Builder $scope) use ($matricula, $workspaceId) {
                                $scope->where('ID_matricula_admin', $matricula)
                                    ->orWhere('matricula_gestor', $matricula)
                                    ->orWhereHas(
                                        'equipes',
                                        function (Builder $team) use ($matricula, $workspaceId) {
                                            $team->where('equipe.workspace_id', $workspaceId)
                                                ->whereHas(
                                                    'membros',
                                                    fn (Builder $member) => $member->where(
                                                        'funcionario.matricula_funcionario',
                                                        $matricula
                                                    )
                                                );
                                        }
                                    );
                            });
                    }
                )
                ->orWhereHas(
                    'equipe',
                    function (Builder $team) use ($matricula, $workspaceId) {
                        $team->where('workspace_id', $workspaceId)
                            ->where(function (Builder $scope) use ($matricula) {
                                $scope->where('matricula_gestor', $matricula)
                                    ->orWhereHas(
                                        'membros',
                                        fn (Builder $member) => $member->where(
                                            'funcionario.matricula_funcionario',
                                            $matricula
                                        )
                                    );
                            });
                    }
                );
        });

        return $query;
    }
}
