<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Stress\StressShipment;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds the isolated 'stress' database connection using fast chunked recursive digit-CTE inserts.
 */
final class SeedStressDataCommand extends Command
{
    protected $signature = 'demo:seed-stress
                            {--rows=1050000 : Number of primary shipment rows to generate}
                            {--fresh : Wipe and recreate stress tables before seeding}
                            {--chunk=100000 : Rows per CTE batch}
                            {--ensure-indexes : Ensure missing secondary indexes exist and run ANALYZE even when already seeded}
                            {--adversarial : Idempotently upsert 12 dedicated SHP-ADV-* edge-case shipments}
                            {--skew : Concentrate ~80% of newly seeded rows in org #1 & status in_transit and ~0.01% in exception}';

    protected $description = 'Seed 1M+ shipment rows, multi-relation child records, and optional adversarial/skewed rows into the isolated stress database';

    /** @var array<string, string> */
    private const array SECONDARY_INDEXES = [
        'stress_shipments_deleted_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_deleted_id_idx ON stress_shipments (deleted_at, id)',
        'stress_shipments_status_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_status_id_idx ON stress_shipments (status, id)',
        'stress_shipments_priority_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_priority_id_idx ON stress_shipments (priority, id)',
        'stress_shipments_org_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_org_id_idx ON stress_shipments (organization_id, id)',
        'stress_shipments_wh_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_wh_id_idx ON stress_shipments (warehouse_id, id)',
        'stress_shipments_carrier_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_carrier_id_idx ON stress_shipments (carrier_id, id)',
        'stress_shipments_value_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_value_id_idx ON stress_shipments (declared_value_cents, id)',
        'stress_shipments_risk_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_risk_id_idx ON stress_shipments (risk_score, id)',
        'stress_shipments_dispatched_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_dispatched_id_idx ON stress_shipments (dispatched_at, id)',
        'stress_shipments_status_priority_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_status_priority_id_idx ON stress_shipments (status, priority, id)',
        'stress_shipments_ref_nocase_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_ref_nocase_idx ON stress_shipments (deleted_at, reference_code COLLATE NOCASE, id)',
        'stress_shipments_active_value_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_value_id_idx ON stress_shipments (deleted_at, declared_value_cents, id)',
        'stress_shipments_active_risk_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_risk_id_idx ON stress_shipments (deleted_at, risk_score, id)',
        'stress_shipments_active_dispatched_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_dispatched_id_idx ON stress_shipments (deleted_at, dispatched_at, id)',
        'stress_shipments_active_status_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_status_id_idx ON stress_shipments (deleted_at, status, id)',
        'stress_shipments_active_priority_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_priority_id_idx ON stress_shipments (deleted_at, priority, id)',
        'stress_shipments_active_status_priority_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_status_priority_id_idx ON stress_shipments (deleted_at, status, priority, id)',
        'stress_shipments_active_org_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_org_id_idx ON stress_shipments (deleted_at, organization_id, id)',
        'stress_shipments_active_wh_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_wh_id_idx ON stress_shipments (deleted_at, warehouse_id, id)',
        'stress_shipments_active_carrier_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_carrier_id_idx ON stress_shipments (deleted_at, carrier_id, id)',
        'stress_shipments_active_ref_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_ref_id_idx ON stress_shipments (deleted_at, reference_code, id)',
        'stress_shipments_active_service_tier_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_service_tier_id_idx ON stress_shipments (deleted_at, service_tier, id)',
        'stress_shipments_active_status_risk_id_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipments_active_status_risk_id_idx ON stress_shipments (deleted_at, status, risk_score, id)',
        'stress_shipments_active_dispatched_coalesce_id_idx' => "CREATE INDEX IF NOT EXISTS stress_shipments_active_dispatched_coalesce_id_idx ON stress_shipments (deleted_at, COALESCE(dispatched_at, '9999-12-31 23:59:59'), id)",
        'stress_customs_status_shipment_idx' => 'CREATE INDEX IF NOT EXISTS stress_customs_status_shipment_idx ON stress_customs_declarations (clearance_status, shipment_id)',
        'stress_legs_shipment_seq_idx' => 'CREATE INDEX IF NOT EXISTS stress_legs_shipment_seq_idx ON stress_shipment_legs (shipment_id, sequence)',
        'stress_shipment_tag_reverse_idx' => 'CREATE INDEX IF NOT EXISTS stress_shipment_tag_reverse_idx ON stress_shipment_tag (tag_id, shipment_id)',
        'stress_audit_notes_notable_idx' => 'CREATE INDEX IF NOT EXISTS stress_audit_notes_notable_idx ON stress_audit_notes (notable_type, notable_id, id)',
    ];

    private const string FTS_TABLE_NAME = 'stress_shipments_fts';

    private const string FTS_VIRTUAL_TABLE_DDL = "CREATE VIRTUAL TABLE IF NOT EXISTS stress_shipments_fts USING fts5(reference_code, content='stress_shipments', content_rowid='id', tokenize='trigram')";

    /** @var array<string, string> */
    private const array FTS_TRIGGERS = [
        'stress_shipments_fts_ai' => 'CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_ai AFTER INSERT ON stress_shipments BEGIN INSERT INTO stress_shipments_fts(rowid, reference_code) VALUES (new.id, new.reference_code); END',
        'stress_shipments_fts_ad' => "CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_ad AFTER DELETE ON stress_shipments BEGIN INSERT INTO stress_shipments_fts(stress_shipments_fts, rowid, reference_code) VALUES ('delete', old.id, old.reference_code); END",
        'stress_shipments_fts_au' => "CREATE TRIGGER IF NOT EXISTS stress_shipments_fts_au AFTER UPDATE OF reference_code ON stress_shipments BEGIN INSERT INTO stress_shipments_fts(stress_shipments_fts, rowid, reference_code) VALUES ('delete', old.id, old.reference_code); INSERT INTO stress_shipments_fts(rowid, reference_code) VALUES (new.id, new.reference_code); END",
    ];

    /** @var array<string, list<string>> */
    private const array PORTABLE_INDEX_COLUMNS = [
        'stress_shipments_deleted_id_idx' => ['stress_shipments', 'deleted_at, id'],
        'stress_shipments_status_id_idx' => ['stress_shipments', 'status, id'],
        'stress_shipments_priority_id_idx' => ['stress_shipments', 'priority, id'],
        'stress_shipments_org_id_idx' => ['stress_shipments', 'organization_id, id'],
        'stress_shipments_wh_id_idx' => ['stress_shipments', 'warehouse_id, id'],
        'stress_shipments_carrier_id_idx' => ['stress_shipments', 'carrier_id, id'],
        'stress_shipments_value_id_idx' => ['stress_shipments', 'declared_value_cents, id'],
        'stress_shipments_risk_id_idx' => ['stress_shipments', 'risk_score, id'],
        'stress_shipments_dispatched_id_idx' => ['stress_shipments', 'dispatched_at, id'],
        'stress_shipments_status_priority_id_idx' => ['stress_shipments', 'status, priority, id'],
        'stress_shipments_active_value_id_idx' => ['stress_shipments', 'deleted_at, declared_value_cents, id'],
        'stress_shipments_active_risk_id_idx' => ['stress_shipments', 'deleted_at, risk_score, id'],
        'stress_shipments_active_dispatched_id_idx' => ['stress_shipments', 'deleted_at, dispatched_at, id'],
        'stress_shipments_active_status_id_idx' => ['stress_shipments', 'deleted_at, status, id'],
        'stress_shipments_active_priority_id_idx' => ['stress_shipments', 'deleted_at, priority, id'],
        'stress_shipments_active_status_priority_id_idx' => ['stress_shipments', 'deleted_at, status, priority, id'],
        'stress_shipments_active_org_id_idx' => ['stress_shipments', 'deleted_at, organization_id, id'],
        'stress_shipments_active_wh_id_idx' => ['stress_shipments', 'deleted_at, warehouse_id, id'],
        'stress_shipments_active_carrier_id_idx' => ['stress_shipments', 'deleted_at, carrier_id, id'],
        'stress_shipments_active_ref_id_idx' => ['stress_shipments', 'deleted_at, reference_code, id'],
        'stress_shipments_active_service_tier_id_idx' => ['stress_shipments', 'deleted_at, service_tier, id'],
        'stress_shipments_active_status_risk_id_idx' => ['stress_shipments', 'deleted_at, status, risk_score, id'],
        'stress_customs_status_shipment_idx' => ['stress_customs_declarations', 'clearance_status, shipment_id'],
        'stress_legs_shipment_seq_idx' => ['stress_shipment_legs', 'shipment_id, sequence'],
        'stress_shipment_tag_reverse_idx' => ['stress_shipment_tag', 'tag_id, shipment_id'],
        'stress_audit_notes_notable_idx' => ['stress_audit_notes', 'notable_type, notable_id, id'],
    ];

    public function handle(): int
    {
        $startedAt = hrtime(true);
        $adversarial = (bool) $this->option('adversarial');
        $skew = (bool) $this->option('skew');
        $rawRows = (int) $this->option('rows');
        $targetRows = $adversarial ? max(0, $rawRows) : max(1, $rawRows);
        $chunkSize = min(1_000_000, max(100, (int) $this->option('chunk')));
        $fresh = (bool) $this->option('fresh');
        $ensureIndexes = (bool) $this->option('ensure-indexes');

        $conn = DB::connection('stress');
        $driver = $conn instanceof Connection ? $conn->getDriverName() : 'sqlite';
        $isSqlite = $driver === 'sqlite';

        $dbPath = (string) config('database.connections.stress.database', database_path('stress.sqlite'));
        $isMemory = $isSqlite && ($dbPath === ':memory:' || str_starts_with($dbPath, 'file::memory:'));

        if ($isSqlite && ! $isMemory) {
            File::ensureDirectoryExists(dirname($dbPath));

            if (! File::exists($dbPath)) {
                touch($dbPath);
            }
        }

        $schema = Schema::connection('stress');

        if ($fresh) {
            $schema->dropAllTables();
            $this->runStressMigrations();
        } elseif (! $schema->hasTable('stress_shipments')) {
            $this->runStressMigrations();
        }

        $existingRows = StressShipment::withTrashed()->count();

        if (! $fresh && $existingRows >= $targetRows) {
            $nowStr = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

            if ($adversarial) {
                if ($isSqlite) {
                    $this->configureSqlitePragmas($conn, $isMemory);
                }

                $this->seedReferenceTables($conn, $nowStr);
                $this->seedAdversarialShipments($conn, $driver, $nowStr);
            }

            $createdIndexes = $this->ensureSecondaryIndexes($conn, $driver, $isMemory, $ensureIndexes || $adversarial);

            if ($createdIndexes > 0) {
                $this->info(sprintf('Created %d missing secondary index(es) and refreshed database statistics.', $createdIndexes));
            } elseif ($ensureIndexes || $adversarial) {
                $this->info('Verified secondary indexes and refreshed database statistics.');
            }

            if ($adversarial) {
                $this->info('Upserted 12 adversarial shipments (SHP-ADV-0001..SHP-ADV-0012).');
            } else {
                $this->info(sprintf(
                    'Stress database already seeded with %s shipment row(s) (target: %s). Skipping.',
                    number_format($existingRows),
                    number_format($targetRows),
                ));
            }

            $this->printSummary($startedAt);

            return self::SUCCESS;
        }

        if ($isSqlite) {
            $this->configureSqlitePragmas($conn, $isMemory);
            $fkRestoreValue = config('database.connections.stress.foreign_key_constraints', true) ? 'ON' : 'OFF';
            $conn->statement('PRAGMA foreign_keys = OFF');
        } else {
            $fkRestoreValue = null;
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $conn->statement('SET FOREIGN_KEY_CHECKS = 0');
            }
        }

        try {
            $nowStr = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $this->seedReferenceTables($conn, $nowStr);

            $baseId = (int) ($conn->table('stress_shipments')->max('id') ?? 0);
            $remaining = max(0, $targetRows - $existingRows);

            if ($remaining > 0) {
                $this->dropSecondaryIndexes($conn, $driver);
                $this->createBatchTempTable($conn, $driver);

                for ($offset = 0; $offset < $remaining; $offset += $chunkSize) {
                    $batchCount = min($chunkSize, $remaining - $offset);
                    $idOffset = $baseId + $offset;

                    $conn->transaction(function () use ($conn, $driver, $idOffset, $batchCount, $nowStr, $skew): void {
                        $this->insertBatch($conn, $driver, $idOffset, $batchCount, $nowStr, $skew);
                    });
                }

                $this->dropBatchTempTable($conn, $driver);
                $this->createSecondaryIndexes($conn, $driver);
                $this->syncPostgresSequences($conn, $driver);
            }

            if ($adversarial) {
                $this->seedAdversarialShipments($conn, $driver, $nowStr);
            }

            $this->runAnalyze($conn, $driver);
        } finally {
            $this->dropBatchTempTable($conn, $driver);

            if ($isSqlite && $fkRestoreValue !== null) {
                $conn->statement("PRAGMA foreign_keys = {$fkRestoreValue}");
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $conn->statement('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        $this->printSummary($startedAt);

        return self::SUCCESS;
    }

    private function runStressMigrations(): void
    {
        Artisan::call('migrate', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--force' => true,
        ], $this->output);
    }

    private function ensureSecondaryIndexes(ConnectionInterface $conn, string $driver, bool $isMemory, bool $forceAnalyze = false): int
    {
        if ($driver === 'sqlite') {
            /** @var list<object{type: string, name: string}> $rows */
            $rows = $conn->select("SELECT type, name FROM sqlite_master WHERE type IN ('index', 'table', 'trigger')");
            $existingIndexes = [];
            $existingTables = [];
            $existingTriggers = [];

            foreach ($rows as $row) {
                match ($row->type) {
                    'index' => $existingIndexes[$row->name] = true,
                    'table' => $existingTables[$row->name] = true,
                    'trigger' => $existingTriggers[$row->name] = true,
                    default => null,
                };
            }

            $missingIndexes = [];

            foreach (self::SECONDARY_INDEXES as $name => $statement) {
                if (! isset($existingIndexes[$name])) {
                    $missingIndexes[$name] = $statement;
                }
            }

            $ftsRepairCount = isset($existingTables[self::FTS_TABLE_NAME]) ? 0 : 1;

            foreach (array_keys(self::FTS_TRIGGERS) as $triggerName) {
                if (! isset($existingTriggers[$triggerName])) {
                    $ftsRepairCount++;
                }
            }

            if ($missingIndexes === [] && $ftsRepairCount === 0 && ! $forceAnalyze) {
                return 0;
            }

            $this->configureSqlitePragmas($conn, $isMemory);

            foreach ($missingIndexes as $statement) {
                $conn->statement($statement);
            }

            $this->ensureSqliteFtsIndex($conn, rebuild: true);
            $this->runAnalyze($conn, $driver);

            return count($missingIndexes) + $ftsRepairCount;
        }

        $created = $this->createSecondaryIndexes($conn, $driver, onlyMissing: true);

        if ($created > 0 || $forceAnalyze) {
            $this->runAnalyze($conn, $driver);
        }

        return $created;
    }

    private function configureSqlitePragmas(ConnectionInterface $conn, bool $isMemory): void
    {
        if (! $isMemory) {
            $conn->statement('PRAGMA journal_mode = WAL');
        }

        $conn->statement('PRAGMA synchronous = NORMAL');
        $conn->statement('PRAGMA temp_store = MEMORY');
        $conn->statement('PRAGMA cache_size = -65536');
    }

    private function dropSecondaryIndexes(ConnectionInterface $conn, string $driver): void
    {
        if ($driver === 'sqlite') {
            foreach (array_keys(self::SECONDARY_INDEXES) as $indexName) {
                $conn->statement("DROP INDEX IF EXISTS {$indexName}");
            }

            foreach (array_keys(self::FTS_TRIGGERS) as $triggerName) {
                $conn->statement("DROP TRIGGER IF EXISTS {$triggerName}");
            }

            return;
        }

        if ($driver === 'pgsql') {
            foreach (array_keys(self::PORTABLE_INDEX_COLUMNS) as $indexName) {
                $conn->statement("DROP INDEX IF EXISTS {$indexName}");
            }
            $conn->statement('DROP INDEX IF EXISTS stress_shipments_active_dispatched_coalesce_id_idx');
            $conn->statement('DROP INDEX IF EXISTS stress_shipments_ref_lower_idx');

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $existing = $this->mysqlExistingIndexes($conn);

            foreach (self::PORTABLE_INDEX_COLUMNS as $indexName => [$table]) {
                if (isset($existing[$table][$indexName])) {
                    $conn->statement("DROP INDEX {$indexName} ON {$table}");
                }
            }
        }
    }

    private function createSecondaryIndexes(ConnectionInterface $conn, string $driver, bool $onlyMissing = false): int
    {
        if ($driver === 'sqlite') {
            foreach (self::SECONDARY_INDEXES as $statement) {
                $conn->statement($statement);
            }

            $this->ensureSqliteFtsIndex($conn, rebuild: true);

            return count(self::SECONDARY_INDEXES);
        }

        if ($driver === 'pgsql') {
            $created = 0;
            $existing = $onlyMissing ? $this->postgresExistingIndexes($conn) : [];

            foreach (self::PORTABLE_INDEX_COLUMNS as $indexName => [$table, $cols]) {
                if ($onlyMissing && isset($existing[$indexName])) {
                    continue;
                }
                $conn->statement("CREATE INDEX IF NOT EXISTS {$indexName} ON {$table} ({$cols})");
                $created++;
            }

            if (! $onlyMissing || ! isset($existing['stress_shipments_active_dispatched_coalesce_id_idx'])) {
                $conn->statement("CREATE INDEX IF NOT EXISTS stress_shipments_active_dispatched_coalesce_id_idx ON stress_shipments (deleted_at, COALESCE(dispatched_at, '9999-12-31 23:59:59'::timestamp), id)");
                $created++;
            }

            $refLowerDef = $existing['stress_shipments_ref_lower_idx'] ?? null;

            if (! $onlyMissing || $refLowerDef === null || ! str_contains(strtolower($refLowerDef), 'text_pattern_ops')) {
                if ($onlyMissing && $refLowerDef !== null) {
                    $conn->statement('DROP INDEX IF EXISTS stress_shipments_ref_lower_idx');
                }
                $conn->statement('CREATE INDEX IF NOT EXISTS stress_shipments_ref_lower_idx ON stress_shipments (deleted_at, LOWER(reference_code) text_pattern_ops, id)');
                $created++;
            }

            return $created;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $existing = $this->mysqlExistingIndexes($conn);
            $created = 0;

            foreach (self::PORTABLE_INDEX_COLUMNS as $indexName => [$table, $cols]) {
                if (isset($existing[$table][$indexName])) {
                    continue;
                }
                $conn->statement("CREATE INDEX {$indexName} ON {$table} ({$cols})");
                $created++;
            }

            return $created;
        }

        return 0;
    }

    private function ensureSqliteFtsIndex(ConnectionInterface $conn, bool $rebuild = true): void
    {
        $conn->statement(self::FTS_VIRTUAL_TABLE_DDL);

        foreach (self::FTS_TRIGGERS as $statement) {
            $conn->statement($statement);
        }

        if ($rebuild) {
            $conn->statement("INSERT INTO stress_shipments_fts(stress_shipments_fts) VALUES('rebuild')");
        }
    }

    /**
     * @return array<string, string>
     */
    private function postgresExistingIndexes(ConnectionInterface $conn): array
    {
        /** @var list<object{indexname: string, indexdef?: string}> $rows */
        $rows = $conn->select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public'");
        $map = [];

        foreach ($rows as $row) {
            $map[$row->indexname] = (string) ($row->indexdef ?? '');
        }

        return $map;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function mysqlExistingIndexes(ConnectionInterface $conn): array
    {
        /** @var Connection $conn */
        $schemaName = $conn->getDatabaseName();
        /** @var list<object{table_name?: string, TABLE_NAME?: string, index_name?: string, INDEX_NAME?: string}> $rows */
        $rows = $conn->select(
            'SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?',
            [$schemaName],
        );

        $map = [];

        foreach ($rows as $row) {
            $table = (string) ($row->table_name ?? $row->TABLE_NAME ?? '');
            $index = (string) ($row->index_name ?? $row->INDEX_NAME ?? '');

            if ($table !== '' && $index !== '') {
                $map[$table][$index] = true;
            }
        }

        return $map;
    }

    private function runAnalyze(ConnectionInterface $conn, string $driver): void
    {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $conn->statement(
                'ANALYZE TABLE stress_regions, stress_organizations, stress_warehouses, stress_carriers, stress_tags, stress_shipments, stress_customs_declarations, stress_shipment_legs, stress_shipment_tag, stress_audit_notes',
            );

            return;
        }

        $conn->statement('ANALYZE');
    }

    private function syncPostgresSequences(ConnectionInterface $conn, string $driver): void
    {
        if ($driver !== 'pgsql') {
            return;
        }

        $tables = [
            'stress_regions',
            'stress_organizations',
            'stress_warehouses',
            'stress_carriers',
            'stress_tags',
            'stress_shipments',
            'stress_customs_declarations',
            'stress_shipment_legs',
            'stress_audit_notes',
        ];

        foreach ($tables as $table) {
            $conn->selectOne(
                "SELECT setval(pg_get_serial_sequence('{$table}', 'id'), COALESCE((SELECT MAX(id) FROM {$table}), 1), (SELECT COUNT(*) > 0 FROM {$table}))",
            );
        }
    }

    private function createBatchTempTable(ConnectionInterface $conn, string $driver): void
    {
        if ($driver === 'pgsql') {
            $conn->statement('CREATE TEMP TABLE IF NOT EXISTS _stress_batch_ids (id BIGINT PRIMARY KEY)');

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $conn->statement('CREATE TEMPORARY TABLE IF NOT EXISTS _stress_batch_ids (id BIGINT UNSIGNED PRIMARY KEY)');

            return;
        }

        $conn->statement('CREATE TEMP TABLE IF NOT EXISTS _stress_batch_ids (id INTEGER PRIMARY KEY)');
    }

    private function dropBatchTempTable(ConnectionInterface $conn, string $driver): void
    {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $conn->statement('DROP TEMPORARY TABLE IF EXISTS _stress_batch_ids');

            return;
        }

        $conn->statement('DROP TABLE IF EXISTS _stress_batch_ids');
    }

    private function seedReferenceTables(ConnectionInterface $conn, string $nowStr): void
    {
        if ($conn->table('stress_regions')->count() === 0) {
            $regions = [
                ['code' => 'NA-E', 'name' => 'North America East', 'hub_timezone' => 'America/New_York'],
                ['code' => 'NA-W', 'name' => 'North America West', 'hub_timezone' => 'America/Los_Angeles'],
                ['code' => 'EU-W', 'name' => 'Western Europe', 'hub_timezone' => 'Europe/Amsterdam'],
                ['code' => 'EU-C', 'name' => 'Central Europe', 'hub_timezone' => 'Europe/Berlin'],
                ['code' => 'EU-N', 'name' => 'Nordics', 'hub_timezone' => 'Europe/Stockholm'],
                ['code' => 'APAC-E', 'name' => 'East Asia', 'hub_timezone' => 'Asia/Tokyo'],
                ['code' => 'APAC-SE', 'name' => 'Southeast Asia', 'hub_timezone' => 'Asia/Singapore'],
                ['code' => 'APAC-S', 'name' => 'South Asia', 'hub_timezone' => 'Asia/Kolkata'],
                ['code' => 'LATAM-S', 'name' => 'South America', 'hub_timezone' => 'America/Sao_Paulo'],
                ['code' => 'LATAM-N', 'name' => 'Mexico & Central America', 'hub_timezone' => 'America/Mexico_City'],
                ['code' => 'MEA-AE', 'name' => 'Middle East', 'hub_timezone' => 'Asia/Dubai'],
                ['code' => 'AF-ZA', 'name' => 'Southern Africa', 'hub_timezone' => 'Africa/Johannesburg'],
            ];

            $conn->table('stress_regions')->insert(array_map(
                static fn (array $r, int $idx): array => [
                    'id' => $idx + 1,
                    ...$r,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ],
                $regions,
                array_keys($regions),
            ));
        }

        if ($conn->table('stress_organizations')->count() === 0) {
            $tiers = ['enterprise', 'growth', 'midmarket', 'startup'];
            $slaHours = [12, 24, 48, 72];
            $orgs = [];

            for ($i = 1; $i <= 250; $i++) {
                $orgs[] = [
                    'id' => $i,
                    'region_id' => (($i - 1) % 12) + 1,
                    'code' => sprintf('ORG-%03d', $i),
                    'name' => sprintf('Global Logistics Org %03d', $i),
                    'tier' => $tiers[($i - 1) % 4],
                    'sla_hours' => $slaHours[($i - 1) % 4],
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ];
            }

            $conn->table('stress_organizations')->insert($orgs);
        }

        if ($conn->table('stress_warehouses')->count() === 0) {
            $cities = [
                ['Newark', 'US'],
                ['Oakland', 'US'],
                ['Rotterdam', 'NL'],
                ['Hamburg', 'DE'],
                ['Gothenburg', 'SE'],
                ['Yokohama', 'JP'],
                ['Singapore', 'SG'],
                ['Mumbai', 'IN'],
                ['Santos', 'BR'],
                ['Manzanillo', 'MX'],
                ['Jebel Ali', 'AE'],
                ['Durban', 'ZA'],
            ];
            $warehouses = [];

            for ($i = 1; $i <= 80; $i++) {
                [$city, $country] = $cities[($i - 1) % count($cities)];
                $warehouses[] = [
                    'id' => $i,
                    'region_id' => (($i - 1) % 12) + 1,
                    'code' => sprintf('WH-%03d', $i),
                    'name' => sprintf('%s Hub #%02d', $city, $i),
                    'city' => $city,
                    'country_code' => $country,
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ];
            }

            $conn->table('stress_warehouses')->insert($warehouses);
        }

        if ($conn->table('stress_carriers')->count() === 0) {
            $classes = ['air', 'ocean', 'ground', 'rail'];
            $carriers = [];

            for ($i = 1; $i <= 40; $i++) {
                $class = $classes[($i - 1) % 4];
                $carriers[] = [
                    'id' => $i,
                    'code' => sprintf('CAR-%03d', $i),
                    'name' => sprintf('%s Carrier %02d', ucfirst($class), $i),
                    'service_class' => $class,
                    'on_time_rate' => 8650 + (($i * 31) % 1300),
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ];
            }

            $conn->table('stress_carriers')->insert($carriers);
        }

        if ($conn->table('stress_tags')->count() === 0) {
            $tags = [
                ['cold-chain', 'Cold Chain', 'info'],
                ['hazmat-certified', 'Hazmat Certified', 'danger'],
                ['priority-customs', 'Priority Customs', 'warning'],
                ['fragile-cargo', 'Fragile Cargo', 'warning'],
                ['bonded-transit', 'Bonded Transit', 'info'],
                ['oversized-freight', 'Oversized Freight', 'neutral'],
                ['vip-sla', 'VIP SLA', 'success'],
                ['expedited-air', 'Expedited Air', 'info'],
                ['port-congested', 'Port Congested', 'danger'],
                ['doc-verified', 'Docs Verified', 'success'],
                ['temp-monitored', 'Temp Monitored', 'info'],
                ['security-escort', 'Security Escort', 'danger'],
                ['lithium-battery', 'Lithium Battery', 'warning'],
                ['pharma-gdp', 'Pharma GDP', 'success'],
                ['high-value', 'High Value', 'warning'],
                ['split-manifest', 'Split Manifest', 'neutral'],
                ['broker-hold', 'Broker Hold', 'danger'],
                ['audit-flagged', 'Audit Flagged', 'danger'],
                ['cross-dock', 'Cross Dock', 'neutral'],
                ['last-mile', 'Last Mile', 'info'],
                ['consolidated', 'Consolidated', 'neutral'],
                ['green-lane', 'Green Lane', 'success'],
                ['night-haul', 'Night Haul', 'neutral'],
                ['return-authorized', 'Return Auth', 'warning'],
            ];

            $conn->table('stress_tags')->insert(array_map(
                static fn (array $tag, int $idx): array => [
                    'id' => $idx + 1,
                    'slug' => $tag[0],
                    'name' => $tag[1],
                    'tone' => $tag[2],
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ],
                $tags,
                array_keys($tags),
            ));
        }

        if ($conn instanceof Connection) {
            $this->syncPostgresSequences($conn, $conn->getDriverName());
        }
    }

    private function insertBatch(
        ConnectionInterface $conn,
        string $driver,
        int $idOffset,
        int $batchCount,
        string $nowStr,
        bool $skew,
    ): void {
        $conn->delete('DELETE FROM _stress_batch_ids');

        $conn->insert(
            'INSERT INTO _stress_batch_ids (id)
             WITH RECURSIVE d(x) AS (
                 SELECT 0
                 UNION ALL
                 SELECT x + 1 FROM d WHERE x < 9
             )
             SELECT ? + (d5.x * 100000 + d4.x * 10000 + d3.x * 1000 + d2.x * 100 + d1.x * 10 + d0.x + 1)
             FROM d d5, d d4, d d3, d d2, d d1, d d0
             WHERE (d5.x * 100000) < ?
               AND (d5.x * 100000 + d4.x * 10000) < ?
               AND (d5.x * 100000 + d4.x * 10000 + d3.x * 1000) < ?
               AND (d5.x * 100000 + d4.x * 10000 + d3.x * 1000 + d2.x * 100 + d1.x * 10 + d0.x + 1) <= ?',
            [$idOffset, $batchCount, $batchCount, $batchCount, $batchCount],
        );

        $orgExpr = $skew
            ? 'CASE WHEN id % 10 < 8 THEN 1 ELSE ((id * 17) % 249) + 2 END'
            : '((id * 17) % 250) + 1';

        $statusExpr = $skew
            ? "CASE
                WHEN id % 10000 = 0 THEN 'exception'
                WHEN id % 10 < 8 THEN 'in_transit'
                ELSE CASE (id * 31) % 7
                    WHEN 0 THEN 'draft'
                    WHEN 1 THEN 'manifested'
                    WHEN 2 THEN 'customs_hold'
                    WHEN 3 THEN 'out_for_delivery'
                    WHEN 4 THEN 'delivered'
                    WHEN 5 THEN 'delivered'
                    ELSE 'cancelled'
                END
            END"
            : "CASE (id * 31) % 20
                WHEN 0 THEN 'draft'
                WHEN 1 THEN 'draft'
                WHEN 2 THEN 'manifested'
                WHEN 3 THEN 'manifested'
                WHEN 4 THEN 'in_transit'
                WHEN 5 THEN 'in_transit'
                WHEN 6 THEN 'in_transit'
                WHEN 7 THEN 'in_transit'
                WHEN 8 THEN 'in_transit'
                WHEN 9 THEN 'in_transit'
                WHEN 10 THEN 'customs_hold'
                WHEN 11 THEN 'customs_hold'
                WHEN 12 THEN 'out_for_delivery'
                WHEN 13 THEN 'out_for_delivery'
                WHEN 14 THEN 'delivered'
                WHEN 15 THEN 'delivered'
                WHEN 16 THEN 'delivered'
                WHEN 17 THEN 'delivered'
                WHEN 18 THEN 'exception'
                ELSE 'cancelled'
            END";

        $refExpr = $this->formatSqlPrefixCode($driver, 'SHP-', 7, 'id');
        $custRefExpr = $this->formatSqlPrefixCode($driver, 'CUST-2026-', 7, 'id');
        $metadataExpr = $this->formatSqlMetadata($driver);
        $insuredExpr = $driver === 'pgsql' ? 'CASE WHEN id % 3 != 0 THEN TRUE ELSE FALSE END' : 'CASE WHEN id % 3 != 0 THEN 1 ELSE 0 END';
        $sigExpr = $driver === 'pgsql' ? 'CASE WHEN id % 4 = 0 THEN TRUE ELSE FALSE END' : 'CASE WHEN id % 4 = 0 THEN 1 ELSE 0 END';

        $dispatchedExpr = $this->formatSqlDateOffset($driver, '?', '-', '(id % 43200) + 60', 'minute');
        $etaExpr = $this->formatSqlDateOffset($driver, '?', '+', '(id % 240) + 4', 'hour');
        $deliveredExpr = $this->formatSqlDateOffset($driver, '?', '-', '(id % 10080) + 10', 'minute');
        $createdExpr = $this->formatSqlDateOffset($driver, '?', '-', '(id % 64800) + 120', 'minute');
        $deletedExpr = $this->formatSqlDateOffset($driver, '?', '-', '(id % 1440) + 5', 'minute');

        $conn->insert(
            "INSERT INTO stress_shipments (
                id,
                reference_code,
                organization_id,
                warehouse_id,
                carrier_id,
                status,
                priority,
                service_tier,
                declared_value_cents,
                weight_grams,
                risk_score,
                is_insured,
                requires_signature,
                metadata,
                dispatched_at,
                eta_at,
                delivered_at,
                created_at,
                updated_at,
                deleted_at
            )
            SELECT
                id,
                {$refExpr},
                {$orgExpr},
                ((id * 13) % 80) + 1,
                ((id * 7) % 40) + 1,
                {$statusExpr},
                CASE (id * 11) % 10
                    WHEN 0 THEN 'economy'
                    WHEN 1 THEN 'economy'
                    WHEN 2 THEN 'standard'
                    WHEN 3 THEN 'standard'
                    WHEN 4 THEN 'standard'
                    WHEN 5 THEN 'standard'
                    WHEN 6 THEN 'express'
                    WHEN 7 THEN 'express'
                    WHEN 8 THEN 'express'
                    ELSE 'critical'
                END,
                CASE id % 5
                    WHEN 0 THEN 'standard'
                    WHEN 1 THEN 'cold_chain'
                    WHEN 2 THEN 'hazmat'
                    WHEN 3 THEN 'oversized'
                    ELSE 'white_glove'
                END,
                ((id * 7919) % 4950000) + 5000,
                ((id * 3571) % 245000) + 500,
                (id * 37) % 101,
                {$insuredExpr},
                {$sigExpr},
                {$metadataExpr},
                CASE WHEN ((id * 31) % 20) <= 2 THEN NULL ELSE {$dispatchedExpr} END,
                CASE WHEN ((id * 31) % 20) <= 1 THEN NULL ELSE {$etaExpr} END,
                CASE WHEN ((id * 31) % 20) BETWEEN 14 AND 17 THEN {$deliveredExpr} ELSE NULL END,
                {$createdExpr},
                ?,
                CASE WHEN id % 50 = 0 THEN {$deletedExpr} ELSE NULL END
            FROM _stress_batch_ids",
            [$nowStr, $nowStr, $nowStr, $nowStr, $nowStr, $nowStr],
        );

        $conn->insert(
            "INSERT INTO stress_customs_declarations (
                shipment_id,
                declaration_number,
                clearance_status,
                duty_cents,
                broker_name,
                created_at,
                updated_at
            )
            SELECT
                id,
                {$custRefExpr},
                CASE id % 4
                    WHEN 0 THEN 'pending'
                    WHEN 1 THEN 'cleared'
                    WHEN 2 THEN 'held'
                    ELSE 'inspected'
                END,
                ((id * 1049) % 450000) + 1500,
                CASE id % 5
                    WHEN 0 THEN 'Kuehne + Nagel Customs'
                    WHEN 1 THEN 'DHL Global Forwarding'
                    WHEN 2 THEN 'Expeditors Intl'
                    WHEN 3 THEN 'DB Schenker Trade'
                    ELSE 'C.H. Robinson Customs'
                END,
                ?,
                ?
            FROM _stress_batch_ids
            WHERE id % 20 < 7",
            [$nowStr, $nowStr],
        );

