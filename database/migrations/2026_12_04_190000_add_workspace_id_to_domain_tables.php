<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['projeto', 'tarefa', 'pontos_usuario'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('workspace_id')
                    ->nullable()
                    ->constrained('workspaces')
                    ->restrictOnDelete();

                $table->index('workspace_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['pontos_usuario', 'tarefa', 'projeto'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['workspace_id']);
                $table->dropIndex(['workspace_id']);
                $table->dropColumn('workspace_id');
            });
        }
    }
};
