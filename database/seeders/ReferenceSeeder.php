<?php

namespace Database\Seeders;

use App\Models\Organization\Departamento;
use App\Models\Task\StatusTarefa;
use Illuminate\Database\Seeder;

class ReferenceSeeder extends Seeder
{
    public function run(): void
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
            StatusTarefa::query()->firstOrCreate([
                'nome_status' => $status,
            ]);
        }

        Departamento::query()->firstOrCreate([
            'nome_departamento' => 'Geral',
        ]);
    }
}
