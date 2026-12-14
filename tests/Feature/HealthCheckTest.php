<?php

declare(strict_types=1);

use function Pest\Laravel\get;

it('reports healthy on the health endpoint', function (): void {
    get('/up')->assertOk();
});
