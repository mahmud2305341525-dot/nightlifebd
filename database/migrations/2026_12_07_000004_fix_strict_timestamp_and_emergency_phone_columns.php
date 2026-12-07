<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->string('phone', 11)->change();
        });

        Schema::table('vendor_deals', function (Blueprint $table) {
            $table->timestamp('starts_at')->nullable()->change();
            $table->timestamp('ends_at')->nullable()->change();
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
