<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_notifications', function (Blueprint $table) {
            $table->unique(['event_id', 'user_id'], 'event_notifications_event_id_user_id_unique');
        });

        $existing = array_column(Schema::getIndexes('venues'), 'name');
        if (! in_array('venues_status_geo_idx', $existing, true)) {
            Schema::table('venues', function (Blueprint $table) {
                $table->index(['status', 'lat', 'lng'], 'venues_status_geo_idx');
            });
        }
    }

    public function down(): void
    {
        $existing = array_column(Schema::getIndexes('venues'), 'name');
        if (in_array('venues_status_geo_idx', $existing, true)) {
            Schema::table('venues', function (Blueprint $table) {
                $table->dropIndex('venues_status_geo_idx');
            });
        }

        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('event_notifications', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('event_notifications', 'event_notifications_event_id_foreign')) {
                $table->index('event_id', 'event_notifications_event_id_foreign');
            }
            if (Schema::hasIndex('event_notifications', 'event_notifications_event_id_user_id_unique')) {
                $table->dropUnique('event_notifications_event_id_user_id_unique');
            }
        });
    }
};
