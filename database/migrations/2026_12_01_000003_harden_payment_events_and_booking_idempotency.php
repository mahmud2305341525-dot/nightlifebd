<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('event_bookings', 'event_bookings_idempotency_key_unique')) {
            Schema::table('event_bookings', function (Blueprint $table) {
                $table->dropUnique('event_bookings_idempotency_key_unique');
            });
        }

        Schema::table('event_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('event_bookings', 'request_fingerprint')) {
                $table->string('request_fingerprint', 64)->nullable()->after('idempotency_key');
            }
            if (! Schema::hasColumn('event_bookings', 'refund_reference')) {
                $table->string('refund_reference', 120)->nullable()->after('provider_reference');
            }
            if (! Schema::hasColumn('event_bookings', 'refunded_at')) {
                $table->timestamp('refunded_at')->nullable()->after('webhook_verified_at');
            }

            if (! Schema::hasIndex('event_bookings', 'event_bookings_user_idempotency_unique')) {
                $table->unique(['user_id', 'idempotency_key'], 'event_bookings_user_idempotency_unique');
            }
        });

        Schema::table('payment_events', function (Blueprint $table) {
            if (! Schema::hasColumn('payment_events', 'provider_event_id')) {
                $table->string('provider_event_id', 120)->nullable()->after('provider_reference');
            }
            if (! Schema::hasColumn('payment_events', 'status_reason')) {
                $table->string('status_reason', 255)->nullable()->after('signature_status');
            }

            if (! Schema::hasIndex('payment_events', 'payment_events_provider_event_unique')) {
                $table->unique(['provider', 'provider_event_id'], 'payment_events_provider_event_unique');
            }
            if (! Schema::hasIndex('payment_events', 'payment_events_booking_type_idx')) {
                $table->index(['event_booking_id', 'event_type'], 'payment_events_booking_type_idx');
            }
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('payment_events', function (Blueprint $table) use ($isMySqlFamily) {
            if (Schema::hasIndex('payment_events', 'payment_events_provider_event_unique')) {
                $table->dropUnique('payment_events_provider_event_unique');
            }
            if ($isMySqlFamily && ! Schema::hasIndex('payment_events', 'payment_events_event_booking_id_foreign')) {
                $table->index('event_booking_id', 'payment_events_event_booking_id_foreign');
            }
            if (Schema::hasIndex('payment_events', 'payment_events_booking_type_idx')) {
                $table->dropIndex('payment_events_booking_type_idx');
            }

            $cols = array_values(array_filter(['provider_event_id', 'status_reason'], fn ($c) => Schema::hasColumn('payment_events', $c)));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('event_bookings', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('event_bookings', 'event_bookings_user_id_foreign')) {
                $table->index('user_id', 'event_bookings_user_id_foreign');
            }
            if (Schema::hasIndex('event_bookings', 'event_bookings_user_idempotency_unique')) {
                $table->dropUnique('event_bookings_user_idempotency_unique');
            }

            $cols = array_values(array_filter(['request_fingerprint', 'refund_reference', 'refunded_at'], fn ($c) => Schema::hasColumn('event_bookings', $c)));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        if (! Schema::hasIndex('event_bookings', 'event_bookings_idempotency_key_unique')) {
            Schema::table('event_bookings', function (Blueprint $table) {
                $table->unique('idempotency_key', 'event_bookings_idempotency_key_unique');
            });
        }
    }
};
