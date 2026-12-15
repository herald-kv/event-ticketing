<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\EnvironmentValidator;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureModels();
        $this->configureRateLimiting();
        $this->configureApiDocs();
        $this->validateEnvironment();
    }

    /**
     * OpenAPI docs (Scramble) at /docs/api: Sanctum bearer auth on every endpoint
     * except those marked @unauthenticated; the local-only demo helpers are hidden.
     */
    private function configureApiDocs(): void
    {
        Scramble::configure()
            ->routes(fn (Route $route): bool => Str::startsWith($route->uri, 'api/v1/')
                && ! Str::startsWith($route->uri, 'api/v1/demo/'))
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
            });
    }

    /**
     * Development safeguards: N+1 queries, silently dropped attributes and typos
     * in attribute names throw instead of passing unnoticed.
     */
    private function configureModels(): void
    {
        $strict = ! $this->app->isProduction();

        Model::preventLazyLoading($strict);
        Model::preventSilentlyDiscardingAttributes($strict);
        Model::preventAccessingMissingAttributes($strict);
    }

    private function configureRateLimiting(): void
    {
        // Brute-force protection: per email AND per IP.
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(5)->by('login:email:'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by('login:ip:'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request): Limit => Limit::perMinute(10)->by('register:'.$request->ip()));

        RateLimiter::for('bookings', fn (Request $request): Limit => Limit::perMinute(30)
            ->by('bookings:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('public', fn (Request $request): Limit => Limit::perMinute(60)->by('public:'.$request->ip()));

        RateLimiter::for('webhooks', fn (Request $request): Limit => Limit::perMinute(300)->by('webhooks:'.$request->ip()));
    }

    private function validateEnvironment(): void
    {
        if ($this->app->environment('testing')) {
            return;
        }

        $validator = $this->app->make(EnvironmentValidator::class);
        $argv = $_SERVER['argv'] ?? [];
        $command = is_array($argv) && isset($argv[1]) && is_string($argv[1]) ? $argv[1] : null;

        if ($validator->shouldValidate($this->app->runningInConsole(), $command)) {
            $validator->assertValid();
        }
    }
}
