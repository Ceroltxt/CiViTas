<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificacoes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('workspace_id')
                ->constrained('workspaces')
                ->cascadeOnDelete();

            $table->unsignedInteger('matricula_funcionario');

            $table->foreign('matricula_funcionario')
                ->references('matricula_funcionario')
                ->on('funcionario')
                ->cascadeOnDelete();

            $table->string('tipo', 80);
            $table->string('titulo', 200);
            $table->text('descricao');
            $table->json('dados')->nullable();
            $table->string('event_key', 191);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['workspace_id', 'matricula_funcionario', 'event_key'],
                'notificacoes_event_unique'
            );

            $table->index(
                ['workspace_id', 'matricula_funcionario', 'read_at'],
                'notificacoes_unread_index'
            );

            $table->index(
                ['workspace_id', 'matricula_funcionario', 'created_at'],
                'notificacoes_recipient_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacoes');
    }
};
