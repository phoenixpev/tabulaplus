<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\DuplicateNormalizer;
use Tabula\Enums\HygieneSeverity;
use Tabula\Events\DuplicateClusterDismissed;
use Tabula\Events\TableHygieneScanned;
use Tabula\Hygiene\DataHygieneConfig;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Hygiene\DuplicateDetector;
use Tabula\Hygiene\DuplicateMatchRule;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\HygieneRule;
use Tabula\Jobs\ScanTableHygieneJob;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class DuplicateDetectionAndHygieneEndpointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createUsersTable();
        $this->runHygieneMigrations();
        HygieneTestState::reset();

        config()->set('tabula.hygiene.store', 'database');
        config()->set('tabula.hygiene.mode', 'auto');
        config()->set('tabula.hygiene.sync_row_threshold', 100);
        config()->set('tabula.hygiene.retention_days', 30);
        config()->set('tabula.hygiene.drivers.database.scope_resolver', static fn (): ?string => HygieneTestState::$tenant);
        config()->set('tabula.queue.tenant_list_resolver', null);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        HygieneTestState::reset();

        parent::tearDown();
    }

    public function test_oracle_prevention_omits_cross_tenant_and_partially_hidden_clusters_and_returns_404_on_dismiss(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $userA = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $teamA->id]);

        // Cross-tenant orders with identical order_number / notes (exact duplicate signature).
        $alphaOrder = Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'SHARED-DUP',
            'notes' => 'Exact duplicate text',
            'status' => 'pending',
            'internal_secret' => 'ALPHA-SSN-1234',
        ]);
        $betaOrder = Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'SHARED-DUP',
            'notes' => 'Exact duplicate text',
            'status' => 'pending',
            'internal_secret' => 'BETA-SSN-5678',
        ]);

        // Seed a cross-tenant cluster directly into store (1 visible row in team A, 1 hidden row in team B)
        // under tenant_scope 'shared-scope' to test live re-authorization oracle defense.
        HygieneTestState::$tenant = 'shared-scope';
        $crossClusterKey = DuplicateClusterData::computeClusterKey(
            'hygiene_orders',
            'shared-scope',
            [(string) $alphaOrder->id, (string) $betaOrder->id],
        );
        $this->app->make(HygieneManager::class)->store()->replaceClusters(
            'hygiene_orders',
            'shared-scope',
            [
                new DuplicateClusterData(
                    tableName: 'hygiene_orders',
                    tenantScope: 'shared-scope',
                    clusterKey: $crossClusterKey,
                    score: 1.0,
                    rowIds: [(string) $alphaOrder->id, (string) $betaOrder->id],
                    matchedRules: [['key' => 'order_number_exact', 'label' => 'Order Number Exact', 'score' => 1.0]],
                    status: 'open',
                    scannedAt: CarbonImmutable::now('UTC'),
                ),
            ],
            2,
            false,
            CarbonImmutable::now('UTC'),
        );

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');

        // User A queries /hygiene -> cluster has only 1 visible row -> OMITTED completely, counts are 0, beta data never leaked!
        $res = $this->actingAs($userA)->getJson('/hy-orders/hygiene')->assertOk();
        $res->assertJsonCount(0, 'clusters')
            ->assertJsonPath('summary.duplicate_clusters_count', 0)
            ->assertJsonPath('summary.duplicate_rows_count', 0);
        $this->assertStringNotContainsString('SHARED-DUP', $res->getContent());
        $this->assertStringNotContainsString('BETA-SSN-5678', $res->getContent());
        $this->assertSame([], $res->json('clusters'));

        // Attempting to dismiss or restore the partially hidden clusterKey MUST return 404 (no existence oracle).
        $this->actingAs($userA)
            ->postJson("/hy-orders/hygiene/duplicates/{$crossClusterKey}/dismiss", ['reason' => 'Probe'])
            ->assertStatus(404);
        $this->actingAs($userA)
            ->deleteJson("/hy-orders/hygiene/duplicates/{$crossClusterKey}/dismiss")
            ->assertStatus(404);

        // Fresh tenant-scoped scan under tenant-a finds 0 cross-tenant clusters against tenant-b.
        HygieneTestState::$tenant = 'tenant-a';
        $this->actingAs($userA)
            ->postJson('/hy-orders/hygiene/scan', ['scope' => 'duplicates'])
            ->assertOk()
            ->assertJsonPath('mode', 'sync')
            ->assertJsonPath('summary.duplicate_clusters_count', 0);
    }

    public function test_masked_text_cell_zero_leak_in_fuzzy_rejection_previews_messages_and_row_meta(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $user = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $team->id]);

        Order::create([
            'team_id' => $team->id,
            'order_number' => 'MSK-1',
            'notes' => 'Acme Corporation',
            'internal_secret' => 'TAX-SECRET-0001',
        ]);
        Order::create([
            'team_id' => $team->id,
            'order_number' => 'MSK-2',
            'notes' => 'Acme Corporation',
            'internal_secret' => 'TAX-SECRET-0002',
        ]);

        // 1. Fuzzy duplicate rule targeting MaskedTextCell rejects with InvalidArgumentException.
        $detector = $this->app->make(DuplicateDetector::class);
        $dupConfig = DuplicateDetectionConfig::make()->rules([
            DuplicateMatchRule::fuzzy('secret_fuzzy', 'internal_secret'),
        ]);
        $maskedCol = Column::make('internal_secret')->component(MaskedTextCell::make());

        try {
            $detector->detect($dupConfig, Order::all(), 'hygiene_orders', null, [$maskedCol]);
            $this->fail('Expected InvalidArgumentException when fuzzy rule targets MaskedTextCell.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MaskedTextCell', $e->getMessage());
        }

        // 2. GET /hy-orders and GET /hy-orders/hygiene never leak MaskedTextCell plaintext or column name in previews/messages.
        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');
        $this->actingAs($user)->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'])->assertOk();

        $hygieneJson = $this->actingAs($user)->getJson('/hy-orders/hygiene')->assertOk();
        $hygieneRaw = (string) $hygieneJson->getContent();
        $hygieneJson->assertJsonCount(1, 'clusters');
        $this->assertArrayNotHasKey('internal_secret', $hygieneJson->json('clusters.0.members.0.preview'));
        $this->assertStringNotContainsString('TAX-SECRET-0001', $hygieneRaw);
        $this->assertStringNotContainsString('TAX-SECRET-0002', $hygieneRaw);

        $dataJson = $this->actingAs($user)->getJson('/hy-orders')->assertOk();
        $dataRaw = (string) $dataJson->getContent();
        $this->assertStringNotContainsString('TAX-SECRET-0001', $dataRaw);
        $this->assertStringNotContainsString('TAX-SECRET-0002', $dataRaw);

        // Per-row hygiene metadata for protected/sensitive rule hides column name and plaintext message.
        $firstRowHygiene = $dataJson->json('data.0._hygiene');
        $this->assertNotNull($firstRowHygiene);
        $secretIssue = collect($firstRowHygiene['issues'])->firstWhere('rule_key', 'secret_present_check');
        $this->assertNotNull($secretIssue);
        $this->assertNull($secretIssue['column']);
        $this->assertSame('A protected field has a data-hygiene issue.', $secretIssue['message']);
    }

    public function test_broken_relation_uses_single_batched_query_on_page_load_and_hygiene_presets_filter_data(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $user = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $team->id]);
        $validCustomer = Customer::create(['name' => 'Real Customer', 'email' => 'real@acme.test']);

        // 4 valid-customer orders + 2 orphan-customer orders (6 rows total).
        for ($i = 1; $i <= 4; $i++) {
            Order::create([
                'team_id' => $team->id,
                'customer_id' => $validCustomer->id,
                'order_number' => "BR-OK-{$i}",
                'notes' => "Unique note {$i}",
            ]);
        }

        // Disable FK checks briefly to insert orphaned foreign key rows.
        Schema::disableForeignKeyConstraints();
        $orphanA = Order::create([
            'team_id' => $team->id,
            'customer_id' => 99991,
            'order_number' => 'BR-ORPHAN-1',
            'notes' => 'Dup Orphan Co',
        ]);
        $orphanB = Order::create([
            'team_id' => $team->id,
            'customer_id' => 99992,
            'order_number' => 'BR-ORPHAN-2',
            'notes' => 'Dup Orphan Co',
        ]);
        Schema::enableForeignKeyConstraints();

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');

        // Verify broken_relation issues execute EXACTLY 1 batched query against `customers` for all 6 rows.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $pageRes = $this->actingAs($user)->getJson('/hy-orders')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $customerQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains(strtolower((string) ($q['query'] ?? '')), 'from "customers"'),
        ));
        $this->assertCount(1, $customerQueries, 'Expected exactly 1 batched broken_relation query on customers.');

        // Verify auto-registered FilterPreset chips appear in schema.
        $presetKeys = collect($pageRes->json('schema.filter_presets'))->pluck('key')->all();
        $this->assertContains('_hygiene_issues', $presetKeys);
        $this->assertContains('_hygiene_duplicates', $presetKeys);

        // Scan so store-backed filter presets return accurate sets.
        $this->actingAs($user)->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'])->assertOk();

        $issuesFiltered = $this->actingAs($user)
            ->getJson('/hy-orders?filter_presets[]=_hygiene_issues')
            ->assertOk()
            ->json('data');
        $issueOrderNumbers = collect($issuesFiltered)->pluck('cells.order_number')->all();
        $this->assertContains('BR-ORPHAN-1', $issueOrderNumbers);
        $this->assertContains('BR-ORPHAN-2', $issueOrderNumbers);
        $this->assertNotContains('BR-OK-1', $issueOrderNumbers);

        $dupFiltered = $this->actingAs($user)
            ->getJson('/hy-orders?filter_presets[]=_hygiene_duplicates')
            ->assertOk()
            ->json('data');
        $dupOrderNumbers = collect($dupFiltered)->pluck('cells.order_number')->sort()->values()->all();
        $this->assertSame(['BR-ORPHAN-1', 'BR-ORPHAN-2'], $dupOrderNumbers);

        $this->assertNotNull($orphanA);
        $this->assertNotNull($orphanB);
    }

    public function test_sync_and_queued_scans_owner_isolation_idempotent_dismiss_restore_and_scoped_sub_tables(): void
    {
        Event::fake([TableHygieneScanned::class, DuplicateClusterDismissed::class]);

        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $alice = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $team->id]);
        $bob = HygieneUser::create(['name' => 'Bob', 'email' => 'bob@alpha.test', 'team_id' => $team->id]);

        $o1 = Order::create(['team_id' => $team->id, 'order_number' => 'DM-1', 'notes' => 'Duplicate Corp']);
        $o2 = Order::create(['team_id' => $team->id, 'order_number' => 'DM-2', 'notes' => 'Duplicate Corp']);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SAME-SKU', 'qty' => 1]);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SAME-SKU', 'qty' => 2]);

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');

        // 1. Sync scan (200 OK) with Idempotency-Key replay.
        $syncRes = $this->actingAs($alice)
            ->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'], ['Idempotency-Key' => 'scan-sync-1'])
            ->assertOk()
            ->assertJsonPath('mode', 'sync')
            ->assertJsonPath('summary.duplicate_clusters_count', 1);

        $this->actingAs($alice)
            ->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'], ['Idempotency-Key' => 'scan-sync-1'])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true');

        Event::assertDispatched(TableHygieneScanned::class, 1);
        $this->assertSame(1, $syncRes->json('summary.duplicate_clusters_count'));

        // 2. Queued scan (202 Accepted) when estimated rows > sync_row_threshold, plus owner-isolated 403 status poll.
        config()->set('tabula.hygiene.sync_row_threshold', 1);
        $scanId = '';
        Queue::fakeFor(function () use ($alice, $bob, &$scanId): void {
            $queuedRes = $this->actingAs($alice)
                ->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'])
                ->assertStatus(202)
                ->assertJsonPath('ok', true)
                ->assertJsonPath('mode', 'queued');

            $scanId = (string) $queuedRes->json('scan_id');
            $this->assertNotSame('', $scanId);
            Queue::assertPushed(ScanTableHygieneJob::class, static fn (ScanTableHygieneJob $j): bool => $j->scanId === $scanId);

            // Owner can poll status (200).
            $this->actingAs($alice)
                ->getJson("/hy-orders/hygiene/scan/{$scanId}")
                ->assertOk()
                ->assertJsonPath('scan_id', $scanId)
                ->assertJsonPath('status', 'queued');

            // Different user MUST receive 403 on status poll!
            $this->actingAs($bob)
                ->getJson("/hy-orders/hygiene/scan/{$scanId}")
                ->assertStatus(403);
        });

        config()->set('tabula.hygiene.sync_row_threshold', 100);

        // 3. Dismiss & restore cluster idempotently, verifying dismissal persists across rescans.
        $clusterKey = (string) $this->actingAs($alice)->getJson('/hy-orders/hygiene')->assertOk()->json('clusters.0.cluster_key');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $clusterKey);

        $dismissRes = $this->actingAs($alice)
            ->postJson("/hy-orders/hygiene/duplicates/{$clusterKey}/dismiss", ['reason' => 'Separate offices'], ['Idempotency-Key' => 'dim-1'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('cluster_key', $clusterKey)
            ->assertJsonPath('dismissed', true);

        $this->actingAs($alice)
            ->postJson("/hy-orders/hygiene/duplicates/{$clusterKey}/dismiss", ['reason' => 'Separate offices'], ['Idempotency-Key' => 'dim-1'])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('dismissed_at', $dismissRes->json('dismissed_at'));

        Event::assertDispatched(DuplicateClusterDismissed::class, 1);

        // Rescan keeps cluster dismissed and hidden unless include_dismissed=1.
        $this->actingAs($alice)->postJson('/hy-orders/hygiene/scan', ['scope' => 'duplicates'])->assertOk();
        $this->actingAs($alice)->getJson('/hy-orders/hygiene')->assertOk()->assertJsonCount(0, 'clusters');
        $this->actingAs($alice)
            ->getJson('/hy-orders/hygiene?include_dismissed=1')
            ->assertOk()
            ->assertJsonCount(1, 'clusters')
            ->assertJsonPath('clusters.0.dismissed', true);

        // Restore cluster idempotently.
        $this->actingAs($alice)
            ->deleteJson("/hy-orders/hygiene/duplicates/{$clusterKey}/dismiss", [], ['Idempotency-Key' => 'res-1'])
            ->assertOk()
            ->assertJsonPath('dismissed', false);

        $this->actingAs($alice)
            ->deleteJson("/hy-orders/hygiene/duplicates/{$clusterKey}/dismiss", [], ['Idempotency-Key' => 'res-1'])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->actingAs($alice)
            ->getJson('/hy-orders/hygiene')
            ->assertOk()
            ->assertJsonCount(1, 'clusters')
            ->assertJsonPath('clusters.0.dismissed', false);

        $this->assertNotNull($o2);
    }

    public function test_scoped_sub_table_hygiene_endpoints(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $alice = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $team->id]);

        $o1 = Order::create(['team_id' => $team->id, 'order_number' => 'SUB-1', 'notes' => 'Parent']);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SAME-SKU', 'qty' => 1]);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SAME-SKU', 'qty' => 2]);

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');

        $orderRowKey = (string) $this->actingAs($alice)->getJson('/hy-orders')->assertOk()->json('data.0._key');
        $details = $this->actingAs($alice)->getJson("/hy-orders/row/{$orderRowKey}/details")->assertOk();
        $scopedHygieneUrl = (string) $details->json('sub_tables.items.endpoints.hygiene');
        $scopedScanUrl = (string) $details->json('sub_tables.items.endpoints.hygiene_scan');

        $this->assertNotSame('', $scopedHygieneUrl);
        $this->assertNotSame('', $scopedScanUrl);

        $this->actingAs($alice)->postJson($scopedScanUrl, ['scope' => 'all'])->assertOk();
        $scopedHygiene = $this->actingAs($alice)->getJson($scopedHygieneUrl)->assertOk();
        $scopedHygiene->assertJsonCount(1, 'clusters');
        $scopedClusterKey = (string) $scopedHygiene->json('clusters.0.cluster_key');

        $scopedDismissTemplate = (string) $details->json('sub_tables.items.endpoints.hygiene_duplicate_dismiss');
        $scopedDismissUrl = str_replace('{clusterKey}', $scopedClusterKey, $scopedDismissTemplate);
        $this->actingAs($alice)->postJson($scopedDismissUrl, ['reason' => 'Sub ok'])->assertOk()->assertJsonPath('dismissed', true);
        $this->actingAs($alice)->deleteJson($scopedDismissUrl)->assertOk()->assertJsonPath('dismissed', false);
    }

    public function test_embed_strips_hygiene_schema_dynamic_summary_presets_and_row_metadata(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $user = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $team->id]);

        Order::create(['team_id' => $team->id, 'order_number' => 'EMB-1', 'notes' => 'Dup Embed']);
        Order::create(['team_id' => $team->id, 'order_number' => 'EMB-2', 'notes' => 'Dup Embed']);

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');
        $this->actingAs($user)->postJson('/hy-orders/hygiene/scan', ['scope' => 'all'])->assertOk();

        $embedUrl = HygieneOrdersTable::signedEmbedUrl(ttlMinutes: 15);
        $embedRes = $this->getJson($embedUrl)->assertOk();

        $embedRes->assertJsonPath('schema.capabilities.data_hygiene', false)
            ->assertJsonPath('schema.capabilities.duplicate_detection', false)
            ->assertJsonMissingPath('schema.hygiene')
            ->assertJsonMissingPath('dynamic.hygiene')
            ->assertJsonMissingPath('data.0._hygiene')
            ->assertJsonPath('endpoints.hygiene', null)
            ->assertJsonPath('endpoints.hygiene_scan', null)
            ->assertJsonPath('endpoints.hygiene_duplicate_dismiss', null);

        $presetKeys = collect($embedRes->json('schema.filter_presets'))->pluck('key')->all();
        $this->assertNotContains('_hygiene_issues', $presetKeys);
        $this->assertNotContains('_hygiene_duplicates', $presetKeys);
    }

    public function test_scan_hygiene_cli_and_prune_cli_dry_run_and_retention(): void
    {
        Event::fake([TableHygieneScanned::class]);

        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create(['team_id' => $team->id, 'order_number' => 'CLI-1', 'notes' => 'CLI Dup Co']);
        Order::create(['team_id' => $team->id, 'order_number' => 'CLI-2', 'notes' => 'CLI Dup Co']);

        Route::table('/hy-orders', HygieneOrdersTable::class)->name('hy.orders');

        // 1. Queued dispatch via CLI.
        Queue::fakeFor(function (): void {
            $this->assertSame(0, Artisan::call('tabula:scan-hygiene', [
                '--table' => HygieneOrdersTable::class,
                '--tenant' => 'tenant-cli',
            ]));
            Queue::assertPushed(ScanTableHygieneJob::class, static fn (ScanTableHygieneJob $j): bool => $j->tenantScope === 'tenant-cli');
        });

        // 2. Synchronous scan via CLI writes issues & clusters to DB store.
        $this->assertSame(0, Artisan::call('tabula:scan-hygiene', [
            '--table' => HygieneOrdersTable::class,
            '--tenant' => 'tenant-cli',
            '--sync' => true,
        ]));
        Event::assertDispatched(TableHygieneScanned::class, static fn (TableHygieneScanned $e): bool => $e->tenantScope === 'tenant-cli');
        $this->assertGreaterThanOrEqual(1, DB::table('tabula_duplicate_clusters')->where('tenant_scope', 'tenant-cli')->count());

        // 3. Invalid --scope fails cleanly.
        $this->assertSame(1, Artisan::call('tabula:scan-hygiene', ['--scope' => 'bogus']));

        // 4. Prune aged hygiene issues and duplicate clusters (supporting --dry-run).
        $oldAt = CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString();
        $freshAt = CarbonImmutable::now('UTC')->subDays(2)->toDateTimeString();

        DB::table('tabula_hygiene_issues')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'hygiene_orders',
                'tenant_scope' => 'tenant-cli',
                'row_id' => '901',
                'rule_key' => 'old_rule',
                'severity' => 'warning',
                'column_key' => 'notes',
                'message' => 'Old issue',
                'scanned_at' => $oldAt,
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'hygiene_orders',
                'tenant_scope' => 'tenant-cli',
                'row_id' => '902',
                'rule_key' => 'fresh_rule',
                'severity' => 'warning',
                'column_key' => 'notes',
                'message' => 'Fresh issue',
                'scanned_at' => $freshAt,
            ],
        ]);
        DB::table('tabula_duplicate_clusters')->where('tenant_scope', 'tenant-cli')->update(['scanned_at' => $oldAt]);

        $this->artisan('tabula:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('tabula_hygiene_issues')->whereIn('row_id', ['901', '902'])->count());
        $this->assertSame(1, DB::table('tabula_duplicate_clusters')->where('tenant_scope', 'tenant-cli')->count());

        $this->artisan('tabula:prune')->assertSuccessful();
        $this->assertSame(['902'], DB::table('tabula_hygiene_issues')->whereIn('row_id', ['901', '902'])->pluck('row_id')->all());
        $this->assertSame(0, DB::table('tabula_duplicate_clusters')->where('tenant_scope', 'tenant-cli')->count());
    }

    public function test_row_level_policy_table_does_not_leak_global_hygiene_counts_on_index_or_dynamic_hygiene(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $alice = HygieneUser::create(['name' => 'Alice', 'email' => 'alice@alpha.test', 'team_id' => $teamA->id]);

        Schema::disableForeignKeyConstraints();
        $orderA = Order::create(['team_id' => $teamA->id, 'customer_id' => 99991, 'order_number' => 'POL-A-1', 'notes' => 'Unique A']);
        $orderB1 = Order::create(['team_id' => $teamB->id, 'customer_id' => 99992, 'order_number' => 'POL-B-1', 'notes' => 'Dup Team B']);
        $orderB2 = Order::create(['team_id' => $teamB->id, 'customer_id' => 99993, 'order_number' => 'POL-B-2', 'notes' => 'Dup Team B']);
        $orderB3 = Order::create(['team_id' => $teamB->id, 'customer_id' => 99994, 'order_number' => 'POL-B-3', 'notes' => 'Unique B']);
        Schema::enableForeignKeyConstraints();

        HygieneTestState::$tenant = 'shared-policy-scope';
        $now = CarbonImmutable::now('UTC');
        $store = $this->app->make(HygieneManager::class)->store();

        $issues = [];
        foreach ([$orderA, $orderB1, $orderB2, $orderB3] as $orphan) {
            $issues[] = new HygieneIssueData(
                tableName: 'hygiene_policy_orders',
                tenantScope: 'shared-policy-scope',
                rowId: (string) $orphan->id,
                ruleKey: 'orphan_customer',
                severity: HygieneSeverity::Error,
                columnKey: 'customer_id',
                message: 'Missing Customer',
                scannedAt: $now,
            );
        }
        $store->replaceIssues('hygiene_policy_orders', 'shared-policy-scope', $issues, 4, false, $now);

        $clusterKey = DuplicateClusterData::computeClusterKey(
            'hygiene_policy_orders',
            'shared-policy-scope',
            [(string) $orderB1->id, (string) $orderB2->id],
        );
        $store->replaceClusters(
            'hygiene_policy_orders',
            'shared-policy-scope',
            [
                new DuplicateClusterData(
                    tableName: 'hygiene_policy_orders',
                    tenantScope: 'shared-policy-scope',
                    clusterKey: $clusterKey,
                    score: 1.0,
                    rowIds: [(string) $orderB1->id, (string) $orderB2->id],
                    matchedRules: [['key' => 'notes_exact', 'label' => 'Notes Exact', 'score' => 1.0]],
                    status: 'open',
                    scannedAt: $now,
                ),
            ],
            4,
            false,
            $now,
        );

        Route::table('/hy-policy', HygienePolicyOrdersTable::class)->name('hy.policy');

        $listRes = $this->actingAs($alice)->getJson('/hy-policy')->assertOk();
        $this->assertNull($listRes->json('dynamic.hygiene'));

        $hygieneRes = $this->actingAs($alice)->getJson('/hy-policy/hygiene')->assertOk();
        $hygieneRes->assertJsonPath('summary.issues_count', 1)
            ->assertJsonPath('summary.errors_count', 1)
            ->assertJsonPath('summary.warnings_count', 0)
            ->assertJsonPath('summary.info_count', 0)
            ->assertJsonPath('summary.duplicate_clusters_count', 0)
            ->assertJsonPath('summary.duplicate_rows_count', 0)
            ->assertJsonPath('summary.scanned_rows', 0)
            ->assertJsonPath('issues.total', 1)
            ->assertJsonCount(1, 'issues.data')
            ->assertJsonPath('rules.0.issue_count', 1)
            ->assertJsonCount(0, 'clusters');

        $raw = (string) $hygieneRes->getContent();
        $this->assertStringNotContainsString('POL-B-1', $raw);
        $this->assertStringNotContainsString('POL-B-2', $raw);
        $this->assertStringNotContainsString('POL-B-3', $raw);
    }

    private function createUsersTable(): void
    {
        Schema::create('hy_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });
    }

    private function runHygieneMigrations(): void
    {
        foreach ([
            'create_tabula_hygiene_issues_table.php.stub',
            'create_tabula_duplicate_clusters_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

final class HygieneTestState
{
    public static ?string $tenant = null;

    public static function reset(): void
    {
        self::$tenant = null;
    }
}

final class HygieneUser extends Authenticatable
{
    protected $table = 'hy_users';

    protected $guarded = [];
}

final class HygieneOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true);
    }

    public function query(): Builder
    {
        $user = request()->user();

        return Order::query()
            ->when(
                $user instanceof HygieneUser && $user->team_id !== null,
                static fn (Builder $q): Builder => $q->where('team_id', $user->team_id),
            )
            ->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('notes', 'Notes')->component(EditableTextCell::make()),
            TextColumn::make('customer_id', 'Customer ID'),
            Column::make('internal_secret', 'Tax ID')->component(
                MaskedTextCell::make()->maskUsing(static fn (string $raw): string => '****-'.substr($raw, -4)),
            ),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('fix_order', 'Fix Order')->handle(static fn () => null),
        ];
    }

    public function bulkActions(): array
    {
        return [
            MergeRecordsAction::make('merge_orders', 'Merge Orders'),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading($order->order_number)
                ->subTable('items', HygieneScopedItemsSubTable::class, static function (HygieneScopedItemsSubTable $sub) use ($order): void {
                    $sub->forOrder($order);
                });
        });
    }

    public function duplicateDetection(): ?DuplicateDetectionConfig
    {
        return DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::exact('notes_exact', 'notes', DuplicateNormalizer::LowerTrim),
            ])
            ->previewColumns(['order_number', 'notes', 'internal_secret'])
            ->mergeAction('merge_orders');
    }

    public function dataHygiene(): ?DataHygieneConfig
    {
        return DataHygieneConfig::make()
            ->showRowBadges(true)
            ->rules([
                HygieneRule::brokenRelation('orphan_customer', 'customer_id', 'customer', 'Missing Customer')
                    ->severity(HygieneSeverity::Error)
                    ->fixAction('fix_order'),
                HygieneRule::custom(
                    'secret_present_check',
                    static fn (Order $order): ?string => $order->internal_secret !== null
                        ? 'Secret '.$order->internal_secret
                        : null,
                    label: 'Secret Present',
                )->column('internal_secret'),
            ]);
    }
}

