<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Alerts\TableAlert;
use Tabula\Automations\Mail\TableAlertTriggeredMail;
use Tabula\Automations\Notifications\TableAlertTriggeredNotification;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\AlertOperator;
use Tabula\Events\TableAlertAutoPaused;
use Tabula\Events\TableAlertCreated;
use Tabula\Events\TableAlertDeleted;
use Tabula\Events\TableAlertEvaluated;
use Tabula\Events\TableAlertFailed;
use Tabula\Events\TableAlertResolved;
use Tabula\Events\TableAlertTriggered;
use Tabula\Events\TableAlertUpdated;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\EvaluateTableAlertJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAlertsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createAlertUsersTable();
        Storage::fake('local');
        Tabula::clearRegisteredAlerts();
        config()->set('tabula.automations.test_throttle_per_minute', 5);
        config()->set('tabula.automations.max_consecutive_failures', 5);
        config()->set('tabula.automations.owner_active_resolver', null);
        config()->set('tabula.queue.tenancy_initializer', null);
        config()->set('tabula.queue.tenancy_finalizer', null);
        config()->set('tabula.preferences.drivers.database.scope_resolver', null);
        config()->set('tabula.alerts.drivers.database.scope_resolver', null);
        config()->set('tabula.alerts.run_history_retention_days', 30);
        TableAlertsOrdersTable::resetState();
        TableAlertTenancyState::reset();
    }

    protected function tearDown(): void
    {
        Tabula::clearRegisteredAlerts();
        CarbonImmutable::setTestNow();
        TableAlertsOrdersTable::resetState();
        TableAlertTenancyState::reset();

        parent::tearDown();
    }

    public function test_disabled_by_default_zero_queries_no_migrations_and_embed_strip(): void
    {
        Order::create(['order_number' => 'AL-1', 'status' => 'failed', 'amount_cents' => 5000]);
        $user = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);

        Route::table('/alerts-disabled', TableAlertsDisabledTable::class)->name('alerts.disabled');
        Route::table('/alerts-enabled', TableAlertsOrdersTable::class)->name('alerts.enabled');

        // 1. Default table emits false/null and rejects set operations with 403.
        $this->actingAs($user)
            ->getJson('/alerts-disabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.table_alerts', false)
            ->assertJsonPath('schema.alerts', null);

        foreach (['list_alerts', 'create_alert', 'update_alert', 'delete_alert', 'toggle_alert', 'test_alert'] as $op) {
            $this->actingAs($user)
                ->postJson('/alerts-disabled/set', ['operation' => $op])
                ->assertStatus(403);
        }

        // 2. Null driver runs CLI & prune cleanly with 0 migrations.
        $this->assertSame(0, Artisan::call('tabula:run-alerts'));
        $this->assertSame(0, Artisan::call('tabula:prune'));

        config()->set('tabula.alerts.driver', 'database');
        $this->assertSame(0, Artisan::call('tabula:run-alerts'));
        $this->assertSame(0, Artisan::call('tabula:prune'));

        // 3. With migrations installed, GET /data executes ZERO queries against alert tables.
        $this->runAlertMigrations();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->actingAs($user)->getJson('/alerts-enabled')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertJsonPath('schema.capabilities.table_alerts', true)
            ->assertJsonPath('schema.alerts.max_per_user', 10)
            ->assertJsonPath('schema.alerts.channels.0.target_mode', 'self_only');

        foreach ($queries as $q) {
            $sql = (string) ($q['query'] ?? '');
            $this->assertStringNotContainsString('tabula_table_alerts', $sql);
            $this->assertStringNotContainsString('tabula_alert_runs', $sql);
        }

        // 4. Guests receive false/null and 403.
        $this->app->make('auth')->forgetGuards();
        $this->getJson('/alerts-enabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.table_alerts', false)
            ->assertJsonPath('schema.alerts', null);

        $this->postJson('/alerts-enabled/set', ['operation' => 'list_alerts'])->assertStatus(403);

        // 5. Public embeds unconditionally strip alerts.
        $embedUrl = TableAlertsOrdersTable::signedEmbedUrl(ttlMinutes: 15);
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.table_alerts', false)
            ->assertJsonPath('schema.alerts', null);
    }

    public function test_crud_idempotency_validation_quotas_and_non_mutating_test_alert(): void
    {
        Event::fake([TableAlertCreated::class, TableAlertUpdated::class, TableAlertDeleted::class]);
        Mail::fake();

        $this->runAlertMigrations();
        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');

        $user = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        Order::create(['order_number' => 'AL-10', 'status' => 'failed', 'amount_cents' => 15000]);
        Order::create(['order_number' => 'AL-11', 'status' => 'failed', 'amount_cents' => 10000]);
        Order::create(['order_number' => 'AL-12', 'status' => 'paid', 'amount_cents' => 5000]);

        Route::table('/alerts-orders', TableAlertsOrdersTable::class)->name('alerts.orders');

        $viewId = (string) $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'save_view',
            'name' => 'Failed Orders',
            'state' => ['filters' => ['status' => 'failed']],
        ])->assertStatus(201)->json('view.id');

        // Dry-run test_alert evaluates read-only without writing runs or sending mail, and enforces 429 rate limit.
        RateLimiter::clear('tabula:automations:throttle:test_alert:table_alerts_orders:user:'.$user->id);

        $testPayload = [
            'operation' => 'test_alert',
            'saved_view_id' => $viewId,
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'sum:amount_cents',
                'operator' => 'gte',
                'threshold' => 20000,
                'only_on_state_change' => true,
                'cooldown_minutes' => 30,
            ],
        ];

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', $testPayload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('metric', 'sum:amount_cents')
            ->assertJsonPath('current_value', 25000)
            ->assertJsonPath('formatted_value', '$250.00')
            ->assertJsonPath('would_trigger', true)
            ->assertJsonPath('requires_baseline', false);

        $this->assertSame(0, DB::table('tabula_alert_runs')->count());
        Mail::assertNothingSent();

        // Test delta dry-run returns requires_baseline = true.
        $this->actingAs($user)
            ->postJson('/alerts-orders/set', [
                'operation' => 'test_alert',
                'state' => ['filters' => ['status' => 'failed']],
                'condition' => [
                    'metric' => 'row_count',
                    'operator' => 'delta_gt',
                    'threshold' => 5,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('current_value', 2)
            ->assertJsonPath('would_trigger', false)
            ->assertJsonPath('requires_baseline', true);

        for ($i = 3; $i <= 5; $i++) {
            $this->actingAs($user)->postJson('/alerts-orders/set', $testPayload)->assertOk();
        }
        $this->actingAs($user)->postJson('/alerts-orders/set', $testPayload)->assertStatus(429);

        // Validation failures (422).
        $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Bad Metric',
            'state' => [],
            'condition' => ['metric' => 'unknown_metric', 'operator' => 'gt', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Bad Cooldown',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gt', 'threshold' => 1, 'cooldown_minutes' => 5],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422);

        // Valid creation + Idempotency-Key replay.
        $createPayload = [
            'operation' => 'create_alert',
            'name' => 'Failed Amount Spike',
            'saved_view_id' => $viewId,
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'sum:amount_cents',
                'operator' => 'gte',
                'threshold' => 20000,
                'only_on_state_change' => true,
                'notify_on_recovery' => true,
                'cooldown_minutes' => 60,
            ],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ];

        $created = $this->actingAs($user)
            ->postJson('/alerts-orders/set', $createPayload, ['Idempotency-Key' => 'alert-create-1'])
            ->assertStatus(201)
            ->assertJsonPath('alert.name', 'Failed Amount Spike')
            ->assertJsonPath('alert.saved_view_name', 'Failed Orders');

        $alertId = (string) $created->json('alert.id');
        Event::assertDispatched(TableAlertCreated::class);

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', $createPayload, ['Idempotency-Key' => 'alert-create-1'])
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('alert.id', $alertId);
        $this->assertSame(1, DB::table('tabula_table_alerts')->count());

        // List, Update + detach, Toggle, Delete.
        $this->actingAs($user)
            ->postJson('/alerts-orders/set', ['operation' => 'list_alerts'])
            ->assertOk()
            ->assertJsonPath('quota.used', 1)
            ->assertJsonPath('quota.max', 10)
            ->assertJsonCount(1, 'alerts');

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', [
                'operation' => 'update_alert',
                'alert_id' => $alertId,
                'name' => 'Failed Amount Detached',
                'detached_from_view' => true,
            ])
            ->assertOk()
            ->assertJsonPath('alert.saved_view_id', null);
        Event::assertDispatched(TableAlertUpdated::class);

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', [
                'operation' => 'toggle_alert',
                'alert_id' => $alertId,
                'is_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('alert.status', 'paused_user');

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', [
                'operation' => 'toggle_alert',
                'alert_id' => $alertId,
                'is_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('alert.status', 'active');

        // Quota checks.
        TableAlertsOrdersTable::$maxPerUserOverride = 1;
        $this->actingAs($user)->postJson('/alerts-orders/set', array_merge($createPayload, ['name' => 'Over Cap']))
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson('/alerts-orders/set', ['operation' => 'delete_alert', 'alert_id' => $alertId])
            ->assertOk()
            ->assertJsonPath('deleted_id', $alertId);
        Event::assertDispatched(TableAlertDeleted::class);
    }

    public function test_state_change_deduplication_recovery_cooldown_and_delta_evaluations(): void
    {
        Event::fake([TableAlertEvaluated::class, TableAlertTriggered::class, TableAlertResolved::class]);
        Mail::fake();
        Notification::fake();

        $this->runAlertMigrations();
        config()->set('tabula.alerts.driver', 'database');

        $user = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        Order::create(['order_number' => 'S-1', 'status' => 'failed', 'amount_cents' => 3000]);
        Order::create(['order_number' => 'S-2', 'status' => 'failed', 'amount_cents' => 4000]);

        Route::table('/alerts-orders', TableAlertsOrdersTable::class)->name('alerts.orders');

        // 1. State-change deduplication + recovery notification.
        $stateChangeId = (string) $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Failed Count >= 2',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'row_count',
                'operator' => 'gte',
                'threshold' => 2,
                'only_on_state_change' => true,
                'notify_on_recovery' => true,
                'cooldown_minutes' => 15,
            ],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        // Tick 1: false -> true => triggered (1 email).
        DB::table('tabula_table_alerts')->where('id', $stateChangeId)->update(['next_run_at' => '2026-11-15 08:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $stateChangeId, '--now' => '2026-11-15T08:00:00Z', '--sync' => true]);
        Mail::assertSent(TableAlertTriggeredMail::class, 1);

        // Tick 2 (still >= 2): suppressed_unchanged (0 new emails).
        DB::table('tabula_table_alerts')->where('id', $stateChangeId)->update(['next_run_at' => '2026-11-15 09:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $stateChangeId, '--now' => '2026-11-15T09:00:00Z', '--sync' => true]);
        Mail::assertSent(TableAlertTriggeredMail::class, 1);

        // Resolve one order -> count = 1 (< 2) => resolved recovery email!
        Order::where('order_number', 'S-2')->update(['status' => 'paid']);
        DB::table('tabula_table_alerts')->where('id', $stateChangeId)->update(['next_run_at' => '2026-11-15 10:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $stateChangeId, '--now' => '2026-11-15T10:00:00Z', '--sync' => true]);
        Mail::assertSent(TableAlertTriggeredMail::class, static fn (TableAlertTriggeredMail $m): bool => $m->payload->isRecovery === true);
        Event::assertDispatched(TableAlertResolved::class);

        // Re-fail -> false -> true re-arms cleanly!
        Order::where('order_number', 'S-2')->update(['status' => 'failed']);
        DB::table('tabula_table_alerts')->where('id', $stateChangeId)->update(['next_run_at' => '2026-11-15 11:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $stateChangeId, '--now' => '2026-11-15T11:00:00Z', '--sync' => true]);

        $runs = DB::table('tabula_alert_runs')->where('alert_id', $stateChangeId)->orderBy('evaluated_at')->pluck('outcome')->all();
        $this->assertSame(['triggered', 'suppressed_unchanged', 'resolved', 'triggered'], $runs);

        // 2. Cooldown suppression when only_on_state_change = false.
        $cooldownId = (string) $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Repeated Cooldown',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'row_count',
                'operator' => 'gte',
                'threshold' => 2,
                'only_on_state_change' => false,
                'notify_on_recovery' => false,
                'cooldown_minutes' => 90,
            ],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'notification',
        ])->assertStatus(201)->json('alert.id');

        DB::table('tabula_table_alerts')->where('id', $cooldownId)->update(['next_run_at' => '2026-11-15 12:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $cooldownId, '--now' => '2026-11-15T12:00:00Z', '--sync' => true]);

        // +60 min (< 90 min cooldown) => suppressed_cooldown.
        DB::table('tabula_table_alerts')->where('id', $cooldownId)->update(['next_run_at' => '2026-11-15 13:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $cooldownId, '--now' => '2026-11-15T13:00:00Z', '--sync' => true]);

        // +120 min (>= 90 min cooldown) => triggered again.
        DB::table('tabula_table_alerts')->where('id', $cooldownId)->update(['next_run_at' => '2026-11-15 14:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $cooldownId, '--now' => '2026-11-15T14:00:00Z', '--sync' => true]);

        Notification::assertSentTo($user, TableAlertTriggeredNotification::class, 2);
        $cooldownOutcomes = DB::table('tabula_alert_runs')->where('alert_id', $cooldownId)->orderBy('evaluated_at')->pluck('outcome')->all();
        $this->assertSame(['triggered', 'suppressed_cooldown', 'triggered'], $cooldownOutcomes);

        // 3. Delta alert: first run records baseline without triggering; second run exceeding delta fires!
        $deltaId = (string) $this->actingAs($user)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Failed Spike Delta',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'row_count',
                'operator' => 'delta_gt',
                'threshold' => 1,
                'only_on_state_change' => true,
                'cooldown_minutes' => 15,
            ],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        DB::table('tabula_table_alerts')->where('id', $deltaId)->update(['next_run_at' => '2026-11-15 15:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $deltaId, '--now' => '2026-11-15T15:00:00Z', '--sync' => true]);

        // Add 2 more failed orders (delta = +2 > 1).
        Order::create(['order_number' => 'S-3', 'status' => 'failed', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'S-4', 'status' => 'failed', 'amount_cents' => 1000]);

        DB::table('tabula_table_alerts')->where('id', $deltaId)->update(['next_run_at' => '2026-11-15 16:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $deltaId, '--now' => '2026-11-15T16:00:00Z', '--sync' => true]);

        $deltaRuns = DB::table('tabula_alert_runs')->where('alert_id', $deltaId)->orderBy('evaluated_at')->get();
        $this->assertSame('baseline', $deltaRuns[0]->outcome);
        $this->assertSame(2, (int) $deltaRuns[0]->value);
        $this->assertSame('triggered', $deltaRuns[1]->outcome);
        $this->assertSame(4, (int) $deltaRuns[1]->value);
        $this->assertSame(2, (int) $deltaRuns[1]->previous_value);

        // Verify list_alerts attaches recent_runs (up to 5).
        $this->actingAs($user)
            ->postJson('/alerts-orders/set', ['operation' => 'list_alerts'])
            ->assertOk()
            ->assertJsonCount(2, 'alerts.0.recent_runs');
    }

    public function test_custom_datasource_security_tenancy_code_alerts_overlap_lock_and_prune(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-16T12:00:00Z'));

        Event::fake([TableAlertAutoPaused::class, TableAlertFailed::class]);
        Mail::fake();

        $this->runAlertMigrations();
        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): ?string => TableAlertTenancyState::$currentTenant);
        config()->set('tabula.queue.tenancy_initializer', static function (TableExecutionContext $ctx): void {
            TableAlertTenancyState::$events[] = 'init:'.($ctx->tenantScope ?? 'null');
            TableAlertTenancyState::$currentTenant = $ctx->tenantScope;
        });
        config()->set('tabula.queue.tenancy_finalizer', static function (TableExecutionContext $ctx): void {
            TableAlertTenancyState::$events[] = 'final:'.($ctx->tenantScope ?? 'null');
            TableAlertTenancyState::$currentTenant = null;
        });

        $alice = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        Route::table('/alerts-ds', TableAlertsDataSourceTable::class)->name('alerts.ds');
        Route::table('/alerts-orders', TableAlertsOrdersTable::class)->name('alerts.orders');

        // 1. Custom DataSource (CollectionDataSource) dry-run + scheduled evaluation.
        TableAlertTenancyState::$currentTenant = 'tenant-a';
        $this->actingAs($alice)->postJson('/alerts-ds/set', [
            'operation' => 'test_alert',
            'state' => ['filters' => ['status' => 'error']],
            'condition' => ['metric' => 'sum:latency_ms', 'operator' => 'gt', 'threshold' => 300],
        ])
            ->assertOk()
            ->assertJsonPath('current_value', 450)
            ->assertJsonPath('would_trigger', true);

        $dsAlertId = (string) $this->actingAs($alice)->postJson('/alerts-ds/set', [
            'operation' => 'create_alert',
            'name' => 'Latency High',
            'state' => ['filters' => ['status' => 'error']],
            'condition' => ['metric' => 'sum:latency_ms', 'operator' => 'gt', 'threshold' => 300],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        // Cross-tenant isolation -> 404.
        TableAlertTenancyState::$currentTenant = 'tenant-b';
        $this->actingAs($alice)->postJson('/alerts-ds/set', [
            'operation' => 'delete_alert',
            'alert_id' => $dsAlertId,
        ])->assertStatus(404);

        // Tenant B alert for multi-tenant run test.
        $bob = TableAlertUser::create(['name' => 'Bob', 'email' => 'bob@beta.com', 'tenant_id' => 't2', 'is_active' => true]);
        $dsAlertB = (string) $this->actingAs($bob)->postJson('/alerts-ds/set', [
            'operation' => 'create_alert',
            'name' => 'Tenant B Alert',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        TableAlertTenancyState::$currentTenant = null;
        DB::table('tabula_table_alerts')->whereIn('id', [$dsAlertId, $dsAlertB])->update([
            'next_run_at' => '2026-11-16 10:00:00',
        ]);

        // Overlap lock dispatches once per minute bucket.
        Queue::fakeFor(function (): void {
            Artisan::call('tabula:run-alerts', ['--now' => '2026-11-16T10:00:00Z']);
            Artisan::call('tabula:run-alerts', ['--now' => '2026-11-16T10:00:00Z']);
            Queue::assertPushed(EvaluateTableAlertJob::class, 2);
        });

        // Synchronous execution at 10:01 fires both with proper tenant init/finalize.
        TableAlertTenancyState::$events = [];
        Artisan::call('tabula:run-alerts', ['--now' => '2026-11-16T10:01:00Z', '--sync' => true]);
        $this->assertNull(TableAlertTenancyState::$currentTenant);
        $this->assertContains('init:tenant-a', TableAlertTenancyState::$events);
        $this->assertContains('final:tenant-a', TableAlertTenancyState::$events);
        $this->assertContains('init:tenant-b', TableAlertTenancyState::$events);
        $this->assertContains('final:tenant-b', TableAlertTenancyState::$events);
        Mail::assertSent(TableAlertTriggeredMail::class, 2);

        // 2. Deactivated owner -> auto-pauses paused_unauthorized without notifying or mutating global Auth.
        config()->set('tabula.automations.owner_active_resolver', static fn (AuthenticatableContract $u): bool => (bool) ($u->is_active ?? false));
        $alice->update(['is_active' => false]);
        $this->app->make('auth')->forgetGuards();

        DB::table('tabula_table_alerts')->where('id', $dsAlertId)->update([
            'next_run_at' => '2026-11-16 11:00:00',
        ]);
        Artisan::call('tabula:run-alerts', ['--alert' => $dsAlertId, '--now' => '2026-11-16T11:00:00Z', '--sync' => true]);

        $this->assertFalse(auth()->check());
        $pausedRow = DB::table('tabula_table_alerts')->where('id', $dsAlertId)->first();
        $this->assertSame('paused_unauthorized', $pausedRow->status);
        $this->assertSame('owner_inactive', $pausedRow->paused_reason);
        Event::assertDispatched(TableAlertAutoPaused::class);

        // 3. Code-defined TableAlert evaluated via Tabula::registerAlert().
        $codeTriggered = false;
        Order::create(['order_number' => 'CODE-AL-1', 'status' => 'failed', 'amount_cents' => 999]);
        Tabula::registerAlert(
            TableAlert::make('code_failed_orders', TableAlertsOrdersTable::class)
                ->hourly()
                ->state(['filters' => ['status' => 'failed']])
                ->metric(AlertMetric::rowCount())
                ->whenMet(AlertOperator::Gte, 1)
                ->onTriggered(static function () use (&$codeTriggered): void {
                    $codeTriggered = true;
                }),
        );
        Artisan::call('tabula:run-alerts', ['--alert' => 'code_failed_orders', '--now' => '2026-11-16T12:00:00Z', '--sync' => true]);
        $this->assertTrue($codeTriggered);

        // 4. tabula:prune deletes runs older than retention days while preserving newer runs.
        DB::table('tabula_alert_runs')->insert([
            [
                'id' => (string) Str::ulid(),
                'alert_id' => $dsAlertId,
                'table_name' => 'table_alerts_data_source',
                'tenant_scope' => 'tenant-a',
                'outcome' => 'ok',
                'value' => 10,
                'previous_value' => null,
                'error' => null,
                'evaluated_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString(),
            ],
            [
                'id' => (string) Str::ulid(),
                'alert_id' => $dsAlertId,
                'table_name' => 'table_alerts_data_source',
                'tenant_scope' => 'tenant-a',
                'outcome' => 'ok',
                'value' => 20,
                'previous_value' => 10,
                'error' => null,
                'evaluated_at' => CarbonImmutable::now('UTC')->subDays(5)->toDateTimeString(),
            ],
        ]);

        $beforeOldCount = DB::table('tabula_alert_runs')
            ->where('evaluated_at', '<', CarbonImmutable::now('UTC')->subDays(30)->toDateTimeString())
            ->count();
        $this->assertSame(1, $beforeOldCount);

        $this->artisan('tabula:prune')->assertSuccessful();

        $afterOldCount = DB::table('tabula_alert_runs')
            ->where('evaluated_at', '<', CarbonImmutable::now('UTC')->subDays(30)->toDateTimeString())
            ->count();
        $this->assertSame(0, $afterOldCount);
        $this->assertGreaterThanOrEqual(1, DB::table('tabula_alert_runs')->count());
    }

    public function test_avg_min_max_metrics_tenant_quota_policy_revocation_and_paused_failed(): void
    {
        Event::fake([TableAlertAutoPaused::class, TableAlertFailed::class]);
        Mail::fake();

        $this->runAlertMigrations();
        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_shared_views', true);
        config()->set('tabula.alerts.max_per_tenant', 2);
        config()->set('tabula.automations.max_consecutive_failures', 2);

        $alice = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        $bob = TableAlertUser::create(['name' => 'Bob', 'email' => 'bob@acme.com', 'tenant_id' => 't1', 'is_active' => true]);

        Order::create(['order_number' => 'AMM-1', 'status' => 'failed', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'AMM-2', 'status' => 'failed', 'amount_cents' => 3000]);
        Order::create(['order_number' => 'AMM-3', 'status' => 'failed', 'amount_cents' => 5000]);

        Route::table('/alerts-orders', TableAlertsOrdersTable::class)->name('alerts.orders');

        // Verify avg, min, max dry-run evaluations.
        foreach ([
            ['avg:amount_cents', 'eq', 3000, 3000, true],
            ['min:amount_cents', 'eq', 1000, 1000, true],
            ['max:amount_cents', 'gte', 5000, 5000, true],
        ] as [$metric, $op, $threshold, $expectedVal, $wouldTrigger]) {
            RateLimiter::clear('tabula:automations:throttle:test_alert:table_alerts_orders:user:'.$alice->id);
            $this->actingAs($alice)->postJson('/alerts-orders/set', [
                'operation' => 'test_alert',
                'state' => ['filters' => ['status' => 'failed']],
                'condition' => ['metric' => $metric, 'operator' => $op, 'threshold' => $threshold],
            ])
                ->assertOk()
                ->assertJsonPath('current_value', $expectedVal)
                ->assertJsonPath('would_trigger', $wouldTrigger);
        }

        // Tenant quota cap = 2.
        $sharerViewId = (string) $this->actingAs($bob)->postJson('/alerts-orders/set', [
            'operation' => 'save_view',
            'name' => 'Shared Failed',
            'is_shared' => true,
            'state' => ['filters' => ['status' => 'failed']],
        ])->assertStatus(201)->json('view.id');

        $viewAlertId = (string) $this->actingAs($alice)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Shared View Alert',
            'saved_view_id' => $sharerViewId,
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        $failingAlertId = (string) $this->actingAs($bob)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Failure Counter Alert',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');

        $this->actingAs($bob)->postJson('/alerts-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Over Tenant Cap',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422);

        // Unshare view -> alert auto-pauses with view_inaccessible.
        $this->actingAs($bob)->postJson('/alerts-orders/set', [
            'operation' => 'update_view',
            'view_id' => $sharerViewId,
            'is_shared' => false,
        ])->assertOk();

        DB::table('tabula_table_alerts')->where('id', $viewAlertId)->update([
            'next_run_at' => '2026-11-16 09:00:00',
        ]);
        Artisan::call('tabula:run-alerts', ['--alert' => $viewAlertId, '--now' => '2026-11-16T09:00:00Z', '--sync' => true]);

        $viewRow = DB::table('tabula_table_alerts')->where('id', $viewAlertId)->first();
        $this->assertSame('paused_unauthorized', $viewRow->status);
        $this->assertSame('view_inaccessible', $viewRow->paused_reason);
        Event::assertDispatched(TableAlertAutoPaused::class, static fn (TableAlertAutoPaused $e): bool => $e->reason === 'view_inaccessible');

        // Revoke table authorize() -> failingAlertId auto-pauses with table_unauthorized.
        TableAlertsOrdersTable::$authorizeClosure = static fn (): bool => false;
        DB::table('tabula_table_alerts')->where('id', $failingAlertId)->update([
            'next_run_at' => '2026-11-16 09:05:00',
        ]);
        Artisan::call('tabula:run-alerts', ['--alert' => $failingAlertId, '--now' => '2026-11-16T09:05:00Z', '--sync' => true]);
        $revokedRow = DB::table('tabula_table_alerts')->where('id', $failingAlertId)->first();
        $this->assertSame('paused_unauthorized', $revokedRow->status);
        $this->assertSame('table_unauthorized', $revokedRow->paused_reason);
        TableAlertsOrdersTable::$authorizeClosure = null;

        // Re-enable failingAlertId and break its metric_key to verify max_consecutive_failures -> paused_failed.
        DB::table('tabula_table_alerts')->where('id', $failingAlertId)->update([
            'is_enabled' => true,
            'status' => 'active',
            'paused_reason' => null,
            'paused_at' => null,
            'metric_key' => 'removed_metric',
            'consecutive_failures' => 0,
        ]);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            DB::table('tabula_table_alerts')->where('id', $failingAlertId)->update([
                'next_run_at' => sprintf('2026-11-16 10:0%d:00', $attempt),
            ]);

            try {
                Artisan::call('tabula:run-alerts', [
                    '--alert' => $failingAlertId,
                    '--now' => sprintf('2026-11-16T10:0%d:00Z', $attempt),
                    '--sync' => true,
                ]);
                $this->fail('Expected InvalidArgumentException for missing metric.');
            } catch (\InvalidArgumentException) {
                // Expected simulated failure
            }
        }

        $failedAlertRow = DB::table('tabula_table_alerts')->where('id', $failingAlertId)->first();
        $this->assertSame('paused_failed', $failedAlertRow->status);
        $this->assertFalse((bool) $failedAlertRow->is_enabled);
        $this->assertSame(2, (int) $failedAlertRow->consecutive_failures);
        Event::assertDispatched(TableAlertFailed::class);
        Event::assertDispatched(TableAlertAutoPaused::class, static fn (TableAlertAutoPaused $e): bool => $e->reason === 'max_consecutive_failures');
    }

    public function test_deleted_route_model_non_model_context_and_scoped_sub_tables_fail_closed_and_use_postgres_safe_quota_queries(): void
    {
        Event::fake([TableAlertAutoPaused::class, TableAlertTriggered::class]);
        Mail::fake();

        $this->runAlertMigrations();
        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.alerts.max_per_tenant', 10);

        $user = TableAlertUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        $teamA = Team::create(['name' => 'Team A', 'slug' => 'team-a']);
        $teamB = Team::create(['name' => 'Team B', 'slug' => 'team-b']);
        $orderA = Order::create(['team_id' => $teamA->id, 'order_number' => 'AL-A1', 'status' => 'paid', 'amount_cents' => 1000]);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'AL-B1', 'status' => 'failed', 'amount_cents' => 9999]);
        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'ITEM-A1', 'qty' => 2]);

        Route::model('team', Team::class);
        Route::table('/al-teams/{team}/orders', TableAlertsTeamScopedOrdersTable::class)->name('al.team.orders');

        // 1. Create alert bound to Team A and assert PostgreSQL-safe quota queries (no FOR UPDATE with count(*)).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $alertId = (string) $this->actingAs($user)->postJson('/al-teams/team-a/orders/set', [
            'operation' => 'create_alert',
            'name' => 'Team A Failed Orders',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('alert.id');
        $createQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $sawQuotaKeyQuery = false;

        foreach ($createQueries as $q) {
            $sql = strtolower((string) ($q['query'] ?? ''));

            if (str_contains($sql, 'tabula_table_alerts') && str_contains($sql, 'select')) {
                $this->assertFalse(
                    str_contains($sql, 'count(') && str_contains($sql, 'for update'),
                    "Unexpected aggregate FOR UPDATE query: {$sql}",
                );

                if (str_contains($sql, 'order by "id"') && str_contains($sql, 'limit')) {
                    $sawQuotaKeyQuery = true;
                }
            }
        }
        $this->assertTrue($sawQuotaKeyQuery);

        // Delete Team A -> worker MUST NOT run any query on `orders` or alert on Team B's failed order; auto-pauses context_missing.
        $teamA->delete();
        DB::table('tabula_table_alerts')->where('id', $alertId)->update([
            'next_run_at' => '2026-11-17 10:00:00',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Artisan::call('tabula:run-alerts', ['--alert' => $alertId, '--now' => '2026-11-17T10:00:00Z', '--sync' => true]);
        $workerQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($workerQueries as $q) {
            $sql = strtolower((string) ($q['query'] ?? ''));
            $this->assertStringNotContainsString('from "orders"', $sql);
        }

        Mail::assertNothingSent();
        Event::assertNotDispatched(TableAlertTriggered::class);
        $pausedRow = DB::table('tabula_table_alerts')->where('id', $alertId)->first();
        $this->assertSame('paused_unauthorized', $pausedRow->status);
        $this->assertFalse((bool) $pausedRow->is_enabled);
        $this->assertSame('context_missing', $pausedRow->paused_reason);
        Event::assertDispatched(TableAlertAutoPaused::class, static fn (TableAlertAutoPaused $e): bool => $e->reason === 'context_missing');

        // 2. Non-Model __tabula_model class in execution_meta['parents'] fails closed without calling stdClass::find().
        DB::table('tabula_table_alerts')->where('id', $alertId)->update([
            'is_enabled' => true,
            'status' => 'active',
            'paused_reason' => null,
            'paused_at' => null,
            'execution_meta' => json_encode([
                'route_params' => ['team' => ['__tabula_model' => Team::class, 'key' => $teamB->id]],
                'parents' => ['order' => ['__tabula_model' => \stdClass::class, 'key' => 1]],
                'scope_chain' => [],
            ], JSON_THROW_ON_ERROR),
            'next_run_at' => '2026-11-17 10:01:00',
        ]);

        Artisan::call('tabula:run-alerts', ['--alert' => $alertId, '--now' => '2026-11-17T10:01:00Z', '--sync' => true]);

        $nonModelRow = DB::table('tabula_table_alerts')->where('id', $alertId)->first();
        $this->assertSame('paused_unauthorized', $nonModelRow->status);
        $this->assertSame('context_missing', $nonModelRow->paused_reason);

        // 3. Scoped sub-tables do NOT expose alerts and reject all alert set operations with 403.
        $teamC = Team::create(['name' => 'Team C', 'slug' => 'team-c']);
        $orderC = Order::create(['team_id' => $teamC->id, 'order_number' => 'AL-C1', 'status' => 'paid', 'amount_cents' => 2500]);
        OrderItem::create(['order_id' => $orderC->id, 'sku' => 'ITEM-C1', 'qty' => 3]);

        $list = $this->actingAs($user)->getJson('/al-teams/team-c/orders')->assertOk();
        $orderRowKey = (string) $list->json('data.0._key');
        $details = $this->actingAs($user)->getJson("/al-teams/team-c/orders/row/{$orderRowKey}/details")->assertOk();
        $details->assertJsonPath('sub_tables.items.schema.capabilities.table_alerts', false)
            ->assertJsonPath('sub_tables.items.schema.alerts', null);

        $scopedGetUrl = (string) $details->json('sub_tables.items.endpoints.get');
        $scopedSetUrl = (string) $details->json('sub_tables.items.endpoints.set');

        $this->actingAs($user)->getJson($scopedGetUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.table_alerts', false)
            ->assertJsonPath('schema.alerts', null);

        foreach (['list_alerts', 'create_alert', 'update_alert', 'delete_alert', 'toggle_alert', 'test_alert'] as $op) {
            $this->actingAs($user)->postJson($scopedSetUrl, ['operation' => $op])->assertStatus(403);
        }

        // Crafted DB record with scope_token / scope_chain fails closed at worker runtime.
        DB::table('tabula_table_alerts')->where('id', $alertId)->update([
            'is_enabled' => true,
            'status' => 'active',
            'paused_reason' => null,
            'paused_at' => null,
            'table_class' => TableAlertsScopedItemsSubTable::class,
            'table_name' => 'table_alerts_scoped_items_sub',
            'execution_meta' => json_encode([
                'route_params' => ['team' => ['__tabula_model' => Team::class, 'key' => $teamC->id]],
                'parents' => [],
                'scope_token' => 'tb_sc_crafted',
                'scope_chain' => [['type' => 'sub_table', 'key' => 'items', 'row_key' => $orderRowKey]],
            ], JSON_THROW_ON_ERROR),
            'next_run_at' => '2026-11-17 10:02:00',
        ]);

        Artisan::call('tabula:run-alerts', ['--alert' => $alertId, '--now' => '2026-11-17T10:02:00Z', '--sync' => true]);

        $scopedPausedRow = DB::table('tabula_table_alerts')->where('id', $alertId)->first();
        $this->assertSame('paused_unauthorized', $scopedPausedRow->status);
        $this->assertSame('table_unauthorized', $scopedPausedRow->paused_reason);
    }

    private function createAlertUsersTable(): void
    {
        Schema::create('table_alert_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('tenant_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function runAlertMigrations(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_table_alerts_table.php.stub',
            'create_tabula_alert_runs_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

final class TableAlertUser extends Authenticatable
{
    use Notifiable;
    use SoftDeletes;

    protected $table = 'table_alert_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}

final class TableAlertTenancyState
{
    public static ?string $currentTenant = null;

    /** @var list<string> */
    public static array $events = [];

    public static function reset(): void
    {
        self::$currentTenant = null;
        self::$events = [];
    }
}

final class TableAlertsDisabledTable extends AbstractTable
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

final class TableAlertsOrdersTable extends AbstractTable
{
    public static ?int $maxPerUserOverride = null;

    public static ?\Closure $authorizeClosure = null;

    public static function resetState(): void
    {
        self::$maxPerUserOverride = null;
        self::$authorizeClosure = null;
    }

    public function authorize(Request $request): bool
    {
        if (self::$authorizeClosure !== null) {
            return (bool) (self::$authorizeClosure)($request);
        }

        return true;
    }

    public function configure(TableConfig $config): void
    {
        $config->allowSavedViews(true, true)
            ->publicEmbed(true);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currency('USD')
                ->inCents(true)
                ->summarize([Sum::make('Total')]),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['failed' => 'Failed', 'paid' => 'Paid']),
        ];
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->metrics([
                AlertMetric::rowCount('Matching orders'),
                ...AlertMetric::fromColumns(['amount_cents']),
                AlertMetric::avg('amount_cents', 'Average order amount'),
                AlertMetric::min('amount_cents', 'Min order amount'),
                AlertMetric::max('amount_cents', 'Max order amount'),
            ])
            ->presets(['hourly', 'daily', 'weekdays', 'weekly'])
            ->minIntervalMinutes(60)
            ->defaultCooldownMinutes(60)
            ->minCooldownMinutes(15)
            ->allowDeltaConditions(true)
            ->allowRecoveryNotification(true)
            ->maxPerUser(self::$maxPerUserOverride ?? 10)
            ->channels(['mail', 'notification']);
    }
}

final class TableAlertsDataSourceTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(static fn (): Collection => new Collection([
            ['id' => 1, 'status' => 'error', 'latency_ms' => 200],
            ['id' => 2, 'status' => 'error', 'latency_ms' => 250],
            ['id' => 3, 'status' => 'ok', 'latency_ms' => 40],
        ]));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id', 'ID'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('latency_ms', 'Latency (ms)'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['error' => 'Error', 'ok' => 'OK']),
        ];
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->metrics([
                AlertMetric::rowCount('Matching events'),
                AlertMetric::sum('latency_ms', 'Total Latency'),
            ])
            ->channels(['mail']);
    }
}

final class TableAlertsTeamScopedOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');

        return Order::query()->when(
            $team instanceof Team,
            static fn (Builder $q): Builder => $q->where('team_id', $team->id),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['failed' => 'Failed', 'paid' => 'Paid']),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading("Order {$order->order_number}")
                ->subTable('items', TableAlertsScopedItemsSubTable::class, static function (TableAlertsScopedItemsSubTable $sub) use ($order): void {
                    $sub->forOrder($order);
                });
        });
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->metrics([AlertMetric::rowCount()])
            ->channels(['mail']);
    }
}

final class TableAlertsScopedItemsSubTable extends AbstractTable
{
    private ?Order $order = null;

    public function forOrder(Order $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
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
        ];
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->metrics([AlertMetric::rowCount()])
            ->channels(['mail']);
    }
}
