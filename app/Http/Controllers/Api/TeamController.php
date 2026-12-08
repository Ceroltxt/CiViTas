<?php

namespace App\Http\Controllers\Api;

use App\Application\Dashboard\DashboardService;
use App\Application\Notification\NotificationService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Team\CreateTeamRequest;
use App\Http\Requests\Team\UpdateTeamRequest;
use App\Http\Resources\Frontend\TeamSummaryResource;
use App\Http\Resources\Frontend\UserSummaryResource;
use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TeamController extends Controller
{
    public function index(Request $request, DashboardService $dashboard): AnonymousResourceCollection
    {
        /** @var Funcionario $funcionario */
        $funcionario = $request->user();

        return TeamSummaryResource::collection($dashboard->teams($funcionario));
    }

    public function gestores(): AnonymousResourceCollection
    {
        $workspaceId = app()->bound('workspace_id')
            ? app('workspace_id')
            : null;

        if (! $workspaceId) {
            return UserSummaryResource::collection(collect());
        }

        $gestores = Funcionario::query()
            ->join(
                'workspace_funcionario as wf',
                'wf.matricula_funcionario',
                '=',
                'funcionario.matricula_funcionario'
            )
            ->where('wf.workspace_id', $workspaceId)
            ->whereIn('wf.role', ['gestor', 'admin'])
            ->select('funcionario.*')
            ->with('cargo')
            ->get();

        return UserSummaryResource::collection($gestores);
    }

    public function store(CreateTeamRequest $request): JsonResponse
    {
        Gate::authorize('create', Equipe::class);

        $data = $request->validated();

        if (app('workspace_role') === 'gestor') {
            abort_unless(
                ! empty($data['ID_projeto']),
                403,
                'O gestor deve vincular a equipe a um projeto sob sua responsabilidade.'
            );

            $projeto = Projeto::query()
                ->where('workspace_id', app('workspace_id'))
                ->findOrFail($data['ID_projeto']);

            abort_unless(
                (int) $projeto->matricula_gestor === (int) $request->user()->matricula_funcionario,
                403,
                'Este projeto não está sob sua responsabilidade.'
            );

            abort_unless(
                (int) $data['matricula_gestor'] === (int) $request->user()->matricula_funcionario,
                403,
                'O gestor deve assumir a gestão da equipe criada.'
            );
        }

        try {

            $equipe = DB::transaction(function () use ($data) {
                $team = Equipe::query()->create([
                    'nome' => $data['nome'],
                    'matricula_gestor' => $data['matricula_gestor'],
                    'pontos_totais' => 0,
                    'workspace_id' => app()->bound('workspace_id') ? app('workspace_id') : null,
                ]);

                if (! empty($data['ID_projeto'])) {
                    $team->projetos()->attach($data['ID_projeto']);
                }

                if (! empty($data['membros'])) {
                    $changes = $team->membros()->sync($data['membros']);

                    $this->notifyAddedMembers(
                        $team,
                        $changes['attached'],
                    );
                }

                return $team;
            });

            return (new TeamSummaryResource($equipe->fresh(['membros', 'projetos'])))
                ->response()
                ->setStatusCode(201);
        } catch (\Exception $e) {
            \Log::error('Erro ao criar equipe no TeamController: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json(['message' => 'Não foi possível criar a equipe.'], 500);
        }
    }

    public function update(UpdateTeamRequest $request, Equipe $team): TeamSummaryResource
    {
        Gate::authorize('update', $team);

        $data = $request->validated();

        DB::transaction(function () use ($team, $data) {
            $team = Equipe::query()
                ->where('workspace_id', app('workspace_id'))
                ->lockForUpdate()
                ->findOrFail($team->ID_equipe);

            Gate::authorize('update', $team);

            if (app('workspace_role') === 'gestor') {
                abort_if(
                    array_key_exists('matricula_gestor', $data)
                        && (int) $data['matricula_gestor'] !== (int) $team->matricula_gestor,
                    403,
                    'Somente o administrador pode alterar o gestor responsável pela equipe.'
                );

                if (array_key_exists('ID_projeto', $data)) {
                    $projetosAtuais = $team->projetos()
                        ->get()
                        ->map(fn ($projeto) => (int) $projeto->ID_projeto)
                        ->sort()
                        ->values()
                        ->all();

                    $projetosSolicitados = empty($data['ID_projeto'])
                        ? []
                        : [(int) $data['ID_projeto']];

                    abort_if(
                        $projetosAtuais !== $projetosSolicitados,
                        403,
                        'Somente o administrador pode alterar o vínculo da equipe com projetos.'
                    );
                }
            }

            if (array_key_exists('nome', $data)) {
                $team->nome = $data['nome'];
            }
            if (array_key_exists('matricula_gestor', $data)) {
                $team->matricula_gestor = $data['matricula_gestor'];
            }
            if (array_key_exists('ID_projeto', $data)) {
                $projetoId = $data['ID_projeto'];

                if ($projetoId) {
                    $projeto = Projeto::query()
                        ->where('workspace_id', app('workspace_id'))
                        ->findOrFail($projetoId);

                    Gate::authorize('update', $projeto);
                }

                $tarefasVinculadas = Tarefa::query()
                    ->where('ID_equipe', $team->ID_equipe)
                    ->whereNotNull('ID_projeto');

                if ($projetoId) {
                    $tarefasVinculadas->where(
                        'ID_projeto',
                        '!=',
                        $projetoId
                    );
                }

                abort_if(
                    $tarefasVinculadas->exists(),
                    409,
                    'Não é possível desvincular a equipe de projetos com tarefas associadas.'
                );

                $team->projetos()->sync(
                    $projetoId ? [$projetoId] : []
                );
            }
            $team->save();

            if (array_key_exists('membros', $data)) {
                $changes = $team->membros()->sync(
                    (array) $data['membros']
                );

                $this->notifyAddedMembers(
                    $team,
                    $changes['attached'],
                );
            }
        });

        return new TeamSummaryResource($team->fresh(['membros', 'projetos']));
    }

    public function destroy(Equipe $team): JsonResponse
    {
        Gate::authorize('delete', $team);

        DB::transaction(function () use ($team) {
            abort_if(
                Tarefa::query()->where('ID_equipe', $team->ID_equipe)->exists(),
                409,
                'A equipe possui tarefas vinculadas. Remova ou transfira as tarefas antes de excluir.'
            );
            $team->membros()->detach();
            $team->projetos()->detach();
            $team->delete();
        });

        return response()->json(['message' => 'Equipe excluída com sucesso.']);
    }

    public function members(Request $request, Equipe $team): JsonResponse
    {
        Gate::authorize('view', $team);

        $team->load(['gestor', 'membros.cargo']);

        $gestor = $team->gestor
            ? (new UserSummaryResource($team->gestor))->additional(['role_override' => 'Gestor'])->toArray($request)
            : null;

        if ($gestor !== null) {
            $gestor['role'] = 'Gestor';
        }

        $members = $team->membros->map(function (Funcionario $membro) use ($request) {
            $data = (new UserSummaryResource($membro))->toArray($request);
            $data['role'] = 'Colaborador';

            return $data;
        })->values();

        return response()->json([
            'gestor' => $gestor,
            'members' => $members,
        ]);
    }

    public function addMember(Request $request, Equipe $team): JsonResponse
    {
        Gate::authorize('update', $team);

        $request->validate([
            'matricula_funcionario' => [
                'required',
                'integer',
                Rule::exists('workspace_funcionario', 'matricula_funcionario')->where('workspace_id', app('workspace_id')),
            ],
        ]);

        $team = DB::transaction(function () use ($request, $team) {
            $team = Equipe::query()
                ->where('workspace_id', app('workspace_id'))
                ->lockForUpdate()
                ->findOrFail($team->getKey());

            Gate::authorize('update', $team);

            $changes = $team->membros()->syncWithoutDetaching([
                $request->matricula_funcionario,
            ]);

            $this->notifyAddedMembers(
                $team,
                $changes['attached'],
            );

            return $team;
        });

        return $this->members($request, $team);
    }

    public function removeMember(Request $request, Equipe $team, Funcionario $funcionario): JsonResponse
    {
        Gate::authorize('update', $team);

        DB::transaction(function () use ($team, $funcionario) {
            $team = Equipe::query()
                ->where('workspace_id', app('workspace_id'))
                ->lockForUpdate()
                ->findOrFail($team->getKey());

            Gate::authorize('update', $team);

            $team->membros()->detach(
                $funcionario->matricula_funcionario
            );
        });

        return response()->json(['message' => 'Membro removido.']);
    }

    private function notifyAddedMembers(
        Equipe $team,
        array $recipientIds,
    ): void {
        if ($recipientIds === []) {
            return;
        }

        $eventId = (string) Str::uuid();

        app(NotificationService::class)->sendToMany(
            (int) $team->workspace_id,
            $recipientIds,
            'team_member_added',
            'Você faz parte de uma nova equipe',
            "Você foi adicionado à equipe {$team->nome}.",
            "team:{$team->getKey()}:members:{$eventId}",
            [
                'team_id' => $team->getKey(),
            ],
        );
    }

    public function colaboradores(): AnonymousResourceCollection
    {
        $colaboradores = Funcionario::query()
            ->join(
                'workspace_funcionario as wf',
                'wf.matricula_funcionario',
                '=',
                'funcionario.matricula_funcionario'
            )
            ->where('wf.workspace_id', app('workspace_id'))
            ->whereIn('wf.role', ['colaborador', 'gestor'])
            ->select('funcionario.*')
            ->with('cargo')
            ->get();

        return UserSummaryResource::collection($colaboradores);
    }
}
