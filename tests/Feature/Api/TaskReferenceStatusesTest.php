<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('required task statuses exist without running seeders', function () {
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
        expect(
            DB::table('status_tarefa')
                ->where('nome_status', $status)
                ->count()
        )->toBe(1);
    }
});
