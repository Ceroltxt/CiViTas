<?php

namespace App\Http\Resources\Identity;

use App\Models\Gamification\PontosUsuario;
use App\Models\Identity\Funcionario;
use App\Services\Identity\ProfileAvatarService;
use App\Support\Frontend\AppRoleResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Funcionario
 */
class FuncionarioResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pontos = 0;

        if (app()->bound('workspace_id') && $this->resource->workspaceRole() !== null) {
            $pontos = (int) PontosUsuario::query()
                ->where('workspace_id', app('workspace_id'))
                ->where('matricula_funcionario', $this->matricula_funcionario)
                ->sum('pontos');
        }

        return [
            'matricula' => $this->matricula_funcionario,
            'nome' => $this->nome,
            'sobrenome' => $this->sobrenome,
            'email' => $this->email,
            'avatar' => app(ProfileAvatarService::class)->get((int) $this->matricula_funcionario),
            'email_verified' => $this->hasVerifiedEmail(),
            'cpf' => $this->CPF,
            'pontos_totais' => $pontos,
            'app_role' => AppRoleResolver::appRoleKey($this->resource),
            'role_label' => AppRoleResolver::resolveFromFuncionario($this->resource),
            'departamento' => $this->whenLoaded('departamento', fn () => [
                'id' => $this->departamento?->ID_departamento,
                'nome' => $this->departamento?->nome_departamento,
            ]),
            'cargo' => $this->whenLoaded('cargo', fn () => [
                'id' => $this->cargo?->ID_cargo,
                'nome' => $this->cargo?->nome_cargo,
            ]),
        ];
    }
}
