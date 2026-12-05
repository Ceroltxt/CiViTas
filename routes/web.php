<?php

use App\Http\Controllers\Identity\EmailVerificationController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login');

Route::view('/login', 'login')->name('login');

Route::get(
    '/email/verify/{id}/{hash}',
    [EmailVerificationController::class, 'show']
)
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::post(
    '/email/verify/{id}/{hash}',
    [EmailVerificationController::class, 'verify']
)
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.confirm');
