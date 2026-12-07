<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_owner_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name', 120);
            $table->string('phone', 30);
            $table->string('trade_license_no', 60)->nullable();
            $table->string('business_address', 255)->nullable();
            $table->string('verification_status', 20)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('admin_managed')->default(false)->index();
            $table->string('ban_reason', 255)->nullable();
        });

        Schema::table('venues', function (Blueprint $table) {
            $table->index(['owner_id', 'status']);
        });

        foreach (DB::table('venues')->whereNotNull('owner_id')->pluck('owner_id')->unique() as $ownerId) {
            $user = DB::table('users')->where('id', $ownerId)->first();
            if ($user) {
                $roleId = DB::table('roles')->where('name', 'venue_partner')->value('id');
                if ($roleId && ! DB::table('model_has_roles')->where('role_id', $roleId)->where('model_type', 'App\Models\User')->where('model_id', $ownerId)->exists()) {
                    DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => 'App\Models\User', 'model_id' => $ownerId]);
                }
            }
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        $isMySqlFamily = in_array($driver, ['mysql', 'mariadb'], true);

        Schema::table('venues', function (Blueprint $table) use ($isMySqlFamily) {
            if ($isMySqlFamily && ! Schema::hasIndex('venues', 'venues_owner_id_foreign')) {
                $table->index('owner_id', 'venues_owner_id_foreign');
            }
            if (Schema::hasIndex('venues', 'venues_owner_id_status_index')) {
                $table->dropIndex(['owner_id', 'status']);
            }
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['admin_managed']);
            $table->dropColumn(['admin_managed', 'ban_reason']);
        });
        Schema::dropIfExists('venue_owner_profiles');
    }
};
