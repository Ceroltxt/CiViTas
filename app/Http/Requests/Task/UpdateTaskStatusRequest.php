<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskStatusRequest extends FormRequest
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
            'status' => [
                'required',
                'string',
                'exists:status_tarefa,nome_status',
                Rule::when(
                    $this->input('context') === 'project-kanban',
                    ['in:a-fazer,em-andamento,em-revisao,concluido']
                ),
            ],
            'context' => ['sometimes', 'string', 'in:project-kanban'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.required' => 'O status da tarefa é obrigatório.',
            'status.exists' => 'O status informado não existe no sistema.',
        ];
    }
}
