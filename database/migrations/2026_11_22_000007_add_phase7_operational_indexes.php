<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->index(['status', 'incident_time'], 'reports_status_incident_idx');
            $table->index(['lat', 'lng', 'incident_time'], 'reports_geo_time_idx');
        });
        Schema::table('safe_havens', function (Blueprint $table) {
            $table->index(['lat', 'lng', 'type'], 'havens_geo_type_idx');
        });
        Schema::table('trips', function (Blueprint $table) {
            $table->index(['user_id', 'expires_at', 'ended_at'], 'trips_active_user_idx');
        });
        Schema::table('dark_spots', function (Blueprint $table) {
            $table->index(['lat', 'lng', 'status'], 'dark_spots_geo_status_idx');
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('dark_spots', function (Blueprint $table) {
            if (Schema::hasIndex('dark_spots', 'dark_spots_geo_status_idx')) {
                $table->dropIndex('dark_spots_geo_status_idx');
            }
        });
        Schema::table('trips', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('trips', 'trips_user_id_foreign')) {
                $table->index('user_id', 'trips_user_id_foreign');
            }
            if (Schema::hasIndex('trips', 'trips_active_user_idx')) {
                $table->dropIndex('trips_active_user_idx');
            }
        });
        Schema::table('safe_havens', function (Blueprint $table) {
            if (Schema::hasIndex('safe_havens', 'havens_geo_type_idx')) {
                $table->dropIndex('havens_geo_type_idx');
            }
        });
        Schema::table('reports', function (Blueprint $table) {
            if (Schema::hasIndex('reports', 'reports_status_incident_idx')) {
                $table->dropIndex('reports_status_incident_idx');
            }
            if (Schema::hasIndex('reports', 'reports_geo_time_idx')) {
                $table->dropIndex('reports_geo_time_idx');
            }
        });
    }
};
