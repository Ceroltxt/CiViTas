<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function resolveWorkspace($candidates, string $record): int
    {
        $ids = collect($candidates)
            ->filter(fn ($id) => $id !== null)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->count() !== 1) {
            throw new RuntimeException(
                "Workspace ausente ou ambiguo: {$record}"
            );
        }

        return $ids->first();
    }

    public function up(): void
    {
        DB::transaction(function () {
            foreach (DB::table('projeto')->get() as $project) {
                $teams = DB::table('projeto_equipe')
                    ->join(
                        'equipe',
                        'equipe.ID_equipe',
                        '=',
                        'projeto_equipe.ID_equipe'
                    )
                    ->where('projeto_equipe.ID_projeto', $project->ID_projeto)
                    ->pluck('equipe.workspace_id');

                if ($teams->contains(null)) {
                    throw new RuntimeException(
                        "Projeto {$project->ID_projeto} possui equipe sem workspace."
                    );
                }

                $workspaceId = $this->resolveWorkspace(
                    $teams,
                    "projeto {$project->ID_projeto}"
                );

                DB::table('projeto')
                    ->where('ID_projeto', $project->ID_projeto)
                    ->update(['workspace_id' => $workspaceId]);
            }

            foreach (DB::table('tarefa')->get() as $task) {
                $candidates = [];

                if ($task->ID_projeto !== null) {
                    $candidates[] = DB::table('projeto')
                        ->where('ID_projeto', $task->ID_projeto)
                        ->value('workspace_id');
                }

                if ($task->ID_equipe !== null) {
                    $candidates[] = DB::table('equipe')
                        ->where('ID_equipe', $task->ID_equipe)
                        ->value('workspace_id');
                }

                if (in_array(null, $candidates, true)) {
                    throw new RuntimeException(
                        "Tarefa {$task->ID_tarefa} possui vinculo sem workspace."
                    );
                }

                if (empty($candidates) && $task->pessoal) {
                    $candidates = DB::table('workspace_funcionario')
                        ->where(
                            'matricula_funcionario',
                            $task->matricula_gestor
                        )
                        ->pluck('workspace_id')
                        ->all();
                }

                $workspaceId = $this->resolveWorkspace(
                    $candidates,
                    "tarefa {$task->ID_tarefa}"
                );

                DB::table('tarefa')
                    ->where('ID_tarefa', $task->ID_tarefa)
                    ->update(['workspace_id' => $workspaceId]);
            }

            foreach (DB::table('pontos_usuario')->get() as $point) {
                $workspaceId = $this->resolveWorkspace(
                    [
                        DB::table('tarefa')
                            ->where('ID_tarefa', $point->ID_tarefa)
                            ->value('workspace_id'),
                    ],
                    "pontuacao {$point->ID_pontos}"
                );

                DB::table('pontos_usuario')
                    ->where('ID_pontos', $point->ID_pontos)
                    ->update(['workspace_id' => $workspaceId]);
            }
        });
    }

    public function down(): void
    {
        // Os vinculos preenchidos devem ser preservados.
        // A migration anterior remove as colunas, se necessario.
    }
};
