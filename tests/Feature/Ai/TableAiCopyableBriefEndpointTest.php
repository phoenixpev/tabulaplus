<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Events\TableAiBriefCopied;
use Tabula\Events\TableSnapshotCreated;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Snapshots\SnapshotManager;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

final class TableAiCopyableBriefEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_shareable_snapshots_table.php.stub';
        $migration->up();
    }

    public function test_opt_in_and_multi_gating_across_capabilities_schema_ai_and_public_embed(): void
    {
        Order::create(['order_number' => 'BR-1', 'status' => 'paid', 'amount_cents' => 1500]);

        Route::table('/brief-default', BriefDefaultSummarizeOnlyTable::class)->name('brief.default');
        Route::table('/brief-no-summarize', BriefWithoutSummarizeTable::class)->name('brief.no_sum');
        Route::table('/brief-no-snap', BriefWithoutSnapshotsTable::class)->name('brief.no_snap');
        Route::table('/brief-denied-snap', BriefClosureDeniedSnapshotsTable::class)->name('brief.denied_snap');
        Route::table('/brief-policy-snap', BriefPolicySnapshotsTable::class)->name('brief.policy_snap');
        Route::table('/brief-full', BriefFullFeatureTable::class)->name('brief.full');

        // 1. Default summarize(true) without copyableBrief(true) => all brief flags false.
        $this->getJson('/brief-default')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_summarize', true)
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', false)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.ai.copyable_brief', false)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', false)
            ->assertJsonPath('schema.ai.copyable_brief_audit', false)
            ->assertJsonPath('schema.ai.brief_title', null)
            ->assertJsonPath('schema.ai.snapshot_ttl_days', null);

        $this->postJson('/brief-default/set', [
            'operation' => 'create_snapshot',
            'state' => ['search' => 'BR-1'],
        ])->assertStatus(403);

        // 2. summarize(false) + copyableBrief(true) => gated off because summarize is disabled.
        $this->getJson('/brief-no-summarize')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', false)
            ->assertJsonPath('schema.ai.copyable_brief', false)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', false)
            ->assertJsonPath('schema.ai.copyable_brief_audit', false)
            ->assertJsonPath('schema.ai.brief_title', null);

        // 3. copyableBrief(true, defaultIncludeSnapshot: true) without shareableSnapshots => brief enabled, snapshot toggle gated off.
        $this->getJson('/brief-no-snap')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', true)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.ai.copyable_brief', true)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', false)
            ->assertJsonPath('schema.ai.copyable_brief_audit', true)
            ->assertJsonPath('schema.ai.brief_title', 'Executive Summary')
            ->assertJsonPath('schema.ai.snapshot_ttl_days', null);

        // 4. Explicit closure denying snapshots => shareable_snapshots false and POST /set 403.
        $this->getJson('/brief-denied-snap')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', true)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', false)
            ->assertJsonPath('schema.ai.snapshot_ttl_days', null);

        $this->postJson('/brief-denied-snap/set', [
            'operation' => 'create_snapshot',
            'source' => 'ai_brief',
            'state' => ['search' => 'BR-1'],
        ])->assertStatus(403);

        // 5. Policy createSnapshot() controls shareable_snapshots and POST /set.
        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $admin = new GenericUser(['id' => 11, 'role' => 'admin']);

        $this->actingAs($viewer)->getJson('/brief-policy-snap')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.ai.snapshot_ttl_days', null);

        $this->actingAs($viewer)->postJson('/brief-policy-snap/set', [
            'operation' => 'create_snapshot',
            'source' => 'ai_brief',
            'state' => ['search' => 'BR-1'],
        ])->assertStatus(403);

        $this->actingAs($admin)->getJson('/brief-policy-snap')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.shareable_snapshots', true)
            ->assertJsonPath('schema.ai.snapshot_ttl_days', 7);

        // 6. Unresolvable snapshot driver disables shareable_snapshots automatically.
        config()->set('tabula.snapshots.driver', 'invalid_driver');
        $this->getJson('/brief-full')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', true)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', false)
            ->assertJsonPath('schema.ai.snapshot_ttl_days', null);

        config()->set('tabula.snapshots.driver', 'cache');
        $this->getJson('/brief-full')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', true)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', true)
            ->assertJsonPath('schema.ai.copyable_brief', true)
            ->assertJsonPath('schema.ai.copyable_brief_default_snapshot', true)
            ->assertJsonPath('schema.ai.copyable_brief_audit', true)
            ->assertJsonPath('schema.ai.brief_title', 'Enterprise Orders Executive Brief')
            ->assertJsonPath('schema.ai.snapshot_ttl_days', 14);

        // 7. Public embed strips ai_copyable_brief, shareable_snapshots, schema.ai, and endpoints.set.
        Tabula::fakeAi();
        $signedUrl = BriefFullFeatureTable::signedEmbedUrl();

        $this->getJson($signedUrl)
            ->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_copyable_brief', false)
            ->assertJsonPath('schema.capabilities.shareable_snapshots', false)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('endpoints.set', null)
            ->assertJsonPath('endpoints.ai_summarize', null);
    }

    public function test_create_snapshot_minting_events_tenant_isolation_recipient_sanitization_and_prototype_pollution(): void
    {
        Order::create(['order_number' => 'ORD-ALPHA', 'status' => 'paid', 'amount_cents' => 4500]);
        Order::create(['order_number' => 'ORD-BETA', 'status' => 'pending', 'amount_cents' => 1200]);

        Route::table('/brief-snap-orders', BriefFullFeatureTable::class)->name('brief.snap_orders');

        $creator = new GenericUser(['id' => 1, 'role' => 'admin']);
        $teammate = new GenericUser(['id' => 2, 'role' => 'viewer']);

        // Validation: prototype pollution (__proto__, constructor, prototype) and invalid source return 422.
        foreach (['__proto__', 'constructor', 'prototype'] as $protoKey) {
            $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
                'operation' => 'create_snapshot',
                'source' => 'ai_brief',
                'state' => [
                    'search' => 'ORD',
                    $protoKey => ['polluted' => true],
                ],
            ])->assertStatus(422);
        }

        $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
            'operation' => 'create_snapshot',
            'source' => 'discord',
            'state' => ['search' => 'ORD'],
        ])->assertStatus(422);

        foreach (['cache', 'database'] as $driver) {
            config()->set('tabula.snapshots.driver', $driver);
            Event::fake([TableSnapshotCreated::class]);

            $res = $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
                'operation' => 'create_snapshot',
                'source' => 'ai_brief',
                'state' => [
                    'search' => 'ORD-ALPHA',
                    'filters' => [
                        'status' => 'paid',
                        'hidden_filter' => 'secret',
                    ],
                    'sort' => [
                        ['column' => 'hidden_col', 'direction' => 'desc'],
                        ['column' => 'order_number', 'direction' => 'asc'],
                    ],
                    'group_by' => 'status',
                    'mode' => 'table',
                    'per_page' => 10,
                ],
            ])->assertStatus(201);

            $snapshotId = (string) $res->json('snapshot_id');
            $url = (string) $res->json('url');
            $expiresAt = (string) $res->json('expires_at');

            $this->assertTrue(Str::isUlid($snapshotId));
            $this->assertStringContainsString("snapshot={$snapshotId}", $url);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $expiresAt);
            $res->assertJsonPath('ok', true)
                ->assertJsonPath('ttl_days', 14);

            Event::assertDispatched(TableSnapshotCreated::class, static function (TableSnapshotCreated $event) use ($snapshotId, $creator): bool {
                return $event->tableClass === BriefFullFeatureTable::class
                    && $event->tableName === 'brief_full_feature'
                    && $event->snapshotId === $snapshotId
                    && $event->actorId === 'user:1'
                    && $event->source === 'ai_brief'
                    && $event->user === $creator;
            });

            // Authorized teammate in same tenant restores exact filtered/sorted/grouped state, with hidden fields stripped.
            $this->actingAs($teammate)->getJson($url)
                ->assertOk()
                ->assertJsonPath('state.search', 'ORD-ALPHA')
                ->assertJsonPath('state.filters.status', 'paid')
                ->assertJsonMissingPath('state.filters.hidden_filter')
                ->assertJsonPath('state.sort.0.column', 'order_number')
                ->assertJsonPath('state.group_by', 'status')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.cells.order_number', 'ORD-ALPHA');

            // Default source when omitted is views_bar.
            Event::fake([TableSnapshotCreated::class]);
            $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
                'operation' => 'create_snapshot',
                'state' => ['search' => 'ORD-BETA'],
            ])->assertStatus(201);

            Event::assertDispatched(TableSnapshotCreated::class, static function (TableSnapshotCreated $event): bool {
                return $event->source === 'views_bar';
            });
        }

        // Cross-tenant link sharing fails closed.
        config()->set('tabula.snapshots.driver', 'cache');
        $tenant = 'tenant-alpha';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): string {
            return $tenant;
        });

        $tenantRes = $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
            'operation' => 'create_snapshot',
            'source' => 'ai_brief',
            'state' => ['search' => 'ORD-ALPHA'],
        ])->assertStatus(201);

        $tenant = 'tenant-beta';
        $this->actingAs($teammate)->getJson((string) $tenantRes->json('url'))
            ->assertOk()
            ->assertJsonPath('state.search', '')
            ->assertJsonCount(2, 'data');

        config()->set('tabula.preferences.drivers.database.scope_resolver', null);

        // Expired snapshots return null on resolve() across both cache and database stores.
        $manager = $this->app->make(SnapshotManager::class);
        $manager->store('cache')->put('01JQR4C8V2W6P9M3K7N5T1X8YZ', 'brief_full_feature', null, null, null, ['search' => 'ORD-ALPHA'], CarbonImmutable::now()->subMinute());
        $this->assertNull($manager->resolve('01JQR4C8V2W6P9M3K7N5T1X8YZ', new BriefFullFeatureTable, Request::create('/brief-snap-orders')));

        config()->set('tabula.snapshots.driver', 'database');
        $manager->store('database')->put('01JQR4C8V2W6P9M3K7N5T1X8YY', 'brief_full_feature', null, null, null, ['search' => 'ORD-ALPHA'], CarbonImmutable::now()->subMinute());
        $this->assertNull($manager->resolve('01JQR4C8V2W6P9M3K7N5T1X8YY', new BriefFullFeatureTable, Request::create('/brief-snap-orders')));
        config()->set('tabula.snapshots.driver', 'cache');

        // Respects tabula.observability.events = false.
        config()->set('tabula.observability.events', false);
        Event::fake([TableSnapshotCreated::class]);
        $this->actingAs($creator)->postJson('/brief-snap-orders/set', [
            'operation' => 'create_snapshot',
            'source' => 'ai_brief',
            'state' => ['search' => 'ORD-ALPHA'],
        ])->assertStatus(201);
        Event::assertNotDispatched(TableSnapshotCreated::class);
    }

    public function test_audit_ai_brief_copy_gating_authorization_validation_and_events(): void
    {
        Route::table('/brief-audit-off', BriefDefaultSummarizeOnlyTable::class)->name('brief.audit_off');
        Route::table('/brief-audit-no-sum', BriefWithoutSummarizeTable::class)->name('brief.audit_no_sum');
        Route::table('/brief-audit-auth', BriefAuditAuthTable::class)->name('brief.audit_auth');
        Route::table('/brief-audit-on', BriefFullFeatureTable::class)->name('brief.audit_on');

        // 1. Returns 404 when auditCopies or copyableBrief or summarize is false.
        Event::fake([TableAiBriefCopied::class]);
        $this->postJson('/brief-audit-off/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'slack',
            'included_snapshot' => false,
        ])->assertStatus(404);

        $this->postJson('/brief-audit-no-sum/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'slack',
            'included_snapshot' => false,
        ])->assertStatus(404);

        Event::assertNotDispatched(TableAiBriefCopied::class);

        // 2. Returns 403 when summarize authorization denies actor.
        $viewer = new GenericUser(['id' => 21, 'role' => 'viewer']);
        $admin = new GenericUser(['id' => 22, 'role' => 'admin']);

        $this->actingAs($viewer)->postJson('/brief-audit-auth/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'slack',
            'included_snapshot' => false,
        ])->assertStatus(403);
        Event::assertNotDispatched(TableAiBriefCopied::class);

        // 3. Validation rules return 422 on invalid format, included_snapshot, or snapshot_id.
        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'discord',
            'included_snapshot' => true,
            'snapshot_id' => '01JQR4C8V2W6P9M3K7N5T1X8YZ',
        ])->assertStatus(422)->assertJsonValidationErrors(['format']);

        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'email',
            'included_snapshot' => 'not-a-bool',
        ])->assertStatus(422)->assertJsonValidationErrors(['included_snapshot']);

        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'markdown',
            'included_snapshot' => true,
            'snapshot_id' => 'bad!',
        ])->assertStatus(422)->assertJsonValidationErrors(['snapshot_id']);

        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'markdown',
            'included_snapshot' => true,
            'snapshot_id' => "01JQR4C8V2W6\nP9M3K7N5T1X8YZ",
        ])->assertStatus(422)->assertJsonValidationErrors(['snapshot_id']);

        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'markdown',
            'included_snapshot' => true,
            'snapshot_id' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['snapshot_id']);

        // 4. Succeeds without Idempotency-Key and dispatches TableAiBriefCopied.
        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'slack',
            'included_snapshot' => true,
            'snapshot_id' => '01JQR4C8V2W6P9M3K7N5T1X8YZ',
        ])
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        Event::assertDispatched(TableAiBriefCopied::class, static function (TableAiBriefCopied $event) use ($admin): bool {
            return $event->tableClass === BriefFullFeatureTable::class
                && $event->tableName === 'brief_full_feature'
                && $event->format === 'slack'
                && $event->includedSnapshot === true
                && $event->snapshotId === '01JQR4C8V2W6P9M3K7N5T1X8YZ'
                && $event->actorId === 'user:22'
                && $event->user === $admin;
        });

        // 5. Nullable snapshot_id works and observability.events = false suppresses event.
        config()->set('tabula.observability.events', false);
        Event::fake([TableAiBriefCopied::class]);
        $this->actingAs($admin)->postJson('/brief-audit-on/set', [
            'operation' => 'audit_ai_brief_copy',
            'format' => 'email',
            'included_snapshot' => false,
            'snapshot_id' => null,
        ])
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        Event::assertNotDispatched(TableAiBriefCopied::class);
    }

    public function test_zero_feat09_regression_and_brief_translations_exist(): void
    {
        Order::create(['order_number' => 'REG-1', 'status' => 'paid', 'amount_cents' => 3000]);

        Route::table('/reg-no-brief', BriefDefaultSummarizeOnlyTable::class)->name('reg.no_brief');
        Route::table('/reg-with-brief', BriefRegressionWithBriefTable::class)->name('reg.with_brief');

        $sanitizer = $this->app->make(AiSchemaSanitizer::class);
        $req = Request::create('/orders');

        $t1 = new BriefDefaultSummarizeOnlyTable;
        $t2 = new BriefRegressionWithBriefTable;

        $c1 = $t1->resolveConfig();
        $c2 = $t2->resolveConfig();
        $ai1 = $c1->getAiConfig();
        $ai2 = $c2->getAiConfig();
        $this->assertNotNull($ai1);
        $this->assertNotNull($ai2);

        $schema1 = $sanitizer->buildSchema($t1, $c1, $ai1, $req);
        $schema2 = $sanitizer->buildSchema($t2, $c2, $ai2, $req);

        $this->assertSame($schema1->toArray(), $schema2->toArray());
        $this->assertSame($schema1->toOutputJsonSchema(), $schema2->toOutputJsonSchema());

        $fake = Tabula::fakeAi();
        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: '1 order totaling $30.00',
            bullets: ['Paid orders are 100%.'],
            anomalies: [],
            suggestedFollowUps: ['Show paid orders'],
        ));

        $r1 = $this->postJson('/reg-no-brief/ai/summarize', ['state' => []])->assertOk()->json();
        $r2 = $this->postJson('/reg-with-brief/ai/summarize', ['state' => []])->assertOk()->json();

        unset($r1['generated_at'], $r2['generated_at']);
        $this->assertSame($r1, $r2);

        $expectedKeys = [
            'brief_share_heading',
            'brief_copy_slack',
            'brief_copy_email',
            'brief_copy_markdown',
            'brief_copied',
            'brief_copied_announcement',
            'brief_copied_with_snapshot_announcement',
            'brief_include_snapshot',
            'brief_snapshot_creating',
            'brief_snapshot_ready',
            'brief_snapshot_ready_ttl',
            'brief_snapshot_error',
            'brief_snapshot_retry',
            'brief_snapshot_link_label',
            'brief_snapshot_expires_note',
            'brief_clipboard_blocked',
            'brief_retry_copy',
            'brief_section_headline',
            'brief_section_takeaways',
            'brief_section_callouts',
            'brief_scope_label',
            'brief_rows_count',
            'brief_generated_prefix',
        ];

        foreach ($expectedKeys as $key) {
            $fullKey = "tabula::tabula.ai.{$key}";
            $translated = trans($fullKey);
            $this->assertNotSame($fullKey, $translated, "Missing translation key: {$fullKey}");
        }
    }

    public function test_date_windowed_create_snapshot_restores_exact_date_window_via_snapshot_url(): void
    {
        CarbonImmutable::setTestNow('2026-12-06 12:00:00');

        try {
            Order::create([
                'order_number' => 'OCT-PAID',
                'status' => 'paid',
                'amount_cents' => 1000,
                'ordered_at' => '2026-10-15 10:00:00',
            ]);
            Order::create([
                'order_number' => 'NOV-PAID',
                'status' => 'paid',
                'amount_cents' => 2500,
                'ordered_at' => '2026-11-12 10:00:00',
            ]);
            Order::create([
                'order_number' => 'NOV-PENDING',
                'status' => 'pending',
                'amount_cents' => 1800,
                'ordered_at' => '2026-11-20 10:00:00',
            ]);
            Order::create([
                'order_number' => 'DEC-PAID',
                'status' => 'paid',
                'amount_cents' => 3000,
                'ordered_at' => '2026-12-05 10:00:00',
            ]);

            Route::table('/brief-date-orders', BriefDateWindowTable::class)->name('brief.date_orders');

            $creator = new GenericUser(['id' => 1, 'role' => 'admin']);
            $teammate = new GenericUser(['id' => 2, 'role' => 'viewer']);

            foreach (['cache', 'database'] as $driver) {
                config()->set('tabula.snapshots.driver', $driver);

                // CalendarView snapshot for November 2026 (while "now" is Dec 6, 2026).
                $calSnap = $this->actingAs($creator)->postJson('/brief-date-orders/set', [
                    'operation' => 'create_snapshot',
                    'source' => 'ai_brief',
                    'state' => [
                        'mode' => 'calendar',
                        'date_start' => '2026-11-01',
                        'date_end' => '2026-11-30',
                        'date_period' => 'month',
                        'filters' => ['status' => 'paid'],
                    ],
                ])->assertStatus(201);

                $this->actingAs($teammate)->getJson((string) $calSnap->json('url'))
                    ->assertOk()
                    ->assertJsonPath('state.mode', 'calendar')
                    ->assertJsonPath('state.date_start', '2026-11-01')
                    ->assertJsonPath('state.date_end', '2026-11-30')
                    ->assertJsonPath('state.date_period', 'month')
                    ->assertJsonPath('state.filters.status', 'paid')
                    ->assertJsonPath('meta.date_window.start', '2026-11-01')
                    ->assertJsonPath('meta.date_window.end', '2026-11-30')
                    ->assertJsonPath('meta.date_window.period', 'month')
                    ->assertJsonPath('meta.date_window.label', 'November 2026')
                    ->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.cells.order_number', 'NOV-PAID');

                // TimelineView snapshot with single-day / quarter window & uppercase date_period.
                $tlSnap = $this->actingAs($creator)->postJson('/brief-date-orders/set', [
                    'operation' => 'create_snapshot',
                    'source' => 'ai_brief',
                    'state' => [
                        'mode' => 'timeline',
                        'date_start' => '2026-10-01',
                        'date_end' => '2026-12-31',
                        'date_period' => 'QUARTER',
                        'filters' => ['status' => 'paid'],
                    ],
                ])->assertStatus(201);

                $this->actingAs($teammate)->getJson((string) $tlSnap->json('url'))
                    ->assertOk()
                    ->assertJsonPath('state.mode', 'timeline')
                    ->assertJsonPath('state.date_start', '2026-10-01')
                    ->assertJsonPath('state.date_end', '2026-12-31')
                    ->assertJsonPath('state.date_period', 'quarter')
                    ->assertJsonPath('meta.date_window.start', '2026-10-01')
                    ->assertJsonPath('meta.date_window.end', '2026-12-31')
                    ->assertJsonPath('meta.date_window.period', 'quarter')
                    ->assertJsonPath('meta.date_window.label', 'Q4 2026')
                    ->assertJsonCount(3, 'data');
            }

            // Invalid date_end < date_start and invalid date_period are stripped without failing ?snapshot= restoration.
            config()->set('tabula.snapshots.driver', 'cache');
            $invertedSnap = $this->actingAs($creator)->postJson('/brief-date-orders/set', [
                'operation' => 'create_snapshot',
                'source' => 'ai_brief',
                'state' => [
                    'mode' => 'calendar',
                    'date_start' => '2026-12-10',
                    'date_end' => '2026-12-01',
                    'date_period' => 'year',
                ],
            ])->assertStatus(201);

            $this->actingAs($teammate)->getJson((string) $invertedSnap->json('url'))
                ->assertOk()
                ->assertJsonPath('state.mode', 'calendar')
                ->assertJsonPath('state.date_start', '2026-12-10')
                ->assertJsonPath('state.date_end', null)
                ->assertJsonPath('state.date_period', null);

            // Inherited snapshot with pre-existing invalid date_end/date_period is sanitized cleanly on read.
            $manager = $this->app->make(SnapshotManager::class);
            $dirtyId = '01JQR4C8V2W6P9M3K7N5T1X8ZZ';
            $manager->store('cache')->put(
                id: $dirtyId,
                tableName: 'brief_date_window',
                ownerType: null,
                ownerId: null,
                tenantScope: null,
                state: [
                    'mode' => 'calendar',
                    'date_start' => '2026-11-15',
                    'date_end' => '2026-11-01',
                    'date_period' => 'decade',
                ],
                expiresAt: CarbonImmutable::now()->addDay(),
            );

            $this->actingAs($teammate)->getJson("/brief-date-orders?snapshot={$dirtyId}")
                ->assertOk()
                ->assertJsonPath('state.mode', 'calendar')
                ->assertJsonPath('state.date_start', '2026-11-15')
                ->assertJsonPath('state.date_end', null)
                ->assertJsonPath('state.date_period', null);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}

final class BriefDefaultSummarizeOnlyTable extends AbstractTable
{
    public function name(): string
    {
        return 'brief_regression_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->summarize(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }
}

final class BriefRegressionWithBriefTable extends AbstractTable
{
    public function name(): string
    {
        return 'brief_regression_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->summarize(true)
                ->copyableBrief(true, defaultIncludeSnapshot: true, auditCopies: true)
                ->briefTitle('Regression Check'),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }
}

final class BriefWithoutSummarizeTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->summarize(false)
                ->copyableBrief(true, defaultIncludeSnapshot: true, auditCopies: true)
                ->briefTitle('Should Be Ignored'),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BriefWithoutSnapshotsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->summarize(true)
                ->copyableBrief(true, defaultIncludeSnapshot: true, auditCopies: true)
                ->briefTitle('Executive Summary'),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BriefClosureDeniedSnapshotsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->shareableSnapshots(true, ttlDays: 7, authorize: static fn (): bool => false)
            ->ai(
                AiConfig::make()
                    ->summarize(true)
                    ->copyableBrief(true, defaultIncludeSnapshot: true),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BriefPolicySnapshotsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(BriefEndpointSnapshotPolicy::class)
            ->shareableSnapshots(true, ttlDays: 7)
            ->ai(AiConfig::make()->summarize(true)->copyableBrief(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BriefAuditAuthTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->summarize(true)
                ->authorizeSummarize(static fn (Request $request): bool => ($request->user()?->role ?? null) === 'admin')
                ->copyableBrief(true, auditCopies: true),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class BriefFullFeatureTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->shareableSnapshots(true, ttlDays: 14)
            ->ai(
                AiConfig::make()
                    ->summarize(true)
                    ->copyableBrief(true, defaultIncludeSnapshot: true, auditCopies: true)
                    ->briefTitle('Enterprise Orders Executive Brief'),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            MoneyColumn::make('amount_cents')->sortable(),
            TextColumn::make('hidden_col')->sortable()->visible(false),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('hidden_filter')->options(['secret' => 'Secret'])->visible(false),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
        ];
    }
}

final class BriefEndpointSnapshotPolicy
{
    public function viewAny(?GenericUser $user = null): bool
    {
        return true;
    }

    public function createSnapshot(?GenericUser $user = null): bool
    {
        return ($user?->role ?? null) === 'admin';
    }
}

final class BriefDateWindowTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->shareableSnapshots(true, ttlDays: 14)
            ->ai(
                AiConfig::make()
                    ->summarize(true)
                    ->copyableBrief(true),
            );
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('ordered_at')->titleColumn('order_number'),
            TimelineView::make()->startDateColumn('ordered_at')->titleColumn('order_number'),
        ];
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('ordered_at')->sortable(),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }
}
