<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_profiles', 'accepts_bangla_qr')) {
                $table->boolean('accepts_bangla_qr')->default(false);
            }
            if (! Schema::hasColumn('vendor_profiles', 'bangla_qr_image_path')) {
                $table->string('bangla_qr_image_path')->nullable();
            }
            if (! Schema::hasColumn('vendor_profiles', 'bangla_qr_merchant_label')) {
                $table->string('bangla_qr_merchant_label', 120)->nullable();
            }
        });

        Schema::create('vendor_pickup_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_code', 24)->unique();
            $table->json('items_json');
            $table->unsignedInteger('total_bdt');
            $table->string('payment_method', 24)->default('pay_at_stall');
            $table->string('status', 24)->default('queued');
            $table->unsignedSmallInteger('estimated_minutes')->nullable();
            $table->string('notes', 200)->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamps();

            $table->index(['vendor_profile_id', 'status', 'created_at'], 'vendor_pickup_orders_queue_idx');
            $table->index(['user_id', 'created_at'], 'vendor_pickup_orders_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_pickup_orders');

        Schema::table('vendor_profiles', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['accepts_bangla_qr', 'bangla_qr_image_path', 'bangla_qr_merchant_label'],
                fn ($col) => Schema::hasColumn('vendor_profiles', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
