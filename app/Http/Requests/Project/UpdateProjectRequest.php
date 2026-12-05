<?php

namespace App\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $workspaceId = app()->bound('workspace_id')
            ? app('workspace_id')
            : null;

        return [
            'nome' => ['sometimes', 'required', 'string', 'max:200'],
            'descricao' => ['nullable', 'string', 'max:2000'],
            'meta' => ['sometimes', 'nullable', 'string', 'max:500'],
            'prioridade' => ['sometimes', 'required', 'string', 'in:alta,media,baixa'],
            'data_inicio' => ['nullable', 'date'],
            'data_previsao_fim' => ['nullable', 'date'],
            'ativo' => ['nullable', 'boolean'],
            'gestores' => ['sometimes', 'nullable', 'array', 'list', 'max:1'],
            'gestores.*' => [
                'required',
                'integer',
                Rule::exists('workspace_funcionario', 'matricula_funcionario')
                    ->where(fn ($query) => $query
                        ->where('workspace_id', $workspaceId)
                        ->whereIn('role', ['gestor', 'admin'])),
            ],
        ];
    }
}
