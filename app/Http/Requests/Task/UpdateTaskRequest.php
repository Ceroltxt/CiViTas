<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskRequest extends FormRequest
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
            'nome' => ['sometimes', 'required', 'string', 'max:200'],
            'descricao' => ['nullable', 'string', 'max:2000'],
            'prioridade' => ['sometimes', 'required', 'string', 'in:alta,media,baixa'],
            'data_prazo' => ['sometimes', 'required', 'date'],
            'ID_projeto' => ['nullable', 'integer', Rule::exists('projeto', 'ID_projeto')->where('workspace_id', app('workspace_id'))],
            'ID_equipe' => ['nullable', 'integer', Rule::exists('equipe', 'ID_equipe')->where('workspace_id', app('workspace_id'))],
            'matricula_colaborador' => ['nullable', 'array'],
            'matricula_colaborador.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('workspace_funcionario', 'matricula_funcionario')
                    ->where('workspace_id', app('workspace_id')),
            ],
            'data_fechamento_automatico' => [
                'nullable',
                'date',
            ],
        ];
    }
}
