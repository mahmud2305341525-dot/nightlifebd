<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('stall_name', 120);
            $table->string('vendor_type', 40);
            $table->string('phone', 30);
            $table->string('service_area', 100);
            $table->text('description')->nullable();
            $table->string('stall_photo_path')->nullable();
            $table->string('verification_status', 20)->default('pending');
            $table->json('safety_badges')->nullable();
            $table->boolean('is_live')->default(false);
            $table->decimal('live_lat', 10, 7)->nullable();
            $table->decimal('live_lng', 10, 7)->nullable();
            $table->string('live_area_label', 100)->nullable();
            $table->string('live_crowd_level', 20)->nullable();
            $table->timestamp('live_started_at')->nullable();
            $table->timestamp('live_until')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['verification_status', 'is_live', 'live_until'], 'vendor_profiles_live_lookup_idx');
        });

        Schema::create('vendor_menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('category', 60)->nullable();
            $table->unsignedInteger('price_bdt');
            $table->boolean('is_available')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['vendor_profile_id', 'is_available', 'sort_order'], 'vendor_menu_items_listing_idx');
        });

        Schema::create('vendor_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('hygiene_rating');
            $table->unsignedTinyInteger('safety_rating');
            $table->string('comment', 500)->nullable();
            $table->timestamps();

            $table->unique(['vendor_profile_id', 'user_id']);
        });

        Schema::create('vendor_deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('description', 255)->nullable();
            $table->string('discount_label', 60);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('max_claims')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['vendor_profile_id', 'is_active', 'ends_at'], 'vendor_deals_active_idx');
        });

        Schema::create('vendor_deal_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_deal_id')->constrained('vendor_deals')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('claim_code', 24)->unique();
            $table->string('status', 20)->default('claimed');
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamps();

            $table->unique(['vendor_deal_id', 'user_id']);
        });

        Schema::create('event_vendor_booths', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
            $table->string('booth_label', 60)->nullable();
            $table->unsignedInteger('fee_bdt')->default(0);
            $table->string('status', 20)->default('pending');
            $table->string('pass_code', 32)->unique();
            $table->string('payment_reference', 64)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'vendor_profile_id']);
        });

        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'vendor_booth_slots')) {
                $table->unsignedInteger('vendor_booth_slots')->default(0);
            }
            if (! Schema::hasColumn('events', 'vendor_booth_fee_bdt')) {
                $table->unsignedInteger('vendor_booth_fee_bdt')->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['vendor_booth_slots', 'vendor_booth_fee_bdt'],
                fn ($col) => Schema::hasColumn('events', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::dropIfExists('event_vendor_booths');
        Schema::dropIfExists('vendor_deal_claims');
        Schema::dropIfExists('vendor_deals');
        Schema::dropIfExists('vendor_reviews');
        Schema::dropIfExists('vendor_menu_items');
        Schema::dropIfExists('vendor_profiles');
    }
};
