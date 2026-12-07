<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_vendor_booths', function (Blueprint $table) {
            if (! Schema::hasColumn('event_vendor_booths', 'currency')) {
                $table->string('currency', 3)->default('BDT')->after('fee_bdt');
            }
            if (! Schema::hasColumn('event_vendor_booths', 'payment_status')) {
                $table->string('payment_status', 20)->default('unpaid')->after('currency');
            }
            if (! Schema::hasColumn('event_vendor_booths', 'payment_provider')) {
                $table->string('payment_provider', 30)->nullable()->after('payment_reference');
            }
            if (! Schema::hasColumn('event_vendor_booths', 'webhook_verified_at')) {
                $table->timestamp('webhook_verified_at')->nullable()->after('paid_at');
            }
        });

        if (! Schema::hasTable('vendor_booth_payment_events')) {
            Schema::create('vendor_booth_payment_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_vendor_booth_id')
                    ->constrained('event_vendor_booths')
                    ->restrictOnDelete();
                $table->string('provider', 30);
                $table->string('event_type', 50);
                $table->string('provider_reference', 255)->nullable();
                $table->string('provider_event_id', 120)->nullable();
                $table->string('signature_status', 20)->default('unverified');
                $table->string('status_reason', 255)->nullable();
                $table->decimal('amount', 10, 2)->nullable();
                $table->string('currency', 3)->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->unique(['provider', 'provider_event_id'], 'vbpe_provider_event_unique');
                $table->index(['event_vendor_booth_id', 'event_type'], 'vbpe_booth_type_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_booth_payment_events');

        Schema::table('event_vendor_booths', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['currency', 'payment_status', 'payment_provider', 'webhook_verified_at'],
                fn (string $col) => Schema::hasColumn('event_vendor_booths', $col)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
