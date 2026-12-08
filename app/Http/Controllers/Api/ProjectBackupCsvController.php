<?php

namespace App\Http\Controllers\Api;

use App\Domain\Authorization\AppProfile;
use App\Http\Controllers\Controller;
use App\Models\Identity\Funcionario;
use App\Support\Export\ProjectBackupCsvExporter;
use Illuminate\Http\Request;

class ProjectBackupCsvController extends Controller
{
    public function __invoke(
        Request $request,
        ProjectBackupCsvExporter $exporter
    ) {
        $this->authorizeBackup($request);

        return $exporter->download();
    }

    private function authorizeBackup(Request $request): Funcionario
    {
        $funcionario = $request->user();

        abort_unless(
            $funcionario instanceof Funcionario,
            403,
            'Usuário não autorizado.'
        );

        abort_unless(
            app()->bound('workspace_id'),
            403,
            'Workspace ativo não identificado.'
        );

        abort_unless(
            $funcionario->workspaceRole() === AppProfile::Admin,
            403,
            'Somente administradores podem exportar backups completos.'
        );

        return $funcionario;
    }
}
