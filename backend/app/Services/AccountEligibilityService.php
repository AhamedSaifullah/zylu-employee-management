<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;

class AccountEligibilityService
{
    /**
     * Check an identity just read from the database and load its current profile for serialization.
     */
    public function allows(User $user): bool
    {
        $storedRole = $user->getRawOriginal('role');
        $role = is_string($storedRole) ? UserRole::tryFrom($storedRole) : null;

        if ($role === null || ! is_int($user->getKey()) || $user->getKey() < 1) {
            return false;
        }

        $profiles = $user->employee()->withTrashed()->limit(2)->get();
        if ($role === UserRole::SuperAdmin) {
            if ($profiles->isNotEmpty()) {
                return false;
            }

            $user->setRelation('employee', null);

            return true;
        }

        $profile = $profiles->first();
        if ($profiles->count() !== 1
            || $profile->getRawOriginal('deleted_at') !== null
            || ! in_array($profile->getRawOriginal('is_active'), [1, true], true)) {
            return false;
        }

        $user->setRelation('employee', $profile);

        return true;
    }
}
