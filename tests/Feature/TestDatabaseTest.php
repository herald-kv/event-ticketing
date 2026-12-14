<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('runs the test suite against MySQL, never SQLite', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('testing');
});
