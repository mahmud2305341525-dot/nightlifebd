<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffAuthorizationService
{
    /**
     * Enforce role hierarchy, self-targeting restrictions, protected admin guards,
     * and last-active-super-admin invariants before banning or suspending a user.
     */
    public function assertCanBanOrSuspend(User $actor, User $target, bool $forbidSelfWith403 = true): void
    {
        if (! $actor->isStaff()) {
            abort(403, __('Unauthorized staff action.'));
        }

        if ($actor->id === $target->id) {
            abort($forbidSelfWith403 ? 403 : 422, __('You cannot ban or suspend your own account.'));
        }

        // Only a super_admin may moderate another staff member (super_admin or safety_admin).
        if (! $actor->hasRole('super_admin') && $target->isStaff()) {
            abort(403, __('Only a super administrator may ban or suspend staff accounts.'));
        }

        if ($target->admin_managed) {
            abort(422, __('Environment-managed administrators cannot be banned or suspended.'));
        }

        if ($target->hasRole('super_admin') && ! $target->is_banned) {
            if (! $this->hasAnotherActiveSuperAdmin($target->id)) {
                abort(422, __('The last active super administrator cannot be banned or suspended.'));
            }
        }
    }

    /**
     * Enforce staff hierarchy and self-review rules for owner approval/rejection.
     */
    public function assertCanReviewOwner(User $actor, User $target, bool $requireNotBanned = false): void
    {
        if (! $actor->isStaff()) {
            abort(403, __('Unauthorized staff action.'));
        }

        if ($actor->id === $target->id) {
            abort(403, __('You cannot approve or reject your own owner profile.'));
        }

        if (! $actor->hasRole('super_admin') && $target->isStaff()) {
            abort(403, __('Only a super administrator may modify staff owner profiles.'));
        }

        if ($requireNotBanned && $target->is_banned) {
            abort(422, __('Cannot approve a banned or suspended account.'));
        }
    }

    /**
     * Lock all super_admin user rows in deterministic ascending ID order to prevent concurrent
     * cross-target demotion races and deadlocks on InnoDB/PostgreSQL.
     */
    public function lockActiveSuperAdmins(): void
    {
        User::role('super_admin')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'is_banned']);
    }

    /**
     * Verify that at least one other unbanned super_admin remains before demoting or deleting a super_admin.
     */
    public function assertAnotherActiveSuperAdminRemains(User $target): void
    {
        if (! $target->hasRole('super_admin') || $target->is_banned) {
            return;
        }

        if (! $this->hasAnotherActiveSuperAdmin($target->id)) {
            abort(422, __('The last active super administrator cannot be demoted or removed.'));
        }
    }

    public function hasAnotherActiveSuperAdmin(int $excludingUserId): bool
    {
        return User::role('super_admin')
            ->where('is_banned', false)
            ->whereKeyNot($excludingUserId)
            ->lockForUpdate()
            ->exists();
    }

    public function revokeSessions(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }
}
