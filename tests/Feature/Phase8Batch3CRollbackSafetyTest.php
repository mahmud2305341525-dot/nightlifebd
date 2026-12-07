<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class Phase8Batch3CRollbackSafetyTest extends TestCase
{
    /**
     * Run a callback against an isolated temporary SQLite database connection.
     */
    private function withIsolatedSqlite(callable $callback): void
    {
        $tmpDb = sys_get_temp_dir().'/nl_b3c_'.Str::random(10).'.sqlite';
        touch($tmpDb);

        $connName = 'sqlite_b3c_test';
        $origConfig = config("database.connections.{$connName}");
        $prevDefault = DB::getDefaultConnection();

        try {
            config([
                "database.connections.{$connName}" => [
                    'driver' => 'sqlite',
                    'database' => $tmpDb,
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
            ]);

            DB::setDefaultConnection($connName);

            $callback($connName);
        } finally {
            DB::setDefaultConnection($prevDefault);
            DB::purge($connName);
            config(["database.connections.{$connName}" => $origConfig]);
            @unlink($tmpDb);
        }
    }

    /**
     * Seed baseline user, emergency contact, and vendor deal rows on the isolated connection.
     *
     * @return array{userId: int, contactId: int, dealId: int, startsAt: string, endsAt: string}
     */
    private function seedBaselineRows(string $connName, string $phone = '01712345678'): array
    {
        $now = '2026-12-07 12:00:00';
        $startsAt = '2026-12-07 18:00:00';
        $endsAt = '2026-12-08 02:00:00';

        $userId = DB::connection($connName)->table('users')->insertGetId([
            'name' => 'Rollback Test User',
            'email' => 'rollback-'.Str::random(6).'@example.com',
            'password' => Hash::make('StrongPass#2026'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $contactId = DB::connection($connName)->table('emergency_contacts')->insertGetId([
            'user_id' => $userId,
            'name' => 'Primary Contact',
            'phone' => $phone,
            'relation' => 'Sister',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $vendorId = DB::connection($connName)->table('vendor_profiles')->insertGetId([
            'user_id' => $userId,
            'stall_name' => 'Test Stall',
            'vendor_type' => 'street_food',
            'phone' => '01812345678',
            'service_area' => 'Banani',
            'verification_status' => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $dealId = DB::connection($connName)->table('vendor_deals')->insertGetId([
            'vendor_profile_id' => $vendorId,
            'title' => 'Midnight Combo',
            'discount_label' => '15% OFF',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'userId' => $userId,
            'contactId' => $contactId,
            'dealId' => $dealId,
            'startsAt' => $startsAt,
            'endsAt' => $endsAt,
        ];
    }

    public function test_safe_rollback_succeeds_when_phones_fit_and_preserves_data_and_not_null_deal_dates(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            $upCode = Artisan::call('migrate', ['--database' => $connName, '--force' => true]);
            $this->assertSame(0, $upCode);

            $seeded = $this->seedBaselineRows($connName, '01712345678');

            // Roll back only 2026_12_07_000004
            $downCode = Artisan::call('migrate:rollback', [
                '--database' => $connName,
                '--step' => 1,
                '--force' => true,
            ]);
            $this->assertSame(0, $downCode);

            // Migration is no longer in migrations table
            $this->assertFalse(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );

            // Phone and deal timestamps are preserved verbatim
            $contact = DB::connection($connName)->table('emergency_contacts')->find($seeded['contactId']);
            $this->assertSame('01712345678', $contact->phone);

            $deal = DB::connection($connName)->table('vendor_deals')->find($seeded['dealId']);
            $this->assertSame($seeded['startsAt'], $deal->starts_at);
            $this->assertSame($seeded['endsAt'], $deal->ends_at);

            // vendor_deals.starts_at and ends_at must remain NOT NULL after rollback
            $columns = collect(Schema::connection($connName)->getColumns('vendor_deals'))->keyBy('name');
            $this->assertFalse($columns['starts_at']['nullable']);
            $this->assertFalse($columns['ends_at']['nullable']);

            // Re-applying forward migration succeeds cleanly
            $reapplyCode = Artisan::call('migrate', ['--database' => $connName, '--force' => true]);
            $this->assertSame(0, $reapplyCode);
            $this->assertTrue(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );
        });
    }

    public function test_rollback_aborts_when_emergency_contact_phone_exceeds_11_characters_and_leaves_state_intact(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));

            $seeded = $this->seedBaselineRows($connName, '+8801712345678'); // 14 chars (E.164)

            $thrown = null;
            try {
                Artisan::call('migrate:rollback', [
                    '--database' => $connName,
                    '--step' => 1,
                    '--force' => true,
                ]);
            } catch (RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(RuntimeException::class, $thrown);
            $this->assertStringContainsString('2026_12_07_000004', $thrown->getMessage());
            $this->assertStringContainsString('exceeding 11 characters', $thrown->getMessage());

            // Migration record remains intact in migrations table
            $this->assertTrue(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );

            // Full phone value is preserved without truncation
            $contact = DB::connection($connName)->table('emergency_contacts')->find($seeded['contactId']);
            $this->assertSame('+8801712345678', $contact->phone);

            // All target columns remain intact
            $this->assertTrue(Schema::connection($connName)->hasColumns('emergency_contacts', ['phone']));
            $this->assertTrue(Schema::connection($connName)->hasColumns('trips', ['expires_at']));
            $this->assertTrue(Schema::connection($connName)->hasColumns('safety_timers', ['due_at']));
            $this->assertTrue(Schema::connection($connName)->hasColumns('sos_requests', ['expires_at']));
            $this->assertTrue(Schema::connection($connName)->hasColumns('vendor_deals', ['starts_at', 'ends_at']));

            // Once offending phone is normalized to 11 chars, rollback + reapply succeeds
            DB::connection($connName)
                ->table('emergency_contacts')
                ->where('id', $seeded['contactId'])
                ->update(['phone' => '01712345678']);

            $this->assertSame(0, Artisan::call('migrate:rollback', [
                '--database' => $connName,
                '--step' => 1,
                '--force' => true,
            ]));
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));
        });
    }

    public function test_rollback_aborts_when_vendor_deals_contain_null_dates(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));

            $seeded = $this->seedBaselineRows($connName, '01712345678');

            // Simulate a row with NULL starts_at before rollback
            Schema::connection($connName)->table('vendor_deals', function (Blueprint $table): void {
                $table->dateTime('starts_at')->nullable()->change();
            });
            DB::connection($connName)
                ->table('vendor_deals')
                ->where('id', $seeded['dealId'])
                ->update(['starts_at' => null]);

            $thrown = null;
            try {
                Artisan::call('migrate:rollback', [
                    '--database' => $connName,
                    '--step' => 1,
                    '--force' => true,
                ]);
            } catch (RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(RuntimeException::class, $thrown);
            $this->assertStringContainsString('2026_12_07_000004', $thrown->getMessage());
            $this->assertStringContainsString('NULL starts_at or ends_at', $thrown->getMessage());

            // Migration record stays intact and row data was not touched
            $this->assertTrue(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );
            $deal = DB::connection($connName)->table('vendor_deals')->find($seeded['dealId']);
            $this->assertNull($deal->starts_at);
            $this->assertSame($seeded['endsAt'], $deal->ends_at);
        });
    }

    public function test_rollback_aborts_when_vendor_deals_contain_null_ends_at(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));

            $seeded = $this->seedBaselineRows($connName, '01712345678');

            // Simulate a row with NULL ends_at before rollback
            Schema::connection($connName)->table('vendor_deals', function (Blueprint $table): void {
                $table->dateTime('ends_at')->nullable()->change();
            });
            DB::connection($connName)
                ->table('vendor_deals')
                ->where('id', $seeded['dealId'])
                ->update(['ends_at' => null]);

            $thrown = null;
            try {
                Artisan::call('migrate:rollback', [
                    '--database' => $connName,
                    '--step' => 1,
                    '--force' => true,
                ]);
            } catch (RuntimeException $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(RuntimeException::class, $thrown);
            $this->assertStringContainsString('2026_12_07_000004', $thrown->getMessage());
            $this->assertStringContainsString('NULL starts_at or ends_at', $thrown->getMessage());

            // Migration record remains intact and no unrelated schema/data state changed
            $this->assertTrue(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );

            $contact = DB::connection($connName)->table('emergency_contacts')->find($seeded['contactId']);
            $this->assertSame('01712345678', $contact->phone);

            $deal = DB::connection($connName)->table('vendor_deals')->find($seeded['dealId']);
            $this->assertSame($seeded['startsAt'], $deal->starts_at);
            $this->assertNull($deal->ends_at);

            $columns = collect(Schema::connection($connName)->getColumns('vendor_deals'))->keyBy('name');
            $this->assertFalse($columns['starts_at']['nullable']);
        });
    }

    public function test_populated_legacy_schema_upgrades_cleanly_through_2026_12_07_000004_and_supports_guarded_rollback(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            // 1. Reproduce exact pre-2026_12_07_000004 legacy schema from the 42 preceding migrations
            $allFiles = collect(glob(database_path('migrations/*.php')))->sort()->values();
            $legacyFiles = $allFiles->reject(fn (string $path): bool => str_contains($path, '2026_12_07_000004'))->all();

            $migrator = app('migrator');
            $migrator->setConnection($connName);
            if (! $migrator->repositoryExists()) {
                $migrator->getRepository()->createRepository();
            }
            $migrator->run($legacyFiles);

            $this->assertFalse(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );

            // 2. Insert representative existing records on the legacy schema
            $seeded = $this->seedBaselineRows($connName, '01712345678');
            $now = '2026-12-07 12:00:00';
            $tripExpiresAt = '2026-12-07 23:59:00';
            $timerDueAt = '2026-12-07 22:30:00';
            $sosExpiresAt = '2026-12-07 23:00:00';

            $tripId = DB::connection($connName)->table('trips')->insertGetId([
                'user_id' => $seeded['userId'],
                'token' => Str::random(40),
                'kind' => 'trip',
                'expires_at' => $tripExpiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $timerId = DB::connection($connName)->table('safety_timers')->insertGetId([
                'user_id' => $seeded['userId'],
                'note' => 'Legacy timer',
                'due_at' => $timerDueAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sosId = DB::connection($connName)->table('sos_requests')->insertGetId([
                'user_id' => $seeded['userId'],
                'request_id' => 'req-legacy-'.Str::random(8),
                'status' => 'completed',
                'expires_at' => $sosExpiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // 3. Apply corrective migration 2026_12_07_000004 forward onto the populated legacy DB
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));
            $this->assertTrue(
                DB::connection($connName)
                    ->table('migrations')
                    ->where('migration', '2026_12_07_000004_fix_strict_timestamp_and_emergency_phone_columns')
                    ->exists()
            );

            // 4. Verify all existing values are preserved verbatim
            $this->assertSame('01712345678', DB::connection($connName)->table('emergency_contacts')->find($seeded['contactId'])->phone);
            $deal = DB::connection($connName)->table('vendor_deals')->find($seeded['dealId']);
            $this->assertSame($seeded['startsAt'], $deal->starts_at);
            $this->assertSame($seeded['endsAt'], $deal->ends_at);
            $this->assertSame($tripExpiresAt, DB::connection($connName)->table('trips')->find($tripId)->expires_at);
            $this->assertSame($timerDueAt, DB::connection($connName)->table('safety_timers')->find($timerId)->due_at);
            $this->assertSame($sosExpiresAt, DB::connection($connName)->table('sos_requests')->find($sosId)->expires_at);

            // 5. Verify final column constraints & widened emergency_contacts.phone (14-char E.164 insertable)
            $dealCols = collect(Schema::connection($connName)->getColumns('vendor_deals'))->keyBy('name');
            $this->assertFalse($dealCols['starts_at']['nullable']);
            $this->assertFalse($dealCols['ends_at']['nullable']);

            $e164ContactId = DB::connection($connName)->table('emergency_contacts')->insertGetId([
                'user_id' => $seeded['userId'],
                'name' => 'E164 Contact',
                'phone' => '+8801712345678',
                'relation' => 'Brother',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // 6. Verify guarded rollback aborts while E.164 row exists, then succeeds & reapplies once removed
            $thrown = null;
            try {
                Artisan::call('migrate:rollback', ['--database' => $connName, '--step' => 1, '--force' => true]);
            } catch (RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $thrown);

            DB::connection($connName)->table('emergency_contacts')->where('id', $e164ContactId)->delete();
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => $connName, '--step' => 1, '--force' => true]));
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));
            $this->assertSame('01712345678', DB::connection($connName)->table('emergency_contacts')->find($seeded['contactId'])->phone);
        });
    }

    public function test_selective_index_migration_rollback_and_reapply_is_idempotent(): void
    {
        $this->withIsolatedSqlite(function (string $connName): void {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => $connName, '--force' => true]));

            $indexMigrations = [
                'database/migrations/2026_10_25_202345_add_performance_indexes.php',
                'database/migrations/2026_10_30_000001_add_unique_constraint_to_emergency_contacts.php',
                'database/migrations/2026_11_22_000007_add_phase7_operational_indexes.php',
                'database/migrations/2026_11_24_000001_add_stage2_performance_and_integrity_indexes.php',
            ];

            foreach ($indexMigrations as $path) {
                // Rollback individually and verify re-running up/down works cleanly
                $this->assertSame(0, Artisan::call('migrate:rollback', [
                    '--database' => $connName,
                    '--path' => $path,
                    '--force' => true,
                ]));
                $this->assertSame(0, Artisan::call('migrate', [
                    '--database' => $connName,
                    '--path' => $path,
                    '--force' => true,
                ]));
            }

            // Calling down() directly when indexes were already dropped must not fail
            $migration = require base_path('database/migrations/2026_10_25_202345_add_performance_indexes.php');
            $migration->down();
            $migration->down();
            $migration->up();
            $this->assertTrue(Schema::connection($connName)->hasIndex('reports', 'reports_venue_status_idx'));
            $this->assertTrue(Schema::connection($connName)->hasIndex('venues', 'venues_status_area_idx'));
        });
    }
}
