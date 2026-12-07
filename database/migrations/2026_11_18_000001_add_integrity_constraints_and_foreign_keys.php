<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add SoftDeletes to reports table if not already present
        if (! Schema::hasColumn('reports', 'deleted_at')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->softDeletes()->after('updated_at');
            });
        }

        // 2. Add self-referencing foreign key on duplicate_of with restrictOnDelete
        // Restrict prevents deleting a parent report while child duplicates reference it,
        // ensuring duplicate corroborating community reports are preserved and never
        // accidentally converted into independent incidents.
        Schema::table('reports', function (Blueprint $table) {
            $table->foreign('duplicate_of')
                ->references('id')
                ->on('reports')
                ->restrictOnDelete();
        });

        // 3. Add CHECK constraints for drivers that support them (MySQL 8+, MariaDB, PostgreSQL)
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        $isMariaDb = $driver === 'mariadb' || ($driver === 'mysql' && str_contains(strtolower((string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION)), 'mariadb'));

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->dropCheckConstraint($driver, $isMariaDb, 'reports', 'chk_reports_severity');
            $this->dropCheckConstraint($driver, $isMariaDb, 'reports', 'chk_reports_rating');
            $this->dropCheckConstraint($driver, $isMariaDb, 'venues', 'chk_venues_lighting');
            $this->dropCheckConstraint($driver, $isMariaDb, 'venues', 'chk_venues_price_tier');

            DB::statement('ALTER TABLE reports ADD CONSTRAINT chk_reports_severity CHECK (severity IS NULL OR (severity >= 1 AND severity <= 5))');
            DB::statement('ALTER TABLE reports ADD CONSTRAINT chk_reports_rating CHECK (rating IS NULL OR (rating >= 1 AND rating <= 5))');
            DB::statement('ALTER TABLE venues ADD CONSTRAINT chk_venues_lighting CHECK (lighting >= 1 AND lighting <= 5)');
            DB::statement('ALTER TABLE venues ADD CONSTRAINT chk_venues_price_tier CHECK (price_tier >= 1 AND price_tier <= 3)');
        }
    }

    public function down(): void
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        $isMariaDb = $driver === 'mariadb' || ($driver === 'mysql' && str_contains(strtolower((string) $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION)), 'mariadb'));

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->dropCheckConstraint($driver, $isMariaDb, 'reports', 'chk_reports_severity');
            $this->dropCheckConstraint($driver, $isMariaDb, 'reports', 'chk_reports_rating');
            $this->dropCheckConstraint($driver, $isMariaDb, 'venues', 'chk_venues_lighting');
            $this->dropCheckConstraint($driver, $isMariaDb, 'venues', 'chk_venues_price_tier');
        }

        Schema::table('reports', function (Blueprint $table) {
            if (Schema::hasColumn('reports', 'duplicate_of')) {
                $table->dropForeign(['duplicate_of']);
            }
            if (Schema::hasColumn('reports', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }

    private function dropCheckConstraint(string $driver, bool $isMariaDb, string $table, string $constraint): void
    {
        if ($driver === 'pgsql' || $isMariaDb) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");

            return;
        }

        if ($driver === 'mysql') {
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS cnt FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
                [$table, $constraint, 'CHECK']
            );
            if ((int) ($exists->cnt ?? 0) > 0) {
                DB::statement("ALTER TABLE {$table} DROP CHECK {$constraint}");
            }
        }
    }
};
