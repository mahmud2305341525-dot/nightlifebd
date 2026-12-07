<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emergency_contacts', function (Blueprint $table) {
            $table->unique(['user_id', 'phone'], 'emergency_contacts_user_phone_unique');
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('emergency_contacts', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('emergency_contacts', 'emergency_contacts_user_id_foreign')) {
                $table->index('user_id', 'emergency_contacts_user_id_foreign');
            }
            if (Schema::hasIndex('emergency_contacts', 'emergency_contacts_user_phone_unique')) {
                $table->dropUnique('emergency_contacts_user_phone_unique');
            }
        });
    }
};
