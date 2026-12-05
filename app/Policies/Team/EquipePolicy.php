<?php

namespace App\Policies\Team;

use App\Domain\Authorization\Concerns\ResolvesFuncionarioAccess;
use App\Domain\Authorization\Permissions;
use App\Models\Identity\Funcionario;
use App\Models\Team\Equipe;

class EquipePolicy
{
    use ResolvesFuncionarioAccess;

    public function viewAny(Funcionario $funcionario): bool
    {
        if (! ($this->isWorkspaceMember($funcionario))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TEAMS_VIEW);
    }

    public function view(Funcionario $funcionario, Equipe $equipe): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $equipe))) {
            return false;
        }

        if (! $funcionario->hasPermission(Permissions::TEAMS_VIEW)) {
            return false;
        }

        if ($this->isAdmin($funcionario)) {
            return true;
        }

        return $this->canManageTeam($funcionario, $equipe)
            || $this->isMemberOfTeam($funcionario, $equipe);
    }

    public function create(Funcionario $funcionario): bool
    {
        if (! ($this->isWorkspaceMember($funcionario))) {
            return false;
        }

        return $funcionario->hasPermission(Permissions::TEAMS_MANAGE);
    }

    public function update(Funcionario $funcionario, Equipe $equipe): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $equipe))) {
            return false;
        }

        if (! $funcionario->hasPermission(Permissions::TEAMS_MANAGE)) {
            return false;
        }

        return $this->canManageTeam($funcionario, $equipe);
    }

    private function canManageTeam(Funcionario $funcionario, Equipe $equipe): bool
    {
        if ($this->isAdmin($funcionario)) {
            return true;
        }

        if (! $this->isGestor($funcionario)) {
            return false;
        }

        $projetos = $equipe->projetos()->get();

        if ($projetos->contains(
            fn ($projeto) => ! $this->belongsToActiveWorkspace($funcionario, $projeto)
        )) {
            return false;
        }

        if ($this->managesTeam($funcionario, $equipe)) {
            return true;
        }

        if ($projetos->isEmpty()) {
            return false;
        }

        return $projetos->every(
            fn ($projeto) => $this->belongsToActiveWorkspace($funcionario, $projeto)
                && (int) $projeto->matricula_gestor === (int) $funcionario->matricula_funcionario
        );
    }

    public function delete(Funcionario $funcionario, Equipe $equipe): bool
    {
        if (! ($this->belongsToActiveWorkspace($funcionario, $equipe))) {
            return false;
        }

        return $this->isAdmin($funcionario)
            && $funcionario->hasPermission(Permissions::TEAMS_MANAGE);
    }
}
