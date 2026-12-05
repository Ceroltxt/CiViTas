<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_invites', function (Blueprint $table) {
            $table->timestamp('declined_at')->nullable();
            $table->timestamp('revoked_at')->nullable();

            $table->unsignedInteger('invited_by')->nullable();

            $table->foreign('invited_by')
                ->references('matricula_funcionario')
                ->on('funcionario')
                ->nullOnDelete();

            $table->index(['workspace_id', 'email']);
            $table->index('email');
        });

        // Invalidar convites legados ainda pendentes.
        DB::table('workspace_invites')
            ->whereNull('accepted_at')
            ->update(['revoked_at' => now()]);

        // Remover tokens legados em texto puro.
        DB::table('workspace_invites')
            ->select(['id', 'token'])
            ->chunkById(200, function ($invites) {
                foreach ($invites as $invite) {
                    DB::table('workspace_invites')
                        ->where('id', $invite->id)
                        ->update([
                            'token' => hash('sha256', $invite->token),
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('workspace_invites', function (Blueprint $table) {
            $table->dropForeign(['invited_by']);
            $table->dropIndex(['workspace_id', 'email']);
            $table->dropIndex(['email']);
            $table->dropColumn([
                'declined_at',
                'revoked_at',
                'invited_by',
            ]);
        });
    }
};
