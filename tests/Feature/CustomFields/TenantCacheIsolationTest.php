<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\CustomFields;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\CustomFieldProvider;
use Tabula\CustomFields\CustomFieldDefinition;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\CustomFieldStorage;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\Enums\CustomFieldType;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableResponseCache;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use WeakReference;

final class TenantCacheIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        DatabaseCustomFieldProvider::flushRequestCache();
        DatabaseFormulaColumnProvider::flushRequestCache();

        TestSchema::migrate();

        foreach ([
            'create_tabula_custom_fields_table.php.stub',
            'create_tabula_formula_columns_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        $alpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create([
            'team_id' => $alpha->id,
            'order_number' => 'A-100',
            'status' => 'paid',
            'amount_cents' => 4000,
            'metadata' => ['tier' => 'gold-a'],
        ]);
        Order::create([
            'team_id' => $beta->id,
            'order_number' => 'B-200',
            'status' => 'paid',
            'amount_cents' => 8000,
            'metadata' => ['region' => 'eu-west'],
        ]);

        config()->set('tabula.preferences.drivers.database.scope_resolver', static function (Request $request): ?string {
            return $request->header('X-Tenant-Id');
        });
    }

    public function test_response_cache_and_schema_hash_isolate_and_invalidate_across_tenants_and_octane_requests(): void
    {
        DB::table('tabula_custom_fields')->insert([
            [
                'id' => '01CF_A',
                'table_name' => 'tenant_cache_orders',
                'tenant_scope' => 'tenant-a',
                'key' => 'tier',
                'label' => 'Tier A',
                'type' => 'text',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->tier',
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => '01CF_B',
                'table_name' => 'tenant_cache_orders',
                'tenant_scope' => 'tenant-b',
                'key' => 'region',
                'label' => 'Region B',
                'type' => 'text',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->region',
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('tabula_formula_columns')->insert([
            [
                'id' => '01FM_A',
                'table_name' => 'tenant_cache_orders',
                'tenant_scope' => 'tenant-a',
                'is_shared' => true,
                'key' => 'formula_a',
                'label' => 'Formula A',
                'expression' => 'amount_cents / 100',
                'format' => 'number',
                'sql_sortable' => false,
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => '01FM_B',
                'table_name' => 'tenant_cache_orders',
                'tenant_scope' => 'tenant-b',
                'is_shared' => true,
                'key' => 'formula_b',
                'label' => 'Formula B',
                'expression' => 'amount_cents * 2',
                'format' => 'number',
                'sql_sortable' => false,
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'tenant_cache_orders';
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                $tenant = request()->header('X-Tenant-Id');
                $teamSlug = $tenant === 'tenant-a' ? 'alpha' : 'beta';

                return Order::query()->whereHas('team', static fn (Builder $q): Builder => $q->where('slug', $teamSlug));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->cache(ttlSeconds: 300, varyByUser: false)
                    ->customFields(DatabaseCustomFieldProvider::class, static fn (CustomFieldsConfig $cf) => $cf
                        ->keyPrefix('cf_')
                        ->allowedJsonColumns(['metadata']))
                    ->formulaColumns(static fn (FormulaColumnsConfig $fc) => $fc
                        ->provider(DatabaseFormulaColumnProvider::class)
                        ->authorizeManage(static fn (): bool => true));
            }
        };

        Route::table('/tenant-cache-orders', $table::class)->name('tenant.cache.orders');

        // 1. Tenant A populates TableResponseCache
        $resA = $this->getJson('/tenant-cache-orders?include=schema,rows', ['X-Tenant-Id' => 'tenant-a']);
        $resA->assertOk();
        $colsA = array_column($resA->json('schema.columns'), 'key');
        $this->assertContains('cf_tier', $colsA);
        $this->assertContains('formula_a', $colsA);
        $this->assertNotContains('cf_region', $colsA);
        $this->assertNotContains('formula_b', $colsA);
        $this->assertSame('gold-a', $resA->json('data.0.cells.cf_tier'));
        $this->assertSame(40, $resA->json('data.0.cells.formula_a'));
        $hashA1 = (string) $resA->json('schema_hash');

        // 2. Tenant B hits same endpoint immediately -> must NOT receive Tenant A cached payload!
        $resB = $this->getJson('/tenant-cache-orders?include=schema,rows', ['X-Tenant-Id' => 'tenant-b']);
        $resB->assertOk();
        $colsB = array_column($resB->json('schema.columns'), 'key');
        $this->assertContains('cf_region', $colsB);
        $this->assertContains('formula_b', $colsB);
        $this->assertNotContains('cf_tier', $colsB);
        $this->assertNotContains('formula_a', $colsB);
        $this->assertSame('eu-west', $resB->json('data.0.cells.cf_region'));
        $this->assertSame(16000, $resB->json('data.0.cells.formula_b'));
        $this->assertNotSame($hashA1, (string) $resB->json('schema_hash'));

        // 3. Tenant A adds a custom field -> schema_hash changes & If-None-Match-Schema with stale hash returns fresh schema
        DB::table('tabula_custom_fields')->insert([
            'id' => '01CF_A2',
            'table_name' => 'tenant_cache_orders',
            'tenant_scope' => 'tenant-a',
            'key' => 'segment',
            'label' => 'Segment A',
            'type' => 'text',
            'storage_mode' => 'json',
            'storage_target' => 'metadata->segment',
            'position' => 2,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resA2 = $this->getJson('/tenant-cache-orders?include=schema,rows', [
            'X-Tenant-Id' => 'tenant-a',
            'If-None-Match-Schema' => $hashA1,
        ]);
        $resA2->assertOk();
        $this->assertNotNull($resA2->json('schema'));
        $colsA2 = array_column($resA2->json('schema.columns'), 'key');
        $this->assertContains('cf_segment', $colsA2);
        $hashA2 = (string) $resA2->json('schema_hash');
        $this->assertNotSame($hashA1, $hashA2);

        // Matching fresh schema hash hits 304/omitted schema optimization cleanly
        $resA3 = $this->getJson('/tenant-cache-orders?include=schema,rows', [
            'X-Tenant-Id' => 'tenant-a',
            'If-None-Match-Schema' => $hashA2,
        ]);
        $resA3->assertOk();
        $this->assertNull($resA3->json('schema'));

        // 4. Tenant A adds a formula via /set -> cache flushes & schema_hash updates cleanly
        $saveFormula = $this->postJson('/tenant-cache-orders/set', [
            'operation' => 'save_formula_column',
            'label' => 'Extra A',
            'expression' => 'amount_cents + 1',
            'format' => 'number',
        ], ['X-Tenant-Id' => 'tenant-a']);
        $saveFormula->assertOk();
        $hashA3 = (string) $saveFormula->json('schema_hash');
        $this->assertNotSame($hashA2, $hashA3);

        $resA4 = $this->getJson('/tenant-cache-orders?include=schema,rows', [
            'X-Tenant-Id' => 'tenant-a',
            'If-None-Match-Schema' => $hashA2,
        ]);
        $resA4->assertOk();
        $this->assertNotNull($resA4->json('schema'));
        $this->assertContains('formula_extra_a', array_column($resA4->json('schema.columns'), 'key'));

        // 5. Octane WeakMap isolation & GC check on shared singletons
        $container = Container::getInstance();
        /** @var TablePayloadSerializer $serializer */
        $serializer = $container->make(TablePayloadSerializer::class);
        /** @var TableQueryEngine $engine */
        $engine = $container->make(TableQueryEngine::class);
        /** @var TableResponseCache $cache */
        $cache = $container->make(TableResponseCache::class);
        $config = $table->resolveConfig();

        $requestA = Request::create('/tenant-cache-orders', 'GET', ['include' => 'schema,rows'], server: ['HTTP_X_TENANT_ID' => 'tenant-a']);
        $requestB = Request::create('/tenant-cache-orders', 'GET', ['include' => 'schema,rows'], server: ['HTTP_X_TENANT_ID' => 'tenant-b']);

        $state = new TableQueryState;
        $container->instance('request', $requestA);
        $builderA = TableBuilder::resolve($table, $config, $requestA);
        $payloadA = $serializer->serialize($table, $config, $state, $engine->execute($table, $config, $state, $requestA), $requestA);
        $cacheHits = 0;
        $cache->rememberPayload($table, $config, $state, $requestA, $payloadA['schema_hash'], true, function () use (&$cacheHits): array {
            $cacheHits++;

            return ['tenant' => 'a'];
        });
        $cachedA = $cache->rememberPayload($table, $config, $state, $requestA, $payloadA['schema_hash'], true, function () use (&$cacheHits): array {
            $cacheHits++;

            return ['tenant' => 'a-miss'];
        });

        $container->instance('request', $requestB);
        $builderB = TableBuilder::resolve($table, $config, $requestB);
        $payloadB = $serializer->serialize($table, $config, $state, $engine->execute($table, $config, $state, $requestB), $requestB);
        $cachedB = $cache->rememberPayload($table, $config, $state, $requestB, $payloadB['schema_hash'], true, function () use (&$cacheHits): array {
            $cacheHits++;

            return ['tenant' => 'b'];
        });

        $this->assertSame(['tenant' => 'a'], $cachedA);
        $this->assertSame(['tenant' => 'b'], $cachedB);
        $this->assertSame(2, $cacheHits);
        $this->assertNotSame($builderA->schemaFingerprint(), $builderB->schemaFingerprint());
        $this->assertNotSame($builderA->tenantScopeTokens(), $builderB->tenantScopeTokens());
        $this->assertNotSame($payloadA['schema_hash'], $payloadB['schema_hash']);

        $weakReqA = WeakReference::create($requestA);
        $container->forgetInstance('request');
        unset($requestA, $builderA, $payloadA);
        gc_collect_cycles();

        $this->assertNull($weakReqA->get(), 'Expected Request A and WeakMap caches to be garbage-collected under Octane.');
    }

    public function test_custom_tenant_resolver_isolates_cache_and_formula_can_reference_custom_field_with_zero_overhead_on_plain_tables(): void
    {
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): ?string => null);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                $org = (string) $request->header('X-Org-Id');

                if ($org === 'org-1') {
                    return [
                        new CustomFieldDefinition(
                            key: 'seats',
                            label: 'Seats',
                            type: CustomFieldType::Number,
                            storage: CustomFieldStorage::json('metadata', 'seats'),
                        ),
                    ];
                }

                return [];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'org:'.((string) $request->header('X-Org-Id'));
            }
        };

        $tableWithCf = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $provider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$provider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    FormulaColumn::make('projected_rev', 'Projected')
                        ->expression('COALESCE(cf_seats, 1) * 100')
                        ->compileToSql()
                        ->sortable(),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->cache(ttlSeconds: 300, varyByUser: false)
                    ->customFields(self::$provider, static fn (CustomFieldsConfig $cf) => $cf
                        ->keyPrefix('cf_')
                        ->allowedJsonColumns(['metadata'])
                        ->tenantResolver(static fn (Request $r): ?string => $r->header('X-Org-Id')));
            }
        };

        Order::query()->where('order_number', 'A-100')->update(['metadata' => json_encode(['seats' => 7], JSON_THROW_ON_ERROR)]);
        Route::table('/org-cf-orders', $tableWithCf::class)->name('org.cf.orders');

        $resOrg1 = $this->getJson('/org-cf-orders?include=schema,rows', ['X-Org-Id' => 'org-1']);
        $resOrg1->assertOk();
        $this->assertContains('cf_seats', array_column($resOrg1->json('schema.columns'), 'key'));
        $this->assertContains('projected_rev', array_column($resOrg1->json('schema.columns'), 'key'));
        $this->assertSame(700, $resOrg1->json('data.0.cells.projected_rev'));
        $this->assertSame(100, $resOrg1->json('data.1.cells.projected_rev'));

        // Different custom X-Org-Id header isolates response cache even though PreferenceManager scope_resolver returns null!
        // Since org-2 lacks cf_seats, projected_rev is fail-closed omitted rather than bleeding org-1's cached payload.
        $resOrg2 = $this->getJson('/org-cf-orders?include=schema,rows', ['X-Org-Id' => 'org-2']);
        $resOrg2->assertOk();
        $this->assertNotContains('cf_seats', array_column($resOrg2->json('schema.columns'), 'key'));
        $this->assertNotContains('projected_rev', array_column($resOrg2->json('schema.columns'), 'key'));
        $this->assertArrayNotHasKey('projected_rev', $resOrg2->json('data.0.cells'));

        // Plain table without CustomFields / FormulaColumns emits untouched schema & null fingerprint (0 overhead)
        $plainTable = new class extends AbstractTable
        {
            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number', 'Order #')];
            }
        };

        $req = Request::create('/plain', 'GET');
        $plainBuilder = TableBuilder::resolve($plainTable, $plainTable->resolveConfig(), $req);
        $this->assertNull($plainBuilder->schemaFingerprint());
        $this->assertSame([], $plainBuilder->tenantScopeTokens());

        Route::table('/plain-orders', $plainTable::class)->name('plain.orders');
        $plainRes = $this->getJson('/plain-orders?include=schema');
        $plainRes->assertOk();
        $this->assertArrayNotHasKey('formula_columns_manage', $plainRes->json('schema.capabilities'));
        $this->assertArrayNotHasKey('formulas', $plainRes->json('schema'));
    }
}
