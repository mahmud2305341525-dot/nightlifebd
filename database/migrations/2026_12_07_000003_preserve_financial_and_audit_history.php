<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_profiles', 'deleted_at')) {
                $table->softDeletes();
            }

            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['organizer_id']);
            $table->unsignedBigInteger('organizer_id')->nullable()->change();
            $table->foreign('organizer_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('event_ticket_tiers', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->restrictOnDelete();
        });

        Schema::table('event_bookings', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->dropForeign(['ticket_tier_id']);
            $table->foreign('event_id')->references('id')->on('events')->restrictOnDelete();
            $table->foreign('ticket_tier_id')->references('id')->on('event_ticket_tiers')->restrictOnDelete();
        });

        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropForeign(['event_booking_id']);
            $table->foreign('event_booking_id')->references('id')->on('event_bookings')->restrictOnDelete();
        });

        Schema::table('event_vendor_booths', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->dropForeign(['vendor_profile_id']);
            $table->foreign('event_id')->references('id')->on('events')->restrictOnDelete();
            $table->foreign('vendor_profile_id')->references('id')->on('vendor_profiles')->restrictOnDelete();
        });

        Schema::table('vendor_pickup_orders', function (Blueprint $table) {
            $table->dropForeign(['vendor_profile_id']);
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('vendor_profile_id')->references('id')->on('vendor_profiles')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_pickup_orders', function (Blueprint $table) {
            $table->dropForeign(['vendor_profile_id']);
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('vendor_profile_id')->references('id')->on('vendor_profiles')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('event_vendor_booths', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->dropForeign(['vendor_profile_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
            $table->foreign('vendor_profile_id')->references('id')->on('vendor_profiles')->cascadeOnDelete();
        });

        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropForeign(['event_booking_id']);
            $table->foreign('event_booking_id')->references('id')->on('event_bookings')->cascadeOnDelete();
        });

        Schema::table('event_bookings', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->dropForeign(['ticket_tier_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
            $table->foreign('ticket_tier_id')->references('id')->on('event_ticket_tiers')->cascadeOnDelete();
        });

        Schema::table('event_ticket_tiers', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['organizer_id']);
            $table->unsignedBigInteger('organizer_id')->nullable(false)->change();
            $table->foreign('organizer_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            if (Schema::hasColumn('vendor_profiles', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
