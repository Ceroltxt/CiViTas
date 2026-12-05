<?php

namespace App\Models\Identity;

use App\Domain\Authorization\AppProfile;
use App\Domain\Authorization\Permissions;
use App\Models\Authorization\Permissao;
use App\Models\Authorization\PermissaoCargo;
use App\Models\Gamification\PontosUsuario;
use App\Models\Organization\Cargo;
use App\Models\Organization\Departamento;
use App\Models\Project\Projeto;
use App\Models\Task\Subtarefa;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'nome',
    'sobrenome',
    'data_nascimento',
    'email',
    'CPF',
    'pontos_totais',
    'senha',
    'ID_departamento',
    'ID_cargo',
])]
#[Hidden(['senha'])]
class Funcionario extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, Notifiable;

    protected $table = 'funcionario';

    protected $primaryKey = 'matricula_funcionario';

    public function getRouteKeyName(): string
    {
        return 'matricula_funcionario';
    }

    public function getAuthPasswordName(): string
    {
        return 'senha';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data_nascimento' => 'date',
            'email_verified_at' => 'datetime',
            'pontos_totais' => 'integer',
            'senha' => 'hashed',
        ];
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class, 'ID_departamento', 'ID_departamento');
    }

    public function cargo(): BelongsTo
    {
        return $this->belongsTo(Cargo::class, 'ID_cargo', 'ID_cargo');
    }

    public function permissoesCargo(): BelongsToMany
    {
        return $this->belongsToMany(
            PermissaoCargo::class,
            'permissao_cargo_funcionario',
            'matricula_funcionario',
            'ID_CP',
        )->withTimestamps();
    }

    public function equipes(): BelongsToMany
    {
        return $this->belongsToMany(
            Equipe::class,
            'equipe_funcionario',
            'matricula_funcionario',
            'ID_equipe',
        )->withTimestamps();
    }

    public function projetosAdministrados(): HasMany
    {
        return $this->hasMany(Projeto::class, 'ID_matricula_admin', 'matricula_funcionario');
    }

    public function tarefasGerenciadas(): HasMany
    {
        return $this->hasMany(Tarefa::class, 'matricula_gestor', 'matricula_funcionario');
    }

    public function tarefasAtribuidas(): BelongsToMany
    {
        return $this->belongsToMany(
            Tarefa::class,
            'tarefa_funcionario',
            'matricula_colaborador',
            'ID_tarefa',
        )->withTimestamps();
    }

    public function subtarefas(): HasMany
    {
        return $this->hasMany(Subtarefa::class, 'matricula_colaborador', 'matricula_funcionario');
    }

    public function pontos(): HasMany
    {
        return $this->hasMany(PontosUsuario::class, 'matricula_funcionario', 'matricula_funcionario');
    }

    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(
            Workspace::class,
            'workspace_funcionario',
            'matricula_funcionario',
            'workspace_id'
        )->withPivot('role')->withTimestamps();
    }

    public function profile(): AppProfile
    {
        $this->loadMissing('cargo');

        return AppProfile::fromCargoName($this->cargo?->nome_cargo);
    }

    public function workspaceRole(): ?AppProfile
    {
        if (! app()->bound('workspace_id')) {
            return null;
        }

        $role = DB::table('workspace_funcionario')
            ->where('workspace_id', app('workspace_id'))
            ->where('matricula_funcionario', $this->getKey())
            ->value('role');

        return $role === null ? null : AppProfile::tryFrom((string) $role);
    }

    public function workspaceProfile(): AppProfile
    {
        if (app()->bound('workspace_id')) {
            return $this->workspaceRole() ?? AppProfile::Colaborador;
        }

        return $this->profile();
    }

    /**
     * Verifica se o funcionário possui determinada permissão
     * conforme o papel do workspace ativo ou, fora dele, seu cargo.
     */
    public function hasPermission(string $slug): bool
    {
        return $this->permissionSlugs()->contains($slug);
    }

    /**
     * @return SupportCollection<int, string>
     */
    public function permissionSlugs(): SupportCollection
    {
        if (app()->bound('workspace_id')) {
            $role = $this->workspaceRole();

            return collect($role ? Permissions::forWorkspaceRole($role->value) : []);
        }

        $this->loadMissing('cargo.permissoes');

        if ($this->cargo === null) {
            return collect();
        }

        /** @var Collection<int, Permissao> $permissoes */
        $permissoes = $this->cargo->permissoes()
            ->wherePivot(
                'ativo',
                DB::connection()->getDriverName() === 'pgsql'
                    ? DB::raw('true')
                    : true
            )
            ->get();

        return $permissoes->pluck('nome_permissao');
    }
}
