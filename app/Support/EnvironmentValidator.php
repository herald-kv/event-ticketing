<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Fails fast when configuration the app cannot run safely without is missing.
 * Only names are reported, never values, so secrets do not leak into logs.
 */
final class EnvironmentValidator
{
    /**
     * Config keys that must be non-empty, mapped to the env variable that sets them.
     *
     * @var array<string, string>
     */
    private const array REQUIRED = [
        'app.key' => 'APP_KEY',
        'database.connections.pgsql.host' => 'DB_HOST',
        'database.connections.pgsql.database' => 'DB_DATABASE',
        'database.connections.pgsql.username' => 'DB_USERNAME',
        'database.redis.default.host' => 'REDIS_HOST',
        'services.payments.webhook_secret' => 'PAYMENT_WEBHOOK_SECRET',
    ];

    /**
     * Commands that serve traffic or process work: these must not start misconfigured.
     *
     * @var list<string>
     */
    private const array GUARDED_COMMANDS = [
        'queue:work',
        'queue:listen',
        'schedule:run',
        'schedule:work',
    ];

    /**
     * @return list<string> names of the missing env variables
     */
    public function missing(): array
    {
        $missing = [];

        foreach (self::REQUIRED as $configKey => $envName) {
            $value = config($configKey);

            if ($value === null || $value === '') {
                $missing[] = $envName;
            }
        }

        return $missing;
    }

    public function shouldValidate(bool $runningInConsole, ?string $command): bool
    {
        if (! $runningInConsole) {
            return true;
        }

        return in_array($command, self::GUARDED_COMMANDS, true);
    }

    public function assertValid(): void
    {
        $missing = $this->missing();

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing required environment variables: '.implode(', ', $missing),
            );
        }
    }
}