final class HygieneScopedItemsSubTable extends AbstractTable
{
    private ?Order $order = null;

    public function forOrder(Order $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function query(): Builder
    {
        $order = $this->order ?? $this->context()->parent('order');

        return OrderItem::query()->when(
            $order instanceof Order,
            static fn (Builder $q): Builder => $q->where('order_id', $order->id),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU'),
            TextColumn::make('qty', 'Qty'),
        ];
    }

    public function duplicateDetection(): ?DuplicateDetectionConfig
    {
        return DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::exact('sku_exact', 'sku', DuplicateNormalizer::LowerTrim),
            ])
            ->previewColumns(['sku', 'qty']);
    }

    public function dataHygiene(): ?DataHygieneConfig
    {
        return DataHygieneConfig::make()
            ->rules([
                HygieneRule::outlierRange('qty_outlier', 'qty', min: 1, max: 100),
            ]);
    }
}

final class HygienePolicyOrderPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function view(mixed $user, Order $order): bool
    {
        return $user instanceof HygieneUser && $order->team_id === $user->team_id;
    }
}

final class HygienePolicyOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'hygiene_policy_orders';
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(HygienePolicyOrderPolicy::class);
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $user = $context->request->user();
        if ($user instanceof HygieneUser && $user->team_id !== null) {
            $query->where('team_id', $user->team_id);
        }
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('customer_id', 'Customer ID'),
        ];
    }

    public function duplicateDetection(): ?DuplicateDetectionConfig
    {
        return DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::exact('notes_exact', 'notes', DuplicateNormalizer::LowerTrim),
            ])
            ->previewColumns(['order_number', 'notes']);
    }

    public function dataHygiene(): ?DataHygieneConfig
    {
        return DataHygieneConfig::make()
            ->rules([
                HygieneRule::brokenRelation('orphan_customer', 'customer_id', 'customer', 'Missing Customer')
                    ->severity(HygieneSeverity::Error),
            ]);
    }
}
