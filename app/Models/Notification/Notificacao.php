<?php

namespace App\Models\Notification;

use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notificacao extends Model
{
    protected $table = 'notificacoes';

    protected $fillable = [
        'workspace_id',
        'matricula_funcionario',
        'tipo',
        'titulo',
        'descricao',
        'dados',
        'event_key',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'workspace_id' => 'integer',
            'matricula_funcionario' => 'integer',
            'dados' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function destinatario(): BelongsTo
    {
        return $this->belongsTo(
            Funcionario::class,
            'matricula_funcionario',
            'matricula_funcionario'
        );
    }
}
