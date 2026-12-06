<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_profiles', 'prep_time_minutes')) {
                $table->unsignedSmallInteger('prep_time_minutes')->default(10)->after('live_crowd_level');
            }
            if (! Schema::hasColumn('vendor_profiles', 'live_announcement')) {
                $table->string('live_announcement', 140)->nullable()->after('prep_time_minutes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['prep_time_minutes', 'live_announcement'],
                fn ($col) => Schema::hasColumn('vendor_profiles', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
