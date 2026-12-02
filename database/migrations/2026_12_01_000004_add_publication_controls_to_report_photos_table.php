<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_photos', function (Blueprint $table) {
            if (! Schema::hasColumn('report_photos', 'is_public')) {
                $table->boolean('is_public')->default(false)->index();
            }
            if (! Schema::hasColumn('report_photos', 'published_at')) {
                $table->timestamp('published_at')->nullable();
            }
            if (! Schema::hasColumn('report_photos', 'published_by')) {
                $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('report_photos', function (Blueprint $table) {
            if (Schema::hasColumn('report_photos', 'published_by')) {
                $table->dropConstrainedForeignId('published_by');
            }
            if (Schema::hasColumn('report_photos', 'published_at')) {
                $table->dropColumn('published_at');
            }
            if (Schema::hasIndex('report_photos', 'report_photos_is_public_index')) {
                $table->dropIndex('report_photos_is_public_index');
            }
            if (Schema::hasColumn('report_photos', 'is_public')) {
                $table->dropColumn('is_public');
            }
        });
    }
};
