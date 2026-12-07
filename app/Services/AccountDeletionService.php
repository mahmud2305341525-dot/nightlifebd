<?php

namespace App\Services;

use App\Models\AlertDelivery;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventTicketTier;
use App\Models\Report;
use App\Models\SosRequest;
use App\Models\User;
use App\Models\VendorPickupOrder;
use App\Models\VendorProfile;
use App\Models\VenueClaim;
use App\Support\PublicCatalogCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AccountDeletionService
{
    public function __construct(private StaffAuthorizationService $staffAuth) {}

    /**
     * Anonymize or remove a user account safely while preserving financial, moderation,
     * and audit history and preventing race conditions on shared ticket tier capacity.
     */
    public function deleteAccount(User $user, ?Request $request = null): void
    {
        $userId = (int) $user->id;

        abort_if($user->admin_managed, 422, 'Environment-managed administrators cannot delete their account.');
        $this->staffAuth->assertAnotherActiveSuperAdminRemains($user);

        // Logout before deleting the model so SessionGuard remember-token cycling cannot re-insert $user.
        if (Auth::check() && (int) Auth::id() === $userId) {
            Auth::logout();
        }

        $claimEvidencePaths = [];

        DB::transaction(function () use ($userId, &$claimEvidencePaths) {
            $lockedUser = User::whereKey($userId)->lockForUpdate()->first();
            if (! $lockedUser) {
                return;
            }

            // Anonymize community reports (including soft-deleted reports) so duplicate_of FKs stay intact.
            $anonymizedReports = Report::withTrashed()
                ->where('user_id', $userId)
                ->update([
                    'user_id' => null,
                    'is_anonymous' => true,
                ]);

            // Collect private claim evidence paths before cascade-deleting user claim rows.
            $claimEvidencePaths = VenueClaim::where('user_id', $userId)
                ->whereNotNull('evidence_path')
                ->pluck('evidence_path')
                ->all();

            // Remove transient private safety/location/contact data.
            $lockedUser->emergencyContacts()->delete();
            $lockedUser->trips()->delete();
            $lockedUser->safetyTimers()->delete();
            $lockedUser->eventNotifications()->delete();
            SosRequest::where('user_id', $userId)->delete();
            AlertDelivery::where('user_id', $userId)->delete();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $userId)->delete();
            }

            // Release held seats for active upcoming bookings using tier row locks (deterministic order).
            $bookings = EventBooking::where('user_id', $userId)
                ->with('event')
                ->orderBy('ticket_tier_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($bookings as $booking) {
                if (! $booking->isCancelled() && $booking->event && $booking->event->starts_at && $booking->event->starts_at->isFuture()) {
                    if ($booking->ticket_tier_id) {
                        $lockedTier = EventTicketTier::whereKey($booking->ticket_tier_id)->lockForUpdate()->first();
                        if ($lockedTier) {
                            $decrement = min((int) $lockedTier->booked_count, (int) $booking->quantity);
                            if ($decrement > 0) {
                                $lockedTier->decrement('booked_count', $decrement);
                            }
                        }
                    }
                    $booking->update(['status' => 'cancelled']);
                }
            }

            // Disassociate financial booking, event organizer, and pickup queue records anonymously.
            $preservedBookings = EventBooking::where('user_id', $userId)->update(['user_id' => null]);
            $preservedEvents = Event::withTrashed()->where('organizer_id', $userId)->update(['organizer_id' => null]);
            $preservedPickups = VendorPickupOrder::where('user_id', $userId)->update(['user_id' => null]);

            // Archive linked vendor stall profile via soft-delete so booth fees, payments, and pickup tokens survive.
            $archivedVendor = 0;
            $vendorProfile = VendorProfile::where('user_id', $userId)->lockForUpdate()->first();
            if ($vendorProfile) {
                $vendorProfile->forceFill([
                    'user_id' => null,
                    'is_live' => false,
                    'live_until' => null,
                ])->save();
                $vendorProfile->delete();
                $archivedVendor = 1;
            }

            AuditLog::record(null, 'user.account_deleted', [
                'anonymized_reports' => $anonymizedReports,
                'preserved_bookings' => $preservedBookings,
                'preserved_events' => $preservedEvents,
                'preserved_pickups' => $preservedPickups,
                'archived_vendor' => $archivedVendor,
            ]);

            if ($anonymizedReports > 0) {
                DB::afterCommit(fn () => PublicCatalogCache::forgetReports());
            }

            if ($archivedVendor > 0) {
                DB::afterCommit(fn () => PublicCatalogCache::forgetHeatmap());
            }

            $lockedUser->forceFill(['remember_token' => null])->save();
            $lockedUser->delete();
        }, 3);

        $privateDisk = Storage::disk(config('filesystems.disks.private_uploads.driver') === 's3' ? 'private_uploads' : 'local');
        $privateDisk->deleteDirectory("private_exports/{$userId}");
        foreach ($claimEvidencePaths as $evidencePath) {
            if (! is_string($evidencePath) || $evidencePath === '') {
                continue;
            }
            if ($privateDisk->exists($evidencePath)) {
                $privateDisk->delete($evidencePath);
            } elseif (Storage::disk('local')->exists($evidencePath)) {
                Storage::disk('local')->delete($evidencePath);
            }
        }

        if ($request && $request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
