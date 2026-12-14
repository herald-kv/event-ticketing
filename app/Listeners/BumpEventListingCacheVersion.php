<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\EventPublished;
use App\Events\EventUpdated;
use App\Services\EventListingService;

final class BumpEventListingCacheVersion
{
    public function __construct(private readonly EventListingService $listing) {}

    public function handle(EventPublished|EventUpdated $event): void
    {
        $this->listing->bumpVersion();
    }
}
