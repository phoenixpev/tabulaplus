<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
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
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Mail\ScheduledExportReadyMail;
use Tabula\Automations\Notifications\ScheduledExportReadyNotification;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Contracts\RecipientResolver;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\ScheduledExportAutoPaused;
use Tabula\Events\ScheduledExportCreated;
use Tabula\Events\ScheduledExportDeleted;
use Tabula\Events\ScheduledExportDelivered;
use Tabula\Events\ScheduledExportUpdated;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;

final class SelfServiceScheduledReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createTestUsersTable();
        Storage::fake('local');
        Storage::fake('exports_disk');
        Tabula::clearScheduledExports();
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.automations.test_throttle_per_minute', 5);
        config()->set('tabula.automations.max_consecutive_failures', 5);
        config()->set('tabula.automations.owner_active_resolver', null);
        config()->set('tabula.queue.tenancy_initializer', null);
        config()->set('tabula.queue.tenancy_finalizer', null);
        config()->set('tabula.preferences.drivers.database.scope_resolver', null);
        config()->set('tabula.scheduled_reports.drivers.database.scope_resolver', null);
        Relation::morphMap([], merge: false);
    }

    protected function tearDown(): void
    {
        Tabula::clearScheduledExports();
        CarbonImmutable::setTestNow();
        Relation::morphMap([], merge: false);
        SelfSchedOrdersTable::resetState();
        SelfSchedTenancyState::reset();

        parent::tearDown();
    }

    public function test_disabled_by_default_zero_queries_no_migrations_and_embed_strip(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 1500]);
        $user = SelfSchedUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);

        Route::table('/sched-disabled', SelfSchedDisabledTable::class)->name('sched.disabled');
        Route::table('/sched-enabled', SelfSchedOrdersTable::class)->name('sched.enabled');

        // 1. Default table emits false/null and rejects set operations with 403.
        $this->actingAs($user)
            ->getJson('/sched-disabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('schema.scheduled_reports', null);

        foreach (['list_schedules', 'create_schedule', 'update_schedule', 'delete_schedule', 'toggle_schedule', 'run_schedule_now'] as $op) {
            $this->actingAs($user)
                ->postJson('/sched-disabled/set', ['operation' => $op])
                ->assertStatus(403);
        }

        // 2. Even when table opts in, null driver keeps feature off and CLI succeeds with zero migrations.
        $this->actingAs($user)
            ->getJson('/sched-enabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('schema.scheduled_reports', null);

        $this->assertSame(0, Artisan::call('tabula:run-scheduled-exports'));

        // Even with database driver configured BEFORE migrations are published, CLI exits 0 gracefully.
        config()->set('tabula.scheduled_reports.driver', 'database');
        $this->assertSame(0, Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database']));

        // 3. Publish/run migrations; verify GET executes ZERO queries against tabula_scheduled_exports.
        $this->runAutomationMigrations();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->actingAs($user)->getJson('/sched-enabled')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertJsonPath('schema.capabilities.scheduled_reports', true)
            ->assertJsonPath('schema.scheduled_reports.max_per_user', 5)
            ->assertJsonPath('schema.scheduled_reports.channels.0.target_mode', 'self_only');

        foreach ($queries as $q) {
            $this->assertStringNotContainsString('tabula_scheduled_exports', (string) ($q['query'] ?? ''));
        }

        // 4. Guests receive false/null and 403.
        $this->app->make('auth')->forgetGuards();
        $this->getJson('/sched-enabled')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('schema.scheduled_reports', null);

        $this->postJson('/sched-enabled/set', ['operation' => 'list_schedules'])->assertStatus(403);

        // 5. Public embeds unconditionally strip scheduled_reports capability & schema.
        $embedUrl = SelfSchedOrdersTable::signedEmbedUrl(ttlMinutes: 15);
        $this->getJson($embedUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('schema.scheduled_reports', null);
    }

    public function test_crud_idempotency_validation_quotas_and_run_now(): void
    {
        Event::fake([ScheduledExportCreated::class, ScheduledExportUpdated::class, ScheduledExportDeleted::class]);
        Mail::fake();

        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');

        $user = SelfSchedUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        Order::create(['order_number' => 'ORD-100', 'status' => 'paid', 'amount_cents' => 2500, 'internal_secret' => 'TOP-SECRET']);

        Route::table('/sched-orders', SelfSchedOrdersTable::class)->name('sched.orders');

        // Create a saved view to link against.
        $viewRes = $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'save_view',
            'name' => 'Paid Orders',
            'state' => ['filters' => ['status' => 'paid']],
        ])->assertStatus(201);
        $viewId = (string) $viewRes->json('view.id');

        // Reject raw cron, min_interval violation, day_of_month > 28, bad timezone, bad format, prototype pollution, masked column.
        $invalidPayloads = [
            ['name' => 'Bad Cron', 'state' => [], 'format' => 'csv', 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0, 'cron' => '* * * * *'], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Too Frequent', 'state' => [], 'format' => 'csv', 'cadence' => ['preset' => 'hourly', 'minute' => 0], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Day 30', 'state' => [], 'format' => 'csv', 'cadence' => ['preset' => 'monthly', 'hour' => 8, 'minute' => 0, 'day_of_month' => 30], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Bad TZ', 'state' => [], 'format' => 'csv', 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'timezone' => 'Bad/Zone', 'channel' => 'mail'],
            ['name' => 'Bad Format', 'state' => [], 'format' => 'pdf', 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Masked Col', 'state' => [], 'format' => 'csv', 'columns' => ['internal_secret'], 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Bad View', 'saved_view_id' => 'nonexistent', 'state' => [], 'format' => 'csv', 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'timezone' => 'UTC', 'channel' => 'mail'],
            ['name' => 'Proto', 'state' => ['filters' => ['__proto__' => 'x']], 'format' => 'csv', 'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'timezone' => 'UTC', 'channel' => 'mail'],
        ];

        foreach ($invalidPayloads as $payload) {
            $this->actingAs($user)
                ->postJson('/sched-orders/set', array_merge(['operation' => 'create_schedule'], $payload))
                ->assertStatus(422);
        }

        // Valid creation with Idempotency-Key deduplication.
        $createBody = [
            'operation' => 'create_schedule',
            'name' => 'Weekly Paid Digest',
            'saved_view_id' => $viewId,
            'state' => ['filters' => ['status' => 'paid']],
            'format' => 'csv',
            'columns' => ['order_number', 'amount_cents'],
            'cadence' => ['preset' => 'weekly', 'hour' => 9, 'minute' => 30, 'day_of_week' => 1],
            'timezone' => 'America/New_York',
            'channel' => 'mail',
            'recipients' => [],
        ];

        $created = $this->actingAs($user)
            ->postJson('/sched-orders/set', $createBody, ['Idempotency-Key' => 'sched-create-1'])
            ->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('schedule.name', 'Weekly Paid Digest')
            ->assertJsonPath('schedule.saved_view_id', $viewId)
            ->assertJsonPath('schedule.saved_view_name', 'Paid Orders')
            ->assertJsonPath('schedule.recipients.0', 'self');

        $scheduleId = (string) $created->json('schedule.id');
        Event::assertDispatched(ScheduledExportCreated::class);

        // Idempotent replay returns exact same schedule without duplicating rows.
        $this->actingAs($user)
            ->postJson('/sched-orders/set', $createBody, ['Idempotency-Key' => 'sched-create-1'])
            ->assertStatus(201)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('schedule.id', $scheduleId);
        $this->assertSame(1, DB::table('tabula_scheduled_exports')->count());

        // List schedules returns record + quota.
        $this->actingAs($user)
            ->postJson('/sched-orders/set', ['operation' => 'list_schedules'])
            ->assertOk()
            ->assertJsonPath('quota.used', 1)
            ->assertJsonPath('quota.max', 5)
            ->assertJsonCount(1, 'schedules');

        // Update & detach from view.
        $this->actingAs($user)
            ->postJson('/sched-orders/set', [
                'operation' => 'update_schedule',
                'schedule_id' => $scheduleId,
                'name' => 'Monthly Paid Digest',
                'detached_from_view' => true,
                'cadence' => ['preset' => 'monthly', 'hour' => 7, 'minute' => 0, 'day_of_month' => 15],
            ])
            ->assertOk()
            ->assertJsonPath('schedule.name', 'Monthly Paid Digest')
            ->assertJsonPath('schedule.saved_view_id', null)
            ->assertJsonPath('schedule.saved_view_name', null);

        Event::assertDispatched(ScheduledExportUpdated::class);

        // Toggle off and back on.
        $this->actingAs($user)
            ->postJson('/sched-orders/set', [
                'operation' => 'toggle_schedule',
                'schedule_id' => $scheduleId,
                'is_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('schedule.is_enabled', false)
            ->assertJsonPath('schedule.status', 'paused_user');

        $this->actingAs($user)
            ->postJson('/sched-orders/set', [
                'operation' => 'toggle_schedule',
                'schedule_id' => $scheduleId,
                'is_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('schedule.is_enabled', true)
            ->assertJsonPath('schedule.status', 'active');

        // Run schedule now + verify rate limiting (5/min).
        RateLimiter::clear('tabula:automations:throttle:run_schedule_now:self_sched_orders:user:'.$user->id);

        for ($i = 1; $i <= 5; $i++) {
            $this->actingAs($user)
                ->postJson('/sched-orders/set', [
                    'operation' => 'run_schedule_now',
                    'schedule_id' => $scheduleId,
                ])
                ->assertStatus(202)
                ->assertJsonPath('queued', true);
        }

        $this->actingAs($user)
            ->postJson('/sched-orders/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])
            ->assertStatus(429);

        Mail::assertSent(ScheduledExportReadyMail::class);

        // Quota enforcement (maxPerUser = 2 on custom table, maxPerTenant = 3).
        SelfSchedOrdersTable::$maxPerUserOverride = 2;
        $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Second Schedule',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201);

        $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Third Schedule Over Quota',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422);

        // Tenant quota enforcement.
        SelfSchedOrdersTable::$maxPerUserOverride = 10;
        config()->set('tabula.scheduled_reports.max_per_tenant', 2);
        $otherUser = SelfSchedUser::create(['name' => 'Bob', 'email' => 'bob@acme.com', 'tenant_id' => 't1']);
        $this->actingAs($otherUser)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Over Tenant Cap',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422);

        // Delete schedule.
        $this->actingAs($user)
            ->postJson('/sched-orders/set', [
                'operation' => 'delete_schedule',
                'schedule_id' => $scheduleId,
            ])
            ->assertOk()
            ->assertJsonPath('deleted_id', $scheduleId);

        Event::assertDispatched(ScheduledExportDeleted::class);
    }

    public function test_anti_spam_recipient_allowlisting_ssrf_prevention_and_attachment_threshold(): void
    {
        Mail::fake();
        Notification::fake();

        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');

        $alice = SelfSchedUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        $teammate = SelfSchedUser::create(['name' => 'Teammate', 'email' => 'teammate@acme.com', 'tenant_id' => 't1']);
        $otherTenantUser = SelfSchedUser::create(['name' => 'Stranger', 'email' => 'stranger@other.com', 'tenant_id' => 't2']);

        Order::create(['order_number' => 'ORD-ANTISPAM', 'status' => 'paid', 'amount_cents' => 3200]);

        Tabula::extendDeliveryChannel('slack', static fn (): DeliveryChannelDriver => new class implements DeliveryChannelDriver
        {
            public static array $delivered = [];

            public function key(): string
            {
                return 'slack';
            }

            public function label(): string
            {
                return 'Slack';
            }

            public function supportsSchedules(): bool
            {
                return true;
            }

            public function supportsAlerts(): bool
            {
                return true;
            }

            public function targetSchema(Request $request): array
            {
                return [
                    'mode' => 'select_targets',
                    'targets' => [
                        ['key' => '#finance-reports', 'label' => '#finance-reports'],
                        ['key' => '#ops-alerts', 'label' => '#ops-alerts'],
                    ],
                ];
            }

            public function validateRecipients(array $recipients, Request $request, RecipientPolicy $policy): array
            {
                $allowed = ['#finance-reports', '#ops-alerts'];

                if ($recipients === []) {
                    throw ValidationException::withMessages(['recipients' => ['Select a channel.']]);
                }

                foreach ($recipients as $r) {
                    if (! in_array($r, $allowed, true)) {
                        throw ValidationException::withMessages(['recipients' => ["Target [{$r}] is not allowlisted."]]);
                    }
                }

                return $recipients;
            }

            public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
            {
                self::$delivered[] = $payload->schedule->recipients;
            }

            public function deliverAlert(AlertDeliveryPayload $payload): void {}
        });

        Route::table('/sched-self', SelfSchedOrdersTable::class)->name('sched.self');
        Route::table('/sched-team', SelfSchedTeamOrdersTable::class)->name('sched.team');

        // 1. Self-only rejects third-party email and resolves fresh owner email from DB at delivery time.
        $this->actingAs($alice)->postJson('/sched-self/set', [
            'operation' => 'create_schedule',
            'name' => 'Self Only Reject',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
            'recipients' => ['thirdparty@acme.com'],
        ])->assertStatus(422)->assertJsonValidationErrors(['recipients']);

        $selfSched = $this->actingAs($alice)->postJson('/sched-self/set', [
            'operation' => 'create_schedule',
            'name' => 'Self Fresh Email',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
            'recipients' => ['self'],
        ])->assertStatus(201);

        // Update owner's email in DB AFTER schedule creation -> delivery uses fresh DB email.
        $alice->update(['email' => 'alice-fresh@acme.com']);
        DB::table('tabula_scheduled_exports')->where('id', $selfSched->json('schedule.id'))->update([
            'next_run_at' => '2026-11-15 10:00:00',
        ]);

        // Test attach_under_bytes: first small file attaches; then threshold 1 byte sends link only without attachment.
        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--now' => '2026-11-15T10:00:00Z', '--sync' => true]);
        Mail::assertSent(ScheduledExportReadyMail::class, static function (ScheduledExportReadyMail $mail): bool {
            return $mail->hasTo('alice-fresh@acme.com') && $mail->attachFile === true;
        });

        Mail::fake();
        config()->set('tabula.automations.channels.mail.attach_under_bytes', 1);
        DB::table('tabula_scheduled_exports')->where('id', $selfSched->json('schedule.id'))->update([
            'next_run_at' => '2026-11-15 10:01:00',
        ]);
        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--now' => '2026-11-15T10:01:00Z', '--sync' => true]);
        Mail::assertSent(ScheduledExportReadyMail::class, static function (ScheduledExportReadyMail $mail): bool {
            return $mail->hasTo('alice-fresh@acme.com') && $mail->attachFile === false;
        });

        // 2. Team mode: domain allowlist + RecipientResolver + maxRecipients + SSRF webhook URL rejection.
        $this->actingAs($alice)->postJson('/sched-team/set', [
            'operation' => 'create_schedule',
            'name' => 'External Rejected',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
            'recipients' => ['evil@gmail.com'],
        ])->assertStatus(422);

        $this->actingAs($alice)->postJson('/sched-team/set', [
            'operation' => 'create_schedule',
            'name' => 'Cross Tenant User Rejected',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'notification',
            'recipients' => ['user:'.$otherTenantUser->id],
        ])->assertStatus(422);

        $this->actingAs($alice)->postJson('/sched-team/set', [
            'operation' => 'create_schedule',
            'name' => 'Over Max Recipients',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
            'recipients' => ['a@acme.com', 'b@acme.com', 'c@acme.com'],
        ])->assertStatus(422);

        $this->actingAs($alice)->postJson('/sched-team/set', [
            'operation' => 'create_schedule',
            'name' => 'SSRF Webhook Blocked',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'slack',
            'recipients' => ['https://169.254.169.254/latest/meta-data/'],
        ])->assertStatus(422);

        $notifSched = $this->actingAs($alice)->postJson('/sched-team/set', [
            'operation' => 'create_schedule',
            'name' => 'Valid Team Notification',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'notification',
            'recipients' => ['user:'.$teammate->id, 'Ops@ACME.COM'],
        ])->assertStatus(201);

        DB::table('tabula_scheduled_exports')->where('id', $notifSched->json('schedule.id'))->update([
            'next_run_at' => '2026-11-15 10:02:00',
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--now' => '2026-11-15T10:02:00Z', '--sync' => true]);
        Notification::assertSentTo($teammate, ScheduledExportReadyNotification::class);
        Notification::assertSentOnDemand(ScheduledExportReadyNotification::class);
    }

    public function test_runtime_owner_reauth_auto_pause_column_resanitization_and_consecutive_failures(): void
    {
        Event::fake([ScheduledExportAutoPaused::class, ScheduledExportDelivered::class]);
        Mail::fake();

        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_shared_views', true);

        Relation::morphMap(['sched_user' => SelfSchedUser::class]);

        $alice = SelfSchedUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        $bob = SelfSchedUser::create(['name' => 'Bob', 'email' => 'bob@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        Order::create([
            'order_number' => 'SEC-1',
            'status' => 'paid',
            'amount_cents' => 4500,
            'internal_secret' => 'SECRET-VALUE-99',
        ]);

        Route::table('/sched-orders', SelfSchedOrdersTable::class)->name('sched.orders');

        // 1. Deactivated owner -> pauses cleanly without mutating global Auth or sending mail.
        config()->set('tabula.automations.owner_active_resolver', static fn (AuthenticatableContract $u): bool => (bool) ($u->is_active ?? false));

        $deactivatedSched = $this->actingAs($alice)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Deactivated Check',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        $alice->update(['is_active' => false]);
        $this->app->make('auth')->forgetGuards();

        DB::table('tabula_scheduled_exports')->where('id', $deactivatedSched)->update([
            'next_run_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--sync' => true]);

        $this->assertFalse(auth()->check());
        Mail::assertNothingSent();
        $row = DB::table('tabula_scheduled_exports')->where('id', $deactivatedSched)->first();
        $this->assertSame('paused_unauthorized', $row->status);
        $this->assertFalse((bool) $row->is_enabled);
        $this->assertSame('owner_inactive', $row->paused_reason);
        Event::assertDispatched(ScheduledExportAutoPaused::class, static fn (ScheduledExportAutoPaused $e): bool => $e->reason === 'owner_inactive');

        // 2. Soft-deleted owner -> pauses owner_missing.
        $deletedSched = $this->actingAs($bob)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Deleted Owner Check',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        $bob->delete();
        DB::table('tabula_scheduled_exports')->where('id', $deletedSched)->update([
            'next_run_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--sync' => true]);

        $deletedRow = DB::table('tabula_scheduled_exports')->where('id', $deletedSched)->first();
        $this->assertSame('paused_unauthorized', $deletedRow->status);
        $this->assertSame('owner_missing', $deletedRow->paused_reason);

        // 3. Revoked export policy / table policy -> auto-pauses.
        $charlie = SelfSchedUser::create(['name' => 'Charlie', 'email' => 'charlie@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        $policySched = $this->actingAs($charlie)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Revoked Policy Check',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        SelfSchedOrdersTable::$allowScheduleClosure = static fn (): bool => false;
        DB::table('tabula_scheduled_exports')->where('id', $policySched)->update([
            'next_run_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--sync' => true]);

        $policyRow = DB::table('tabula_scheduled_exports')->where('id', $policySched)->first();
        $this->assertSame('paused_unauthorized', $policyRow->status);
        $this->assertSame('export_unauthorized', $policyRow->paused_reason);
        SelfSchedOrdersTable::$allowScheduleClosure = null;

        // 4. Shared Saved View becomes inaccessible -> auto-pauses view_inaccessible.
        $sharer = SelfSchedUser::create(['name' => 'Sharer', 'email' => 'sharer@acme.com', 'tenant_id' => 't1', 'is_active' => true]);
        $sharedViewId = (string) $this->actingAs($sharer)->postJson('/sched-orders/set', [
            'operation' => 'save_view',
            'name' => 'Shared Ops',
            'is_shared' => true,
            'state' => ['filters' => ['status' => 'paid']],
        ])->assertStatus(201)->json('view.id');

        $viewSched = $this->actingAs($charlie)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'View Access Check',
            'saved_view_id' => $sharedViewId,
            'state' => ['filters' => ['status' => 'paid']],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        // Unshare the view so Charlie loses visibility.
        $this->actingAs($sharer)->postJson('/sched-orders/set', [
            'operation' => 'update_view',
            'view_id' => $sharedViewId,
            'is_shared' => false,
        ])->assertOk();

        DB::table('tabula_scheduled_exports')->where('id', $viewSched)->update([
            'next_run_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--sync' => true]);

        $viewRow = DB::table('tabula_scheduled_exports')->where('id', $viewSched)->first();
        $this->assertSame('paused_unauthorized', $viewRow->status);
        $this->assertSame('view_inaccessible', $viewRow->paused_reason);

        // 5. Column becomes hidden after creation -> stripped at runtime from generated CSV.
        SelfSchedOrdersTable::$allowUnmaskedSecret = true;
        $colSched = $this->actingAs($charlie)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Column Re-Sanitization',
            'state' => [],
            'format' => 'csv',
            'columns' => ['order_number', 'internal_secret'],
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        SelfSchedOrdersTable::$allowUnmaskedSecret = false;
        DB::table('tabula_scheduled_exports')->where('id', $colSched)->update([
            'next_run_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        Artisan::call('tabula:run-scheduled-exports', ['--source' => 'database', '--sync' => true]);

        $deliveredEvent = Event::dispatched(ScheduledExportDelivered::class)->first()[0];
        $exportFiles = Storage::disk('exports_disk')->allFiles('self-sched');
        $this->assertNotEmpty($exportFiles);
        $csv = Storage::disk('exports_disk')->get($exportFiles[0]);
        $this->assertStringContainsString('SEC-1', $csv);
        $this->assertStringNotContainsString('SECRET-VALUE-99', $csv);
        $this->assertSame(1, $deliveredEvent->rowCount);

        // 6. Consecutive runtime failures reach max_consecutive_failures -> transitions to paused_failed.
        config()->set('tabula.automations.max_consecutive_failures', 2);
        Tabula::extendExportDriver('csv', static function (): never {
            throw new \RuntimeException('Simulated writer outage');
        });

        $failSched = $this->actingAs($charlie)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Failing Schedule',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            DB::table('tabula_scheduled_exports')->where('id', $failSched)->update([
                'next_run_at' => sprintf('2026-11-15 12:0%d:00', $attempt),
            ]);

            try {
                Artisan::call('tabula:run-scheduled-exports', [
                    '--source' => 'database',
                    '--now' => sprintf('2026-11-15T12:0%d:00Z', $attempt),
                    '--sync' => true,
                ]);
            } catch (\RuntimeException) {
                // Expected simulated failure
            }
        }

        $failedRow = DB::table('tabula_scheduled_exports')->where('id', $failSched)->first();
        $this->assertSame('paused_failed', $failedRow->status);
        $this->assertFalse((bool) $failedRow->is_enabled);
        $this->assertSame(2, (int) $failedRow->consecutive_failures);
    }

    public function test_multi_tenant_isolation_cli_merge_tenancy_lifecycle_and_overlap_lock(): void
    {
        Mail::fake();
        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');

        // Route-based scope_resolver proves synthetic Route binding works in worker rehydration.
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function (Request $request): ?string {
            $routeTenant = $request->route('tenant');

            if (is_string($routeTenant) && $routeTenant !== '') {
                return $routeTenant;
            }

            return SelfSchedTenancyState::$currentTenant;
        });

        config()->set('tabula.queue.tenancy_initializer', static function (TableExecutionContext $ctx): void {
            SelfSchedTenancyState::$events[] = 'init:'.($ctx->tenantScope ?? 'null');
            SelfSchedTenancyState::$currentTenant = $ctx->tenantScope;
        });
        config()->set('tabula.queue.tenancy_finalizer', static function (TableExecutionContext $ctx): void {
            SelfSchedTenancyState::$events[] = 'final:'.($ctx->tenantScope ?? 'null');
            SelfSchedTenancyState::$currentTenant = null;
        });

        Route::table('/t/{tenant}/sched-orders', SelfSchedOrdersTable::class)->name('tenant.sched.orders');

        $userA = SelfSchedUser::create(['name' => 'TenantA', 'email' => 'a@t1.com', 'tenant_id' => 't1']);
        $userB = SelfSchedUser::create(['name' => 'TenantB', 'email' => 'b@t2.com', 'tenant_id' => 't2']);
        Order::create(['order_number' => 'MT-1', 'status' => 'paid', 'amount_cents' => 1000]);

        $schedA = $this->actingAs($userA)->postJson('/t/tenant-a/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Tenant A Schedule',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 6, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        $schedB = $this->actingAs($userB)->postJson('/t/tenant-b/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Tenant B Schedule',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 6, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        // Cross-tenant access returns 404 even by same user.
        $this->actingAs($userA)->postJson('/t/tenant-b/sched-orders/set', [
            'operation' => 'delete_schedule',
            'schedule_id' => $schedA,
        ])->assertStatus(404);

        // Merge code-defined + DB-defined schedules and verify overlap lock + tenancy lifecycle.
        $codeRan = false;
        Tabula::scheduleExport(
            ScheduledExport::make('code_daily_06', SelfSchedOrdersTable::class)
                ->dailyAt('06:00')
                ->timezone('UTC')
                ->disk('exports_disk')
                ->path('code-sched')
                ->onCompleted(static function () use (&$codeRan): void {
                    $codeRan = true;
                }),
        );

        DB::table('tabula_scheduled_exports')->whereIn('id', [$schedA, $schedB])->update([
            'next_run_at' => '2026-11-15 05:59:00',
        ]);

        // Dry run dispatches 0 jobs and sends 0 emails.
        Queue::fakeFor(function (): void {
            Artisan::call('tabula:run-scheduled-exports', [
                '--now' => '2026-11-15T06:00:00Z',
                '--dry-run' => true,
            ]);
            Queue::assertNothingPushed();
        });

        // Two concurrent invocations in the same minute bucket dispatch each DB record exactly once.
        Queue::fakeFor(function (): void {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--now' => '2026-11-15T05:59:00Z',
            ]);
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--now' => '2026-11-15T05:59:00Z',
            ]);
            Queue::assertPushed(GenerateTableExportJob::class, 2);
        });

        // Now run both code + DB schedules synchronously at 06:00 (new minute bucket) and assert tenancy lifecycle.
        SelfSchedTenancyState::$events = [];
        Artisan::call('tabula:run-scheduled-exports', [
            '--now' => '2026-11-15T06:00:00Z',
            '--sync' => true,
        ]);

        $this->assertTrue($codeRan);
        $this->assertNull(SelfSchedTenancyState::$currentTenant);
        $this->assertContains('init:tenant-a', SelfSchedTenancyState::$events);
        $this->assertContains('final:tenant-a', SelfSchedTenancyState::$events);
        $this->assertContains('init:tenant-b', SelfSchedTenancyState::$events);
        $this->assertContains('final:tenant-b', SelfSchedTenancyState::$events);
    }

    public function test_preset_view_linking_column_selection_gate_and_run_now_guards(): void
    {
        Mail::fake();
        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');

        $user = SelfSchedUser::create(['name' => 'Dana', 'email' => 'dana@acme.com', 'tenant_id' => 't1']);
        Order::create(['order_number' => 'PV-1', 'status' => 'paid', 'amount_cents' => 1000]);

        Route::table('/sched-orders', SelfSchedOrdersTable::class)->name('sched.orders');

        // Link against a PresetView using key or prefixed ID.
        $presetSched = $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Preset Paid Schedule',
            'saved_view_id' => 'paid_preset',
            'state' => ['filters' => ['status' => 'paid']],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201);

        $presetScheduleId = (string) $presetSched->json('schedule.id');
        $presetSched->assertJsonPath('schedule.saved_view_id', 'preset:paid_preset')
            ->assertJsonPath('schedule.saved_view_name', 'Paid Preset');

        // run_schedule_now rejects paused_unauthorized schedules with 422.
        DB::table('tabula_scheduled_exports')->where('id', $presetScheduleId)->update([
            'is_enabled' => false,
            'status' => 'paused_unauthorized',
            'paused_reason' => 'export_unauthorized',
        ]);
        $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'run_schedule_now',
            'schedule_id' => $presetScheduleId,
        ])->assertStatus(422);

        // allow_run_now = false rejects run_schedule_now with 403.
        config()->set('tabula.scheduled_reports.allow_run_now', false);
        $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'run_schedule_now',
            'schedule_id' => $presetScheduleId,
        ])->assertStatus(403);
        config()->set('tabula.scheduled_reports.allow_run_now', true);

        // allowsColumnSelection(false) rejects custom column subsets with 422.
        SelfSchedOrdersTable::$allowColumnSelectionOverride = false;
        $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Custom Columns Blocked',
            'state' => [],
            'format' => 'csv',
            'columns' => ['order_number'],
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        SelfSchedOrdersTable::$allowColumnSelectionOverride = true;

        // Disallowed format at runtime triggers failure tracking without writing export file.
        $xlsxSched = $this->actingAs($user)->postJson('/sched-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Removed Format Check',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        DB::table('tabula_scheduled_exports')->where('id', $xlsxSched)->update([
            'format' => 'xlsx',
            'next_run_at' => '2026-11-15 08:00:00',
        ]);

        try {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--schedule' => $xlsxSched,
                '--now' => '2026-11-15T08:00:00Z',
                '--sync' => true,
            ]);
            $this->fail('Expected RuntimeException for disallowed runtime format.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer allowed', $e->getMessage());
        }

        $row = DB::table('tabula_scheduled_exports')->where('id', $xlsxSched)->first();
        $this->assertSame('failed', $row->last_status);
        $this->assertSame(1, (int) $row->consecutive_failures);
    }

    public function test_deleted_route_model_non_model_context_and_scoped_sub_tables_fail_closed_and_use_postgres_safe_quota_queries(): void
    {
        Event::fake([ScheduledExportAutoPaused::class]);
        Mail::fake();

        $this->runAutomationMigrations();
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.scheduled_reports.max_per_tenant', 10);

        $user = SelfSchedUser::create(['name' => 'Alice', 'email' => 'alice@acme.com', 'tenant_id' => 't1']);
        $teamA = Team::create(['name' => 'Team A', 'slug' => 'team-a']);
        $teamB = Team::create(['name' => 'Team B', 'slug' => 'team-b']);
        $orderA = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-A1', 'status' => 'paid', 'amount_cents' => 1000]);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-B1', 'status' => 'paid', 'amount_cents' => 9999]);
        OrderItem::create(['order_id' => $orderA->id, 'sku' => 'ITEM-A1', 'qty' => 2]);

        Route::model('team', Team::class);
        Route::table('/sc-teams/{team}/orders', SelfSchedTeamScopedOrdersTable::class)->name('sc.team.orders');

        // 1. Create schedule bound to Team A and assert PostgreSQL-safe quota queries (no FOR UPDATE with count(*)).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $schedId = (string) $this->actingAs($user)->postJson('/sc-teams/team-a/orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Team A Digest',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');
        $createQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $sawQuotaKeyQuery = false;

        foreach ($createQueries as $q) {
            $sql = strtolower((string) ($q['query'] ?? ''));

            if (str_contains($sql, 'tabula_scheduled_exports') && str_contains($sql, 'select')) {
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

        // Delete Team A -> worker MUST NOT run any query on `orders` or leak Team B rows; auto-pauses context_missing.
        $teamA->delete();
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'next_run_at' => '2026-11-17 10:00:00',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'database',
            '--schedule' => $schedId,
            '--now' => '2026-11-17T10:00:00Z',
            '--sync' => true,
        ]);
        $workerQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($workerQueries as $q) {
            $sql = strtolower((string) ($q['query'] ?? ''));
            $this->assertStringNotContainsString('from "orders"', $sql);
        }

        Mail::assertNothingSent();
        $pausedRow = DB::table('tabula_scheduled_exports')->where('id', $schedId)->first();
        $this->assertSame('paused_unauthorized', $pausedRow->status);
        $this->assertFalse((bool) $pausedRow->is_enabled);
        $this->assertSame('context_missing', $pausedRow->paused_reason);
        Event::assertDispatched(ScheduledExportAutoPaused::class, static fn (ScheduledExportAutoPaused $e): bool => $e->reason === 'context_missing');

        // 2. Non-Model __tabula_model class in execution_meta fails closed without calling stdClass::find().
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'is_enabled' => true,
            'status' => 'active',
            'paused_reason' => null,
            'paused_at' => null,
            'execution_meta' => json_encode([
                'route_params' => ['team' => ['__tabula_model' => \stdClass::class, 'key' => 1]],
                'parents' => [],
                'scope_chain' => [],
            ], JSON_THROW_ON_ERROR),
            'next_run_at' => '2026-11-17 10:01:00',
        ]);

        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'database',
            '--schedule' => $schedId,
            '--now' => '2026-11-17T10:01:00Z',
            '--sync' => true,
        ]);

        $nonModelRow = DB::table('tabula_scheduled_exports')->where('id', $schedId)->first();
        $this->assertSame('paused_unauthorized', $nonModelRow->status);
        $this->assertSame('context_missing', $nonModelRow->paused_reason);

        // 3. Scoped sub-tables do NOT expose scheduled_reports and reject all schedule set operations with 403.
        $teamC = Team::create(['name' => 'Team C', 'slug' => 'team-c']);
        $orderC = Order::create(['team_id' => $teamC->id, 'order_number' => 'ORD-C1', 'status' => 'paid', 'amount_cents' => 2200]);
        OrderItem::create(['order_id' => $orderC->id, 'sku' => 'ITEM-C1', 'qty' => 3]);

        $list = $this->actingAs($user)->getJson('/sc-teams/team-c/orders')->assertOk();
        $orderRowKey = (string) $list->json('data.0._key');
        $details = $this->actingAs($user)->getJson("/sc-teams/team-c/orders/row/{$orderRowKey}/details")->assertOk();
        $details->assertJsonPath('sub_tables.items.schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('sub_tables.items.schema.scheduled_reports', null);

        $scopedGetUrl = (string) $details->json('sub_tables.items.endpoints.get');
        $scopedSetUrl = (string) $details->json('sub_tables.items.endpoints.set');

        $this->actingAs($user)->getJson($scopedGetUrl)
            ->assertOk()
            ->assertJsonPath('schema.capabilities.scheduled_reports', false)
            ->assertJsonPath('schema.scheduled_reports', null);

        foreach (['list_schedules', 'create_schedule', 'update_schedule', 'delete_schedule', 'toggle_schedule', 'run_schedule_now'] as $op) {
            $this->actingAs($user)->postJson($scopedSetUrl, ['operation' => $op])->assertStatus(403);
        }

        // Crafted DB record with scope_token / scope_chain fails closed at worker runtime.
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'is_enabled' => true,
            'status' => 'active',
            'paused_reason' => null,
            'paused_at' => null,
            'table_class' => SelfSchedScopedItemsSubTable::class,
            'table_name' => 'self_sched_scoped_items_sub',
            'execution_meta' => json_encode([
                'route_params' => ['team' => ['__tabula_model' => Team::class, 'key' => $teamC->id]],
                'parents' => [],
                'scope_token' => 'tb_sc_crafted',
                'scope_chain' => [['type' => 'sub_table', 'key' => 'items', 'row_key' => $orderRowKey]],
            ], JSON_THROW_ON_ERROR),
            'next_run_at' => '2026-11-17 10:02:00',
        ]);

        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'database',
            '--schedule' => $schedId,
            '--now' => '2026-11-17T10:02:00Z',
            '--sync' => true,
        ]);

        $scopedPausedRow = DB::table('tabula_scheduled_exports')->where('id', $schedId)->first();
        $this->assertSame('paused_unauthorized', $scopedPausedRow->status);
        $this->assertSame('table_unauthorized', $scopedPausedRow->paused_reason);
    }

    private function createTestUsersTable(): void
    {
        Schema::create('self_sched_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('tenant_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function runAutomationMigrations(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_scheduled_exports_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

final class SelfSchedUser extends Authenticatable
{
    use Notifiable;
    use SoftDeletes;

    protected $table = 'self_sched_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}

final class SelfSchedTenancyState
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

final class SelfSchedDisabledTable extends AbstractTable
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

final class SelfSchedOrdersTable extends AbstractTable
{
    public static ?int $maxPerUserOverride = null;

    public static bool $allowUnmaskedSecret = false;

    public static bool $allowColumnSelectionOverride = true;

    public static ?\Closure $allowScheduleClosure = null;

    public static ?\Closure $authorizeClosure = null;

    public static function resetState(): void
    {
        self::$maxPerUserOverride = null;
        self::$allowUnmaskedSecret = false;
        self::$allowColumnSelectionOverride = true;
        self::$allowScheduleClosure = null;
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
            TextColumn::make('order_number', 'Order #')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
            TextColumn::make('status', 'Status'),
            TextColumn::make('internal_secret', 'Secret')->component(
                MaskedTextCell::make()->exportUnmasked(static fn (): bool => self::$allowUnmaskedSecret),
            ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('paid_preset', 'Paid Preset')->filters(['status' => 'paid']),
        ];
    }

    public function export(): ?ExportConfig
    {
        $schedule = ScheduledReportConfig::make()
            ->presets(['daily', 'weekdays', 'weekly', 'monthly'])
            ->minIntervalMinutes(60)
            ->maxPerUser(self::$maxPerUserOverride ?? 5)
            ->channels(['mail', 'notification'])
            ->disk('exports_disk')
            ->path('self-sched')
            ->allowColumnSelection(self::$allowColumnSelectionOverride)
            ->allowRunNow(true);

        if (self::$allowScheduleClosure !== null) {
            $schedule->authorize(self::$allowScheduleClosure);
        }

        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->selfServiceSchedules($schedule);
    }
}

final class SelfSchedTeamOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->channels(['mail', 'notification', 'slack'])
                    ->allowTeamRecipients(true)
                    ->allowedRecipientDomains(['acme.com'])
                    ->maxRecipients(2)
                    ->disk('exports_disk')
                    ->path('team-sched')
                    ->recipientResolver(new class implements RecipientResolver
                    {
                        public function resolveUser(string $userId, ?string $tenantScope, Request $request): AuthenticatableContract|string|null
                        {
                            $owner = $request->user();
                            $ownerTenant = $owner?->tenant_id ?? null;

                            return SelfSchedUser::query()
                                ->where('id', $userId)
                                ->where('is_active', true)
                                ->when($ownerTenant !== null, static fn ($q) => $q->where('tenant_id', $ownerTenant))
                                ->first();
                        }
                    }),
            );
    }
}

final class SelfSchedTeamScopedOrdersTable extends AbstractTable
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

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, Order $order): void {
            $detail->heading("Order {$order->order_number}")
                ->subTable('items', SelfSchedScopedItemsSubTable::class, static function (SelfSchedScopedItemsSubTable $sub) use ($order): void {
                    $sub->forOrder($order);
                });
        });
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->presets(['daily'])
                    ->channels(['mail'])
                    ->disk('exports_disk')
                    ->path('team-scoped-sched'),
            );
    }
}

final class SelfSchedScopedItemsSubTable extends AbstractTable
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

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->selfServiceSchedules(
                ScheduledReportConfig::make()->presets(['daily'])->channels(['mail']),
            );
    }
}
