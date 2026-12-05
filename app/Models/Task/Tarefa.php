<?php

namespace App\Models\Task;

use App\Models\Gamification\PontosUsuario;
use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Team\Equipe;
use App\Models\Workspace\Workspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'workspace_id',
    'nome',
    'descricao',
    'pontos_base',
    'prioridade',
    'data_inicio',
    'data_prazo',
    'data_conclusao',
    'pessoal',
    'tipo',
    'complexidade',
    'categoria',
    'programa',
    'matricula_gestor',
    'ID_projeto',
    'ID_equipe',
    'ID_status_tarefa',
    'data_fechamento_automatico',
    'foi_reaberta',
    'penalidade_reabertura_aplicada',
    'quantidade_reaberturas',
])]
class Tarefa extends Model
{
    protected $table = 'tarefa';

    protected $primaryKey = 'ID_tarefa';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'workspace_id' => 'integer',
            'pontos_base' => 'integer',
            'data_inicio' => 'date',
            'data_prazo' => 'date',
            'data_conclusao' => 'date',
            'pessoal' => 'boolean',
            'data_fechamento_automatico' => 'datetime',
            'foi_reaberta' => 'boolean',
            'penalidade_reabertura_aplicada' => 'boolean',
            'quantidade_reaberturas' => 'integer',
        ];
    }

    public function gestor(): BelongsTo
    {
        return $this->belongsTo(Funcionario::class, 'matricula_gestor', 'matricula_funcionario');
    }

    public function projeto(): BelongsTo
    {
        return $this->belongsTo(Projeto::class, 'ID_projeto', 'ID_projeto');
    }

    public function equipe(): BelongsTo
    {
        return $this->belongsTo(Equipe::class, 'ID_equipe', 'ID_equipe');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(StatusTarefa::class, 'ID_status_tarefa', 'ID_status_tarefa');
    }

    public function colaboradores(): BelongsToMany
    {
        return $this->belongsToMany(
            Funcionario::class,
            'tarefa_funcionario',
            'ID_tarefa',
            'matricula_colaborador',
        )->withTimestamps();
    }

    public function subtarefas(): HasMany
    {
        return $this->hasMany(Subtarefa::class, 'ID_tarefa', 'ID_tarefa');
    }

    public function historico(): HasMany
    {
        return $this->hasMany(HistoricoTarefa::class, 'ID_tarefa', 'ID_tarefa')
            ->orderByDesc('created_at')
            ->orderByDesc('ID_historico');
    }

    public function anexos(): HasMany
    {
        return $this->hasMany(Anexo::class, 'ID_tarefa', 'ID_tarefa');
    }

    public function pontos(): HasMany
    {
        return $this->hasMany(PontosUsuario::class, 'ID_tarefa', 'ID_tarefa');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'workspace_id');
    }
}
