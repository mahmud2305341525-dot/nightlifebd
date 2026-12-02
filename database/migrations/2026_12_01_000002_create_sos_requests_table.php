<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sos_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('request_id', 64);
            $table->string('status', 20)->default('processing');
            $table->string('summary', 255)->nullable();
            $table->json('response_payload')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['user_id', 'request_id'], 'sos_requests_user_request_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sos_requests');
    }
};
