<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\BoardController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\ClickUpCsvImportController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\Identity\AuthController;
use App\Http\Controllers\Api\Identity\ProfileAvatarController;
use App\Http\Controllers\Api\Identity\ProfileController;
use App\Http\Controllers\Api\Identity\ProfilePasswordController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NavigationController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProjectBackupCsvController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectCsvExportController;
use App\Http\Controllers\Api\ProjectCsvImportController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskCsvExportController;
use App\Http\Controllers\Api\TaskCsvImportController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Controllers\Api\WorkspaceInviteController;
use Illuminate\Support\Facades\Route;

Route::get('/status', StatusController::class)->name('status');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->name('login');

    Route::post('/register', [AuthController::class, 'register'])
        ->name('register');

    Route::post('/resend-verification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:email-verification-resend')
        ->name('resend-verification');

    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:password-reset-request')
        ->name('forgot-password');

    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:password-reset-submit')
        ->name('reset-password');

    Route::middleware('auth:sanctum')->group(function () {
        Route::middleware(['email.verified', 'throttle:20,1'])->group(function () {
            Route::get('/avatar', [ProfileAvatarController::class, 'show'])->name('avatar.show');
            Route::post('/avatar', [ProfileAvatarController::class, 'store'])->name('avatar.store');
            Route::delete('/avatar', [ProfileAvatarController::class, 'destroy'])->name('avatar.destroy');
            Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::patch('/password', [ProfilePasswordController::class, 'update'])->name('password.update');
        });

        Route::get('/me', [AuthController::class, 'me'])
            ->middleware('email.verified')
            ->name('me');

        Route::post('/logout', [AuthController::class, 'logout'])
            ->name('logout');
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])
        ->name('logout');
});

Route::middleware(['auth:sanctum', 'email.verified'])->group(function () {
    Route::get('/projects/backup/export', ProjectBackupCsvController::class)
        ->name('projects.backup.export');
    Route::get('/workspaces', [WorkspaceController::class, 'index'])
        ->name('workspaces.index');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])
        ->name('workspaces.store');
    Route::patch('/workspaces/{workspace}', [WorkspaceController::class, 'update'])
        ->name('workspaces.update');
    Route::delete('/workspaces/{workspace}', [WorkspaceController::class, 'destroy'])
        ->name('workspaces.destroy');
    Route::get('/workspace/members', [WorkspaceInviteController::class, 'members'])
        ->name('workspace.members');
    Route::delete('/workspace/members/{matricula}', [WorkspaceInviteController::class, 'removeMember'])
        ->whereNumber('matricula')
        ->name('workspace.members.destroy');
    Route::get('/invites', [WorkspaceInviteController::class, 'index'])
        ->name('invites.index');
    Route::post('/invites', [WorkspaceInviteController::class, 'store'])
        ->name('invites.store');
    Route::get('/invites/received', [WorkspaceInviteController::class, 'received'])
        ->name('invites.received');
    Route::post('/invites/{id}/accept', [WorkspaceInviteController::class, 'accept'])
        ->whereNumber('id')
        ->name('invites.accept');
    Route::post('/invites/{id}/decline', [WorkspaceInviteController::class, 'decline'])
        ->whereNumber('id')
        ->name('invites.decline');
    Route::delete('/invites/{id}', [WorkspaceInviteController::class, 'destroy'])
        ->whereNumber('id')
        ->name('invites.destroy');

    Route::get('/me', [MeController::class, 'show'])
        ->name('me.summary');
    Route::get('/me/current-project', [MeController::class, 'currentProject'])
        ->name('me.current-project');

    Route::get('/navigation', [NavigationController::class, 'index'])
        ->name('navigation');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications');

    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->name('notifications.unread-count');

    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');

    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
        ->whereNumber('id')
        ->name('notifications.read');

    Route::prefix('dashboard')->name('dashboard.')->group(function () {
        Route::get('/metrics', [DashboardController::class, 'metrics'])->name('metrics');
        Route::get('/agenda', [DashboardController::class, 'agenda'])->name('agenda');
        Route::get('/ranking', [DashboardController::class, 'ranking'])->name('ranking');
        Route::get('/projects', [DashboardController::class, 'projects'])->name('projects');
    });

    Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
    // Exportar projetos em CSV
    Route::get('/projects/export', ProjectCsvExportController::class)
        ->name('projects.export');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

    // Importar projetos em CSV
    Route::post('/projects/import/preview', [ProjectCsvImportController::class, 'preview'])
        ->name('projects.import.preview');

    Route::post('/projects/import/confirm', [ProjectCsvImportController::class, 'confirm'])
        ->name('projects.import.confirm');

    Route::get('/teams', [TeamController::class, 'index'])->name('teams');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::put('/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
    Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
    Route::get('/teams/{team}/members', [TeamController::class, 'members'])->name('teams.members');
    Route::post('/teams/{team}/members', [TeamController::class, 'addMember'])->name('teams.members.add');
    Route::delete('/teams/{team}/members/{funcionario}', [TeamController::class, 'removeMember'])->name('teams.members.remove');
    Route::get('/gestores', [TeamController::class, 'gestores'])->name('gestores');
    Route::get('/colaboradores', [TeamController::class, 'colaboradores'])->name('colaboradores');
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');

    // Exportar tarefas em CSV
    Route::get('/tasks/export', TaskCsvExportController::class)
        ->name('tasks.export');

    // Importar tarefas em CSV
    Route::post('/tasks/import/preview', [TaskCsvImportController::class, 'preview'])
        ->name('tasks.import.preview');
    Route::post('/tasks/import/confirm', [TaskCsvImportController::class, 'confirm'])
        ->name('tasks.import.confirm');

    // Importar projetos e tarefas do ClickUp
    Route::post('/clickup/import/preview', [ClickUpCsvImportController::class, 'preview'])
        ->name('clickup.import.preview');

    Route::post('/clickup/import/confirm', [ClickUpCsvImportController::class, 'confirm'])
        ->name('clickup.import.confirm');

    Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');
    Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->name('tasks.update-status');
    Route::patch('/tasks/{task}/subtasks/{subtask}/toggle', [TaskController::class, 'toggleSubtask'])->name('tasks.subtasks.toggle');
    Route::post('/tasks/{task}/comments', [TaskController::class, 'addComment'])->name('tasks.comments');

    Route::prefix('board')->name('board.')->group(function () {
        Route::get('/tasks', [BoardController::class, 'tasks'])->name('tasks');
        Route::get('/timeline', [BoardController::class, 'timeline'])->name('timeline');
    });

    Route::get('/calendar/events', [CalendarController::class, 'events'])->name('calendar.events');

    // Consultar as opções disponíveis para os filtros de auditoria
    Route::get('/audit-logs/filters', [AuditLogController::class, 'filters'])
        ->name('audit-logs.filters');

    // Consultar o histórico de atividades
    Route::get('/audit-logs', [AuditLogController::class, 'index'])
        ->name('audit-logs');

    // Exportar o histórico em CSV
    Route::get('/audit-logs/export', [AuditLogController::class, 'export'])
        ->name('audit-logs.export');

});
