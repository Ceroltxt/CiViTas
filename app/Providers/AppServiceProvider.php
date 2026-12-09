<?php

namespace App\Providers;

use App\Database\PostgresConnection;
use App\Mail\Transport\BrevoTransport;
use App\Models\Identity\Funcionario;
use App\Models\Project\Projeto;
use App\Models\Task\Tarefa;
use App\Models\Team\Equipe;
use App\Policies\Identity\FuncionarioPolicy;
use App\Policies\Project\ProjetoPolicy;
use App\Policies\Task\TarefaPolicy;
use App\Policies\Team\EquipePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Connection::resolverFor(
            'pgsql',
            function ($connection, $database, $prefix, $config) {
                return new PostgresConnection(
                    $connection,
                    $database,
                    $prefix,
                    $config,
                );
            },
        );
    }

    public function boot(): void
    {
        Mail::extend('brevo', fn (array $config) => new BrevoTransport(
            (string) config('services.brevo.key'),
        ));

        $this->registerPolicies();
        $this->configureDefaults();
        $this->configureRateLimiters();
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Tarefa::class, TarefaPolicy::class);
        Gate::policy(Projeto::class, ProjetoPolicy::class);
        Gate::policy(Equipe::class, EquipePolicy::class);
        Gate::policy(Funcionario::class, FuncionarioPolicy::class);
    }

    protected function configureDefaults(): void
    {
        JsonResource::withoutWrapping();

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function configureRateLimiters(): void
    {
        RateLimiter::for('email-verification-resend', function (Request $request) {
            $email = $request->input('email');

            $normalizedEmail = is_string($email)
                ? mb_strtolower(trim($email))
                : '';

            return [
                Limit::perMinute(5)
                    ->by('ip:'.$request->ip()),

                Limit::perMinute(1)
                    ->by('email:'.hash('sha256', $normalizedEmail)),

                Limit::perHour(5)
                    ->by('hourly-email:'.hash('sha256', $normalizedEmail)),
            ];
        });

        RateLimiter::for('password-reset-request', function (Request $request) {
            $email = $request->input('email');

            $normalizedEmail = is_string($email)
                ? mb_strtolower(trim($email))
                : '';

            return [
                Limit::perMinute(5)
                    ->by('ip:'.$request->ip()),

                Limit::perMinute(1)
                    ->by('email:'.hash('sha256', $normalizedEmail)),

                Limit::perHour(5)
                    ->by('hourly-email:'.hash('sha256', $normalizedEmail)),
            ];
        });

        RateLimiter::for('password-reset-submit', function (Request $request) {
            $email = $request->input('email');

            $normalizedEmail = is_string($email)
                ? mb_strtolower(trim($email))
                : '';

            return [
                Limit::perMinute(10)
                    ->by('ip:'.$request->ip()),

                Limit::perMinute(5)
                    ->by('email:'.hash('sha256', $normalizedEmail)),
            ];
        });
    }
}
