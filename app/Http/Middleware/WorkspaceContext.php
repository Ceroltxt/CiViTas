<?php

namespace App\Http\Middleware;

use App\Domain\Authorization\AppProfile;
use App\Models\Identity\Funcionario;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceContext
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->forgetInstance('workspace_id');
        app()->forgetInstance('workspace_role');

        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        if (
            $request->is('api/workspaces')
            || (
                $request->is('api/workspaces/*')
                && (
                    (
                        $request->isMethod('PATCH')
                        && $request->routeIs('api.workspaces.update', 'workspaces.update')
                    )
                    || (
                        $request->isMethod('DELETE')
                        && $request->routeIs('api.workspaces.destroy', 'workspaces.destroy')
                    )
                )
            )
            || (
                $request->isMethod('GET')
                && $request->is('api/invites/received')
            )
            || (
                $request->isMethod('POST')
                && $request->is(
                    'api/invites/*/accept',
                    'api/invites/*/decline'
                )
            )
            || $request->is('api/auth/*')
            || $request->is('api/logout')
            || $request->is('api/status')
        ) {
            return $next($request);
        }

        if (! $user instanceof Funcionario) {
            return response()->json([
                'message' => 'Acesso negado.',
            ], 403);
        }

        $workspaceId = filter_var(
            $request->header('X-Workspace-Id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($workspaceId === false) {
            return response()->json([
                'message' => 'Informe um workspace válido.',
                'code' => 'WORKSPACE_REQUIRED',
            ], 403);
        }

        $membership = DB::table('workspace_funcionario')
            ->where('workspace_id', $workspaceId)
            ->where('matricula_funcionario', $user->getKey())
            ->first();

        $role = $membership
            ? AppProfile::tryFrom((string) $membership->role)
            : null;

        if ($role === null) {
            return response()->json([
                'message' => 'Acesso negado a este workspace.',
                'code' => 'WORKSPACE_ACCESS_DENIED',
            ], 403);
        }

        app()->instance('workspace_id', $workspaceId);
        app()->instance('workspace_role', $role->value);

        $request->attributes->set('workspace_id', $workspaceId);
        $request->attributes->set('workspace_role', $role->value);

        try {
            return $next($request);
        } finally {
            app()->forgetInstance('workspace_id');
            app()->forgetInstance('workspace_role');
        }
    }
}
