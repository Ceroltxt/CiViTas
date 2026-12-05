<?php

namespace App\Support\Export;

use App\Models\Identity\Funcionario;
use Closure;
use Illuminate\Support\Facades\Gate;

final class WorkspaceExportContext
{
    public static function wrap(Closure $callback): Closure
    {
        $funcionario = auth()->user();
        $workspaceId = app('workspace_id');

        abort_unless($funcionario instanceof Funcionario, 403);

        return static function () use (
            $callback,
            $funcionario,
            $workspaceId
        ): void {
            $previous = [];

            foreach (['workspace_id', 'workspace_role'] as $key) {
                if (app()->bound($key)) {
                    $previous[$key] = app($key);
                }
            }

            try {
                app()->instance('workspace_id', $workspaceId);

                $role = $funcionario->workspaceRole();

                abort_if($role === null, 403);

                app()->instance('workspace_role', $role->value);

                $callback(Gate::forUser($funcionario));
            } finally {
                foreach (['workspace_id', 'workspace_role'] as $key) {
                    app()->forgetInstance($key);

                    if (array_key_exists($key, $previous)) {
                        app()->instance($key, $previous[$key]);
                    }
                }
            }
        };
    }
}
