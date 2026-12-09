<?php

use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Workspace\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $this->workspace = Workspace::query()
        ->where('nome', 'Workspace Padrão')
        ->firstOrFail();

    $this->gestor = Funcionario::query()
        ->where('email', 'gestor@civitas.test')
        ->firstOrFail();

    $this->withHeader(
        'X-Workspace-Id',
        (string) $this->workspace->id
    );
});

function clickUpCsv(array $rows): UploadedFile
{
    $headers = [
        'Task ID',
        'Task Name',
        'List Name',
        'Status',
        'Priority',
        'Parent ID',
        'Task Content',
        'Due Date',
        'Due Date Text',
        'Start Date',
        'Start Date Text',
        'Space Name',
        'Folder Name/Path',
        'Assignees',
    ];

    $lines = [implode(',', $headers)];

    foreach ($rows as $row) {
        $lines[] = implode(',', array_map(
            fn ($value) => '"' . str_replace('"', '""', (string) $value) . '"',
            $row
        ));
    }

    return UploadedFile::fake()->createWithContent(
        'clickup.csv',
        implode("\n", $lines)
    );
}

test('gestor can preview ClickUp CSV without creating projects or tasks', function () {
    Sanctum::actingAs($this->gestor);

    $file = clickUpCsv([
        [
            'click-001',
            'Tarefa de prévia',
            'Lista de Teste',
            'to do',
            '2',
            '',
            'Descrição da tarefa',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);


    $taskCountBefore = Tarefa::query()->count();
    $response = $this->post(
        route('api.clickup.import.preview'),
        ['file' => $file]
    );

    $response->assertOk()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('total_rows', 1)
        ->assertJsonPath('valid_rows', 1)
        ->assertJsonPath('invalid_rows', 0)
        ->assertJsonPath('projects_count', 1)
        ->assertJsonPath('tasks_count', 1)
        ->assertJsonPath('subtasks_count', 0);

    expect(
        Projeto::query()
            ->where('nome', 'Lista de Teste')
            ->exists()
    )->toBeFalse();

    expect(
        Tarefa::query()
            ->where('nome', 'Tarefa de prévia')
            ->exists()
    )->toBeFalse();
});

test('gestor can import ClickUp lists, tasks and subtasks', function () {
    Sanctum::actingAs($this->gestor);

    $file = clickUpCsv([
        [
            'click-001',
            'Tarefa principal',
            'Lista A',
            'to do',
            '2',
            '',
            'Descrição principal',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'click-002',
            'Subtarefa concluída',
            'Lista A',
            'complete',
            '4',
            'click-001',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'click-003',
            'Outra tarefa',
            'Lista B',
            'in progress',
            '3',
            '',
            'Descrição da segunda tarefa',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);

    $taskCountBefore = Tarefa::query()->count();
    $response = $this->post(
        route('api.clickup.import.confirm'),
        ['file' => $file]
    );

    $response->assertCreated()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('imported_projects', 2)
        ->assertJsonPath('imported_tasks', 2)
        ->assertJsonPath('imported_subtasks', 1);

    $this->assertDatabaseHas('projeto', [
        'nome' => 'Lista A',
        'workspace_id' => $this->workspace->id,
    ]);

    $this->assertDatabaseHas('projeto', [
        'nome' => 'Lista B',
        'workspace_id' => $this->workspace->id,
    ]);

    $this->assertDatabaseHas('tarefa', [
        'nome' => 'Tarefa principal',
        'workspace_id' => $this->workspace->id,
        'prioridade' => 'alta',
        'data_prazo' => null,
    ]);

    $this->assertDatabaseHas('tarefa', [
        'nome' => 'Outra tarefa',
        'workspace_id' => $this->workspace->id,
        'prioridade' => 'media',
        'data_prazo' => null,
    ]);

    $mainTask = Tarefa::query()
        ->where('nome', 'Tarefa principal')
        ->firstOrFail();

    $this->assertDatabaseHas('subtarefa', [
        'ID_tarefa' => $mainTask->ID_tarefa,
        'nome' => 'Subtarefa concluída',
        'concluida' => true,
    ]);

    $this->assertDatabaseHas('historico_tarefa', [
        'ID_tarefa' => $mainTask->ID_tarefa,
        'acao' => 'Tarefa importada do ClickUp',
    ]);
});

test('ClickUp import rejects collaborators', function () {
    $matricula = DB::table('workspace_funcionario')
        ->where('workspace_id', $this->workspace->id)
        ->where('role', 'colaborador')
        ->value('matricula_funcionario');

    if (! $matricula) {
        test()->markTestSkipped(
            'O workspace de teste não possui colaborador cadastrado.'
        );
    }

    $colaborador = Funcionario::findOrFail($matricula);

    Sanctum::actingAs($colaborador);

    $file = clickUpCsv([
        [
            'click-004',
            'Tarefa não autorizada',
            'Lista Restrita',
            'to do',
            '3',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);

    $response = $this->post(
        route('api.clickup.import.preview'),
        ['file' => $file]
    );

    $response->assertForbidden();

    expect(
        Projeto::query()
            ->where('nome', 'Lista Restrita')
            ->exists()
    )->toBeFalse();
});

test('ClickUp preview rejects duplicate task IDs and their subtasks', function () {
    Sanctum::actingAs($this->gestor);

    $file = clickUpCsv([
        [
            'duplicate-001',
            'Primeira tarefa',
            'Lista A',
            'to do',
            '3',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'duplicate-001',
            'Segunda tarefa',
            'Lista A',
            'to do',
            '3',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'child-001',
            'Subtarefa',
            'Lista A',
            'to do',
            '3',
            'duplicate-001',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);

    $taskCountBefore = Tarefa::query()->count();
    $response = $this->post(
        route('api.clickup.import.preview'),
        ['file' => $file]
    );

    $response->assertUnprocessable()
        ->assertJsonPath('valid', false)
        ->assertJsonPath('total_rows', 3)
        ->assertJsonPath('invalid_rows', 3)
        ->assertJsonPath('valid_rows', 0)
        ->assertJsonPath('tasks_count', 0)
        ->assertJsonPath('subtasks_count', 0);

    expect(
        Projeto::query()->where('nome', 'Lista A')->exists()
    )->toBeFalse();

    expect(Tarefa::query()->count())->toBe($taskCountBefore);
});

test('ClickUp preview rejects subtasks whose parent has an invalid status', function () {
    Sanctum::actingAs($this->gestor);

    $file = clickUpCsv([
        [
            'parent-invalid',
            'Tarefa principal inválida',
            'Lista A',
            'status desconhecido',
            '3',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'child-valid',
            'Subtarefa aparentemente válida',
            'Lista A',
            'to do',
            '3',
            'parent-invalid',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);


    $taskCountBefore = Tarefa::query()->count();
    $response = $this->post(
        route('api.clickup.import.preview'),
        ['file' => $file]
    );

    $response->assertUnprocessable()
        ->assertJsonPath('valid', false)
        ->assertJsonPath('total_rows', 2)
        ->assertJsonPath('invalid_rows', 2)
        ->assertJsonPath('valid_rows', 0)
        ->assertJsonPath('tasks_count', 0)
        ->assertJsonPath('subtasks_count', 0);

    expect(
        Projeto::query()->where('nome', 'Lista A')->exists()
    )->toBeFalse();

    expect(Tarefa::query()->count())->toBe($taskCountBefore);
});

test('ClickUp import preserves validation and completion statuses', function () {
    Sanctum::actingAs($this->gestor);

    $file = clickUpCsv([
        [
            'click-validate',
            'Tarefa para validar',
            'Lista de Teste',
            'validate',
            '3',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'click-complete',
            'Tarefa concluída',
            'Lista de Teste',
            'complete',
            '2',
            '',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
        [
            'click-child',
            'Subtarefa concluída',
            'Lista de Teste',
            'complete',
            '3',
            'click-complete',
            '',
            '',
            '',
            '',
            '',
            'Team Space',
            '',
            '[]',
        ],
    ]);

    $response = $this->post(
        route('api.clickup.import.confirm'),
        ['file' => $file]
    );

    $response->assertCreated()
        ->assertJsonPath('valid', true)
        ->assertJsonPath('imported_projects', 1)
        ->assertJsonPath('imported_tasks', 2)
        ->assertJsonPath('imported_subtasks', 1);

    $validarId = DB::table('status_tarefa')
        ->where('nome_status', 'validar')
        ->value('ID_status_tarefa');

    $concluidoId = DB::table('status_tarefa')
        ->where('nome_status', 'concluido')
        ->value('ID_status_tarefa');

    $validarTask = Tarefa::query()
        ->where('nome', 'Tarefa para validar')
        ->firstOrFail();

    $completedTask = Tarefa::query()
        ->where('nome', 'Tarefa concluída')
        ->firstOrFail();

    expect($validarTask->ID_status_tarefa)->toBe($validarId);
    expect($validarTask->data_conclusao)->toBeNull();

    expect($completedTask->ID_status_tarefa)->toBe($concluidoId);
    expect($completedTask->data_conclusao)->not->toBeNull();

    $this->assertDatabaseHas('subtarefa', [
        'ID_tarefa' => $completedTask->ID_tarefa,
        'nome' => 'Subtarefa concluída',
        'concluida' => true,
    ]);
});