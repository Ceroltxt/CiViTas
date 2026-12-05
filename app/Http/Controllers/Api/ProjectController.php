<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Project\CreateProjectRequest;
use App\Http\Requests\Project\UpdateProjectRequest;
use App\Http\Resources\Frontend\ProjectProgressResource;
use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProjectController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Projeto::class);

        $workspaceId = app('workspace_id');

        $projects = Projeto::query()
            ->where('workspace_id', $workspaceId)
            ->with([
                'gestor',
                'equipes' => fn ($query) => $query
                    ->where('equipe.workspace_id', $workspaceId),
                'equipes.membros',
                'equipes.gestor',
                'tarefas' => fn ($query) => $query
                    ->where('tarefa.workspace_id', $workspaceId),
            ])
            ->get()
            ->filter(fn (Projeto $project) => Gate::allows('view', $project))
            ->values();

        return ProjectProgressResource::collection($projects);
    }

    public function store(CreateProjectRequest $request): JsonResponse
    {
        Gate::authorize('create', Projeto::class);

        /** @var Funcionario $user */
        $user = $request->user();
        $data = $request->validated();

        $projeto = DB::transaction(function () use ($data, $user) {
            return Projeto::query()->create([
                'nome' => $data['nome'],
                'descricao' => $data['descricao'] ?? null,
                'meta' => $data['meta'] ?? null,
                'prioridade' => $data['prioridade'] ?? 'media',
                'data_inicio' => $data['data_inicio'] ?? now(),
                'data_previsao_fim' => $data['data_previsao_fim'] ?? null,
                'ativo' => DB::raw('true'),
                'ID_matricula_admin' => $user->matricula_funcionario,
                'workspace_id' => app()->bound('workspace_id') ? app('workspace_id') : null,
                'matricula_gestor' => $data['gestores'][0] ?? null,
            ]);
        });

        return (new ProjectProgressResource(
            $projeto->fresh(['gestor', 'equipes.membros', 'equipes.gestor', 'tarefas'])
        ))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateProjectRequest $request, Projeto $project): ProjectProgressResource
    {
        Gate::authorize('update', $project);

        $data = $request->validated();

        if (array_key_exists('gestores', $data)) {
            abort_unless(
                app()->bound('workspace_role')
                    && app('workspace_role') === 'admin',
                403,
                'Somente administradores podem alterar o gestor do projeto.'
            );

            $project->matricula_gestor = $data['gestores'][0] ?? null;
        }

        if (array_key_exists('nome', $data)) {
            $project->nome = $data['nome'];
        }
        if (array_key_exists('descricao', $data)) {
            $project->descricao = $data['descricao'];
        }
        if (array_key_exists('meta', $data)) {
            $project->meta = $data['meta'];
        }
        if (array_key_exists('prioridade', $data)) {
            $project->prioridade = $data['prioridade'];
        }
        if (array_key_exists('data_inicio', $data)) {
            $project->data_inicio = $data['data_inicio'];
        }
        if (array_key_exists('data_previsao_fim', $data)) {
            $project->data_previsao_fim = $data['data_previsao_fim'];
        }
        if (array_key_exists('ativo', $data)) {
            $project->ativo = $data['ativo'];
        }

        $project->save();

        return new ProjectProgressResource(
            $project->fresh(['gestor', 'equipes.membros', 'equipes.gestor', 'tarefas'])
        );
    }

    public function destroy(Request $request, Projeto $project): JsonResponse
    {
        Gate::authorize('delete', $project);

        abort_unless(
            (int) $project->workspace_id === (int) app('workspace_id'),
            403
        );

        $request->validate([
            'confirmation' => ['required', 'string', 'in:EXCLUIR'],
        ]);

        DB::transaction(function () use ($project) {
            $project->tarefas()
                ->where('workspace_id', $project->workspace_id)
                ->delete();

            abort_if(
                $project->tarefas()->exists(),
                409,
                'Existem tarefas com vínculos inconsistentes.'
            );

            $project->equipes()->detach();
            $project->delete();
        });

        return response()->json([
            'message' => 'Projeto excluído com sucesso.',
        ]);
    }
}
