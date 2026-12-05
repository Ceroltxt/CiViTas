<?php

namespace App\Http\Resources\Frontend;

use App\Models\Project\Projeto;
use App\Models\Team\Equipe;
use App\Support\Frontend\ProjectProgressCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin Projeto */
class ProjectProgressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->ID_projeto,
            'name' => $this->nome,
            'description' => $this->descricao,
            'meta' => $this->meta,
            'prioridade' => $this->prioridade ?? 'media',
            'ativo' => (bool) $this->ativo,
            'status' => $this->ativo ? 'ativo' : 'concluido',
            'data_inicio' => $this->data_inicio,
            'data_previsao_fim' => $this->data_previsao_fim,
            'gestor' => $this->whenLoaded('gestor', function () {
                return $this->gestor
                    ? [
                        'id' => (string) $this->gestor->matricula_funcionario,
                        'name' => trim("{$this->gestor->nome} {$this->gestor->sobrenome}"),
                    ]
                    : null;
            }),
            'progress' => ProjectProgressCalculator::forProject($this->resource),
            'color' => ProjectProgressCalculator::colorForId($this->ID_projeto),
            'teams' => $this->whenLoaded(
                'equipes',
                fn () => $this->equipes
                    ->filter(
                        fn (Equipe $equipe) => $request->user()
                            && Gate::forUser($request->user())
                                ->allows('view', $equipe)
                    )
                    ->values()
                    ->map(fn (Equipe $equipe) => new ProjectTeamResource($equipe, $this->resource)),
            ),
        ];
    }
}
