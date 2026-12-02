<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->string('share_pin', 255)->nullable()->change();
        });

        // Safely hash any existing plaintext tracking PINs without invalidating active links.
        DB::table('trips')
            ->whereNotNull('share_pin')
            ->where('share_pin', '!=', '')
            ->orderBy('id')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    $info = password_get_info((string) $row->share_pin);
                    if (($info['algoName'] ?? 'unknown') === 'unknown') {
                        DB::table('trips')
                            ->where('id', $row->id)
                            ->update(['share_pin' => Hash::make((string) $row->share_pin)]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Intentionally preserve column width and irreversible one-way hashes on rollback
        // so existing hashed PINs are never truncated or corrupted.
    }
};
