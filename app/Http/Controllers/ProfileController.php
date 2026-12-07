<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\AccountDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        if ($request->user()->isVenueOwner() && ($request->has('business_name') || $request->user()->ownerProfile()->exists())) {
            if ($request->has('business_name')) {
                $ownerData = $request->validate([
                    'business_name' => ['required', 'string', 'max:120'],
                    'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/', 'regex:/^(?:\D*\d){8,}\D*$/'],
                    'trade_license_no' => ['nullable', 'string', 'max:60'],
                    'business_address' => ['nullable', 'string', 'max:255'],
                ]);
            }
        }

        DB::transaction(function () use ($request, $ownerData) {
            $safe = $request->safe()->except(['business_name', 'trade_license_no', 'business_address']);
            $user = $request->user();
            $user->fill($safe);
            if (! $request->has('business_name') || $request->has('is_adult_confirmed')) {
                $user->is_adult_confirmed = $request->boolean('is_adult_confirmed');
            }
            if (isset($ownerData['phone'])) {
                $user->phone = $ownerData['phone'];
            }
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $user->save();

            if ($user->isVenueOwner()) {
                if (! empty($ownerData)) {
                    $user->ownerProfile()->updateOrCreate(['user_id' => $user->id], $ownerData);
                } elseif (array_key_exists('phone', $safe) && filled($safe['phone'])) {
                    $user->ownerProfile()->update(['phone' => $safe['phone']]);
                }
            }
        });

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, AccountDeletionService $deletionService): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $deletionService->deleteAccount($request->user(), $request);

        return Redirect::to('/')->with('nl_clear_client_pii', true);
    }
}
