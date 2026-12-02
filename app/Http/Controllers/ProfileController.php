<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\AlertDelivery;
use App\Models\AuditLog;
use App\Models\EventBooking;
use App\Models\Report;
use App\Models\SosRequest;
use App\Services\StaffAuthorizationService;
use App\Support\PublicCatalogCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $ownerData = [];
        if ($request->user()->isVenueOwner()) {
            $ownerData = $request->validate([
                'business_name' => ['required', 'string', 'max:120'],
                'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/'],
                'trade_license_no' => ['nullable', 'string', 'max:60'],
                'business_address' => ['nullable', 'string', 'max:255'],
            ]);
        }
        DB::transaction(function () use ($request, $ownerData) {
            $request->user()->fill($request->safe()->except(array_keys($ownerData)));
            $request->user()->is_adult_confirmed = $request->boolean('is_adult_confirmed');
            if ($request->user()->isDirty('email')) {
                $request->user()->email_verified_at = null;
            }
            $request->user()->save();
            if ($request->user()->isVenueOwner()) {
                $request->user()->ownerProfile()->updateOrCreate(['user_id' => $request->user()->id], $ownerData);
            }
        });

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, StaffAuthorizationService $staffAuth): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $userId = $user->id;

        abort_if($user->admin_managed, 422, 'Environment-managed administrators cannot delete their account.');
        $staffAuth->assertAnotherActiveSuperAdminRemains($user);

        // Logout before deleting the model so SessionGuard remember-token cycling cannot re-insert $user.
        Auth::logout();

        DB::transaction(function () use ($user, $userId) {
            // Anonymize community reports while preserving incident evidence and safety scores.
            $anonymizedReports = Report::where('user_id', $userId)->update([
                'user_id' => null,
                'is_anonymous' => true,
            ]);

            // Remove transient private safety/location/contact data.
            $user->emergencyContacts()->delete();
            $user->trips()->delete();
            $user->safetyTimers()->delete();
            $user->eventNotifications()->delete();
            SosRequest::where('user_id', $userId)->delete();
            AlertDelivery::where('user_id', $userId)->delete();

            // Release held seats for active upcoming bookings and preserve financial + payment records anonymously.
            $bookings = $user->eventBookings()->with(['event', 'ticketTier'])->get();
            foreach ($bookings as $booking) {
                if (! $booking->isCancelled() && $booking->event && $booking->event->starts_at->isFuture()) {
                    if ($booking->ticketTier) {
                        $tier = $booking->ticketTier;
                        $decrement = min($tier->booked_count, $booking->quantity);
                        if ($decrement > 0) {
                            $tier->decrement('booked_count', $decrement);
                        }
                    }
                    $booking->update(['status' => 'cancelled']);
                }
            }

            // Disassociate financial booking & payment_event audit history from deleted user instead of cascading deletion.
            $preservedBookings = EventBooking::where('user_id', $userId)->update(['user_id' => null]);

            AuditLog::record(null, 'user.account_deleted', [
                'anonymized_reports' => $anonymizedReports,
                'preserved_bookings' => $preservedBookings,
            ]);

            if ($anonymizedReports > 0) {
                DB::afterCommit(fn () => PublicCatalogCache::forgetReports());
            }

            $user->delete();
        }, 3);

        Storage::disk('local')->deleteDirectory("private_exports/{$userId}");

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
