<?php

namespace App\Policies;

use App\Models\User;

/**
 * Captain stations are only listed and removed here; they are marked from the
 * cashier screen, never created in the admin panel.
 */
class CaptainDevicePolicy
{
    private const PERMISSION = 'captain.manage_devices';

    public function viewAny(User $user): bool
    {
        return $user->can(self::PERMISSION);
    }

    public function view(User $user, mixed $model): bool
    {
        return $user->can(self::PERMISSION);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, mixed $model): bool
    {
        return false;
    }

    public function delete(User $user, mixed $model): bool
    {
        return $user->can(self::PERMISSION);
    }

    public function deleteAny(User $user): bool
    {
        return $user->can(self::PERMISSION);
    }
}
