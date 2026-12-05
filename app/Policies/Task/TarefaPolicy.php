<?php

namespace App\Policies\Task;

use App\Domain\Authorization\Concerns\ResolvesFuncionarioAccess;
use App\Domain\Authorization\Permissions;
use App\Models\Identity\Funcionario;
use App\Models\Task\Tarefa;

class TarefaPolicy
{
    use ResolvesFuncionarioAccess;

    public function viewAny(Funcionario $funcionario): bool
    {
        if (! ($this->isWorkspaceMember($funcionario))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_VIEW);
    }

    public function view(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_VIEW)
            && $this->canViewTaskInScope($funcionario, $tarefa);
    }

    public function create(Funcionario $funcionario): bool
    {
        if (! ($this->isWorkspaceMember($funcionario))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_CREATE);
    }

    /**
     * Criação de tarefa pessoal (colaborador).
     */
    public function createPersonal(Funcionario $funcionario): bool
    {
        if (! ($this->isWorkspaceMember($funcionario))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_CREATE_PERSONAL);
    }

    public function update(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_UPDATE)
            && $this->canEditOrDeleteTask($funcionario, $tarefa);
    }

    public function updateStatus(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_UPDATE)
            && $this->canMutateTaskInScope($funcionario, $tarefa);
    }

    public function moveOnProjectBoard(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! $this->belongsToActiveWorkspace($funcionario, $tarefa)
            || $tarefa->pessoal
            || ! $funcionario->hasPermission(Permissions::TASKS_UPDATE)) {
            return false;
        }

        $tarefa->loadMissing('projeto');

        $projeto = $tarefa->projeto;

        if (! $projeto || ! $this->belongsToActiveWorkspace($funcionario, $projeto)) {
            return false;
        }

        return $this->isAdmin($funcionario)
            || ($this->isGestor($funcionario)
                && (int) $projeto->matricula_gestor === (int) $funcionario->matricula_funcionario);
    }

    public function delete(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_DELETE)
            && $this->canEditOrDeleteTask($funcionario, $tarefa);
    }

    /**
     * Atribuir tarefa a outros colaboradores — gestor/admin apenas.
     */
    public function assign(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        if ($tarefa->pessoal || ! $funcionario->hasPermission(Permissions::TASKS_ASSIGN)) {
            return false;
        }

        if ($this->isAdmin($funcionario)) {
            return true;
        }

        if ($this->isGestor($funcionario)) {
            $tarefa->loadMissing(['projeto', 'equipe']);

            return $this->managesProject($funcionario, $tarefa->projeto)
                || $this->managesTeam($funcionario, $tarefa->equipe)
                || $this->isTaskGestor($funcionario, $tarefa);
        }

        return false;
    }

    public function attach(Funcionario $funcionario, Tarefa $tarefa): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $tarefa))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TASKS_ATTACH)
            && $this->canMutateTaskInScope($funcionario, $tarefa);
    }
}
