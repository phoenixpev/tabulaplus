<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RowAction;
use Tabula\Automations\RowTriggers\RowTrigger;
use Tabula\Automations\RowTriggers\RowTriggerAction;
use Tabula\Automations\RowTriggers\RowTriggerConfig;
use Tabula\Automations\RowTriggers\RowTriggerContext;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\Automations\RowTriggers\RowTriggerManager;
use Tabula\Automations\RowTriggers\RowTriggerRecursionGuard;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DnsResolver;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Events\RowTriggerAutoPaused;
use Tabula\Events\RowTriggerExecuted;
use Tabula\Events\RowTriggerFailed;
use Tabula\History\ChangeHistoryConfig;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Jobs\ExecuteRowTriggerJob;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class RowTriggerAutomationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createUsersTable();
        $this->runTriggerAndHistoryMigrations();
        Storage::fake('local');

        RowTriggerTestState::reset();

        config()->set('tabula.row_triggers.enabled', true);
        config()->set('tabula.row_triggers.store', 'database');
        config()->set('tabula.row_triggers.max_consecutive_failures', 2);
        config()->set('tabula.row_triggers.run_history_retention_days', 30);
        config()->set('tabula.automations.test_throttle_per_minute', 3);
        config()->set('tabula.automations.channels.webhook.enabled', true);
        config()->set('tabula.automations.channels.webhook.targets', [
            'ops-hook' => [
                'label' => 'Ops Hook',
                'url' => 'https://hooks.partner.test/triggers',
                'secret' => 'whsec_trigger_secret',
            ],
        ]);
        config()->set('tabula.queue.tenant_list_resolver', null);
        config()->set('tabula.queue.tenancy_initializer', null);
        config()->set('tabula.queue.tenancy_finalizer', null);

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        RowTriggerTestState::reset();
        $this->app->make(RowTriggerManager::class)->resetArrayStore();

        parent::tearDown();
    }

    public function test_triggers_fire_post_commit_for_inline_batch_quick_create_row_bulk_actions_and_opt_in_import(): void
    {
        Event::fake([RowTriggerExecuted::class, DeliveryChannelDispatched::class]);
        Http::fake([
            'https://hooks.partner.test/*' => Http::response(['ok' => true], 200),
        ]);

        $user = RowTriggerUser::create(['name' => 'Trigger Admin', 'email' => 'admin@acme.test']);
        $this->actingAs($user);

        Route::table('/rt-orders', RowTriggerOrdersTable::class)->name('rt.orders');

        $o1 = Order::create([
            'order_number' => 'RT-1',
            'status' => 'pending',
            'amount_cents' => 5000,
            'notes' => 'Start',
            'internal_secret' => 'SECRET-SSN-9999',
        ]);
        $o2 = Order::create([
            'order_number' => 'RT-2',
            'status' => 'pending',
            'amount_cents' => 6000,
            'notes' => 'Start 2',
            'internal_secret' => 'SECRET-SSN-8888',
        ]);

        $rows = $this->getJson('/rt-orders')->assertOk()->json('data');
        $k1 = $rows[0]['_key'];
        $v1 = $rows[0]['_version'];
        $k2 = $rows[1]['_key'];
        $v2 = $rows[1]['_version'];

        // 1. Updating unrelated column (`notes`) does NOT fire FieldChanged trigger watching `status`.
        $notesEdit = $this->postJson('/rt-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $k1,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Changed note only'],
            'version' => $v1,
        ])->assertOk();
        $v1 = $notesEdit->json('row._version');
        $this->assertFalse((bool) $o1->fresh()->is_priority);
        $this->assertCount(0, Http::recorded());

        // 2. Inline cell edit on watched `status` column fires FieldChanged -> assignColumn + runAction + deliver webhook.
        //    Also verifies ChangeHistoryContext attribution and MaskedTextCell zero-leak in rowSummary & changedColumns!
        $this->postJson('/rt-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $k1,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'escalated'],
            'version' => $v1,
        ])->assertOk();

        $this->assertTrue((bool) $o1->fresh()->is_priority);
        $this->assertSame(['status:escalated:'.$o1->id], RowTriggerTestState::$ranRowActions);

        // Verify ChangeHistoryContext attribution recorded the trigger reason & meta.
        $triggerHistory = DB::table('tabula_change_history')
            ->where('subject_id', (string) $o1->id)
            ->where('reason', 'Row trigger [on_status_escalated]')
            ->first();
        $this->assertNotNull($triggerHistory);
        $historyMeta = json_decode((string) $triggerHistory->meta, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('on_status_escalated', $historyMeta['trigger_key']);
        $this->assertSame('field_changed', $historyMeta['trigger_event']);

        // Verify webhook payload contains ZERO MaskedTextCell plaintext or column keys.
        $whReqs = Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/triggers');
        $this->assertCount(1, $whReqs);
        $whRaw = $whReqs->first()[0]->body();
        $this->assertStringNotContainsString('SECRET-SSN-9999', $whRaw);
        $this->assertStringNotContainsString('internal_secret', $whRaw);
        $whJson = json_decode($whRaw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('row_trigger.fired', $whJson['event']);
        $this->assertSame('on_status_escalated', $whJson['data']['trigger_key']);
        $this->assertArrayNotHasKey('internal_secret', $whJson['data']['row_summary']);

        // 3. Batch cell edit triggers FieldChanged on o2.
        $this->postJson('/rt-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $k2,
                    'column' => 'status',
                    'interaction' => 'update',
                    'payload' => ['value' => 'escalated'],
                    'version' => $v2,
                ],
            ],
        ])->assertOk();
        $this->assertTrue((bool) $o2->fresh()->is_priority);

        // 4. Quick-create fires Created trigger.
        $createRes = $this->postJson('/rt-orders/set', [
            'operation' => 'create_row',
            'values' => [
                'order_number' => 'RT-CREATED',
                'status' => 'urgent_new',
                'amount_cents' => 9000,
                'internal_secret' => 'CREATED-SECRET-1111',
            ],
        ])->assertStatus(201);
        $createdOrder = Order::where('order_number', 'RT-CREATED')->firstOrFail();
        $this->assertTrue((bool) $createdOrder->is_priority);
        $this->assertStringNotContainsString('CREATED-SECRET-1111', json_encode(Http::recorded()->map(static fn (array $p): string => $p[0]->body())->all(), JSON_THROW_ON_ERROR));
        $createdKey = (string) $createRes->json('row._key');

        // 5. Row action (ActionExecutor) fires Updated/FieldChanged trigger.
        $oRow = Order::create(['order_number' => 'RT-ROW-ACT', 'status' => 'pending', 'amount_cents' => 100]);
        $oRowKey = collect($this->getJson('/rt-orders')->assertOk()->json('data'))->firstWhere('cells.order_number', 'RT-ROW-ACT')['_key'];
        $this->postJson('/rt-orders/action', [
            'scope' => 'row',
            'action' => 'mark_escalated',
            'row_key' => $oRowKey,
        ])->assertOk();
        $this->assertTrue((bool) $oRow->fresh()->is_priority);

        // 6. Bulk action (ActionExecutor) fires Updated/FieldChanged trigger.
        $oBulk = Order::create(['order_number' => 'RT-BULK-ACT', 'status' => 'pending', 'amount_cents' => 200]);
        $oBulkKey = collect($this->getJson('/rt-orders')->assertOk()->json('data'))->firstWhere('cells.order_number', 'RT-BULK-ACT')['_key'];
        $this->postJson('/rt-orders/action', [
            'scope' => 'bulk',
            'action' => 'bulk_escalate',
            'keys' => [$oBulkKey],
        ])->assertOk();
        $this->assertTrue((bool) $oBulk->fresh()->is_priority);

        // 7. ImportExecutor: default fireOnImport(false) skips trigger; opt-in fireOnImport(true) fires trigger!
        $csv = "order_number,status,amount_cents\nRT-IMP-1,escalated,500\nRT-IMP-2,urgent_new,700\n";
        $preview = $this->postJson('/rt-orders/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', $csv),
        ])->assertOk();

        $this->postJson('/rt-orders/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('imported', 2);

        $imp1 = Order::where('order_number', 'RT-IMP-1')->firstOrFail();
        $imp2 = Order::where('order_number', 'RT-IMP-2')->firstOrFail();
        // on_status_escalated has fireOnImport = false -> skipped
        $this->assertFalse((bool) $imp1->is_priority);
        // on_import_urgent has fireOnImport = true -> fired!
        $this->assertTrue((bool) $imp2->is_priority);

        // Verify database run history captured executed runs.
        $this->assertGreaterThanOrEqual(5, DB::table('tabula_trigger_runs')->where('outcome', 'executed')->count());
        Event::assertDispatched(RowTriggerExecuted::class);
        $this->assertNotEmpty($createdKey);
    }

    public function test_recursion_cycle_guard_depth_cap_cooldown_dedup_and_circuit_breaker_auto_pause(): void
    {
        Event::fake([RowTriggerExecuted::class, RowTriggerFailed::class, RowTriggerAutoPaused::class]);

        $now = CarbonImmutable::parse('2026-12-23T15:00:00Z');
        CarbonImmutable::setTestNow($now);

        $engine = $this->app->make(RowTriggerEngine::class);
        $table = new RowTriggerGuardTable;
        $config = $table->resolveConfig();

        // 1. Cycle A -> B -> A terminates cleanly with skipped_recursion (never loops infinitely).
        $order = Order::create(['order_number' => 'CYC-1', 'status' => 'start', 'notes' => 'init']);
        $triggerA = $table->rowTriggers()->findTrigger('cycle_a');
        $this->assertNotNull($triggerA);

        $engine->executeTrigger(
            table: $table,
            config: $config,
            trigger: $triggerA,
            row: $order,
            event: RowTriggerEvent::Updated,
            changedColumns: ['status'],
            now: $now,
        );

        $outcomes = DB::table('tabula_trigger_runs')
            ->where('table_name', $table->name())
            ->where('row_id', (string) $order->id)
            ->pluck('outcome')
            ->all();
        $this->assertContains('executed', $outcomes);
        $this->assertContains('skipped_recursion', $outcomes);

        // 2. Depth cap: incomingDepth == maxDepth immediately skips with skipped_recursion.
        $deepOrder = Order::create(['order_number' => 'DEEP-1', 'status' => 'cool']);
        $coolTrigger = $table->rowTriggers()->findTrigger('cooldown_rule');
        $this->assertNotNull($coolTrigger);

        $depthRecord = $engine->executeTrigger(
            table: $table,
            config: $config,
            trigger: $coolTrigger,
            row: $deepOrder,
            event: RowTriggerEvent::Updated,
            changedColumns: ['status'],
            now: $now,
            incomingDepth: 2,
        );
        $this->assertSame('skipped_recursion', $depthRecord->outcome);

        // 3. Cooldown deduplication suppresses repeat fire within 60 minutes and re-fires after expiry.
        $first = $engine->executeTrigger($table, $config, $coolTrigger, $deepOrder, RowTriggerEvent::Updated, now: $now);
        $second = $engine->executeTrigger($table, $config, $coolTrigger, $deepOrder, RowTriggerEvent::Updated, now: $now->addMinutes(30));
        $third = $engine->executeTrigger($table, $config, $coolTrigger, $deepOrder, RowTriggerEvent::Updated, now: $now->addMinutes(61));
        $this->assertSame('executed', $first->outcome);
        $this->assertSame('skipped_cooldown', $second->outcome);
        $this->assertSame('executed', $third->outcome);

        // 4. Circuit breaker auto-pauses trigger after max_consecutive_failures (2) and dispatches RowTriggerAutoPaused.
        $failOrder = Order::create(['order_number' => 'FAIL-1', 'status' => 'boom']);
        $failTrigger = $table->rowTriggers()->findTrigger('always_fails');
        $this->assertNotNull($failTrigger);

        $fail1 = $engine->executeTrigger($table, $config, $failTrigger, $failOrder, RowTriggerEvent::Updated, now: $now);
        $this->assertSame('failed', $fail1->outcome);
        Event::assertNotDispatched(RowTriggerAutoPaused::class);

        $fail2 = $engine->executeTrigger($table, $config, $failTrigger, $failOrder, RowTriggerEvent::Updated, now: $now->addSecond());
        $this->assertSame('failed', $fail2->outcome);
        Event::assertDispatched(RowTriggerFailed::class, 2);
        Event::assertDispatched(RowTriggerAutoPaused::class, static fn (RowTriggerAutoPaused $e): bool => $e->triggerKey === 'always_fails'
            && $e->consecutiveFailures === 2);

        // Subsequent invocation is immediately skipped_paused.
        $afterPause = $engine->executeTrigger($table, $config, $failTrigger, $failOrder, RowTriggerEvent::Updated, now: $now->addSeconds(2));
        $this->assertSame('skipped_paused', $afterPause->outcome);
    }

    public function test_transaction_rollback_prevents_trigger_from_firing(): void
    {
        Event::fake([RowTriggerExecuted::class]);

        $engine = $this->app->make(RowTriggerEngine::class);
        $table = new RowTriggerGuardTable;
        $config = $table->resolveConfig();
        $order = Order::create(['order_number' => 'RB-1', 'status' => 'cool']);

        try {
            DB::transaction(static function () use ($engine, $table, $config, $order): void {
                $engine->dispatchMutation($table, $config, $order, RowTriggerEvent::Updated, changedColumns: ['status']);

                throw new \RuntimeException('Simulated rollback');
            });
        } catch (\RuntimeException) {
            // Expected rollback.
        }

        Event::assertNotDispatched(RowTriggerExecuted::class);
        $this->assertSame(0, DB::table('tabula_trigger_runs')->count());
    }

    public function test_run_triggers_cli_sla_sweep_dry_run_force_overlap_lock_and_tenant_hooks(): void
    {
        Event::fake([RowTriggerExecuted::class]);

        $now = CarbonImmutable::parse('2026-12-23T18:00:00Z');
        $staleOrder = Order::create(['order_number' => 'SLA-STALE', 'status' => 'pending', 'is_priority' => false]);
        Order::whereKey($staleOrder->id)->update(['updated_at' => $now->subHours(5)->toDateTimeString()]);

        $freshOrder = Order::create(['order_number' => 'SLA-FRESH', 'status' => 'pending', 'is_priority' => false]);
        Order::whereKey($freshOrder->id)->update(['updated_at' => $now->subMinutes(10)->toDateTimeString()]);

        Route::table('/rt-sla', RowTriggerSlaTable::class)->name('rt.sla');

        config()->set('tabula.queue.tenant_list_resolver', static fn (): array => ['tenant-x']);
        config()->set('tabula.queue.tenancy_initializer', static function ($ctx): void {
            RowTriggerTestState::$tenancyEvents[] = 'init:'.$ctx->tenantScope;
        });
        config()->set('tabula.queue.tenancy_finalizer', static function ($ctx): void {
            RowTriggerTestState::$tenancyEvents[] = 'final:'.$ctx->tenantScope;
        });

        // 1. --dry-run matches stale row only, performs zero mutations, and does not acquire overlap lock.
        $this->assertSame(0, Artisan::call('tabula:run-triggers', [
            '--table' => RowTriggerSlaTable::class,
            '--dry-run' => true,
            '--now' => $now->toIso8601ZuluString(),
        ]));
        $this->assertFalse((bool) $staleOrder->fresh()->is_priority);
        $this->assertContains('init:tenant-x', RowTriggerTestState::$tenancyEvents);
        $this->assertContains('final:tenant-x', RowTriggerTestState::$tenancyEvents);

        // 2. First real queued run dispatches ExecuteRowTriggerJob; second run in same minute hits overlap lock.
        Queue::fakeFor(function () use ($now): void {
            $this->assertSame(0, Artisan::call('tabula:run-triggers', [
                '--table' => RowTriggerSlaTable::class,
                '--now' => $now->toIso8601ZuluString(),
            ]));
            $this->assertSame(0, Artisan::call('tabula:run-triggers', [
                '--table' => RowTriggerSlaTable::class,
                '--now' => $now->toIso8601ZuluString(),
            ]));
            Queue::assertPushed(ExecuteRowTriggerJob::class, 1);

            // 3. --force bypasses overlap lock and dispatches again.
            $this->assertSame(0, Artisan::call('tabula:run-triggers', [
                '--table' => RowTriggerSlaTable::class,
                '--force' => true,
                '--now' => $now->toIso8601ZuluString(),
            ]));
            Queue::assertPushed(ExecuteRowTriggerJob::class, 2);
        });

        // 4. --sync --force executes immediately on stale order only (fresh order untouched).
        $this->assertSame(0, Artisan::call('tabula:run-triggers', [
            '--table' => RowTriggerSlaTable::class,
            '--force' => true,
            '--sync' => true,
            '--now' => $now->toIso8601ZuluString(),
        ]));

        $this->assertTrue((bool) $staleOrder->fresh()->is_priority);
        $this->assertFalse((bool) $freshOrder->fresh()->is_priority);
        Event::assertDispatched(RowTriggerExecuted::class, 1);
    }

    public function test_test_row_trigger_dry_run_endpoint_enforces_auth_zero_side_effects_and_throttling(): void
    {
        Http::fake();

        $user = RowTriggerUser::create(['name' => 'Ops', 'email' => 'ops@acme.test']);
        $this->actingAs($user);

        $order = Order::create([
            'order_number' => 'DRY-1',
            'status' => 'escalated',
            'amount_cents' => 3000,
            'is_priority' => false,
            'internal_secret' => 'DRY-SECRET',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-1', 'qty' => 1]);

        Route::table('/rt-orders', RowTriggerOrdersTable::class)->name('rt.orders');
        Route::table('/rt-disabled', RowTriggerDisabledTable::class)->name('rt.disabled');

        $listRes = $this->getJson('/rt-orders')->assertOk();
        $rowKey = (string) $listRes->json('data.0._key');

        // 1. Table without rowTriggers() returns 404.
        $this->postJson('/rt-disabled/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'missing',
            'row_key' => $rowKey,
        ])->assertStatus(404);

        // 2. Unauthorized row trigger access returns 403.
        RowTriggerOrdersTable::$authorizeTriggers = false;
        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertStatus(403);
        RowTriggerOrdersTable::$authorizeTriggers = true;

        // 3. Unknown trigger_key returns 404; tampered row_key returns 403.
        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'does_not_exist',
            'row_key' => $rowKey,
        ])->assertStatus(404);

        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => 'tb1_tampered',
        ])->assertStatus(403);

        // 4. Scoped sub-table rejects test_row_trigger with 404.
        $details = $this->getJson("/rt-orders/row/{$rowKey}/details")->assertOk();
        $scopedSetUrl = (string) $details->json('sub_tables.items.endpoints.set');
        $this->postJson($scopedSetUrl, [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertStatus(404);

        // 5. Valid dry-run returns matched=true + would_execute with ZERO DB/HTTP/run-log side effects.
        RateLimiter::clear('tabula:automations:throttle:test_row_trigger:row_trigger_orders:user:'.$user->id);
        $dryRes = $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertOk();

        $dryRes->assertJsonPath('ok', true)
            ->assertJsonPath('trigger_key', 'on_status_escalated')
            ->assertJsonPath('row_key', $rowKey)
            ->assertJsonPath('matched', true)
            ->assertJsonPath('blocked_reason', null)
            ->assertJsonCount(3, 'would_execute');

        $this->assertFalse((bool) $order->fresh()->is_priority);
        $this->assertSame([], RowTriggerTestState::$ranRowActions);
        $this->assertSame(0, DB::table('tabula_trigger_runs')->count());
        Http::assertNothingSent();

        // 6. Rate limiting enforces 429 after 3/min.
        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertOk();
        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertOk();
        $this->postJson('/rt-orders/set', [
            'operation' => 'test_row_trigger',
            'trigger_key' => 'on_status_escalated',
            'row_key' => $rowKey,
        ])->assertStatus(429);
    }

    public function test_prune_removes_aged_trigger_runs_and_supports_dry_run(): void
    {
        DB::table('tabula_trigger_runs')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'table_class' => RowTriggerOrdersTable::class,
                'trigger_key' => 'old_trigger',
                'tenant_scope' => null,
                'row_id' => '1',
                'event' => 'updated',
                'dedup_hash' => null,
                'outcome' => 'executed',
                'depth' => 1,
                'actions_executed' => json_encode([], JSON_THROW_ON_ERROR),
                'error' => null,
                'executed_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString(),
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'orders',
                'table_class' => RowTriggerOrdersTable::class,
                'trigger_key' => 'recent_trigger',
                'tenant_scope' => null,
                'row_id' => '2',
                'event' => 'updated',
                'dedup_hash' => null,
                'outcome' => 'executed',
                'depth' => 1,
                'actions_executed' => json_encode([], JSON_THROW_ON_ERROR),
                'error' => null,
                'executed_at' => CarbonImmutable::now('UTC')->subDays(2)->toDateTimeString(),
            ],
        ]);

        // --dry-run preserves both rows.
        $this->artisan('tabula:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('tabula_trigger_runs')->count());

        // Real prune deletes only the 45-day-old row.
        $this->artisan('tabula:prune')->assertSuccessful();
        $remaining = DB::table('tabula_trigger_runs')->pluck('trigger_key')->all();
        $this->assertSame(['recent_trigger'], $remaining);
    }

    public function test_queued_job_before_payload_strips_masked_sensitive_and_hidden_attributes(): void
    {
        $table = new RowTriggerQueuedSecretTable;
        $config = $table->resolveConfig();
        $engine = $this->app->make(RowTriggerEngine::class);

        $order = RowTriggerHiddenOrder::create([
            'order_number' => 'RT-SEC-1',
            'status' => 'escalated',
            'currency' => 'EUR',
            'notes' => 'HIDDEN-NEW-NOTE-777',
            'internal_secret' => 'MASKED-NEW-SSN-888',
        ]);

        Queue::fakeFor(function () use ($engine, $table, $config, $order): void {
            $engine->dispatchMutation(
                table: $table,
                config: $config,
                row: $order,
                event: RowTriggerEvent::FieldChanged,
                before: [
                    'order_number' => 'RT-SEC-1',
                    'status' => 'pending',
                    'currency' => 'USD',
                    'notes' => 'HIDDEN-OLD-NOTE-777',
                    'internal_secret' => 'MASKED-OLD-SSN-888',
                ],
                changedColumns: ['status'],
            );

            Queue::assertPushed(ExecuteRowTriggerJob::class, function (ExecuteRowTriggerJob $job): bool {
                if (! is_array($job->before)) {
                    return false;
                }

                $encoded = json_encode($job->before, JSON_THROW_ON_ERROR);

                return ($job->before['order_number'] ?? null) === 'RT-SEC-1'
                    && ($job->before['status'] ?? null) === 'pending'
                    && ! array_key_exists('internal_secret', $job->before)
                    && ! array_key_exists('currency', $job->before)
                    && ! array_key_exists('notes', $job->before)
                    && ! str_contains($encoded, 'MASKED-OLD-SSN-888')
                    && ! str_contains($encoded, 'HIDDEN-OLD-NOTE-777');
            });
        });
    }

    public function test_paused_sla_trigger_skips_db_query_and_records_single_skipped_paused_entry(): void
    {
        $now = CarbonImmutable::parse('2026-12-23T18:00:00Z');
        for ($i = 1; $i <= 3; $i++) {
            $order = Order::create(['order_number' => "SLA-PAUSED-{$i}", 'status' => 'pending', 'is_priority' => false]);
            Order::whereKey($order->id)->update(['updated_at' => $now->subHours(5)->toDateTimeString()]);
        }

        $table = new RowTriggerSlaTable;
        $this->app->make(RowTriggerManager::class)->store()->pauseTrigger(
            $table->name(),
            'stale_pending_sla',
            'Maintenance pause',
            $now,
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $stats = $this->app->make(RowTriggerEngine::class)->evaluateSlaTriggers(
            table: $table,
            config: $table->resolveConfig(),
            now: $now,
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $orderQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains(strtolower((string) ($q['query'] ?? '')), 'from "orders"'),
        ));
        $this->assertCount(0, $orderQueries);
        $this->assertSame(0, $stats['evaluated']);
        $this->assertSame(0, $stats['matched']);
        $this->assertSame(1, $stats['skipped']);

        $pausedRows = DB::table('tabula_trigger_runs')
            ->where('table_name', $table->name())
            ->where('trigger_key', 'stale_pending_sla')
            ->where('outcome', 'skipped_paused')
            ->get();
        $this->assertCount(1, $pausedRows);
        $this->assertSame('', $pausedRows->first()->row_id);
        $this->assertSame(0, Order::where('is_priority', true)->count());
    }

    public function test_run_triggers_command_succeeds_when_zero_tables_match(): void
    {
        config()->set('tabula.typegen.paths', []);

        // 1. Empty discovery with non-matching --table returns exit code 0.
        $this->assertSame(0, Artisan::call('tabula:run-triggers', [
            '--table' => 'NoSuchTableThatMatchesNothing',
        ]));
        $this->assertStringContainsString(
            'No matching tables discovered for row-trigger SLA evaluation.',
            Artisan::output(),
        );

        // 2. Discovered table excluded by --table still initializes $totalFailed and returns exit code 0.
        Route::table('/rt-disabled', RowTriggerDisabledTable::class)->name('rt.disabled');

        $this->assertSame(0, Artisan::call('tabula:run-triggers', [
            '--table' => 'NoSuchTableThatMatchesNothing',
        ]));
        $this->assertStringContainsString(
            'Row triggers evaluated: 0 evaluated, 0 matched, 0 executed, 0 skipped, 0 failed.',
            Artisan::output(),
        );
    }

    public function test_recursion_guard_inherits_scope_across_fresh_and_null_requests_without_tombstone(): void
    {
        RowTriggerRecursionGuard::flush();

        try {
            $req1 = Request::create('/trigger-one', 'POST');
            $req2 = Request::create('/trigger-two', 'POST');
            $req3 = Request::create('/trigger-three', 'POST');

            $keyA = RowTriggerRecursionGuard::chainKey(RowTriggerOrdersTable::class, '42', 'trigger_a');
            $keyB = RowTriggerRecursionGuard::chainKey(RowTriggerOrdersTable::class, '42', 'trigger_b');
            $keyC = RowTriggerRecursionGuard::chainKey(RowTriggerOrdersTable::class, '42', 'trigger_c');

            RowTriggerRecursionGuard::run(
                $req1,
                RowTriggerOrdersTable::class,
                '42',
                'trigger_a',
                function () use ($req1, $req2, $req3, $keyA, $keyB, $keyC): void {
                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req1));
                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req3));
                    $this->assertFalse(
                        RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                    );
                    $this->assertTrue(
                        RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_b', maxDepth: 5),
                    );

                    RowTriggerRecursionGuard::run(
                        $req2,
                        RowTriggerOrdersTable::class,
                        '42',
                        'trigger_b',
                        function () use ($req2, $req3, $keyA, $keyB): void {
                            $this->assertSame(2, RowTriggerRecursionGuard::currentDepth($req2));
                            $this->assertSame(2, RowTriggerRecursionGuard::currentDepth($req3));
                            $this->assertFalse(
                                RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                            );
                            $this->assertFalse(
                                RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_b', maxDepth: 5),
                            );
                            $this->assertSame([$keyA, $keyB], RowTriggerRecursionGuard::visitedChain($req3));
                        },
                    );

                    // Exiting $req2 must NOT leave a zero-depth tombstone masking $req1.
                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req1));
                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req2));
                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req3));
                    $this->assertFalse(
                        RowTriggerRecursionGuard::canEnter($req2, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                    );
                    $this->assertFalse(
                        RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                    );
                    $this->assertSame([$keyA], RowTriggerRecursionGuard::visitedChain($req2));

                    // run(null, ...) inside $req1 inherits $req1's active chain and depth.
                    RowTriggerRecursionGuard::run(
                        null,
                        RowTriggerOrdersTable::class,
                        '42',
                        'trigger_c',
                        function () use ($req3, $keyA, $keyC): void {
                            $this->assertSame(2, RowTriggerRecursionGuard::currentDepth(null));
                            $this->assertSame(2, RowTriggerRecursionGuard::currentDepth($req3));
                            $this->assertFalse(
                                RowTriggerRecursionGuard::canEnter(null, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                            );
                            $this->assertFalse(
                                RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
                            );
                            $this->assertFalse(
                                RowTriggerRecursionGuard::canEnter(null, RowTriggerOrdersTable::class, '42', 'trigger_c', maxDepth: 5),
                            );
                            $this->assertSame([$keyA, $keyC], RowTriggerRecursionGuard::visitedChain(null));
                        },
                    );

                    $this->assertSame(1, RowTriggerRecursionGuard::currentDepth($req1));
                    $this->assertSame([$keyA], RowTriggerRecursionGuard::visitedChain($req3));
                    $this->assertTrue(
                        RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_c', maxDepth: 5),
                    );
                },
            );

            $this->assertSame(0, RowTriggerRecursionGuard::currentDepth($req1));
            $this->assertSame([], RowTriggerRecursionGuard::visitedChain($req1));
            $this->assertTrue(
                RowTriggerRecursionGuard::canEnter($req3, RowTriggerOrdersTable::class, '42', 'trigger_a', maxDepth: 5),
            );
        } finally {
            RowTriggerRecursionGuard::flush();
        }
    }

    private function createUsersTable(): void
    {
        Schema::create('rt_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
        });
    }

    private function runTriggerAndHistoryMigrations(): void
    {
        foreach ([
            'create_tabula_trigger_runs_table.php.stub',
            'create_tabula_change_history_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

final class RowTriggerUser extends Authenticatable
{
    use Notifiable;

    protected $table = 'rt_users';

    protected $guarded = [];
}

final class RowTriggerTestState
{
    /** @var list<string> */
    public static array $ranRowActions = [];

    /** @var list<string> */
    public static array $tenancyEvents = [];

    public static function reset(): void
    {
        self::$ranRowActions = [];
        self::$tenancyEvents = [];
        RowTriggerOrdersTable::$authorizeTriggers = true;
    }
}

final class RowTriggerDisabledTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number', 'Order #')];
    }
}

final class RowTriggerOrdersTable extends AbstractTable
{
    public static bool $authorizeTriggers = true;

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(true)
            ->changeHistory(
                ChangeHistoryConfig::make()
                    ->driver('database')
                    ->includeUnmappedAttributes(['is_priority']),
            );
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('status')->component(EditableTextCell::make()),
            Column::make('notes')->component(EditableTextCell::make()),
            MoneyColumn::make('amount_cents', 'Amount')->currency('USD')->inCents(true),
            Column::make('internal_secret')->component(
                MaskedTextCell::make()->maskUsing(static fn (string $raw): string => '****-'.substr($raw, -4)),
            ),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()->fields([
            QuickCreateField::text('order_number')->required(),
            QuickCreateField::text('status')->required(),
            QuickCreateField::number('amount_cents'),
            QuickCreateField::text('internal_secret'),
        ]);
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->mode(ExecutionMode::Sync)
            ->formats(['csv'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->required(),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ]);
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('record_escalation', 'Record Escalation')
                ->handle(static function (Order $order): ActionResult {
                    RowTriggerTestState::$ranRowActions[] = 'status:'.$order->status.':'.$order->id;

                    return ActionResult::success('Recorded');
                }),
            RowAction::make('mark_escalated', 'Mark Escalated')
                ->handle(static function (Order $order): ActionResult {
                    $order->update(['status' => 'escalated']);

                    return ActionResult::success('Escalated');
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('bulk_escalate', 'Bulk Escalate')
                ->handle(static function ($rows): ActionResult {
                    foreach ($rows as $row) {
                        $row->update(['status' => 'escalated']);
                    }

                    return ActionResult::success('Bulk escalated');
                }),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading($order->order_number)
                ->subTable('items', RowTriggerScopedItemsSubTable::class, static function (RowTriggerScopedItemsSubTable $sub) use ($order): void {
                    $sub->forOrder($order);
                });
        });
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return RowTriggerConfig::make()
            ->executionMode(ExecutionMode::Sync)
            ->authorize(static fn (): bool => self::$authorizeTriggers)
            ->triggers([
                RowTrigger::make('on_status_escalated', 'Status Escalated')
                    ->on(RowTriggerEvent::FieldChanged)
                    ->watchColumns(['status'])
                    ->when(static fn (Order $order): bool => $order->status === 'escalated')
                    ->fireOnImport(false)
                    ->actions([
                        RowTriggerAction::assignColumn('is_priority', true),
                        RowTriggerAction::runAction('record_escalation'),
                        RowTriggerAction::deliver('webhook', ['ops-hook'], 'Escalation Alert', 'Order escalated'),
                    ]),
                RowTrigger::make('on_import_urgent', 'Urgent Created or Imported')
                    ->on(RowTriggerEvent::Created)
                    ->when(static fn (Order $order): bool => $order->status === 'urgent_new')
                    ->fireOnImport(true)
                    ->actions([
                        RowTriggerAction::assignColumn('is_priority', true),
                        RowTriggerAction::deliver('webhook', ['ops-hook'], 'Urgent Created', 'New urgent order'),
                    ]),
            ]);
    }
}

