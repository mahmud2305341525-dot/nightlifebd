<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\StaffAuthorizationService;
use App\Support\PortableQuery;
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
            ->when($request->filled('q'), fn ($q) => $q->where(function ($sub) use ($request) {
                $term = trim((string) $request->q);
                PortableQuery::whereContains($sub, 'name', $term);
                PortableQuery::orWhereContains($sub, 'email', $term);
            }))
            ->when($request->filled('role'), fn ($q) => $q->role($request->string('role')))
            ->when($request->filled('banned'), fn ($q) => $q->where('is_banned', $request->boolean('banned')))
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.users', ['users' => $users, 'roles' => self::ROLES]);
    }

    public function update(Request $request, User $user, StaffAuthorizationService $staffAuth)
    {
        $d = $request->validate([
            'role' => ['required', Rule::in(self::ROLES)],
            'is_banned' => ['nullable', 'boolean'],
            'ban_reason' => ['nullable', 'string', 'max:255'],
        ]);
        abort_if($user->id === $request->user()->id, 422, 'You cannot change your own role or ban yourself.');
        abort_if($user->admin_managed, 422, 'Environment-managed administrators cannot be modified from the UI.');

        DB::transaction(function () use ($request, $user, $d, $staffAuth) {
            // Lock all super_admin rows in ascending ID order before mutating privileges to prevent concurrent bypass/deadlock.
            $staffAuth->lockActiveSuperAdmins();

            $actor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->hasRole('super_admin') && ! $actor->is_banned, 403);

            $target = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($request->boolean('is_banned')) {
                $staffAuth->assertCanBanOrSuspend($actor, $target, false);
            }

            if ($d['role'] !== 'super_admin') {
                $staffAuth->assertAnotherActiveSuperAdminRemains($target);
            }

            $roles = match ($d['role']) {
                'venue_partner' => ['user', 'venue_partner'],
                'event_organizer' => ['event_organizer'],
                'safety_admin' => ['safety_admin'],
                'super_admin' => ['super_admin'],
                default => ['user'],
            };
            $target->syncRoles(array_map(fn ($role) => Role::findOrCreate($role), $roles));
            $banned = $request->boolean('is_banned');
            $target->forceFill([
                'is_banned' => $banned,
                'ban_reason' => $banned ? ($d['ban_reason'] ?? null) : null,
            ])->save();

            if ($banned) {
                $staffAuth->revokeSessions($target);
            }

            AuditLog::record($request->user()->id, 'user.updated', ['user_id' => $target->id, 'role' => $d['role'], 'banned' => $banned]);
        }, 3);

        return back()->with('status', __('User updated.'));
    }
}
