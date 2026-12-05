<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            try {
                DB::statement('ALTER TABLE venues DROP CHECK chk_venues_price_tier');
            } catch (Throwable) {
            }
        }

        Schema::table('venues', function (Blueprint $table) {
            $table->unsignedTinyInteger('price_tier')->nullable()->default(2)->change();

            if (! Schema::hasColumn('venues', 'avg_cost_bdt')) {
                $table->unsignedInteger('avg_cost_bdt')->nullable()->after('price_tier');
            }
            if (! Schema::hasColumn('venues', 'opening_hours')) {
                $table->string('opening_hours', 160)->nullable()->after('closes_at');
            }
            if (! Schema::hasColumn('venues', 'phone')) {
                $table->string('phone', 40)->nullable()->after('area');
            }
            if (! Schema::hasColumn('venues', 'website')) {
                $table->string('website', 255)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('venues', 'cuisine')) {
                $table->string('cuisine', 160)->nullable()->after('vibe_tags');
            }
            if (! Schema::hasColumn('venues', 'external_rating')) {
                $table->decimal('external_rating', 3, 2)->nullable()->after('badge');
            }
            if (! Schema::hasColumn('venues', 'external_rating_count')) {
                $table->unsignedInteger('external_rating_count')->nullable()->after('external_rating');
            }
            if (! Schema::hasColumn('venues', 'external_source_synced_at')) {
                $table->timestamp('external_source_synced_at')->nullable()->after('imported_at');
            }
            if (! Schema::hasColumn('venues', 'google_place_id')) {
                $table->string('google_place_id', 120)->nullable()->index()->after('source_id');
            }
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE venues ADD CONSTRAINT chk_venues_price_tier CHECK (price_tier IS NULL OR (price_tier >= 1 AND price_tier <= 4))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            try {
                DB::statement('ALTER TABLE venues DROP CHECK chk_venues_price_tier');
            } catch (Throwable) {
            }
        }

        Schema::table('venues', function (Blueprint $table) {
            $cols = array_filter([
                'avg_cost_bdt',
                'opening_hours',
                'phone',
                'website',
                'cuisine',
                'external_rating',
                'external_rating_count',
                'external_source_synced_at',
                'google_place_id',
            ], fn (string $c) => Schema::hasColumn('venues', $c));

            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE venues ADD CONSTRAINT chk_venues_price_tier CHECK (price_tier >= 1 AND price_tier <= 3)');
        }
    }
};
