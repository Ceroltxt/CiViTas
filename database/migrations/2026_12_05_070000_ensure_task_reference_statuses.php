<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $statuses = [
            'a-fazer',
            'em-andamento',
            'em-revisao',
            'validar',
            'bloqueado',
            'atrasado',
            'concluido',
            'pausado',
            'cancelado',
            'fechada',
        ];

        foreach ($statuses as $status) {
            DB::table('status_tarefa')->insertOrIgnore([
                'nome_status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Preserva os status utilizados pelas tarefas existentes.
    }
};
