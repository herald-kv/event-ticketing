<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\EnvironmentValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureModels();
        $this->validateEnvironment();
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
