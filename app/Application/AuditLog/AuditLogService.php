<?php

namespace App\Application\AuditLog;

use App\Models\Identity\Funcionario;
use App\Models\Task\HistoricoTarefa;
use App\Models\Task\Tarefa;
use App\Support\Frontend\TaskQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AuditLogService
{
    /**
     * Retorna somente as tarefas que o funcionário pode visualizar,
     * aplicando os filtros informados.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Tarefa>
     */
    private function filteredTasks(
        Funcionario $funcionario,
        array $filters = [],
    ): Builder {
        $query = TaskQueryBuilder::forFuncionario($funcionario);

        if (! empty($filters['project_id'])) {
            $query->where('ID_projeto', $filters['project_id']);
        }

        if (! empty($filters['team_id'])) {
            $query->where('ID_equipe', $filters['team_id']);
        }

        if (! empty($filters['manager_id'])) {
            $query->where('matricula_gestor', $filters['manager_id']);
        }

        if (! empty($filters['task_id'])) {
            $query->where('ID_tarefa', $filters['task_id']);
        }

        return $query;
    }

    /**
     * Consulta os registros de auditoria respeitando o escopo de tarefas.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<HistoricoTarefa>
     */
    public function historyQuery(
        Funcionario $funcionario,
        array $filters = [],
    ): Builder {
        $taskQuery = $this->filteredTasks($funcionario, $filters)
            ->select('ID_tarefa');

        $query = HistoricoTarefa::query()
            ->with([
                'funcionario',
                'tarefa.projeto',
                'tarefa.equipe',
                'tarefa.gestor',
                'tarefa.status',
            ])
            ->whereIn('ID_tarefa', $taskQuery);

        if (! empty($filters['start_date'])) {
            $query->whereDate(
                'created_at',
                '>=',
                $filters['start_date'],
            );
        }

        if (! empty($filters['end_date'])) {
            $query->whereDate(
                'created_at',
                '<=',
                $filters['end_date'],
            );
        }

        return $query;
    }

    /**
     * Lista os registros de auditoria.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, HistoricoTarefa>
     */
    public function logs(
        Funcionario $funcionario,
        array $filters = [],
        int $limit = 100,
    ): Collection {
        return $this->historyQuery($funcionario, $filters)
            ->latest()
            ->limit(max(1, min($limit, 100)))
            ->get();
    }

    /**
     * Monta as opções dos filtros usando somente tarefas acessíveis.
     *
     * @return array{
     *     projects: Collection<int, array{id: string, name: string}>,
     *     teams: Collection<int, array{id: string, name: string}>,
     *     managers: Collection<int, array{id: string, name: string}>,
     *     tasks: Collection<int, array{id: string, name: string}>
     * }
     */
    public function filterOptions(Funcionario $funcionario): array
    {
        $tasks = $this->filteredTasks($funcionario)
            ->with([
                'projeto',
                'equipe',
                'gestor',
            ])
            ->get();

        $projects = $tasks
            ->filter(fn (Tarefa $task) => $task->projeto !== null)
            ->map(fn (Tarefa $task) => [
                'id' => (string) $task->projeto->ID_projeto,
                'name' => $task->projeto->nome,
            ])
            ->unique('id')
            ->sortBy('name')
            ->values();

        $teams = $tasks
            ->filter(fn (Tarefa $task) => $task->equipe !== null)
            ->map(fn (Tarefa $task) => [
                'id' => (string) $task->equipe->ID_equipe,
                'name' => $task->equipe->nome,
            ])
            ->unique('id')
            ->sortBy('name')
            ->values();

        $managers = $tasks
            ->filter(fn (Tarefa $task) => $task->gestor !== null)
            ->map(fn (Tarefa $task) => [
                'id' => (string) $task->gestor->matricula_funcionario,
                'name' => trim(
                    $task->gestor->nome.' '.$task->gestor->sobrenome,
                ),
            ])
            ->unique('id')
            ->sortBy('name')
            ->values();

        $taskOptions = $tasks
            ->map(fn (Tarefa $task) => [
                'id' => (string) $task->ID_tarefa,
                'name' => $task->nome,
            ])
            ->unique('id')
            ->sortBy('name')
            ->values();

        return [
            'projects' => $projects,
            'teams' => $teams,
            'managers' => $managers,
            'tasks' => $taskOptions,
        ];
    }
}
