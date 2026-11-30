<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public const ROLES = ['user', 'venue_partner', 'event_organizer', 'safety_admin', 'super_admin'];

    public function index(Request $request)
    {
        $users = User::with('roles')
            ->withCount('reports')
            ->when($request->filled('q'), fn ($q) => $q->where(function ($q) use ($request) {
                $q->where('name', 'like', '%'.$request->q.'%')->orWhere('email', 'like', '%'.$request->q.'%');
            }))
            ->when($request->filled('role'), fn ($q) => $q->role($request->string('role')))
            ->when($request->filled('banned'), fn ($q) => $q->where('is_banned', $request->boolean('banned')))
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.users', ['users' => $users, 'roles' => self::ROLES]);
    }

    public function update(Request $request, User $user)
    {
        $d = $request->validate([
            'role' => ['required', Rule::in(self::ROLES)],
            'is_banned' => ['nullable', 'boolean'],
            'ban_reason' => ['nullable', 'string', 'max:255'],
        ]);
        abort_if($user->id === $request->user()->id, 422, 'You cannot change your own role or ban yourself.');
        abort_if($user->admin_managed, 422, 'Environment-managed administrators cannot be modified from the UI.');

        DB::transaction(function () use ($request, $user, $d) {
            if ($request->boolean('is_banned') && $user->hasRole('super_admin')
                && User::role('super_admin')->whereKeyNot($user->id)->count() === 0) {
                abort(422, 'The last super administrator cannot be banned.');
            }
            if (in_array($d['role'], ['super_admin', 'safety_admin'], true) && $user->hasRole('super_admin') && $d['role'] !== 'super_admin'
                && User::role('super_admin')->whereKeyNot($user->id)->count() === 0) {
                abort(422, 'The last super administrator cannot be demoted.');
            }
            $roles = match ($d['role']) {
                'venue_partner' => ['user', 'venue_partner'],
                'event_organizer' => ['user', 'event_organizer'],
                'safety_admin' => ['safety_admin'],
                'super_admin' => ['super_admin'],
                default => ['user'],
            };
            $user->syncRoles(array_map(fn ($role) => Role::findOrCreate($role), $roles));
            $banned = $request->boolean('is_banned');
            $user->update([
                'is_banned' => $banned,
                'ban_reason' => $banned ? ($d['ban_reason'] ?? null) : null,
            ]);
            AuditLog::record($request->user()->id, 'user.updated', ['user_id' => $user->id, 'role' => $d['role'], 'banned' => $banned]);
        });

        return back()->with('status', __('User updated.'));
    }
}
