<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;

/**
 * Per-account service entitlement: device quota and the window in which the
 * account's devices may connect. Kept in one place so every registration and
 * assignment path applies the same rules.
 */
class UserEntitlement
{
    public const DEFAULT_DEVICE_LIMIT = 150;

    /** effective quota — a null/legacy value means the default. */
    public static function deviceLimit(User $user): int
    {
        return max(0, (int) ($user->device_limit ?? self::DEFAULT_DEVICE_LIMIT));
    }

    /** Devices that currently count against the quota (recycled ones do not). */
    public static function deviceCount(User $user): int
    {
        return Device::where('user_id', $user->id)->count();
    }

    /**
     * Why $additional more devices cannot be given to this user, or null when
     * they can. Callers decide how to surface the message.
     */
    public static function assignmentError(User $user, int $additional = 1): ?string
    {
        if ($additional <= 0) {
            return null;
        }

        if (self::deviceCount($user) + $additional > self::deviceLimit($user)) {
            return __('messages.device_limit_reached', ['limit' => self::deviceLimit($user)]);
        }

        return null;
    }

    /** Is the account currently inside its service window? Admins are exempt. */
    public static function canConnect(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        if ($user->valid_from !== null && $user->valid_from->gt(now())) {
            return false;
        }

        if ($user->valid_until !== null && $user->valid_until->lte(now())) {
            return false;
        }

        return true;
    }
}
