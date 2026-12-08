<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'account_type' => ['sometimes', 'in:user,venue_owner'],
            'business_name' => ['required_if:account_type,venue_owner', 'nullable', 'string', 'max:120'],
            'phone' => ['required_if:account_type,venue_owner', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()-]{7,29}$/'],
            'trade_license_no' => ['nullable', 'string', 'max:60'],
            'business_address' => ['nullable', 'string', 'max:255'],
        ]);
        $accountType = $request->input('account_type', 'user');

        $user = DB::transaction(function () use ($request, $accountType) {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $accountType === 'venue_owner' ? $request->phone : null,
                'password' => Hash::make($request->password),
            ]);
            // Pending venue owner applicants remain regular citizens until administrator approval.
            $user->syncRoles([Role::findOrCreate('user')]);
            if ($accountType === 'venue_owner') {
                $user->ownerProfile()->create([
                    'business_name' => $request->business_name,
                    'phone' => $request->phone,
                    'trade_license_no' => $request->trade_license_no,
                    'business_address' => $request->business_address,
                    'verification_status' => 'pending',
                ]);
            }

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        if ($accountType === 'venue_owner') {
            return redirect(route('dashboard', absolute: false))
                ->with('status', __('Account created. Your venue owner application is pending administrator approval.'));
        }

        return redirect(route('dashboard', absolute: false));
    }
}
