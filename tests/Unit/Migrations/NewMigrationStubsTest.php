<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Tests\TestCase;

final class NewMigrationStubsTest extends TestCase
{
    /**
     * @return array<string, array{
     *     stub: string,
     *     tables: array<string, array{
     *         columns: list<string>,
     *         indexes: array<string, array{columns: list<string>, unique: bool}>
     *     }>
     * }>
     */
    private function stubDefinitions(): array
    {
        return [
            'data_feeds' => [
                'stub' => 'create_tabula_data_feeds_table.php.stub',
                'tables' => [
                    'tabula_data_feeds' => [
                        'columns' => [
                            'id',
                            'table_name',
                            'table_class',
                            'route_name_prefix',
                            'route_params',
                            'tenant_scope',
                            'owner_id',
                            'name',
                            'format',
                            'token_hash',
                            'token_prefix',
                            'query_state',
                            'columns',
                            'max_rows',
                            'expires_at',
                            'revoked_at',
                            'last_accessed_at',
                            'access_count',
                            'created_at',
                            'updated_at',
                        ],
                        'indexes' => [
                            'tabula_feeds_token_hash_uniq' => [
                                'columns' => ['token_hash'],
                                'unique' => true,
                            ],
                            'tabula_feeds_table_tenant_owner_idx' => [
                                'columns' => ['table_name', 'tenant_scope', 'owner_id'],
                                'unique' => false,
                            ],
                            'tabula_feeds_expiry_revoked_idx' => [
                                'columns' => ['expires_at', 'revoked_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                ],
            ],
            'partner_portals' => [
                'stub' => 'create_tabula_partner_portals_table.php.stub',
                'tables' => [
                    'tabula_partner_portals' => [
                        'columns' => [
                            'id',
                            'table_name',
                            'table_class',
                            'route_name_prefix',
                            'route_params',
                            'tenant_scope',
                            'label',
                            'recipient_email',
                            'token_hash',
                            'token_prefix',
                            'scope_values',
                            'allowed_columns',
                            'allowed_editable_columns',
                            'allowed_actions',
                            'allow_attachments_view',
                            'allow_attachments_upload',
                            'allow_attachments_delete',
                            'allow_comments_view',
                            'allow_comments_create',
                            'allow_exports',
                            'allowed_export_formats',
                            'require_otp',
                            'max_uses',
                            'use_count',
                            'rate_limit_per_minute',
                            'created_by_actor_id',
                            'expires_at',
                            'revoked_at',
                            'last_accessed_at',
                            'metadata',
                            'created_at',
                            'updated_at',
                        ],
                        'indexes' => [
                            'tabula_portals_token_hash_uniq' => [
                                'columns' => ['token_hash'],
                                'unique' => true,
                            ],
                            'tabula_portals_table_tenant_revoked_idx' => [
                                'columns' => ['table_name', 'tenant_scope', 'revoked_at'],
                                'unique' => false,
                            ],
                            'tabula_portals_expiry_revoked_idx' => [
                                'columns' => ['expires_at', 'revoked_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                    'tabula_partner_portal_sessions' => [
                        'columns' => [
                            'id',
                            'grant_id',
                            'session_token_hash',
                            'ip_hash',
                            'user_agent_hash',
                            'expires_at',
                            'revoked_at',
                            'last_seen_at',
                            'created_at',
                            'updated_at',
                        ],
                        'indexes' => [
                            'tabula_portal_sessions_token_hash_uniq' => [
                                'columns' => ['session_token_hash'],
                                'unique' => true,
                            ],
                            'tabula_portal_sessions_grant_idx' => [
                                'columns' => ['grant_id', 'revoked_at'],
                                'unique' => false,
                            ],
                            'tabula_portal_sessions_expiry_idx' => [
                                'columns' => ['expires_at', 'revoked_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                ],
            ],
            'trigger_runs' => [
                'stub' => 'create_tabula_trigger_runs_table.php.stub',
                'tables' => [
                    'tabula_trigger_runs' => [
                        'columns' => [
                            'id',
                            'table_name',
                            'table_class',
                            'trigger_key',
                            'tenant_scope',
                            'row_id',
                            'event',
                            'dedup_hash',
                            'outcome',
                            'depth',
                            'actions_executed',
                            'error',
                            'executed_at',
                        ],
                        'indexes' => [
                            'tabula_trigger_runs_lookup_idx' => [
                                'columns' => ['table_name', 'trigger_key', 'tenant_scope', 'executed_at'],
                                'unique' => false,
                            ],
                            'tabula_trigger_runs_dedup_idx' => [
                                'columns' => ['dedup_hash', 'executed_at'],
                                'unique' => false,
                            ],
                            'tabula_trigger_runs_prune_idx' => [
                                'columns' => ['executed_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                ],
            ],
            'hygiene_issues' => [
                'stub' => 'create_tabula_hygiene_issues_table.php.stub',
                'tables' => [
                    'tabula_hygiene_issues' => [
                        'columns' => [
                            'id',
                            'table_name',
                            'tenant_scope',
                            'row_id',
                            'rule_key',
                            'severity',
                            'column_key',
                            'message',
                            'scanned_at',
                        ],
                        'indexes' => [
                            'tabula_hygiene_issue_uniq' => [
                                'columns' => ['table_name', 'tenant_scope', 'row_id', 'rule_key'],
                                'unique' => true,
                            ],
                            'tabula_hygiene_sev_idx' => [
                                'columns' => ['table_name', 'tenant_scope', 'severity'],
                                'unique' => false,
                            ],
                            'tabula_hygiene_prune_idx' => [
                                'columns' => ['scanned_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                ],
            ],
            'duplicate_clusters' => [
                'stub' => 'create_tabula_duplicate_clusters_table.php.stub',
                'tables' => [
                    'tabula_duplicate_clusters' => [
                        'columns' => [
                            'id',
                            'table_name',
                            'tenant_scope',
                            'cluster_key',
                            'score',
                            'row_ids',
                            'matched_rules',
                            'status',
                            'dismissed_by',
                            'dismiss_reason',
                            'dismissed_at',
                            'scanned_at',
                            'created_at',
                            'updated_at',
                        ],
                        'indexes' => [
                            'tabula_dup_cluster_uniq' => [
                                'columns' => ['table_name', 'tenant_scope', 'cluster_key'],
                                'unique' => true,
                            ],
                            'tabula_dup_cluster_list_idx' => [
                                'columns' => ['table_name', 'tenant_scope', 'status', 'score'],
                                'unique' => false,
                            ],
                            'tabula_dup_cluster_prune_idx' => [
                                'columns' => ['scanned_at'],
                                'unique' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function loadMigration(string $stub): Migration
    {
        $path = dirname(__DIR__, 3).'/database/migrations/'.$stub;
        $this->assertFileExists($path);

        $migration = require $path;
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    public function test_all_five_migration_stubs_create_and_drop_expected_schema(): void
    {
        foreach ($this->stubDefinitions() as $name => $definition) {
            $migration = $this->loadMigration($definition['stub']);

            foreach (array_keys($definition['tables']) as $table) {
                $this->assertFalse(Schema::hasTable($table), "Table [{$table}] should not exist before up().");
            }

            $migration->up();

            foreach ($definition['tables'] as $table => $spec) {
                $this->assertTrue(Schema::hasTable($table), "Table [{$table}] should exist after up() for [{$name}].");
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $table);

                $actualColumns = Schema::getColumnListing($table);
                sort($actualColumns);
                $expectedColumns = $spec['columns'];
                sort($expectedColumns);
                $this->assertSame($expectedColumns, $actualColumns, "Column mismatch on table [{$table}].");

                foreach ($actualColumns as $column) {
                    $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $column);
                }

                $this->assertSame([], Schema::getForeignKeys($table), "Table [{$table}] must not define DB foreign keys.");

                $indexesByName = [];
                $hasIdPrimaryKey = false;

                foreach (Schema::getIndexes($table) as $index) {
                    $indexesByName[$index['name']] = $index;

                    if ($index['primary'] === true && $index['columns'] === ['id']) {
                        $hasIdPrimaryKey = true;
                    }
                }

                $this->assertTrue($hasIdPrimaryKey, "Table [{$table}] must define ULID primary key on [id].");

                foreach ($spec['indexes'] as $indexName => $expectedIndex) {
                    $this->assertLessThanOrEqual(64, strlen($indexName), "Index [{$indexName}] exceeds MySQL 64-char limit.");
                    $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $indexName);
                    $this->assertArrayHasKey($indexName, $indexesByName, "Missing index [{$indexName}] on table [{$table}].");
                    $this->assertSame($expectedIndex['columns'], $indexesByName[$indexName]['columns'], "Index [{$indexName}] column mismatch.");
                    $this->assertSame($expectedIndex['unique'], $indexesByName[$indexName]['unique'], "Index [{$indexName}] unique flag mismatch.");
                }
            }

            $migration->down();

            foreach (array_keys($definition['tables']) as $table) {
                $this->assertFalse(Schema::hasTable($table), "Table [{$table}] should be dropped after down().");
            }

            // down() must remain idempotent when re-run
            $migration->down();

            foreach (array_keys($definition['tables']) as $table) {
                $this->assertFalse(Schema::hasTable($table), "Table [{$table}] should remain absent after repeated down().");
            }
        }
    }

    public function test_migration_stubs_respect_configured_table_names_and_connection(): void
    {
        $overrides = [
            [
                'stub' => 'create_tabula_data_feeds_table.php.stub',
                'connection_key' => 'tabula.feeds.drivers.database.connection',
                'tables' => [
                    'tabula.feeds.drivers.database.table' => ['default' => 'tabula_data_feeds', 'custom' => 'custom_data_feeds'],
                ],
            ],
            [
                'stub' => 'create_tabula_partner_portals_table.php.stub',
                'connection_key' => 'tabula.partner_portals.drivers.database.connection',
                'tables' => [
                    'tabula.partner_portals.drivers.database.grants_table' => ['default' => 'tabula_partner_portals', 'custom' => 'custom_partner_portals'],
                    'tabula.partner_portals.drivers.database.sessions_table' => ['default' => 'tabula_partner_portal_sessions', 'custom' => 'custom_partner_portal_sessions'],
                ],
            ],
            [
                'stub' => 'create_tabula_trigger_runs_table.php.stub',
                'connection_key' => 'tabula.row_triggers.drivers.database.connection',
                'tables' => [
                    'tabula.row_triggers.drivers.database.runs_table' => ['default' => 'tabula_trigger_runs', 'custom' => 'custom_trigger_runs'],
                ],
            ],
            [
                'stub' => 'create_tabula_hygiene_issues_table.php.stub',
                'connection_key' => 'tabula.hygiene.drivers.database.connection',
                'tables' => [
                    'tabula.hygiene.drivers.database.issues_table' => ['default' => 'tabula_hygiene_issues', 'custom' => 'custom_hygiene_issues'],
                ],
            ],
            [
                'stub' => 'create_tabula_duplicate_clusters_table.php.stub',
                'connection_key' => 'tabula.hygiene.drivers.database.connection',
                'tables' => [
                    'tabula.hygiene.drivers.database.clusters_table' => ['default' => 'tabula_duplicate_clusters', 'custom' => 'custom_duplicate_clusters'],
                ],
            ],
        ];

        Config::set('database.connections.tabula_alt', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        foreach ($overrides as $entry) {
            Config::set($entry['connection_key'], 'tabula_alt');

            foreach ($entry['tables'] as $configKey => $names) {
                Config::set($configKey, $names['custom']);
            }

            $migration = $this->loadMigration($entry['stub']);
            $migration->up();

            foreach ($entry['tables'] as $names) {
                $this->assertTrue(Schema::connection('tabula_alt')->hasTable($names['custom']));
                $this->assertFalse(Schema::connection('tabula_alt')->hasTable($names['default']));
                $this->assertFalse(Schema::hasTable($names['custom']));
            }

            $migration->down();

            foreach ($entry['tables'] as $names) {
                $this->assertFalse(Schema::connection('tabula_alt')->hasTable($names['custom']));
            }

            Config::set($entry['connection_key'], null);

            foreach ($entry['tables'] as $configKey => $names) {
                Config::set($configKey, $names['default']);
            }
        }
    }

    public function test_defaults_null_tenant_scope_and_unique_constraints(): void
    {
        $migrations = array_map(
            fn (array $def): Migration => $this->loadMigration($def['stub']),
            $this->stubDefinitions(),
        );

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $now = '2026-12-23 19:00:00';
        $feedHash = hash('sha256', 'feed-token-1');
        DB::table('tabula_data_feeds')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => 'orders',
            'table_class' => 'App\\Tables\\OrdersTable',
            'route_name_prefix' => 'orders',
            'tenant_scope' => null,
            'owner_id' => 'user-1',
            'name' => 'Open orders',
            'format' => 'ics',
            'token_hash' => $feedHash,
            'token_prefix' => 'tb_fd_01234567',
            'query_state' => json_encode([]),
            'expires_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $feedRow = DB::table('tabula_data_feeds')->where('token_hash', $feedHash)->first();
        $this->assertNotNull($feedRow);
        $this->assertNull($feedRow->tenant_scope);
        $this->assertSame(1000, (int) $feedRow->max_rows);
        $this->assertSame(0, (int) $feedRow->access_count);

        $grantId = (string) Str::ulid();
        $portalHash = hash('sha256', 'portal-token-1');
        DB::table('tabula_partner_portals')->insert([
            'id' => $grantId,
            'table_name' => 'orders',
            'table_class' => 'App\\Tables\\OrdersTable',
            'route_name_prefix' => 'orders',
            'tenant_scope' => null,
            'label' => 'Acme Portal',
            'token_hash' => $portalHash,
            'token_prefix' => 'tb_pt_01234567',
            'scope_values' => json_encode(['vendor_id' => 42]),
            'allowed_columns' => json_encode(['order_number']),
            'expires_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $portalRow = DB::table('tabula_partner_portals')->where('id', $grantId)->first();
        $this->assertNotNull($portalRow);
        $this->assertSame(0, (int) $portalRow->allow_attachments_view);
        $this->assertSame(0, (int) $portalRow->allow_attachments_upload);
        $this->assertSame(0, (int) $portalRow->allow_attachments_delete);
        $this->assertSame(0, (int) $portalRow->allow_comments_view);
        $this->assertSame(0, (int) $portalRow->allow_comments_create);
        $this->assertSame(0, (int) $portalRow->allow_exports);
        $this->assertSame(0, (int) $portalRow->require_otp);
        $this->assertSame(0, (int) $portalRow->use_count);

        DB::table('tabula_partner_portal_sessions')->insert([
            'id' => (string) Str::ulid(),
            'grant_id' => $grantId,
            'session_token_hash' => hash('sha256', 'session-1'),
            'expires_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('tabula_trigger_runs')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => 'orders',
            'table_class' => 'App\\Tables\\OrdersTable',
            'trigger_key' => 'escalate_overdue',
            'tenant_scope' => null,
            'row_id' => '101',
            'event' => 'sla_elapsed',
            'outcome' => 'executed',
            'executed_at' => $now,
        ]);

        $triggerRow = DB::table('tabula_trigger_runs')->first();
        $this->assertNotNull($triggerRow);
        $this->assertSame(0, (int) $triggerRow->depth);

        DB::table('tabula_hygiene_issues')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => 'orders',
            'tenant_scope' => 'tenant-a',
            'row_id' => '101',
            'rule_key' => 'missing_email',
            'severity' => 'error',
            'message' => 'Email is required.',
            'scanned_at' => $now,
        ]);

        $clusterKey = hash('sha256', 'orders|tenant-a|101,102');
        DB::table('tabula_duplicate_clusters')->insert([
            'id' => (string) Str::ulid(),
            'table_name' => 'orders',
            'tenant_scope' => 'tenant-a',
            'cluster_key' => $clusterKey,
            'score' => 0.9425,
            'row_ids' => json_encode(['101', '102']),
            'matched_rules' => json_encode([['key' => 'email_exact', 'label' => 'Email', 'score' => 1.0]]),
            'scanned_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $clusterRow = DB::table('tabula_duplicate_clusters')->first();
        $this->assertNotNull($clusterRow);
        $this->assertSame('open', $clusterRow->status);

        $this->assertThrowsUniqueViolation(static function () use ($feedHash, $now): void {
            DB::table('tabula_data_feeds')->insert([
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'table_class' => 'App\\Tables\\OrdersTable',
                'route_name_prefix' => 'orders',
                'owner_id' => 'user-2',
                'name' => 'Duplicate token',
                'format' => 'csv',
                'token_hash' => $feedHash,
                'token_prefix' => 'tb_fd_01234567',
                'query_state' => json_encode([]),
                'expires_at' => $now,
            ]);
        });

        $this->assertThrowsUniqueViolation(static function () use ($now): void {
            DB::table('tabula_hygiene_issues')->insert([
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'tenant_scope' => 'tenant-a',
                'row_id' => '101',
                'rule_key' => 'missing_email',
                'severity' => 'error',
                'message' => 'Duplicate issue.',
                'scanned_at' => $now,
            ]);
        });

        $this->assertThrowsUniqueViolation(static function () use ($clusterKey, $now): void {
            DB::table('tabula_duplicate_clusters')->insert([
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'tenant_scope' => 'tenant-a',
                'cluster_key' => $clusterKey,
                'score' => 0.9000,
                'row_ids' => json_encode(['101', '102']),
                'matched_rules' => json_encode([]),
                'scanned_at' => $now,
            ]);
        });

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
    }

    private function assertThrowsUniqueViolation(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected QueryException for unique constraint violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
