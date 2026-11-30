<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminBootstrap
{
    public function sync(): ?User
    {
        $admin = config('nightlife.admin', []);
        $name = trim((string) ($admin['name'] ?? 'NightLifeBD Admin'));
        $email = strtolower(trim((string) ($admin['email'] ?? '')));
        $password = (string) ($admin['password'] ?? '');

        if ($email === '' || $password === '') {
            return null;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('ADMIN_EMAIL must be a valid email address.');
        }
        if (app()->environment('production')) {
            if (strlen($password) < 12) {
                throw new RuntimeException('ADMIN_PASSWORD must be at least 12 characters in production.');
            }
            if (in_array($password, ['password', 'ChangeMe-Strong#2026'], true)) {
                throw new RuntimeException('ADMIN_PASSWORD must not use a known default in production.');
            }
        }

        return DB::transaction(function () use ($name, $email, $password) {
            $user = User::firstOrNew(['email' => $email]);
            $user->fill([
                'name' => $name,
                'email_verified_at' => now(),
                'is_adult_confirmed' => true,
                'admin_managed' => true,
                'is_banned' => false,
                'ban_reason' => null,
            ]);
            if (! $user->exists || ! Hash::check($password, (string) $user->password)) {
                $user->forceFill(['password' => Hash::make($password)]);
            }
            $user->save();
            $user->syncRoles(['super_admin']);

            User::where('admin_managed', true)
                ->whereKeyNot($user->getKey())
                ->get()
                ->each(function (User $previous) use ($user) {
                    if (User::role('super_admin')->whereKeyNot($previous->getKey())->exists()) {
                        $previous->forceFill(['admin_managed' => false])->save();
                        $previous->syncRoles(['user']);
                        AuditLog::record($user->id, 'env_admin.changed', [
                            'previous_admin_id' => $previous->id,
                            'new_admin_id' => $user->id,
                        ]);
                    }
                });

            return $user;
        });
    }
}
