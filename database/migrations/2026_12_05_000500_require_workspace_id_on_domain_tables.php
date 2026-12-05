<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'projeto',
            'equipe',
            'tarefa',
            'pontos_usuario',
        ];

        foreach ($tables as $tableName) {
            $missing = DB::table($tableName)
                ->whereNull('workspace_id')
                ->count();

            if ($missing > 0) {
                throw new RuntimeException(
                    "Tabela {$tableName}: {$missing} registros sem workspace."
                );
            }
        }

        foreach ($tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedBigInteger('workspace_id')
                    ->nullable(false)
                    ->change();
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'pontos_usuario',
            'tarefa',
            'equipe',
            'projeto',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedBigInteger('workspace_id')
                    ->nullable()
                    ->change();
            });
        }
    }
};