        $hubCodeExpr = $this->formatSqlPrefixCode($driver, 'HUB-', 2, '((b.id * 13) % 80) + 1');
        $gtwCodeExpr = $this->formatSqlPrefixCode($driver, 'GTW-', 2, '(b.id % 12) + 1');
        $dstCodeExpr = $this->formatSqlPrefixCode($driver, 'DST-', 2, '((b.id + 5) % 24) + 1');

        $conn->insert(
            "INSERT INTO stress_shipment_legs (
                shipment_id,
                sequence,
                origin_code,
                destination_code,
                transport_mode,
                status,
                distance_km,
                created_at,
                updated_at
            )
            SELECT
                b.id,
                legs.seq_no,
                CASE WHEN legs.seq_no = 1 THEN {$hubCodeExpr} ELSE {$gtwCodeExpr} END,
                CASE WHEN legs.seq_no = 1 THEN {$gtwCodeExpr} ELSE {$dstCodeExpr} END,
                CASE (b.id + legs.seq_no) % 4
                    WHEN 0 THEN 'air'
                    WHEN 1 THEN 'ocean'
                    WHEN 2 THEN 'ground'
                    ELSE 'rail'
                END,
                CASE (b.id + legs.seq_no) % 4
                    WHEN 0 THEN 'scheduled'
                    WHEN 1 THEN 'departed'
                    WHEN 2 THEN 'arrived'
                    ELSE 'delayed'
                END,
                ((b.id * 293 + legs.seq_no * 137) % 8500) + 120,
                ?,
                ?
            FROM _stress_batch_ids b
            CROSS JOIN (SELECT 1 AS seq_no UNION ALL SELECT 2 AS seq_no) legs",
            [$nowStr, $nowStr],
        );

        $conn->insert(
            "INSERT INTO stress_shipment_tag (shipment_id, tag_id, assigned_by)
             SELECT id, (id % 24) + 1, 'system'
             FROM _stress_batch_ids
             UNION ALL
             SELECT id, ((id + 7) % 24) + 1, 'rules_engine'
             FROM _stress_batch_ids
             WHERE id % 2 = 0",
        );

        $noteDivExpr = in_array($driver, ['mysql', 'mariadb'], true) ? '(id DIV 4) % 5' : '(id / 4) % 5';
        $noteBodyExpr = match ($driver) {
            'pgsql' => "'Automated checkpoint note #' || id::text || ' for shipment SHP-' || LPAD(id::text, 7, '0') || '.'",
            'mysql', 'mariadb' => "CONCAT('Automated checkpoint note #', id, ' for shipment SHP-', LPAD(id, 7, '0'), '.')",
            default => "printf('Automated checkpoint note #%d for shipment SHP-%07d.', id, id)",
        };

        $conn->insert(
            "INSERT INTO stress_audit_notes (
                notable_type,
                notable_id,
                author,
                category,
                body,
                created_at
            )
            SELECT
                ?,
                id,
                CASE id % 4
                    WHEN 0 THEN 'Compliance Bot'
                    WHEN 1 THEN 'Alex Mercer'
                    WHEN 2 THEN 'Jordan Taylor'
                    ELSE 'Customs Desk'
                END,
                CASE {$noteDivExpr}
                    WHEN 0 THEN 'compliance'
                    WHEN 1 THEN 'customs'
                    WHEN 2 THEN 'damage'
                    WHEN 3 THEN 'routing'
                    ELSE 'sla'
                END,
                {$noteBodyExpr},
                ?
            FROM _stress_batch_ids
            WHERE id % 4 = 0",
            [StressShipment::class, $nowStr],
        );
    }

    private function formatSqlPrefixCode(string $driver, string $prefix, int $padWidth, string $expr): string
    {
        return match ($driver) {
            'pgsql' => "'{$prefix}' || LPAD(({$expr})::text, {$padWidth}, '0')",
            'mysql', 'mariadb' => "CONCAT('{$prefix}', LPAD({$expr}, {$padWidth}, '0'))",
            default => "printf('{$prefix}%0{$padWidth}d', {$expr})",
        };
    }

    private function formatSqlDateOffset(string $driver, string $placeholder, string $sign, string $offsetExpr, string $unit): string
    {
        if ($driver === 'pgsql') {
            return "(CAST({$placeholder} AS timestamp) {$sign} (({$offsetExpr}) * INTERVAL '1 {$unit}'))";
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $fn = $sign === '-' ? 'DATE_SUB' : 'DATE_ADD';
            $mysqlUnit = strtoupper($unit);

            return "{$fn}(CAST({$placeholder} AS DATETIME), INTERVAL ({$offsetExpr}) {$mysqlUnit})";
        }

        return "datetime({$placeholder}, printf('{$sign}%d {$unit}s', {$offsetExpr}))";
    }

    private function formatSqlMetadata(string $driver): string
    {
        $fn = match ($driver) {
            'pgsql' => 'json_build_object',
            'mysql', 'mariadb' => 'JSON_OBJECT',
            default => 'json_object',
        };

        $hsExpr = match ($driver) {
            'pgsql' => "(8400 + (id % 95))::text || '.' || LPAD((((id * 7) % 90) + 10)::text, 2, '0')",
            'mysql', 'mariadb' => "CONCAT(8400 + (id % 95), '.', LPAD(((id * 7) % 90) + 10, 2, '0'))",
            default => "printf('%04d.%02d', 8400 + (id % 95), ((id * 7) % 90) + 10)",
        };

        $brokerExpr = $this->formatSqlPrefixCode($driver, 'BRK-', 3, '(id % 45) + 1');

        return "{$fn}(
            'incoterms', CASE id % 5
                WHEN 0 THEN 'DDP'
                WHEN 1 THEN 'FOB'
                WHEN 2 THEN 'CIF'
                WHEN 3 THEN 'EXW'
                ELSE 'DAP'
            END,
            'hs_code', {$hsExpr},
            'temperature_c', CASE WHEN id % 5 = 1 THEN -18 + (id % 12) ELSE 18 + (id % 7) END,
            'broker_code', {$brokerExpr},
            'sla_breach_risk', CASE
                WHEN (id * 37) % 101 >= 80 THEN 'high'
                WHEN (id * 37) % 101 >= 50 THEN 'medium'
                ELSE 'low'
            END
        )";
    }

    /**
     * Idempotently upsert 12 dedicated adversarial shipments (SHP-ADV-0001..SHP-ADV-0012).
     */
    private function seedAdversarialShipments(ConnectionInterface $conn, string $driver, string $nowStr): void
    {
        $longUrl = 'https://stress.tabula.test/manifest/'.str_repeat('a1b2c3d4e5', 496).'zzzz';
        $longNoteFull = str_repeat('X', 5000);
        $longNoteBody = $driver === 'sqlite' ? $longNoteFull : mb_substr($longNoteFull, 0, 255);
        $rtlCjkEmoji = 'مراقبة الشحنات الحرجة | בדיקת עומס מערכת | 東京大阪緊急貨物 | 👨‍👩‍👧‍👦👩🏽‍🔬🏳️‍🌈';

        $allTagIds = $conn->table('stress_tags')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $firstOrgId = (int) ($conn->table('stress_organizations')->orderBy('id')->value('id') ?? 1);
        $firstWarehouseId = (int) ($conn->table('stress_warehouses')->orderBy('id')->value('id') ?? 1);
        $firstCarrierId = (int) ($conn->table('stress_carriers')->orderBy('id')->value('id') ?? 1);

        $cases = [
            [
                'reference_code' => 'SHP-ADV-0001',
                'status' => 'in_transit',
                'priority' => 'express',
                'service_tier' => 'standard',
                'declared_value_cents' => 250000,
                'weight_grams' => 12500,
                'risk_score' => 45,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DDP',
                    'hs_code' => '8471.30',
                    'temperature_c' => 20,
                    'broker_code' => 'BRK-ADV1',
                    'sla_breach_risk' => 'medium',
                    'long_payload_url' => $longUrl,
                    'adversarial_case' => 'long_5000_char_unbroken',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(48)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0001', 'clearance_status' => 'cleared', 'duty_cents' => 12000, 'broker_name' => 'Kuehne + Nagel Customs'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-01', 'destination_code' => 'DST-01', 'transport_mode' => 'air', 'status' => 'departed', 'distance_km' => 4200]],
                'tag_ids' => array_slice($allTagIds, 0, 2),
                'notes' => [['author' => 'Stress Harness', 'category' => 'compliance', 'body' => $longNoteBody]],
            ],
            [
                'reference_code' => 'SHP-ADV-0002',
                'status' => 'in_transit',
                'priority' => 'critical',
                'service_tier' => 'cold_chain',
                'declared_value_cents' => 490000,
                'weight_grams' => 42000,
                'risk_score' => 78,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'CIF',
                    'hs_code' => '3004.90',
                    'temperature_c' => -20,
                    'broker_code' => 'BRK-ADV2',
                    'sla_breach_risk' => 'high',
                    'adversarial_case' => 'all_24_tags_overflow',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(24)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0002', 'clearance_status' => 'inspected', 'duty_cents' => 35000, 'broker_name' => 'DHL Global Forwarding'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-02', 'destination_code' => 'DST-02', 'transport_mode' => 'air', 'status' => 'departed', 'distance_km' => 6100]],
                'tag_ids' => $allTagIds,
                'notes' => [['author' => 'Tag Stress Bot', 'category' => 'routing', 'body' => 'Attached all 24 operational tags to stress SelectCell overflow modal.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0003',
                'status' => 'draft',
                'priority' => 'economy',
                'service_tier' => 'standard',
                'declared_value_cents' => 15000,
                'weight_grams' => 3000,
                'risk_score' => 10,
                'is_insured' => false,
                'requires_signature' => false,
                'metadata' => [
                    'incoterms' => 'EXW',
                    'hs_code' => '8501.10',
                    'temperature_c' => 22,
                    'broker_code' => 'BRK-ADV3',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'null_timestamps',
                ],
                'dispatched_at' => null,
                'eta_at' => null,
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => null,
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-03', 'destination_code' => 'DST-03', 'transport_mode' => 'ground', 'status' => 'scheduled', 'distance_km' => 320]],
                'tag_ids' => array_slice($allTagIds, 0, 1),
                'notes' => [['author' => 'Null Tester', 'category' => 'sla', 'body' => 'All lifecycle timestamps intentionally NULL.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0004',
                'status' => 'customs_hold',
                'priority' => 'express',
                'service_tier' => 'white_glove',
                'declared_value_cents' => 875000,
                'weight_grams' => 19500,
                'risk_score' => 65,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DAP',
                    'hs_code' => '9018.90',
                    'temperature_c' => 15,
                    'broker_code' => 'BRK-ADV4',
                    'sla_breach_risk' => 'medium',
                    'unicode_payload' => $rtlCjkEmoji,
                    'adversarial_case' => 'rtl_cjk_zwj_emoji',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(72)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0004', 'clearance_status' => 'held', 'duty_cents' => 64000, 'broker_name' => 'Expeditors Intl'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-04', 'destination_code' => 'DST-04', 'transport_mode' => 'ocean', 'status' => 'delayed', 'distance_km' => 8900]],
                'tag_ids' => array_slice($allTagIds, 1, 3),
                'notes' => [['author' => 'i18n Inspector', 'category' => 'customs', 'body' => $rtlCjkEmoji]],
            ],
            [
                'reference_code' => 'SHP-ADV-0005',
                'status' => 'manifested',
                'priority' => 'economy',
                'service_tier' => 'standard',
                'declared_value_cents' => 0,
                'weight_grams' => 1,
                'risk_score' => 0,
                'is_insured' => false,
                'requires_signature' => false,
                'metadata' => [
                    'incoterms' => 'FOB',
                    'hs_code' => '4901.99',
                    'temperature_c' => 21,
                    'broker_code' => 'BRK-ADV5',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'zero_extremes',
                ],
                'dispatched_at' => null,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(96)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => null,
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-05', 'destination_code' => 'DST-05', 'transport_mode' => 'rail', 'status' => 'scheduled', 'distance_km' => 850]],
                'tag_ids' => [],
                'notes' => [['author' => 'Boundary Bot', 'category' => 'compliance', 'body' => 'Zero value and zero risk score boundary fixture.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0006',
                'status' => 'out_for_delivery',
                'priority' => 'critical',
                'service_tier' => 'oversized',
                'declared_value_cents' => 9999999999,
                'weight_grams' => 0,
                'risk_score' => 100,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DDP',
                    'hs_code' => '8802.40',
                    'temperature_c' => 19,
                    'broker_code' => 'BRK-ADV6',
                    'sla_breach_risk' => 'high',
                    'adversarial_case' => 'max_value_max_risk_zero_weight',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(12)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0006', 'clearance_status' => 'cleared', 'duty_cents' => 9950000, 'broker_name' => 'DB Schenker Trade'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-06', 'destination_code' => 'DST-06', 'transport_mode' => 'air', 'status' => 'arrived', 'distance_km' => 11200]],
                'tag_ids' => array_slice($allTagIds, 5, 4),
                'notes' => [['author' => 'Boundary Bot', 'category' => 'sla', 'body' => 'Max declared value 9999999999, max risk 100, zero weight division guard.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0007',
                'status' => 'in_transit',
                'priority' => 'standard',
                'service_tier' => 'standard',
                'declared_value_cents' => 55000,
                'weight_grams' => 7800,
                'risk_score' => 30,
                'is_insured' => true,
                'requires_signature' => false,
                'metadata' => [
                    'incoterms' => 'FOB',
                    'hs_code' => '8517.62',
                    'temperature_c' => 20,
                    'broker_code' => 'BRK-ADV7',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'missing_customs_and_legs',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(36)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => null,
                'legs' => [],
                'tag_ids' => array_slice($allTagIds, 2, 1),
                'notes' => [],
            ],
            [
                'reference_code' => 'SHP-ADV-0008',
                'status' => 'cancelled',
                'priority' => 'standard',
                'service_tier' => 'standard',
                'declared_value_cents' => 92000,
                'weight_grams' => 5400,
                'risk_score' => 55,
                'is_insured' => false,
                'requires_signature' => false,
                'metadata' => [
                    'incoterms' => 'EXW',
                    'hs_code' => '8473.30',
                    'temperature_c' => 18,
                    'broker_code' => 'BRK-ADV8',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'soft_deleted',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(48)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => $nowStr,
                'customs' => null,
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-08', 'destination_code' => 'DST-08', 'transport_mode' => 'ground', 'status' => 'scheduled', 'distance_km' => 450]],
                'tag_ids' => array_slice($allTagIds, 3, 2),
                'notes' => [['author' => 'Archive Auditor', 'category' => 'compliance', 'body' => 'Soft-deleted adversarial fixture for TrashedFilter checks.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0009',
                'status' => 'delivered',
                'priority' => 'express',
                'service_tier' => 'cold_chain',
                'declared_value_cents' => 310000,
                'weight_grams' => 8900,
                'risk_score' => 25,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DDP',
                    'hs_code' => '3002.15',
                    'temperature_c' => 4,
                    'broker_code' => 'BRK-ADV9',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'dst_spring_forward_timestamp',
                ],
                'dispatched_at' => '2026-03-29 01:30:00',
                'eta_at' => '2026-03-29 04:30:00',
                'delivered_at' => '2026-03-29 05:15:00',
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0009', 'clearance_status' => 'cleared', 'duty_cents' => 14500, 'broker_name' => 'C.H. Robinson Customs'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-09', 'destination_code' => 'DST-09', 'transport_mode' => 'air', 'status' => 'arrived', 'distance_km' => 2100]],
                'tag_ids' => array_slice($allTagIds, 0, 2),
                'notes' => [['author' => 'Clock Watcher', 'category' => 'routing', 'body' => 'DST spring-forward 2026-03-29 01:30:00 boundary fixture.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0010',
                'status' => 'delivered',
                'priority' => 'standard',
                'service_tier' => 'standard',
                'declared_value_cents' => 180000,
                'weight_grams' => 11200,
                'risk_score' => 15,
                'is_insured' => true,
                'requires_signature' => false,
                'metadata' => [
                    'incoterms' => 'CIF',
                    'hs_code' => '8542.31',
                    'temperature_c' => 20,
                    'broker_code' => 'BRK-ADV10',
                    'sla_breach_risk' => 'low',
                    'adversarial_case' => 'leap_day_timestamp',
                ],
                'dispatched_at' => '2024-02-29 23:59:59',
                'eta_at' => '2024-03-01 00:00:01',
                'delivered_at' => '2024-03-01 12:00:00',
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0010', 'clearance_status' => 'cleared', 'duty_cents' => 9800, 'broker_name' => 'Kuehne + Nagel Customs'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-10', 'destination_code' => 'DST-10', 'transport_mode' => 'ground', 'status' => 'arrived', 'distance_km' => 620]],
                'tag_ids' => array_slice($allTagIds, 4, 2),
                'notes' => [['author' => 'Calendar Auditor', 'category' => 'sla', 'body' => 'Leap-day 2024-02-29 23:59:59 timestamp fixture.']],
            ],
            [
                'reference_code' => 'SHP-ADV-0011',
                'status' => 'customs_hold',
                'priority' => 'critical',
                'service_tier' => 'hazmat',
                'declared_value_cents' => 10000,
                'weight_grams' => 2500,
                'risk_score' => 88,
                'is_insured' => false,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DAP',
                    'hs_code' => '2804.69',
                    'temperature_c' => 12,
                    'broker_code' => 'BRK-ADV11',
                    'sla_breach_risk' => 'high',
                    'adversarial_case' => 'high_duty_ratio_multi_notes',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(60)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0011', 'clearance_status' => 'held', 'duty_cents' => 25000, 'broker_name' => 'DHL Global Forwarding'],
                'legs' => [
                    ['sequence' => 1, 'origin_code' => 'HUB-11', 'destination_code' => 'GTW-01', 'transport_mode' => 'ocean', 'status' => 'arrived', 'distance_km' => 5400],
                    ['sequence' => 2, 'origin_code' => 'GTW-01', 'destination_code' => 'DST-11', 'transport_mode' => 'rail', 'status' => 'delayed', 'distance_km' => 980],
                ],
                'tag_ids' => array_slice($allTagIds, 8, 3),
                'notes' => [
                    ['author' => 'Customs Desk', 'category' => 'customs', 'body' => 'Duty assessment exceeds declared value (250% ratio).'],
                    ['author' => 'Hazmat Desk', 'category' => 'damage', 'body' => 'Secondary containment inspection verified intact.'],
                ],
            ],
            [
                'reference_code' => 'SHP-ADV-0012',
                'status' => 'exception',
                'priority' => 'critical',
                'service_tier' => 'hazmat',
                'declared_value_cents' => 760000,
                'weight_grams' => 34000,
                'risk_score' => 99,
                'is_insured' => true,
                'requires_signature' => true,
                'metadata' => [
                    'incoterms' => 'DDP',
                    'hs_code' => '2933.99',
                    'temperature_c' => -80,
                    'broker_code' => 'BRK-ADV12',
                    'sla_breach_risk' => 'high',
                    'adversarial_case' => 'ultra_cold_exception',
                ],
                'dispatched_at' => $nowStr,
                'eta_at' => CarbonImmutable::parse($nowStr, 'UTC')->addHours(18)->format('Y-m-d H:i:s'),
                'delivered_at' => null,
                'deleted_at' => null,
                'customs' => ['declaration_number' => 'CUST-ADV-0012', 'clearance_status' => 'pending', 'duty_cents' => 45000, 'broker_name' => 'Expeditors Intl'],
                'legs' => [['sequence' => 1, 'origin_code' => 'HUB-12', 'destination_code' => 'DST-12', 'transport_mode' => 'air', 'status' => 'delayed', 'distance_km' => 7200]],
                'tag_ids' => array_slice($allTagIds, 0, 5),
                'notes' => [['author' => 'Cold-Chain Telemetry', 'category' => 'sla', 'body' => 'Ultra-cold cryo exception excursion logged at -80C threshold.']],
            ],
        ];

        $this->syncPostgresSequences($conn, $driver);

        foreach ($cases as $case) {
            $existingId = $conn->table('stress_shipments')
                ->where('reference_code', $case['reference_code'])
                ->value('id');

            $attributes = [
                'reference_code' => $case['reference_code'],
                'organization_id' => $firstOrgId,
                'warehouse_id' => $firstWarehouseId,
                'carrier_id' => $firstCarrierId,
                'status' => $case['status'],
                'priority' => $case['priority'],
                'service_tier' => $case['service_tier'],
                'declared_value_cents' => $case['declared_value_cents'],
                'weight_grams' => $case['weight_grams'],
                'risk_score' => $case['risk_score'],
                'is_insured' => $case['is_insured'],
                'requires_signature' => $case['requires_signature'],
                'metadata' => json_encode($case['metadata'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'dispatched_at' => $case['dispatched_at'],
                'eta_at' => $case['eta_at'],
                'delivered_at' => $case['delivered_at'],
                'updated_at' => $nowStr,
                'deleted_at' => $case['deleted_at'],
            ];

            if ($existingId !== null) {
                $shipmentId = (int) $existingId;
                $conn->table('stress_shipments')
                    ->where('id', $shipmentId)
                    ->update($attributes);
            } else {
                $shipmentId = (int) $conn->table('stress_shipments')->insertGetId([
                    ...$attributes,
                    'created_at' => $nowStr,
                ]);
            }

            $conn->table('stress_customs_declarations')->where('shipment_id', $shipmentId)->delete();
            if ($case['customs'] !== null) {
                $conn->table('stress_customs_declarations')->insert([
                    'shipment_id' => $shipmentId,
                    ...$case['customs'],
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ]);
            }

            $conn->table('stress_shipment_legs')->where('shipment_id', $shipmentId)->delete();
            if ($case['legs'] !== []) {
                $conn->table('stress_shipment_legs')->insert(array_map(
                    static fn (array $leg): array => [
                        'shipment_id' => $shipmentId,
                        ...$leg,
                        'created_at' => $nowStr,
                        'updated_at' => $nowStr,
                    ],
                    $case['legs'],
                ));
            }

            $conn->table('stress_shipment_tag')->where('shipment_id', $shipmentId)->delete();
            if ($case['tag_ids'] !== []) {
                $conn->table('stress_shipment_tag')->insert(array_map(
                    static fn (int $tagId): array => [
                        'shipment_id' => $shipmentId,
                        'tag_id' => $tagId,
                        'assigned_by' => 'adversarial_seeder',
                    ],
                    $case['tag_ids'],
                ));
            }

            $conn->table('stress_audit_notes')
                ->where('notable_type', StressShipment::class)
                ->where('notable_id', $shipmentId)
                ->delete();

            if ($case['notes'] !== []) {
                $conn->table('stress_audit_notes')->insert(array_map(
                    static fn (array $note): array => [
                        'notable_type' => StressShipment::class,
                        'notable_id' => $shipmentId,
                        'author' => $note['author'],
                        'category' => $note['category'],
                        'body' => $note['body'],
                        'created_at' => $nowStr,
                    ],
                    $case['notes'],
                ));
            }
        }
    }

    private function printSummary(int $startedAt): void
    {
        $conn = DB::connection('stress');
        $elapsed = round((hrtime(true) - $startedAt) / 1_000_000_000, 2);

        $counts = [
            'stress_regions' => $conn->table('stress_regions')->count(),
            'stress_organizations' => $conn->table('stress_organizations')->count(),
            'stress_warehouses' => $conn->table('stress_warehouses')->count(),
            'stress_carriers' => $conn->table('stress_carriers')->count(),
            'stress_tags' => $conn->table('stress_tags')->count(),
            'stress_shipments' => $conn->table('stress_shipments')->count(),
            'stress_customs_declarations' => $conn->table('stress_customs_declarations')->count(),
            'stress_shipment_legs' => $conn->table('stress_shipment_legs')->count(),
            'stress_shipment_tag' => $conn->table('stress_shipment_tag')->count(),
            'stress_audit_notes' => $conn->table('stress_audit_notes')->count(),
        ];

        $totalRows = array_sum($counts);

        $this->table(
            ['Table', 'Rows'],
            array_map(
                static fn (string $table, int $count): array => [$table, number_format($count)],
                array_keys($counts),
                array_values($counts),
            ),
        );

        $this->info(sprintf('Seeded %s total rows in %.2fs.', number_format($totalRows), $elapsed));
    }
}
