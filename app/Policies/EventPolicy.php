<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Access\Response;

final class EventPolicy
{
    /**
     * Published events are public. Drafts are visible only to their organiser,
     * and to everyone else they simply do not exist (404, not 403).
     */
    public function view(?User $user, Event $event): Response
    {
        return $event->isPublished() || ($user !== null && $event->isOwnedBy($user))
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Role::Organiser);
    }

    /**
     * Organisers can change only their own events.
     */
    public function update(User $user, Event $event): bool
    {
        return $user->hasRole(Role::Organiser) && $event->isOwnedBy($user);
    }
}
