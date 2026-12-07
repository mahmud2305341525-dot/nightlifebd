<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_pings', function (Blueprint $table) {
            if (! Schema::hasIndex('trip_pings', 'trip_pings_trip_id_id_index')) {
                $table->index(['trip_id', 'id'], 'trip_pings_trip_id_id_index');
            }
        });

        Schema::table('event_ticket_tiers', function (Blueprint $table) {
            if (! Schema::hasIndex('event_ticket_tiers', 'event_ticket_tiers_event_id_index')) {
                $table->index('event_id', 'event_ticket_tiers_event_id_index');
            }
        });

        Schema::table('safety_timers', function (Blueprint $table) {
            if (! Schema::hasIndex('safety_timers', 'safety_timers_user_active_due_idx')) {
                $table->index(['user_id', 'confirmed_at', 'alerted_at', 'due_at'], 'safety_timers_user_active_due_idx');
            }
            if (! Schema::hasIndex('safety_timers', 'safety_timers_due_pending_idx')) {
                $table->index(['confirmed_at', 'alerted_at', 'due_at'], 'safety_timers_due_pending_idx');
            }
        });

        Schema::table('report_photos', function (Blueprint $table) {
            if (! Schema::hasIndex('report_photos', 'report_photos_report_public_idx')) {
                $table->index(['report_id', 'is_public'], 'report_photos_report_public_idx');
            }
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            if (! Schema::hasIndex('audit_logs', 'audit_logs_created_at_index')) {
                $table->index('created_at', 'audit_logs_created_at_index');
            }
            if (! Schema::hasIndex('audit_logs', 'audit_logs_user_created_idx')) {
                $table->index(['user_id', 'created_at'], 'audit_logs_user_created_idx');
            }
        });

        Schema::table('alert_deliveries', function (Blueprint $table) {
            if (! Schema::hasIndex('alert_deliveries', 'alert_deliveries_created_at_index')) {
                $table->index('created_at', 'alert_deliveries_created_at_index');
            }
            if (! Schema::hasIndex('alert_deliveries', 'alert_deliveries_user_created_idx')) {
                $table->index(['user_id', 'created_at'], 'alert_deliveries_user_created_idx');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasIndex('events', 'events_status_ends_starts_idx')) {
                $table->index(['status', 'ends_at', 'starts_at'], 'events_status_ends_starts_idx');
            }
        });

        Schema::table('reports', function (Blueprint $table) {
            if (! Schema::hasIndex('reports', 'reports_user_status_created_idx')) {
                $table->index(['user_id', 'status', 'created_at'], 'reports_user_status_created_idx');
            }
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('trip_pings', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('trip_pings', 'trip_pings_trip_id_foreign')) {
                $table->index('trip_id', 'trip_pings_trip_id_foreign');
            }
            if (Schema::hasIndex('trip_pings', 'trip_pings_trip_id_id_index')) {
                $table->dropIndex('trip_pings_trip_id_id_index');
            }
        });

        Schema::table('event_ticket_tiers', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('event_ticket_tiers', 'event_ticket_tiers_event_id_foreign')) {
                $table->index('event_id', 'event_ticket_tiers_event_id_foreign');
            }
            if (Schema::hasIndex('event_ticket_tiers', 'event_ticket_tiers_event_id_index')) {
                $table->dropIndex('event_ticket_tiers_event_id_index');
            }
        });

        Schema::table('safety_timers', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('safety_timers', 'safety_timers_user_id_foreign')) {
                $table->index('user_id', 'safety_timers_user_id_foreign');
            }
            if (Schema::hasIndex('safety_timers', 'safety_timers_user_active_due_idx')) {
                $table->dropIndex('safety_timers_user_active_due_idx');
            }
            if (Schema::hasIndex('safety_timers', 'safety_timers_due_pending_idx')) {
                $table->dropIndex('safety_timers_due_pending_idx');
            }
        });

        Schema::table('report_photos', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('report_photos', 'report_photos_report_id_foreign')) {
                $table->index('report_id', 'report_photos_report_id_foreign');
            }
            if (Schema::hasIndex('report_photos', 'report_photos_report_public_idx')) {
                $table->dropIndex('report_photos_report_public_idx');
            }
        });

        Schema::table('audit_logs', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('audit_logs', 'audit_logs_user_id_foreign')) {
                $table->index('user_id', 'audit_logs_user_id_foreign');
            }
            if (Schema::hasIndex('audit_logs', 'audit_logs_created_at_index')) {
                $table->dropIndex('audit_logs_created_at_index');
            }
            if (Schema::hasIndex('audit_logs', 'audit_logs_user_created_idx')) {
                $table->dropIndex('audit_logs_user_created_idx');
            }
        });

        Schema::table('alert_deliveries', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('alert_deliveries', 'alert_deliveries_user_id_foreign')) {
                $table->index('user_id', 'alert_deliveries_user_id_foreign');
            }
            if (Schema::hasIndex('alert_deliveries', 'alert_deliveries_created_at_index')) {
                $table->dropIndex('alert_deliveries_created_at_index');
            }
            if (Schema::hasIndex('alert_deliveries', 'alert_deliveries_user_created_idx')) {
                $table->dropIndex('alert_deliveries_user_created_idx');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasIndex('events', 'events_status_ends_starts_idx')) {
                $table->dropIndex('events_status_ends_starts_idx');
            }
        });

        Schema::table('reports', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('reports', 'reports_user_id_foreign')) {
                $table->index('user_id', 'reports_user_id_foreign');
            }
            if (Schema::hasIndex('reports', 'reports_user_status_created_idx')) {
                $table->dropIndex('reports_user_status_created_idx');
            }
        });
    }
};
