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
                'password' => Hash::make($request->password),
            ]);
            $roles = $accountType === 'venue_owner' ? ['user', 'venue_partner'] : ['user'];
            $user->syncRoles(array_map(fn ($role) => Role::findOrCreate($role), $roles));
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

        return redirect(route($accountType === 'venue_owner' ? 'partner.dashboard' : 'dashboard', absolute: false));
    }
}
