<?php

namespace App\Http\Requests\Team;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTeamRequest extends FormRequest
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
        return [
            'nome' => ['required', 'string', 'max:200'],
            'matricula_gestor' => ['required', 'integer', Rule::exists('workspace_funcionario', 'matricula_funcionario')->where('workspace_id', app('workspace_id'))],
            'ID_projeto' => ['nullable', 'integer', Rule::exists('projeto', 'ID_projeto')->where('workspace_id', app('workspace_id'))],
            'membros' => ['nullable', 'array'],
            'membros.*' => ['integer', Rule::exists('workspace_funcionario', 'matricula_funcionario')->where('workspace_id', app('workspace_id'))],
            'descricao' => ['nullable', 'string'],
            'prazo' => ['nullable', 'string'],
        ];
    }
}
