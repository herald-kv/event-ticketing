<?php

declare(strict_types=1);

return [
    /*
     * The demo console (/demo) and its helper endpoints (/api/v1/demo/*).
     * Off unless explicitly enabled, and always off in production.
     */
    'enabled' => (bool) env('DEMO_CONSOLE_ENABLED', false),

    'mailpit_url' => env('DEMO_MAILPIT_URL', 'http://localhost:8025'),
];
