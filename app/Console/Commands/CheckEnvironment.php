<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\EnvironmentValidator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:check-env')]
#[Description('Verify that all required environment variables are set')]
final class CheckEnvironment extends Command
{
    public function handle(EnvironmentValidator $validator): int
    {
        $missing = $validator->missing();

        if ($missing !== []) {
            $this->components->error('Missing: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $this->components->info('Environment OK.');

        return self::SUCCESS;
    }
}
