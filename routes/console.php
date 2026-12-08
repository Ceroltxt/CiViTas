<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tasks:notify-deadlines')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => Schema::hasTable('notificacoes'));

Schedule::command('tasks:close-expired')
    ->everyMinute()
    ->withoutOverlapping();
