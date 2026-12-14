<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * A report belongs to the admin who requested it. Other users, including other
 * admins, get 404.
 */
final class ReportExportPolicy
{
    public function view(User $user, ReportExport $report): Response
    {
        return $user->hasRole(Role::Admin) && $report->admin_id === $user->id
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
