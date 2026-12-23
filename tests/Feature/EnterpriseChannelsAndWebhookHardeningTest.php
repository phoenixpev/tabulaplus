<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tabula\AbstractTable;
use Tabula\Actions\WebhookAction;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Automations\Channels\StorageDropDeliveryChannel;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\ScheduleCadence;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DnsResolver;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Events\ScheduledExportDelivered;
use Tabula\Events\TableAlertResolved;
use Tabula\Events\TableAlertTriggered;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Exceptions\UnsafeStoragePathException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class EnterpriseChannelsAndWebhookHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        $this->createUsersTable();
        $this->runAutomationMigrations();

        Storage::fake('local');
        Storage::fake('exports_disk');
        Storage::fake('drop_disk');
        Storage::fake('unlisted_disk');
        Sleep::fake();

        Tabula::clearRegisteredAlerts();
        Tabula::clearScheduledExports();
        EnterpriseChannelTestTenant::reset();

        config()->set('tabula.alerts.driver', 'database');
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.automations.channels.slack.enabled', false);
        config()->set('tabula.automations.channels.teams.enabled', false);
        config()->set('tabula.automations.channels.webhook.enabled', false);
        config()->set('tabula.automations.channels.storage_drop.enabled', false);
        config()->set('tabula.automations.channels.slack.targets', []);
        config()->set('tabula.automations.channels.teams.targets', []);
        config()->set('tabula.automations.channels.webhook.targets', []);
        config()->set('tabula.automations.channels.storage_drop.targets', []);
        config()->set('tabula.automations.channels.storage_drop.allowed_disks', null);
        config()->set('tabula.automations.channels.webhook.require_signing', true);
        config()->set('tabula.security.outbound.require_https', true);
        config()->set('tabula.security.outbound.allow_private_networks', false);
        config()->set('tabula.alerts.drivers.database.scope_resolver', static fn (): ?string => EnterpriseChannelTestTenant::$current);
        config()->set('tabula.scheduled_reports.drivers.database.scope_resolver', static fn (): ?string => EnterpriseChannelTestTenant::$current);
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): ?string => EnterpriseChannelTestTenant::$current);

        $this->bindFakeDns([
            'hooks.slack.com' => ['93.184.216.34'],
            'acme.webhook.office.com' => ['93.184.216.35'],
            'hooks.partner.test' => ['93.184.216.36'],
            'private-dns.partner.test' => ['10.20.30.40'],
            'mixed-dns.partner.test' => ['93.184.216.36', '169.254.169.254'],
        ]);
    }

    protected function tearDown(): void
    {
        Tabula::clearRegisteredAlerts();
        Tabula::clearScheduledExports();
        CarbonImmutable::setTestNow();
        EnterpriseChannelTestTenant::reset();

        parent::tearDown();
    }

    public function test_enterprise_channels_are_disabled_by_default_and_expose_only_named_tenant_scoped_targets(): void
    {
        $user = EnterpriseChannelUser::create(['name' => 'Ops', 'email' => 'ops@acme.test', 'tenant_id' => 'tenant-a']);
        Order::create(['order_number' => 'EC-1', 'status' => 'failed', 'amount_cents' => 2500]);

        Route::table('/ec-orders', EnterpriseChannelsOrdersTable::class)->name('ec.orders');
        EnterpriseChannelTestTenant::$current = 'tenant-a';

        // 1. All 4 enterprise channels are omitted when disabled (only mail remains).
        $disabledSchema = $this->actingAs($user)->getJson('/ec-orders')->assertOk();
        $alertChannelKeys = collect($disabledSchema->json('schema.alerts.channels'))->pluck('key')->all();
        $scheduleChannelKeys = collect($disabledSchema->json('schema.scheduled_reports.channels'))->pluck('key')->all();
        $this->assertSame(['mail'], $alertChannelKeys);
        $this->assertSame(['mail'], $scheduleChannelKeys);

        // Creating an alert or schedule against a disabled channel fails 422.
        $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Slack Disabled',
            'state' => [],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'slack',
            'recipients' => ['ops-slack'],
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_schedule',
            'name' => 'Webhook Disabled',
            'format' => 'csv',
            'columns' => ['order_number'],
            'state' => [],
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'webhook',
            'recipients' => ['erp-hook'],
        ])->assertStatus(422);

        // 2. Enable channels with tenant-scoped named targets and secrets; secrets/URLs must never leak in schema.
        $this->enableAllEnterpriseTargets();

        $enabledSchema = $this->actingAs($user)->getJson('/ec-orders')->assertOk();
        $alertChannels = collect($enabledSchema->json('schema.alerts.channels'))->keyBy('key');
        $scheduleChannels = collect($enabledSchema->json('schema.scheduled_reports.channels'))->keyBy('key');

        foreach (['slack', 'teams', 'webhook', 'storage_drop'] as $key) {
            $this->assertSame('select_targets', $alertChannels[$key]['target_mode']);
            $this->assertSame('select_targets', $scheduleChannels[$key]['target_mode']);
        }

        // Tenant A sees only tenant-a / unrestricted targets, never tenant-b targets.
        $this->assertSame(['ops-slack', 'sec-slack'], collect($alertChannels['slack']['targets'])->pluck('key')->all());
        $this->assertSame(['ops-teams'], collect($alertChannels['teams']['targets'])->pluck('key')->all());
        $this->assertSame(['erp-hook'], collect($alertChannels['webhook']['targets'])->pluck('key')->all());
        $this->assertSame(['finance-drop'], collect($alertChannels['storage_drop']['targets'])->pluck('key')->all());

        $serialized = json_encode($enabledSchema->json('schema'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('hooks.slack.com', $serialized);
        $this->assertStringNotContainsString('acme.webhook.office.com', $serialized);
        $this->assertStringNotContainsString('whsec_super_secret_key', $serialized);
        $this->assertStringNotContainsString('exports/finance', $serialized);
        $this->assertStringNotContainsString('tenant-b-slack', $serialized);

        // 3. Reject arbitrary URLs, path traversals, unknown keys, cross-tenant keys, and empty recipients.
        foreach ([
            ['slack', ['https://hooks.slack.com/services/T0/B0/evil']],
            ['slack', ['tenant-b-slack']],
            ['slack', ['unknown-target']],
            ['slack', []],
            ['teams', ['https://acme.webhook.office.com/webhookb2/evil']],
            ['webhook', ['https://hooks.partner.test/direct-bypass']],
            ['storage_drop', ['../../etc/passwd']],
            ['storage_drop', ['s3://bucket/path']],
        ] as [$channel, $recipients]) {
            $this->actingAs($user)->postJson('/ec-orders/set', [
                'operation' => 'create_alert',
                'name' => 'Rejected Target',
                'state' => [],
                'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => $channel,
                'recipients' => $recipients,
            ])->assertStatus(422);

            $this->actingAs($user)->postJson('/ec-orders/set', [
                'operation' => 'create_schedule',
                'name' => 'Rejected Schedule Target',
                'format' => 'csv',
                'columns' => ['order_number'],
                'state' => [],
                'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => $channel,
                'recipients' => $recipients,
            ])->assertStatus(422);
        }
    }

    public function test_table_alerts_deliver_end_to_end_via_slack_teams_signed_webhook_and_storage_drop(): void
    {
        Event::fake([TableAlertTriggered::class, TableAlertResolved::class, DeliveryChannelDispatched::class]);
        Http::fake([
            'https://hooks.slack.com/*' => Http::response(['ok' => true], 200),
            'https://acme.webhook.office.com/*' => Http::response('1', 200),
            'https://hooks.partner.test/*' => Http::response(['received' => true], 200),
        ]);

        $this->enableAllEnterpriseTargets();
        EnterpriseChannelTestTenant::$current = 'tenant-a';

        $user = EnterpriseChannelUser::create(['name' => 'Ops', 'email' => 'ops@acme.test', 'tenant_id' => 'tenant-a']);
        Order::create(['order_number' => 'AL-1', 'status' => 'failed', 'amount_cents' => 4200]);

        Route::table('/ec-orders', EnterpriseChannelsOrdersTable::class)->name('ec.orders');

        // Slack alert with mrkdwn injection characters in alert name and 2 targets (verifies accurate recipientCount).
        $slackAlertId = (string) $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Spike <@channel> & <https://evil.test|click>',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1, 'only_on_state_change' => true],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'slack',
            'recipients' => ['ops-slack', 'sec-slack'],
        ])->assertStatus(201)->json('alert.id');

        $teamsAlertId = (string) $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Teams Alert',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1, 'only_on_state_change' => true],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'teams',
            'recipients' => ['ops-teams'],
        ])->assertStatus(201)->json('alert.id');

        $webhookAlertId = (string) $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Webhook Alert',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => [
                'metric' => 'row_count',
                'operator' => 'gte',
                'threshold' => 1,
                'only_on_state_change' => true,
                'notify_on_recovery' => true,
            ],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'webhook',
            'recipients' => ['erp-hook'],
        ])->assertStatus(201)->json('alert.id');

        $storageAlertId = (string) $this->actingAs($user)->postJson('/ec-orders/set', [
            'operation' => 'create_alert',
            'name' => 'Storage Drop Alert',
            'state' => ['filters' => ['status' => 'failed']],
            'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1, 'only_on_state_change' => true],
            'cadence' => ['preset' => 'hourly', 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'storage_drop',
            'recipients' => ['finance-drop'],
        ])->assertStatus(201)->json('alert.id');

        DB::table('tabula_table_alerts')->update(['next_run_at' => '2026-12-23 19:00:00']);
        $this->assertSame(0, Artisan::call('tabula:run-alerts', ['--now' => '2026-12-23T19:00:00Z', '--sync' => true]));

        // Verify Slack Block Kit payload & mrkdwn escaping (sent to 2 targets).
        $slackRequests = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://hooks.slack.com/'));
        $this->assertCount(2, $slackRequests);
        $slackBody = (string) $slackRequests->first()[0]->body();
        $this->assertStringNotContainsString('<@channel>', $slackBody);
        $this->assertStringContainsString('&lt;@channel&gt; &amp; &lt;https://evil.test|click&gt;', $slackBody);
        $slackJson = json_decode($slackBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('header', $slackJson['blocks'][0]['type']);
        $this->assertSame('section', $slackJson['blocks'][1]['type']);
        $this->assertNotEmpty($slackRequests->first()[0]->header('X-Tabula-Delivery')[0] ?? '');

        Event::assertDispatched(TableAlertTriggered::class, static fn (TableAlertTriggered $e): bool => $e->alertId === $slackAlertId
            && $e->channel === 'slack'
            && $e->recipientCount === 2);

        // Verify Teams Adaptive Card v1.4 payload.
        $teamsRequests = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://acme.webhook.office.com/'));
        $this->assertCount(1, $teamsRequests);
        $teamsJson = json_decode($teamsRequests->first()[0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('message', $teamsJson['type']);
        $this->assertSame('application/vnd.microsoft.card.adaptive', $teamsJson['attachments'][0]['contentType']);
        $this->assertSame('AdaptiveCard', $teamsJson['attachments'][0]['content']['type']);
        $this->assertSame('1.4', $teamsJson['attachments'][0]['content']['version']);

        // Verify Webhook canonical envelope, HMAC-SHA256 signature, replay timestamp, and reserved-header protection.
        $webhookRequests = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://hooks.partner.test/'));
        $this->assertCount(1, $webhookRequests);
        $whReq = $webhookRequests->first()[0];
        $whBody = $whReq->body();
        $whTs = $whReq->header('X-Tabula-Timestamp')[0] ?? '';
        $whSig = $whReq->header('X-Tabula-Signature')[0] ?? '';
        $whDelivery = $whReq->header('X-Tabula-Delivery')[0] ?? '';

        $this->assertNotSame('', $whTs);
        $this->assertNotSame('', $whDelivery);
        $this->assertSame('alert.triggered', $whReq->header('X-Tabula-Event')[0] ?? '');
        $this->assertSame('sha256='.hash_hmac('sha256', "{$whTs}.{$whBody}", 'whsec_super_secret_key'), $whSig);
        $this->assertSame('erp-val', $whReq->header('X-Custom-Erp')[0] ?? '');

        $whJson = json_decode($whBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $whJson['schema_version']);
        $this->assertSame($whDelivery, $whJson['delivery_id']);
        $this->assertSame('alert.triggered', $whJson['event']);
        $this->assertSame('tenant-a', $whJson['tenant_scope']);
        $this->assertSame($webhookAlertId, $whJson['data']['alert_id']);

        // Verify Storage Drop wrote alert JSON file under configured directory.
        $droppedFiles = Storage::disk('drop_disk')->allFiles('exports/finance');
        $this->assertCount(1, $droppedFiles);
        $droppedJson = json_decode((string) Storage::disk('drop_disk')->get($droppedFiles[0]), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('alert.triggered', $droppedJson['event']);
        $this->assertSame($storageAlertId, $droppedJson['data']['alert_id']);

        // Resolve the failed order to verify alert.resolved recovery webhook.
        Order::query()->update(['status' => 'paid']);
        DB::table('tabula_table_alerts')->where('id', $webhookAlertId)->update(['next_run_at' => '2026-12-23 20:00:00']);
        $this->assertSame(0, Artisan::call('tabula:run-alerts', [
            '--alert' => $webhookAlertId,
            '--now' => '2026-12-23T20:00:00Z',
            '--sync' => true,
        ]));

        $resolvedReqs = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://hooks.partner.test/')
            && ($r->header('X-Tabula-Event')[0] ?? '') === 'alert.resolved');
        $this->assertCount(1, $resolvedReqs);
        Event::assertDispatched(TableAlertResolved::class);
        Event::assertDispatched(DeliveryChannelDispatched::class, 5);
        $this->assertNotEmpty($teamsAlertId);
    }

    public function test_scheduled_exports_deliver_end_to_end_via_slack_teams_webhook_and_streaming_storage_drop(): void
    {
        Event::fake([ScheduledExportDelivered::class, DeliveryChannelDispatched::class]);
        Http::fake([
            'https://hooks.slack.com/*' => Http::response(['ok' => true], 200),
            'https://acme.webhook.office.com/*' => Http::response('1', 200),
            'https://hooks.partner.test/*' => Http::response(['ok' => true], 200),
        ]);

        $this->enableAllEnterpriseTargets();
        config()->set('tabula.automations.channels.storage_drop.targets.finance-drop.filename_template', '{table}/{date}_daily.{ext}');
        EnterpriseChannelTestTenant::$current = 'tenant-a';

        $user = EnterpriseChannelUser::create(['name' => 'Ops', 'email' => 'ops@acme.test', 'tenant_id' => 'tenant-a']);
        Order::create(['order_number' => 'SE-101', 'status' => 'paid', 'amount_cents' => 9900]);
        Order::create(['order_number' => 'SE-102', 'status' => 'paid', 'amount_cents' => 4500]);

        Route::table('/ec-orders', EnterpriseChannelsOrdersTable::class)->name('ec.orders');

        $scheduleIds = [];
        foreach ([
            'slack' => ['ops-slack', 'sec-slack'],
            'teams' => ['ops-teams'],
            'webhook' => ['erp-hook'],
            'storage_drop' => ['finance-drop'],
        ] as $channel => $recipients) {
            $scheduleIds[$channel] = (string) $this->actingAs($user)->postJson('/ec-orders/set', [
                'operation' => 'create_schedule',
                'name' => "Daily {$channel}",
                'format' => 'csv',
                'columns' => ['order_number', 'status'],
                'state' => [],
                'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => $channel,
                'recipients' => $recipients,
            ])->assertStatus(201)->json('schedule.id');
        }

        // Run all 4 schedules synchronously via CLI.
        $this->assertSame(0, Artisan::call('tabula:run-scheduled-exports', [
            '--now' => '2026-12-24T08:00:00Z',
            '--force' => true,
            '--sync' => true,
        ]));

        // Slack received 2 requests with download link button; recipientCount = 2.
        $slackReqs = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://hooks.slack.com/'));
        $this->assertCount(2, $slackReqs);
        $this->assertStringContainsString('Scheduled report ready', $slackReqs->first()[0]->body());
        Event::assertDispatched(ScheduledExportDelivered::class, static fn (ScheduledExportDelivered $e): bool => $e->scheduleId === $scheduleIds['slack']
            && $e->channel === 'slack'
            && $e->recipientCount === 2
            && $e->rowCount === 2);

        // Teams received Adaptive Card v1.4.
        $teamsReqs = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://acme.webhook.office.com/'));
        $this->assertCount(1, $teamsReqs);
        $this->assertStringContainsString('AdaptiveCard', $teamsReqs->first()[0]->body());

        // Signed Webhook received scheduled_export.ready with valid HMAC.
        $whReqs = Http::recorded(static fn (HttpClientRequest $r): bool => str_starts_with($r->url(), 'https://hooks.partner.test/'));
        $this->assertCount(1, $whReqs);
        $whReq = $whReqs->first()[0];
        $ts = $whReq->header('X-Tabula-Timestamp')[0] ?? '';
        $this->assertSame('scheduled_export.ready', $whReq->header('X-Tabula-Event')[0] ?? '');
        $this->assertSame('sha256='.hash_hmac('sha256', "{$ts}.{$whReq->body()}", 'whsec_super_secret_key'), $whReq->header('X-Tabula-Signature')[0] ?? '');

        // Storage drop streamed actual CSV artifact to drop_disk.
        $dropped = Storage::disk('drop_disk')->allFiles('exports/finance');
        $this->assertCount(1, $dropped);
        $csv = (string) Storage::disk('drop_disk')->get($dropped[0]);
        $this->assertStringContainsString('SE-101', $csv);
        $this->assertStringContainsString('SE-102', $csv);

        // Second run with overwrite=false appends collision suffix rather than clobbering existing file.
        $this->assertSame(0, Artisan::call('tabula:run-scheduled-exports', [
            '--schedule' => $scheduleIds['storage_drop'],
            '--now' => '2026-12-24T08:05:00Z',
            '--force' => true,
            '--sync' => true,
        ]));
        $droppedAfterSecondRun = Storage::disk('drop_disk')->allFiles('exports/finance');
        $this->assertCount(2, $droppedAfterSecondRun);
    }

    public function test_webhook_retries_redirect_rejection_missing_secret_and_storage_path_traversal_refusal(): void
    {
        $this->enableAllEnterpriseTargets();
        config()->set('tabula.automations.channels.webhook.max_retries', 2);

        $user = EnterpriseChannelUser::create(['name' => 'Ops', 'email' => 'ops@acme.test', 'tenant_id' => 'tenant-a']);
        Order::create(['order_number' => 'WH-1', 'status' => 'failed', 'amount_cents' => 100]);
        Route::table('/ec-orders', EnterpriseChannelsOrdersTable::class)->name('ec.orders');
        EnterpriseChannelTestTenant::$current = 'tenant-a';

        $createWebhookAlert = function (string $targetKey) use ($user): string {
            return (string) $this->actingAs($user)->postJson('/ec-orders/set', [
                'operation' => 'create_alert',
                'name' => "WH {$targetKey}",
                'state' => [],
                'condition' => ['metric' => 'row_count', 'operator' => 'gte', 'threshold' => 1, 'only_on_state_change' => false, 'cooldown_minutes' => 15],
                'cadence' => ['preset' => 'hourly', 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'webhook',
                'recipients' => [$targetKey],
            ])->assertStatus(201)->json('alert.id');
        };

        // 1. 429 + 500 -> retries and succeeds with stable X-Tabula-Delivery ID.
        Http::fake([
            'https://hooks.partner.test/retry' => Http::sequence()
                ->push('Rate limited', 429, ['Retry-After' => '1'])
                ->push('Server error', 500)
                ->push(['ok' => true], 200),
            'https://hooks.partner.test/bad-request' => Http::response('Bad payload', 400),
            'https://hooks.partner.test/redirect' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            'http://169.254.169.254/*' => Http::response('secret-iam-creds', 200),
        ]);

        config()->set('tabula.automations.channels.webhook.targets.erp-hook.url', 'https://hooks.partner.test/retry');
        $retryId = $createWebhookAlert('erp-hook');
        DB::table('tabula_table_alerts')->where('id', $retryId)->update(['next_run_at' => '2026-12-23 10:00:00']);
        Artisan::call('tabula:run-alerts', ['--alert' => $retryId, '--now' => '2026-12-23T10:00:00Z', '--sync' => true]);

        $retryReqs = Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/retry');
        $this->assertCount(3, $retryReqs);
        $deliveryIds = $retryReqs->map(static fn (array $pair): string => $pair[0]->header('X-Tabula-Delivery')[0] ?? '')->unique()->values()->all();
        $this->assertCount(1, $deliveryIds);

        // 2. HTTP 400 does NOT retry.
        config()->set('tabula.automations.channels.webhook.targets.bad-hook', [
            'label' => 'Bad Hook',
            'url' => 'https://hooks.partner.test/bad-request',
            'secret' => 'whsec_test',
            'tenant_scopes' => ['tenant-a'],
        ]);
        $badId = $createWebhookAlert('bad-hook');
        DB::table('tabula_table_alerts')->where('id', $badId)->update(['next_run_at' => '2026-12-23 10:05:00']);
        try {
            Artisan::call('tabula:run-alerts', ['--alert' => $badId, '--now' => '2026-12-23T10:05:00Z', '--sync' => true]);
            $this->fail('Expected HTTP 400 webhook failure to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('400', $e->getMessage());
        }
        $badReqs = Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/bad-request');
        $this->assertCount(1, $badReqs);

        // 3. HTTP 302 redirect to metadata endpoint is rejected without following.
        config()->set('tabula.automations.channels.webhook.targets.redirect-hook', [
            'label' => 'Redirect Hook',
            'url' => 'https://hooks.partner.test/redirect',
            'secret' => 'whsec_test',
            'tenant_scopes' => ['tenant-a'],
        ]);
        $redirectId = $createWebhookAlert('redirect-hook');
        DB::table('tabula_table_alerts')->where('id', $redirectId)->update(['next_run_at' => '2026-12-23 10:10:00']);
        try {
            Artisan::call('tabula:run-alerts', ['--alert' => $redirectId, '--now' => '2026-12-23T10:10:00Z', '--sync' => true]);
            $this->fail('Expected HTTP 302 redirect rejection to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('302', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/redirect'));
        $this->assertCount(0, Http::recorded(static fn (HttpClientRequest $r): bool => str_contains($r->url(), '169.254.169.254')));

        // 4. Missing signing secret with require_signing=true fails closed (zero HTTP requests).
        config()->set('tabula.automations.channels.webhook.targets.unsigned-hook', [
            'label' => 'Unsigned Hook',
            'url' => 'https://hooks.partner.test/unsigned',
            'secret' => '',
            'tenant_scopes' => ['tenant-a'],
        ]);
        $unsignedId = $createWebhookAlert('unsigned-hook');
        DB::table('tabula_table_alerts')->where('id', $unsignedId)->update(['next_run_at' => '2026-12-23 10:15:00']);
        try {
            Artisan::call('tabula:run-alerts', ['--alert' => $unsignedId, '--now' => '2026-12-23T10:15:00Z', '--sync' => true]);
            $this->fail('Expected missing signing secret to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('signing secret', strtolower($e->getMessage()));
        }
        $this->assertCount(0, Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/unsigned'));

        // 5. StorageDropDeliveryChannel refuses path traversal templates and unallowlisted disks.
        Storage::disk('exports_disk')->put('src/report.csv', "order_number\nORD-1\n");
        config()->set('tabula.automations.channels.storage_drop.allowed_disks', ['drop_disk']);
        config()->set('tabula.automations.channels.storage_drop.targets.traversal-drop', [
            'label' => 'Traversal Drop',
            'disk' => 'drop_disk',
            'directory' => 'exports',
            'filename_template' => '../../escape/{table}.{ext}',
        ]);
        config()->set('tabula.automations.channels.storage_drop.targets.unlisted-drop', [
            'label' => 'Unlisted Drop',
            'disk' => 'unlisted_disk',
            'directory' => 'exports',
        ]);

        $storageDriver = $this->app->make(DeliveryChannelManager::class)->driver('storage_drop');
        $this->assertInstanceOf(StorageDropDeliveryChannel::class, $storageDriver);

        $traversalSchedule = new ScheduledExportRecord(
            id: '01TRAV',
            tableName: 'orders',
            tableClass: EnterpriseChannelsOrdersTable::class,
            ownerType: EnterpriseChannelUser::class,
            ownerId: (string) $user->id,
            tenantScope: null,
            savedViewId: null,
            schemaVersion: 1,
            name: 'Traversal',
            format: 'csv',
            columns: ['order_number'],
            state: [],
            executionMeta: [],
            cadence: new ScheduleCadence(ScheduleCadencePreset::Daily, 8, 0),
            cronExpression: '0 8 * * *',
            timezone: 'UTC',
            channel: 'storage_drop',
            recipients: ['traversal-drop'],
            isEnabled: true,
            status: AutomationStatus::Active,
        );

        try {
            $storageDriver->deliverScheduledExport(new ScheduledExportDeliveryPayload(
                schedule: $traversalSchedule,
                table: new EnterpriseChannelsOrdersTable,
                owner: $user,
                request: Request::create('/ec-orders'),
                policy: new RecipientPolicy,
                tenantScope: null,
                exportRecord: ['id' => 'EXP-1', 'disk' => 'exports_disk', 'path' => 'src/report.csv'],
                format: 'csv',
                rowCount: 1,
            ));
            $this->fail('Expected UnsafeStoragePathException for path traversal template.');
        } catch (UnsafeStoragePathException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], Storage::disk('drop_disk')->allFiles());
        $targetKeys = collect($storageDriver->targetSchema(Request::create('/ec-orders'))['targets'])->pluck('key')->all();
        $this->assertNotContains('unlisted-drop', $targetKeys);
    }

    public function test_webhook_action_blocks_ssrf_targets_redirects_and_disallowed_hosts_and_pins_public_requests(): void
    {
        Http::fake([
            'https://hooks.partner.test/*' => Http::response(['ok' => true], 200),
            'https://acme.webhook.office.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            'http://169.254.169.254/*' => Http::response('metadata-leak', 200),
            'https://10.0.0.5/*' => Http::response(['internal' => true], 200),
        ]);

        $order = Order::create(['order_number' => 'WHA-1', 'status' => 'pending', 'amount_cents' => 1000]);
        Route::table('/ec-webhooks', WebhookHardeningOrdersTable::class)->name('ec.webhooks');
        $rowKey = (string) $this->getJson('/ec-webhooks')->assertOk()->json('data.0._key');

        // All SSRF vectors fail closed with zero HTTP requests sent.
        foreach ([
            'ssrf_loopback',
            'ssrf_metadata',
            'ssrf_private_ip',
            'ssrf_mapped_ipv6',
            'ssrf_dns_private',
            'ssrf_dns_mixed',
            'disallowed_host',
        ] as $actionKey) {
            try {
                $this->withoutExceptionHandling()
                    ->postJson('/ec-webhooks/action', [
                        'scope' => 'row',
                        'action' => $actionKey,
                        'row_key' => $rowKey,
                    ]);
                $this->fail("Expected WebhookAction [{$actionKey}] to throw UnsafeOutboundUrlException.");
            } catch (UnsafeOutboundUrlException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertCount(0, Http::recorded());

        // Redirect response is NOT followed (allow_redirects = false) and returns error.
        $redirectRes = $this->withExceptionHandling()->postJson('/ec-webhooks/action', [
            'scope' => 'row',
            'action' => 'redirect_to_metadata',
            'row_key' => $rowKey,
        ])->assertOk();
        $redirectRes->assertJsonPath('ok', false)
            ->assertJsonPath('meta.status', 302);
        $this->assertCount(1, Http::recorded());
        $this->assertCount(0, Http::recorded(static fn (HttpClientRequest $r): bool => str_contains($r->url(), '169.254.169.254')));

        // Public allowlisted host succeeds with HMAC signature header.
        $okRes = $this->postJson('/ec-webhooks/action', [
            'scope' => 'row',
            'action' => 'valid_signed',
            'row_key' => $rowKey,
        ])->assertOk();
        $okRes->assertJsonPath('ok', true)
            ->assertJsonPath('meta.status', 200);

        $publicReq = Http::recorded(static fn (HttpClientRequest $r): bool => $r->url() === 'https://hooks.partner.test/orders')->first()[0];
        $expectedSig = 'sha256='.hash_hmac('sha256', $publicReq->body(), 'action_hmac_secret');
        $this->assertSame($expectedSig, $publicReq->header('X-Tabula-Signature')[0] ?? '');

        // Server-side opt-in allowPrivateNetwork(true) permits private RFC1918 targets.
        $optInRes = $this->postJson('/ec-webhooks/action', [
            'scope' => 'row',
            'action' => 'private_opt_in',
            'row_key' => $rowKey,
        ])->assertOk();
        $optInRes->assertJsonPath('ok', true)
            ->assertJsonPath('meta.status', 200);

        $this->assertSame('WHA-1', $order->fresh()->order_number);
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function bindFakeDns(array $map): void
    {
        $this->app->instance(DnsResolver::class, new class($map) implements DnsResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function resolve(string $host): array
            {
                return $this->map[$host] ?? ['93.184.216.34'];
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);
    }

    private function enableAllEnterpriseTargets(): void
    {
        config()->set('tabula.automations.channels.slack.enabled', true);
        config()->set('tabula.automations.channels.slack.targets', [
            'ops-slack' => [
                'label' => '#ops-alerts',
                'webhook_url' => 'https://hooks.slack.com/services/T1/B1/OPS',
                'tenant_scopes' => ['tenant-a'],
            ],
            'sec-slack' => [
                'label' => '#sec-alerts',
                'webhook_url' => 'https://hooks.slack.com/services/T1/B1/SEC',
                'tenant_scopes' => null,
            ],
            'tenant-b-slack' => [
                'label' => '#tenant-b',
                'webhook_url' => 'https://hooks.slack.com/services/T2/B2/TB',
                'tenant_scopes' => ['tenant-b'],
            ],
        ]);

        config()->set('tabula.automations.channels.teams.enabled', true);
        config()->set('tabula.automations.channels.teams.targets', [
            'ops-teams' => [
                'label' => 'Ops Teams Channel',
                'webhook_url' => 'https://acme.webhook.office.com/webhookb2/ops',
                'tenant_scopes' => ['tenant-a'],
            ],
        ]);

        config()->set('tabula.automations.channels.webhook.enabled', true);
        config()->set('tabula.automations.channels.webhook.targets', [
            'erp-hook' => [
                'label' => 'ERP Webhook',
                'url' => 'https://hooks.partner.test/erp',
                'secret' => 'whsec_super_secret_key',
                'headers' => [
                    'X-Custom-Erp' => 'erp-val',
                    'x-tabula-signature' => 'sha256=spoofed',
                ],
                'tenant_scopes' => ['tenant-a'],
            ],
        ]);

        config()->set('tabula.automations.channels.storage_drop.enabled', true);
        config()->set('tabula.automations.channels.storage_drop.allowed_disks', ['drop_disk']);
        config()->set('tabula.automations.channels.storage_drop.targets', [
            'finance-drop' => [
                'label' => 'Finance Drop',
                'disk' => 'drop_disk',
                'directory' => 'exports/finance',
                'overwrite' => false,
                'tenant_scopes' => ['tenant-a'],
            ],
        ]);
    }

    private function createUsersTable(): void
    {
        Schema::create('ec_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('tenant_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function runAutomationMigrations(): void
    {
        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_table_alerts_table.php.stub',
            'create_tabula_alert_runs_table.php.stub',
            'create_tabula_scheduled_exports_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

final class EnterpriseChannelTestTenant
{
    public static ?string $current = null;

    public static function reset(): void
    {
        self::$current = null;
    }
}

final class EnterpriseChannelUser extends Authenticatable
{
    use Notifiable;
    use SoftDeletes;

    protected $table = 'ec_users';

    protected $guarded = [];
}

final class EnterpriseChannelsOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function configure(TableConfig $config): void
    {
        $config->allowSavedViews(true, true);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount')->currency('USD')->inCents(true),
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
            ->metrics([AlertMetric::rowCount('Matching orders')])
            ->presets(['hourly', 'daily'])
            ->minIntervalMinutes(60)
            ->defaultCooldownMinutes(0)
            ->minCooldownMinutes(0)
            ->allowRecoveryNotification(true)
            ->channels(['mail', 'slack', 'teams', 'webhook', 'storage_drop']);
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->presets(['daily', 'weekly'])
                    ->minIntervalMinutes(60)
                    ->channels(['mail', 'slack', 'teams', 'webhook', 'storage_drop'])
                    ->disk('exports_disk')
                    ->path('exports-src')
                    ->allowRunNow(true),
            );
    }
}

final class WebhookHardeningOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function rowActions(): array
    {
        return [
            WebhookAction::make('ssrf_loopback', 'Loopback')->url('https://127.0.0.1/hook'),
            WebhookAction::make('ssrf_metadata', 'Metadata')->url('https://169.254.169.254/latest/meta-data/'),
            WebhookAction::make('ssrf_private_ip', 'Private')->url('https://10.0.0.5/internal'),
            WebhookAction::make('ssrf_mapped_ipv6', 'Mapped IPv6')->url('https://[::ffff:169.254.169.254]/latest/meta-data/'),
            WebhookAction::make('ssrf_dns_private', 'DNS Private')->url('https://private-dns.partner.test/hook'),
            WebhookAction::make('ssrf_dns_mixed', 'DNS Mixed')->url('https://mixed-dns.partner.test/hook'),
            WebhookAction::make('disallowed_host', 'Wrong Host')
                ->allowedHosts(['hooks.partner.test'])
                ->url('https://acme.webhook.office.com/hook'),
            WebhookAction::make('redirect_to_metadata', 'Redirect')
                ->url('https://acme.webhook.office.com/redirect'),
            WebhookAction::make('valid_signed', 'Valid Signed')
                ->allowedHosts(['hooks.partner.test'])
                ->secret('action_hmac_secret')
                ->url('https://hooks.partner.test/orders'),
            WebhookAction::make('private_opt_in', 'Private Opt-In')
                ->allowPrivateNetwork(true)
                ->url('https://10.0.0.5/internal'),
        ];
    }
}
