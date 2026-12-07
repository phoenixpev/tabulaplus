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
 * Seeds the isolated 'stress' SQLite connection using fast chunked recursive digit-CTE inserts.
 */
final class SeedStressDataCommand extends Command
{
    protected $signature = 'demo:seed-stress
                            {--rows=1050000 : Number of primary shipment rows to generate}
                            {--fresh : Wipe and recreate stress tables before seeding}
                            {--chunk=100000 : Rows per CTE batch}
                            {--ensure-indexes : Ensure missing secondary indexes exist and run ANALYZE even when already seeded}';

    protected $description = 'Seed 1M+ shipment rows and multi-relation child records into the isolated stress SQLite database';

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

    public function handle(): int
    {
        $startedAt = hrtime(true);
        $targetRows = max(1, (int) $this->option('rows'));
        $chunkSize = min(1_000_000, max(100, (int) $this->option('chunk')));
        $fresh = (bool) $this->option('fresh');

        $dbPath = (string) config('database.connections.stress.database', database_path('stress.sqlite'));
        $isMemory = $dbPath === ':memory:' || str_starts_with($dbPath, 'file::memory:');

        if (! $isMemory) {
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

        $conn = DB::connection('stress');
        $existingRows = StressShipment::withTrashed()->count();
        $ensureIndexes = (bool) $this->option('ensure-indexes');

        if (! $fresh && $existingRows >= $targetRows) {
            $createdIndexes = $this->ensureSecondaryIndexes($conn, $isMemory, $ensureIndexes);

            if ($createdIndexes > 0) {
                $this->info(sprintf('Created %d missing secondary index(es) and refreshed SQLite statistics.', $createdIndexes));
            } elseif ($ensureIndexes) {
                $this->info('Verified secondary indexes and refreshed SQLite statistics.');
            }

            $this->info(sprintf(
                'Stress database already seeded with %s shipment row(s) (target: %s). Skipping.',
                number_format($existingRows),
                number_format($targetRows),
            ));
            $this->printSummary($startedAt);

            return self::SUCCESS;
        }

        $this->configureSqlitePragmas($conn, $isMemory);

        $fkRestoreValue = config('database.connections.stress.foreign_key_constraints', true) ? 'ON' : 'OFF';
        $conn->statement('PRAGMA foreign_keys = OFF');

        try {
            $nowStr = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $this->seedReferenceTables($conn, $nowStr);

            $baseId = (int) ($conn->table('stress_shipments')->max('id') ?? 0);
            $remaining = $targetRows - $existingRows;

            if ($remaining > 0) {
                foreach (array_keys(self::SECONDARY_INDEXES) as $indexName) {
                    $conn->statement("DROP INDEX IF EXISTS {$indexName}");
                }

                $conn->statement('CREATE TEMP TABLE IF NOT EXISTS _stress_batch_ids (id INTEGER PRIMARY KEY)');

                for ($offset = 0; $offset < $remaining; $offset += $chunkSize) {
                    $batchCount = min($chunkSize, $remaining - $offset);
                    $idOffset = $baseId + $offset;

                    $conn->transaction(function () use ($conn, $idOffset, $batchCount, $nowStr): void {
                        $this->insertBatch($conn, $idOffset, $batchCount, $nowStr);
                    });
                }

                $conn->statement('DROP TABLE IF EXISTS _stress_batch_ids');

                foreach (self::SECONDARY_INDEXES as $statement) {
                    $conn->statement($statement);
                }
            }

            $conn->statement('ANALYZE');
        } finally {
            $conn->statement('DROP TABLE IF EXISTS _stress_batch_ids');
            $conn->statement("PRAGMA foreign_keys = {$fkRestoreValue}");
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

    private function ensureSecondaryIndexes(ConnectionInterface $conn, bool $isMemory, bool $forceAnalyze = false): int
    {
        if (! $conn instanceof Connection || $conn->getDriverName() !== 'sqlite') {
            return 0;
        }

        /** @var list<object{name: string}> $rows */
        $rows = $conn->select("SELECT name FROM sqlite_master WHERE type = 'index'");
        $existing = [];

        foreach ($rows as $row) {
            $existing[$row->name] = true;
        }

        $missing = [];

        foreach (self::SECONDARY_INDEXES as $name => $statement) {
            if (! isset($existing[$name])) {
                $missing[$name] = $statement;
            }
        }

        if ($missing === [] && ! $forceAnalyze) {
            return 0;
        }

        $this->configureSqlitePragmas($conn, $isMemory);

        foreach ($missing as $statement) {
            $conn->statement($statement);
        }

        $conn->statement('ANALYZE');

        return count($missing);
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
    }

    private function insertBatch(ConnectionInterface $conn, int $idOffset, int $batchCount, string $nowStr): void
    {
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
                printf('SHP-%07d', id),
                ((id * 17) % 250) + 1,
                ((id * 13) % 80) + 1,
                ((id * 7) % 40) + 1,
                CASE (id * 31) % 20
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
                END,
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
                CASE WHEN id % 3 != 0 THEN 1 ELSE 0 END,
                CASE WHEN id % 4 = 0 THEN 1 ELSE 0 END,
                json_object(
                    'incoterms', CASE id % 5
                        WHEN 0 THEN 'DDP'
                        WHEN 1 THEN 'FOB'
                        WHEN 2 THEN 'CIF'
                        WHEN 3 THEN 'EXW'
                        ELSE 'DAP'
                    END,
                    'hs_code', printf('%04d.%02d', 8400 + (id % 95), ((id * 7) % 90) + 10),
                    'temperature_c', CASE WHEN id % 5 = 1 THEN -18 + (id % 12) ELSE 18 + (id % 7) END,
                    'broker_code', printf('BRK-%03d', (id % 45) + 1),
                    'sla_breach_risk', CASE
                        WHEN (id * 37) % 101 >= 80 THEN 'high'
                        WHEN (id * 37) % 101 >= 50 THEN 'medium'
                        ELSE 'low'
                    END
                ),
                CASE WHEN ((id * 31) % 20) <= 2 THEN NULL ELSE datetime(?, printf('-%d minutes', (id % 43200) + 60)) END,
                CASE WHEN ((id * 31) % 20) <= 1 THEN NULL ELSE datetime(?, printf('+%d hours', (id % 240) + 4)) END,
                CASE WHEN ((id * 31) % 20) BETWEEN 14 AND 17 THEN datetime(?, printf('-%d minutes', (id % 10080) + 10)) ELSE NULL END,
                datetime(?, printf('-%d minutes', (id % 64800) + 120)),
                ?,
                CASE WHEN id % 50 = 0 THEN datetime(?, printf('-%d minutes', (id % 1440) + 5)) ELSE NULL END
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
                printf('CUST-2026-%07d', id),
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
                CASE WHEN legs.seq_no = 1 THEN printf('HUB-%02d', ((b.id * 13) % 80) + 1) ELSE printf('GTW-%02d', (b.id % 12) + 1) END,
                CASE WHEN legs.seq_no = 1 THEN printf('GTW-%02d', (b.id % 12) + 1) ELSE printf('DST-%02d', ((b.id + 5) % 24) + 1) END,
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
                CASE (id / 4) % 5
                    WHEN 0 THEN 'compliance'
                    WHEN 1 THEN 'customs'
                    WHEN 2 THEN 'damage'
                    WHEN 3 THEN 'routing'
                    ELSE 'sla'
                END,
                printf('Automated checkpoint note #%d for shipment SHP-%07d.', id, id),
                ?
            FROM _stress_batch_ids
            WHERE id % 4 = 0",
            [StressShipment::class, $nowStr],
        );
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
