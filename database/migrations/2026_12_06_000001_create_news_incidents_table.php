<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('news_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('source_name', 120);
            $table->string('source_url', 512)->unique();
            $table->timestamp('published_at')->nullable()->index();
            $table->text('summary')->nullable();
            $table->string('category', 40)->default('other')->index();
            $table->unsignedTinyInteger('severity')->default(3);
            $table->string('area_name', 80)->nullable()->index();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('confidence', 30)->default('external_rss');
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['expires_at', 'published_at'], 'news_incidents_active_idx');
            $table->index(['lat', 'lng'], 'news_incidents_geo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('news_incidents');
    }
};