final class RowTriggerScopedItemsSubTable extends AbstractTable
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
        return [TextColumn::make('sku', 'SKU')];
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return RowTriggerConfig::make()
            ->executionMode(ExecutionMode::Sync)
            ->triggers([
                RowTrigger::make('sub_trigger')->on(RowTriggerEvent::Updated)->actions([
                    RowTriggerAction::assignColumn('qty', 9),
                ]),
            ]);
    }
}

final class RowTriggerGuardTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return RowTriggerConfig::make()
            ->executionMode(ExecutionMode::Sync)
            ->maxDepth(2)
            ->triggers([
                RowTrigger::make('cycle_a')
                    ->on(RowTriggerEvent::Updated)
                    ->when(static fn (Order $order): bool => $order->status === 'start')
                    ->actions([
                        RowTriggerAction::assignColumn('status', 'step_b'),
                    ]),
                RowTrigger::make('cycle_b')
                    ->on(RowTriggerEvent::Updated)
                    ->when(static fn (Order $order): bool => $order->status === 'step_b')
                    ->actions([
                        RowTriggerAction::assignColumn('status', 'start'),
                    ]),
                RowTrigger::make('cooldown_rule')
                    ->on(RowTriggerEvent::Updated)
                    ->when(static fn (Order $order): bool => $order->status === 'cool')
                    ->cooldownMinutes(60)
                    ->actions([
                        RowTriggerAction::assignColumn('notes', 'cooled'),
                    ]),
                RowTrigger::make('always_fails')
                    ->on(RowTriggerEvent::Updated)
                    ->when(static fn (Order $order, ?array $before, RowTriggerContext $ctx): bool => $order->status === 'boom' && ! $ctx->isDryRun)
                    ->actions([
                        RowTriggerAction::runAction('nonexistent_action_to_fail'),
                    ]),
            ]);
    }
}

final class RowTriggerSlaTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return RowTriggerConfig::make()
            ->executionMode(ExecutionMode::Queued)
            ->triggers([
                RowTrigger::make('stale_pending_sla', 'Stale Pending SLA')
                    ->on(RowTriggerEvent::SlaElapsed)
                    ->olderThanHours(2, 'updated_at')
                    ->when(static fn (Order $order): bool => $order->status === 'pending')
                    ->actions([
                        RowTriggerAction::assignColumn('is_priority', true),
                    ]),
            ]);
    }
}

final class RowTriggerHiddenOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['notes'];
}

final class RowTriggerQueuedSecretTable extends AbstractTable
{
    public function query(): Builder
    {
        return RowTriggerHiddenOrder::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('currency', 'Currency')->sensitive(),
            TextColumn::make('notes', 'Notes'),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return RowTriggerConfig::make()
            ->executionMode(ExecutionMode::Queued)
            ->triggers([
                RowTrigger::make('watch_status', 'Watch Status')
                    ->on(RowTriggerEvent::FieldChanged)
                    ->watchColumns(['status'])
                    ->actions([
                        RowTriggerAction::assignColumn('is_priority', true),
                    ]),
            ]);
    }
}
