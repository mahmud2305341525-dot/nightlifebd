<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Report;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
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
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        // Data Privacy & Safety Scoring Integrity:
        // Disassociate and anonymize community reports so that personal user identity is completely removed
        // while vital community incident evidence and venue safety scores remain preserved without foreign key errors.
        Report::where('user_id', $user->id)->update([
            'user_id' => null,
            'is_anonymous' => true,
        ]);

        // Clean up user-specific private data
        $user->emergencyContacts()->delete();
        $user->trips()->delete();

        // Release held event ticket capacity for any active future bookings before user deletion
        foreach ($user->eventBookings()->with(['event', 'ticketTier'])->get() as $booking) {
            if (! $booking->isCancelled() && $booking->event && $booking->event->starts_at->isFuture()) {
                if ($booking->ticketTier) {
                    $tier = $booking->ticketTier;
                    $decrement = min($tier->booked_count, $booking->quantity);
                    if ($decrement > 0) {
                        $tier->decrement('booked_count', $decrement);
                    }
                }
            }
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
