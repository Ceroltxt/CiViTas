<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use App\Models\Workspace\Workspace;
use App\Models\Workspace\WorkspaceInvite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class WorkspaceInviteController extends Controller
{
    private function pending()
    {
        return WorkspaceInvite::query()
            ->whereNull('accepted_at')
            ->whereNull('declined_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    private function adminWorkspace(Request $request): Workspace
    {
        $workspace = Workspace::query()
            ->lockForUpdate()
            ->findOrFail(app('workspace_id'));

        $membership = DB::table('workspace_funcionario')
            ->where('workspace_id', $workspace->getKey())
            ->where('matricula_funcionario', $request->user()->getKey())
            ->lockForUpdate()
            ->first();

        abort_unless($membership?->role === 'admin', 403);

        return $workspace;
    }

    public function members(Request $request): JsonResponse
    {
        abort_unless(app('workspace_role') === 'admin', 403);

        $members = DB::table('workspace_funcionario as wf')
            ->join(
                'funcionario as f',
                'f.matricula_funcionario',
                '=',
                'wf.matricula_funcionario'
            )
            ->where('wf.workspace_id', app('workspace_id'))
            ->select([
                'f.matricula_funcionario as id',
                'f.nome',
                'f.sobrenome',
                'f.email',
                'wf.role',
                'wf.created_at as joined_at',
            ])
            ->orderBy('f.nome')
            ->orderBy('f.sobrenome')
            ->orderBy('f.matricula_funcionario')
            ->get();

        return response()->json($members);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(app('workspace_role') === 'admin', 403);

        return response()->json(
            WorkspaceInvite::query()
                ->where('workspace_id', app('workspace_id'))
                ->latest('id')
                ->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(app('workspace_role') === 'admin', 403);

        $data = $request->validate([
            'email' => 'required|string|email|max:255',
            'role' => 'required|in:admin,gestor,colaborador',
        ]);

        $email = mb_strtolower(trim($data['email']));

        $invite = DB::transaction(function () use ($request, $data, $email) {
            $workspace = $this->adminWorkspace($request);

            $member = Funcionario::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();

            if ($member) {
                $exists = DB::table('workspace_funcionario')
                    ->where('workspace_id', $workspace->getKey())
                    ->where('matricula_funcionario', $member->getKey())
                    ->exists();

                abort_if($exists, 409, 'Usuario ja pertence ao workspace.');
            }

            $duplicate = $this->pending()
                ->where('workspace_id', $workspace->getKey())
                ->where('email', $email)
                ->exists();

            abort_if($duplicate, 409, 'Ja existe um convite pendente.');

            return WorkspaceInvite::create([
                'workspace_id' => $workspace->getKey(),
                'email' => $email,
                'role' => $data['role'],
                'token' => hash('sha256', Str::random(64)),
                'expires_at' => now()->addDays(7),
                'invited_by' => $request->user()->getKey(),
            ]);
        });

        $invite->load('workspace');

        $url = rtrim(config('app.frontend_url'), '/').'/login';

        $sent = true;

        try {
            Mail::raw(
                'Voce recebeu um convite para o workspace '
                .$invite->workspace->nome
                ." no CiViTas.\n\n"
                ."Perfil: {$invite->role}\n"
                ."Validade: 7 dias.\n\n"
                ."Entre ou crie uma conta com este mesmo e-mail: {$url}\n"
                .'O convite estara disponivel na tela de workspaces.',
                function ($message) use ($email) {
                    $message->to($email)
                        ->subject('Convite para o CiViTas');
                }
            );
        } catch (Throwable $e) {
            $sent = false;

            Log::warning('Falha no envio de convite.', [
                'invite_id' => $invite->getKey(),
                'exception' => $e::class,
            ]);
        }

        return response()->json([
            'message' => $sent
                ? 'Convite enviado com sucesso.'
                : 'Convite criado, mas o e-mail nao foi enviado.',
            'email_sent' => $sent,
            'invite' => $invite,
        ], 201);
    }

    public function received(Request $request): JsonResponse
    {
        return response()->json(
            $this->pending()
                ->where('email', mb_strtolower(trim($request->user()->email)))
                ->with('workspace:id,nome')
                ->latest('id')
                ->get()
        );
    }

    private function resolveInvite(
        Request $request,
        string $id,
        bool $accept
    ): JsonResponse {
        abort_unless(ctype_digit($id), 404);

        $email = mb_strtolower(trim($request->user()->email));

        DB::transaction(function () use ($request, $id, $email, $accept) {
            $candidate = WorkspaceInvite::query()
                ->where('email', $email)
                ->findOrFail($id);

            $workspace = Workspace::query()
                ->lockForUpdate()
                ->findOrFail($candidate->workspace_id);

            $invite = WorkspaceInvite::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('email', $email)
                ->lockForUpdate()
                ->findOrFail($id);

            abort_if(
                $invite->accepted_at ||
                $invite->declined_at ||
                $invite->revoked_at ||
                $invite->expires_at->lte(now()),
                409,
                'Convite indisponivel.'
            );

            if ($accept) {
                $membership = DB::table('workspace_funcionario')
                    ->where('workspace_id', $workspace->getKey())
                    ->where('matricula_funcionario', $request->user()->getKey());

                if (! $membership->exists()) {
                    DB::table('workspace_funcionario')->insert([
                        'workspace_id' => $workspace->getKey(),
                        'matricula_funcionario' => $request->user()->getKey(),
                        'role' => $invite->role,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $invite->update(['accepted_at' => now()]);
            } else {
                $invite->update(['declined_at' => now()]);
            }
        });

        return response()->json([
            'message' => $accept
                ? 'Convite aceito com sucesso.'
                : 'Convite recusado com sucesso.',
        ]);
    }

    public function accept(Request $request, string $id): JsonResponse
    {
        return $this->resolveInvite($request, $id, true);
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        return $this->resolveInvite($request, $id, false);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless(app('workspace_role') === 'admin', 403);

        DB::transaction(function () use ($request, $id) {
            $workspace = $this->adminWorkspace($request);

            $invite = $this->pending()
                ->where('workspace_id', $workspace->getKey())
                ->lockForUpdate()
                ->findOrFail($id);

            $invite->update(['revoked_at' => now()]);
        });

        return response()->json([
            'message' => 'Convite cancelado com sucesso.',
        ]);
    }
}
