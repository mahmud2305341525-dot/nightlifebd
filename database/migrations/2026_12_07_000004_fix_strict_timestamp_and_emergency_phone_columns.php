<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Convert critical expiry/deadline columns from implicit-ON-UPDATE TIMESTAMP to explicit DATETIME
        // so updates (e.g. trip view_count increment, ping update, SOS completion) never overwrite TTLs.
        Schema::table('trips', function (Blueprint $table) {
            $table->dateTime('expires_at')->change();
        });

        Schema::table('safety_timers', function (Blueprint $table) {
            $table->dateTime('due_at')->change();
        });

        Schema::table('sos_requests', function (Blueprint $table) {
            $table->dateTime('expires_at')->change();
        });

        Schema::table('vendor_deals', function (Blueprint $table) {
            $table->dateTime('starts_at')->change();
            $table->dateTime('ends_at')->change();
        });

        // Align emergency_contacts.phone with E.164 Bangladesh numbers (+8801XXXXXXXXX) and users/vendor_profiles.phone.
        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->string('phone', 30)->change();
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $lengthExpr = $driver === 'sqlite' ? 'LENGTH(phone) > 11' : 'CHAR_LENGTH(phone) > 11';

        // Check all preconditions before executing any DDL so failed rollbacks leave every table untouched.
        $longPhoneCount = DB::table('emergency_contacts')
            ->whereNotNull('phone')
            ->whereRaw($lengthExpr)
            ->count();

        if ($longPhoneCount > 0) {
            throw new RuntimeException(
                "Cannot roll back migration 2026_12_07_000004: {$longPhoneCount} emergency_contacts row(s) have phone numbers exceeding 11 characters. Clean up or archive those records explicitly before rolling back."
            );
        }

        $nullDealDates = DB::table('vendor_deals')
            ->where(function ($query) {
                $query->whereNull('starts_at')->orWhereNull('ends_at');
            })
            ->count();

        if ($nullDealDates > 0) {
            throw new RuntimeException(
                "Cannot roll back migration 2026_12_07_000004: {$nullDealDates} vendor_deals row(s) have NULL starts_at or ends_at values that cannot satisfy NOT NULL."
            );
        }

        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->string('phone', 11)->change();
        });

        // Preserve original NOT NULL DATETIME definition from 2026_12_06_000003 without introducing NULLs or TIMESTAMP 1067 errors.
        Schema::table('vendor_deals', function (Blueprint $table) {
            $table->dateTime('starts_at')->nullable(false)->change();
            $table->dateTime('ends_at')->nullable(false)->change();
        });

        Schema::table('sos_requests', function (Blueprint $table) {
            $table->timestamp('expires_at')->change();
        });

        Schema::table('safety_timers', function (Blueprint $table) {
            $table->timestamp('due_at')->change();
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->timestamp('expires_at')->change();
        });
    }
};
