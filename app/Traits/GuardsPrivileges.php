<?php

namespace App\Traits;

use App\Models\Role;
use App\Models\User;

/**
 * Keeps the right to manage users, roles or employees from becoming a way to
 * become Administrator.
 */
trait GuardsPrivileges
{
    protected function actorIsAdministrator(): bool
    {
        return auth()->user()?->role?->name === 'Administrator';
    }

    /** Only an Administrator hands out the Administrator role. */
    protected function guardRoleAssignment($roleId): void
    {
        if ($roleId && ! $this->actorIsAdministrator()) {
            abort_if(
                Role::whereKey($roleId)->value('name') === 'Administrator',
                403,
                'Only an Administrator can assign the Administrator role.'
            );
        }
    }

    /** Only an Administrator changes or removes an Administrator's account. */
    protected function guardAccount(?User $user): void
    {
        if ($user?->role?->name === 'Administrator' && ! $this->actorIsAdministrator()) {
            abort(403, 'Only an Administrator can change an Administrator account.');
        }
    }
}
