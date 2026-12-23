<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Actions\WebhookAction;
use Tabula\Alerts\AlertCondition;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Alerts\TableAlertRecord;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\Channels\MailDeliveryChannel;
use Tabula\Automations\Channels\NotificationDeliveryChannel;
use Tabula\Automations\Channels\SlackDeliveryChannel;
use Tabula\Automations\Channels\StorageDropDeliveryChannel;
use Tabula\Automations\Channels\TeamsDeliveryChannel;
use Tabula\Automations\Channels\WebhookDeliveryChannel;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\Mail\RowTriggerFiredMail;
use Tabula\Automations\Notifications\RowTriggerFiredNotification;
use Tabula\Automations\RecipientPolicy;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\RowTriggers\RowTrigger;
use Tabula\Automations\RowTriggers\RowTriggerAction;
use Tabula\Automations\RowTriggers\RowTriggerConfig;
use Tabula\Automations\RowTriggers\RowTriggerRecursionGuard;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;
use Tabula\Automations\RowTriggers\Stores\ArrayRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\CacheRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\DatabaseRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\NullRowTriggerStore;
use Tabula\Automations\ScheduleCadence;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DnsResolver;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RowTriggerDeliveryChannel;
use Tabula\Enums\AlertOperator;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RowTriggerActionType;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Exceptions\UnsafeStoragePathException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class EnterpriseDeliveryChannelsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->bindFakeDns(['93.184.216.34']);
        Sleep::fake();
    }

    /**
     * @param  list<string>  $ips
     */
    private function bindFakeDns(array $ips): void
    {
        $this->app->instance(DnsResolver::class, new class($ips) implements DnsResolver
        {
            /** @param list<string> $ips */
            public function __construct(private readonly array $ips) {}

            public function resolve(string $host): array
            {
                return $this->ips;
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);
    }

    private function makeOwner(): GenericUser
    {
        return new GenericUser(['id' => 10, 'email' => 'owner@acme.test']);
    }

    private function makeNotifiableOwner(): object
    {
        return new class extends GenericUser
        {
            use Notifiable;

            public function __construct()
            {
                parent::__construct(['id' => 10, 'email' => 'owner@acme.test']);
            }

            public function getKey(): mixed
            {
                return $this->getAuthIdentifier();
            }
        };
    }

    private function makeTable(): EnterpriseChannelTestTable
    {
        return new EnterpriseChannelTestTable;
    }

    private function makeAlertPayload(
        string $channel,
        array $recipients,
        RecipientPolicy $policy,
        ?string $tenantScope = null,
    ): AlertDeliveryPayload {
        $alert = new TableAlertRecord(
            id: '01ALERT',
            tableName: 'orders',
            tableClass: EnterpriseChannelTestTable::class,
            ownerType: GenericUser::class,
            ownerId: '10',
            tenantScope: $tenantScope,
            savedViewId: null,
            schemaVersion: 1,
            name: 'High Pending Orders',
            state: [],
            executionMeta: [],
            condition: new AlertCondition(
                metric: 'pending_count',
                operator: AlertOperator::Gt,
                threshold: 10.0,
            ),
            cadence: new ScheduleCadence(ScheduleCadencePreset::Daily, 9, 0),
            cronExpression: '0 9 * * *',
            timezone: 'UTC',
            channel: $channel,
            recipients: $recipients,
            isEnabled: true,
            status: AutomationStatus::Active,
        );

        return new AlertDeliveryPayload(
            alert: $alert,
            metric: AlertMetric::rowCount('Pending Orders'),
            table: $this->makeTable(),
            owner: $this->makeOwner(),
            request: Request::create('/orders'),
            policy: $policy,
            tenantScope: $tenantScope,
            currentValue: 42,
            previousValue: 8,
            formattedValue: '42',
            isRecovery: false,
            evaluatedAt: CarbonImmutable::parse('2026-12-23T19:00:00Z'),
        );
    }

    private function makeSchedulePayload(
        string $channel,
        array $recipients,
        RecipientPolicy $policy,
        array $exportRecord,
        ?string $tenantScope = null,
    ): ScheduledExportDeliveryPayload {
        $schedule = new ScheduledExportRecord(
            id: '01SCHED',
            tableName: 'orders',
            tableClass: EnterpriseChannelTestTable::class,
            ownerType: GenericUser::class,
            ownerId: '10',
            tenantScope: $tenantScope,
            savedViewId: null,
            schemaVersion: 1,
            name: 'Daily Orders CSV',
            format: 'csv',
            columns: ['order_number'],
            state: [],
            executionMeta: [],
            cadence: new ScheduleCadence(ScheduleCadencePreset::Daily, 8, 0),
            cronExpression: '0 8 * * *',
            timezone: 'UTC',
            channel: $channel,
            recipients: $recipients,
            isEnabled: true,
            status: AutomationStatus::Active,
        );

        return new ScheduledExportDeliveryPayload(
            schedule: $schedule,
            table: $this->makeTable(),
            owner: $this->makeOwner(),
            request: Request::create('/orders'),
            policy: $policy,
            tenantScope: $tenantScope,
            exportRecord: $exportRecord,
            format: 'csv',
            rowCount: 15,
        );
    }

    private function makeRowTriggerPayload(
        array $recipients,
        RecipientPolicy $policy,
        ?Authenticatable $actor = null,
        ?string $tenantScope = null,
    ): RowTriggerDeliveryPayload {
        return new RowTriggerDeliveryPayload(
            deliveryId: '01TRIGDEL',
            triggerKey: 'escalate_overdue',
            triggerLabel: 'Escalate Overdue',
            event: 'field_changed',
            table: $this->makeTable(),
            rowKey: 'tb1_abc',
            rowSummary: ['order_number' => 'ORD-99', 'status' => 'urgent'],
            changedColumns: ['status'],
            recipients: $recipients,
            title: 'Order Escalated',
            message: 'Please review <@channel> & <https://evil.test|link>',
            actor: $actor,
            request: Request::create('/orders'),
            policy: $policy,
            tenantScope: $tenantScope,
            triggeredAt: CarbonImmutable::parse('2026-12-23T19:00:00Z'),
        );
    }

    public function test_delivery_channel_manager_keeps_enterprise_channels_opt_in(): void
    {
        $manager = new DeliveryChannelManager;

        $this->assertTrue($manager->has('mail'));
        $this->assertTrue($manager->has('notification'));
        $this->assertFalse($manager->has('slack'));
        $this->assertFalse($manager->has('teams'));
        $this->assertFalse($manager->has('webhook'));
        $this->assertFalse($manager->has('storage_drop'));

        foreach (['slack', 'teams', 'webhook', 'storage_drop'] as $channel) {
            try {
                $manager->driver($channel);
                $this->fail("Expected disabled channel [{$channel}] to throw.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        config()->set('tabula.automations.channels.slack.enabled', true);
        config()->set('tabula.automations.channels.teams.enabled', true);
        config()->set('tabula.automations.channels.webhook.enabled', true);
        config()->set('tabula.automations.channels.storage_drop.enabled', true);

        $this->assertInstanceOf(SlackDeliveryChannel::class, $manager->driver('slack'));
        $this->assertInstanceOf(TeamsDeliveryChannel::class, $manager->driver('teams'));
        $this->assertInstanceOf(WebhookDeliveryChannel::class, $manager->driver('webhook'));
        $this->assertInstanceOf(StorageDropDeliveryChannel::class, $manager->driver('storage_drop'));
    }

    public function test_mail_and_notification_implement_policy_aware_and_row_trigger_contracts(): void
    {
        Mail::fake();
        Notification::fake();
        Event::fake([DeliveryChannelDispatched::class]);

        $mail = new MailDeliveryChannel;
        $notification = new NotificationDeliveryChannel;

        $this->assertInstanceOf(PolicyAwareDeliveryChannel::class, $mail);
        $this->assertInstanceOf(RowTriggerDeliveryChannel::class, $mail);
        $this->assertInstanceOf(PolicyAwareDeliveryChannel::class, $notification);
        $this->assertInstanceOf(RowTriggerDeliveryChannel::class, $notification);

        $request = Request::create('/orders');
        $selfOnly = new RecipientPolicy(allowTeamRecipients: false);
        $teamPolicy = new RecipientPolicy(allowTeamRecipients: true, allowedDomains: ['acme.test']);

        $this->assertSame(['mode' => 'self_only'], $mail->targetSchemaForPolicy($request, $selfOnly));
        $this->assertSame('emails', $mail->targetSchemaForPolicy($request, $teamPolicy)['mode']);
        $this->assertSame(['mode' => 'self_only'], $notification->targetSchemaForPolicy($request, $selfOnly));
        $this->assertSame('users_or_emails', $notification->targetSchemaForPolicy($request, $teamPolicy)['mode']);

        $owner = $this->makeNotifiableOwner();
        $this->assertSame(1, $mail->countResolvedTargets(['self'], $owner, $request, $selfOnly));
        $this->assertSame(2, $mail->countResolvedTargets(['self', 'ops@acme.test', 'bad@evil.test'], $owner, $request, $teamPolicy));

        // AlertConfig and ScheduledReportConfig honor PolicyAwareDeliveryChannel with no secret leakage.
        config()->set('tabula.automations.channels.slack.enabled', true);
        config()->set('tabula.automations.channels.slack.targets', [
            'ops-alerts' => ['label' => '#ops-alerts', 'webhook_url' => 'https://hooks.slack.com/services/T1/B1/SECRET'],
        ]);

        $manager = new DeliveryChannelManager;
        $alertSchema = AlertConfig::make()
            ->channels(['mail', 'notification', 'slack'])
            ->toSchema($this->makeTable(), TableConfig::make(), $request, $manager);

        $this->assertSame('self_only', $alertSchema['channels'][0]['target_mode']);
        $this->assertSame('self_only', $alertSchema['channels'][1]['target_mode']);
        $this->assertSame('select_targets', $alertSchema['channels'][2]['target_mode']);
        $this->assertSame([['key' => 'ops-alerts', 'label' => '#ops-alerts']], $alertSchema['channels'][2]['targets']);
        $this->assertStringNotContainsString('SECRET', json_encode($alertSchema, JSON_THROW_ON_ERROR));

        $scheduleSchema = ScheduledReportConfig::make()
            ->channels(['mail', 'slack'])
            ->toSchema(ExportConfig::make(), TableConfig::make(), $request, $manager);
        $this->assertSame('self_only', $scheduleSchema['channels'][0]['target_mode']);
        $this->assertSame('select_targets', $scheduleSchema['channels'][1]['target_mode']);

        // Deliver row trigger via mail (with null actor) and notification (with actor).
        $mail->deliverRowTrigger($this->makeRowTriggerPayload(['ops@acme.test', 'blocked@evil.test'], $teamPolicy, actor: null));
        Mail::assertSent(RowTriggerFiredMail::class, static fn (RowTriggerFiredMail $m): bool => $m->hasTo('ops@acme.test') && ! $m->hasTo('blocked@evil.test'));

        $notification->deliverRowTrigger($this->makeRowTriggerPayload(['self'], $selfOnly, actor: $owner));
        Notification::assertSentTo($owner, RowTriggerFiredNotification::class);

        Event::assertDispatchedTimes(DeliveryChannelDispatched::class, 2);
    }

    public function test_slack_channel_escapes_mrkdwn_enforces_named_targets_and_blocks_disallowed_hosts(): void
    {
        Event::fake([DeliveryChannelDispatched::class]);
        Http::fake([
            'https://hooks.slack.com/*' => Http::response('ok', 200),
        ]);

        config()->set('tabula.automations.channels.slack.enabled', true);
        config()->set('tabula.automations.channels.slack.targets', [
            'ops-alerts' => ['label' => '#ops-alerts', 'webhook_url' => 'https://hooks.slack.com/services/T1/B1/S1', 'tenant_scopes' => ['t1']],
            'other-tenant' => ['label' => '#other', 'webhook_url' => 'https://hooks.slack.com/services/T2/B2/S2', 'tenant_scopes' => ['t2']],
        ]);

        $channel = new SlackDeliveryChannel;
        $policy = new RecipientPolicy(tenantScope: 't1');
        $request = Request::create('/orders');

        // Reject arbitrary user-supplied URLs and cross-tenant targets.
        foreach (['https://hooks.slack.com/services/USER/URL', 'other-tenant', 'unknown-target'] as $badTarget) {
            try {
                $channel->validateRecipients([$badTarget], $request, $policy);
                $this->fail("Expected target [{$badTarget}] to fail validation.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $validated = $channel->validateRecipients(['ops-alerts'], $request, $policy);
        $this->assertSame(['ops-alerts'], $validated);

        $channel->deliverRowTrigger($this->makeRowTriggerPayload(['ops-alerts'], $policy, tenantScope: 't1'));

        Http::assertSent(static function (HttpClientRequest $req): bool {
            $body = $req->body();
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

            return $req->url() === 'https://hooks.slack.com/services/T1/B1/S1'
                && ! str_contains($body, '<@channel>')
                && str_contains($body, '&lt;@channel&gt;')
                && str_contains($body, '&amp;')
                && str_contains($body, '&lt;https://evil.test|link&gt;')
                && is_array($decoded['blocks'] ?? null);
        });

        Event::assertDispatched(DeliveryChannelDispatched::class, static fn (DeliveryChannelDispatched $e): bool => $e->channel === 'slack' && $e->targetCount === 1 && $e->kind === 'row_trigger');

        // Disallowed host fails closed via OutboundUrlGuard.
        config()->set('tabula.automations.channels.slack.targets', [
            'bad-host' => ['label' => 'Bad', 'webhook_url' => 'https://evil.example.test/hook'],
        ]);

        $this->expectException(UnsafeOutboundUrlException::class);
        $channel->deliverAlert($this->makeAlertPayload('slack', ['bad-host'], new RecipientPolicy));
    }

    public function test_teams_channel_sends_adaptive_card_and_enforces_wildcard_host_allowlist(): void
    {
        Event::fake([DeliveryChannelDispatched::class]);
        Http::fake([
            'https://acme.webhook.office.com/*' => Http::response('1', 200),
        ]);

        config()->set('tabula.automations.channels.teams.enabled', true);
        config()->set('tabula.automations.channels.teams.targets', [
            'ops-teams' => ['label' => 'Ops Channel', 'webhook_url' => 'https://acme.webhook.office.com/webhookb2/abc'],
        ]);

        $channel = new TeamsDeliveryChannel;
        $channel->deliverAlert($this->makeAlertPayload('teams', ['ops-teams'], new RecipientPolicy));

        Http::assertSent(static function (HttpClientRequest $req): bool {
            $data = json_decode($req->body(), true, 512, JSON_THROW_ON_ERROR);
            $card = $data['attachments'][0]['content'] ?? [];

            return $data['type'] === 'message'
                && ($card['type'] ?? null) === 'AdaptiveCard'
                && ($card['version'] ?? null) === '1.4';
        });

        Event::assertDispatched(DeliveryChannelDispatched::class, static fn (DeliveryChannelDispatched $e): bool => $e->channel === 'teams' && $e->kind === 'alert');

        config()->set('tabula.automations.channels.teams.targets', [
            'spoofed' => ['label' => 'Spoofed', 'webhook_url' => 'https://evil-webhook.office.com/hook'],
        ]);

        $this->expectException(UnsafeOutboundUrlException::class);
        $channel->deliverAlert($this->makeAlertPayload('teams', ['spoofed'], new RecipientPolicy));
    }

    public function test_webhook_channel_signs_payload_protects_headers_retries_transient_errors_and_rejects_redirects(): void
    {
        Event::fake([DeliveryChannelDispatched::class]);
        Http::fake([
            'https://erp.example.test/retry' => Http::sequence()
                ->push('rate limited', 429, ['Retry-After' => '1'])
                ->push('server error', 502)
                ->push('ok', 200),
            'https://erp.example.test/client-error' => Http::response('bad request', 400),
            'https://erp.example.test/redirect' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        ]);

        config()->set('tabula.automations.channels.webhook.enabled', true);
        config()->set('tabula.automations.channels.webhook.max_retries', 2);
        config()->set('tabula.automations.channels.webhook.targets', [
            'erp-retry' => [
                'label' => 'ERP',
                'url' => 'https://erp.example.test/retry',
                'secret' => 'whsec_test_123',
                'headers' => ['x-tabula-signature' => 'spoofed', 'X-Custom' => 'kept'],
            ],
            'erp-400' => [
                'label' => 'ERP 400',
                'url' => 'https://erp.example.test/client-error',
                'secret' => 'whsec_test_123',
            ],
            'erp-302' => [
                'label' => 'ERP 302',
                'url' => 'https://erp.example.test/redirect',
                'secret' => 'whsec_test_123',
            ],
            'erp-unsigned' => [
                'label' => 'Unsigned',
                'url' => 'https://erp.example.test/retry',
                'secret' => '',
            ],
        ]);

        $channel = new WebhookDeliveryChannel;
        $channel->deliverAlert($this->makeAlertPayload('webhook', ['erp-retry'], new RecipientPolicy));

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);
        $firstDeliveryId = $recorded[0][0]->header('X-Tabula-Delivery')[0] ?? null;
        $this->assertNotEmpty($firstDeliveryId);

        foreach ($recorded as [$req]) {
            $ts = $req->header('X-Tabula-Timestamp')[0] ?? '';
            $sig = $req->header('X-Tabula-Signature')[0] ?? '';
            $expected = 'sha256='.hash_hmac('sha256', "{$ts}.{$req->body()}", 'whsec_test_123');
            $decoded = json_decode($req->body(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame($firstDeliveryId, $req->header('X-Tabula-Delivery')[0] ?? null);
            $this->assertSame($expected, $sig);
            $this->assertSame('kept', $req->header('X-Custom')[0] ?? null);
            $this->assertSame(1, $decoded['schema_version']);
            $this->assertSame('alert.triggered', $decoded['event']);
        }

        // 400 client error must NOT retry.
        try {
            $channel->deliverAlert($this->makeAlertPayload('webhook', ['erp-400'], new RecipientPolicy));
            $this->fail('Expected HTTP 400 webhook failure.');
        } catch (RuntimeException) {
            $this->assertCount(4, Http::recorded());
        }

        // 302 redirect must be rejected without following or retrying.
        try {
            $channel->deliverAlert($this->makeAlertPayload('webhook', ['erp-302'], new RecipientPolicy));
            $this->fail('Expected HTTP 302 redirect rejection.');
        } catch (RuntimeException) {
            $this->assertCount(5, Http::recorded());
        }

        // Missing signing secret fails closed when require_signing is true.
        $this->expectException(RuntimeException::class);
        $channel->deliverAlert($this->makeAlertPayload('webhook', ['erp-unsigned'], new RecipientPolicy));
    }

    public function test_storage_drop_channel_streams_exports_avoids_overwrite_and_rejects_traversal(): void
    {
        Event::fake([DeliveryChannelDispatched::class]);
        Storage::fake('local');
        Storage::fake('s3');

        Storage::disk('local')->put('tabula/exports/daily.csv', "order_number\nORD-1\n");

        config()->set('tabula.automations.channels.storage_drop.enabled', true);
        config()->set('tabula.automations.channels.storage_drop.allowed_disks', ['s3']);
        config()->set('tabula.automations.channels.storage_drop.targets', [
            's3-finance' => [
                'label' => 'Finance S3',
                'disk' => 's3',
                'directory' => 'drops/finance',
                'filename_template' => '{table}/{export_id}.{ext}',
                'overwrite' => false,
            ],
            's3-traversal' => [
                'label' => 'Bad Path',
                'disk' => 's3',
                'directory' => 'drops/finance',
                'filename_template' => '../escape.{ext}',
            ],
            'disallowed-disk' => [
                'label' => 'Blocked Disk',
                'disk' => 'ftp',
                'directory' => 'drops',
            ],
        ]);

        $channel = new StorageDropDeliveryChannel;
        $schema = $channel->targetSchema(Request::create('/orders'));
        $targetKeys = array_column($schema['targets'] ?? [], 'key');
        $this->assertNotContains('disallowed-disk', $targetKeys);

        $exportRecord = ['id' => 'EXP42', 'disk' => 'local', 'path' => 'tabula/exports/daily.csv'];

        $channel->deliverScheduledExport($this->makeSchedulePayload('storage_drop', ['s3-finance'], new RecipientPolicy, $exportRecord));
        Storage::disk('s3')->assertExists('drops/finance/orders/EXP42.csv');
        $this->assertSame("order_number\nORD-1\n", Storage::disk('s3')->get('drops/finance/orders/EXP42.csv'));

        // Second delivery with overwrite=false writes collision-suffixed copy rather than overwriting.
        $channel->deliverScheduledExport($this->makeSchedulePayload('storage_drop', ['s3-finance'], new RecipientPolicy, $exportRecord));
        $files = Storage::disk('s3')->allFiles('drops/finance/orders');
        $this->assertCount(2, $files);

        // Alert JSON drop works.
        $channel->deliverAlert($this->makeAlertPayload('storage_drop', ['s3-finance'], new RecipientPolicy));
        Event::assertDispatchedTimes(DeliveryChannelDispatched::class, 3);

        // Unsafe template throws UnsafeStoragePathException.
        $this->expectException(UnsafeStoragePathException::class);
        $channel->deliverScheduledExport($this->makeSchedulePayload('storage_drop', ['s3-traversal'], new RecipientPolicy, $exportRecord));
    }

    public function test_webhook_action_blocks_ssrf_and_respects_allowed_hosts_and_private_opt_in(): void
    {
        TestSchema::migrate();
        Http::fake([
            'https://10.0.0.5/hook' => Http::response(['ok' => true], 200),
            'https://hooks.allowed.test/hook' => Http::response(['ok' => true], 200),
        ]);

        $order = Order::create(['order_number' => 'W-1', 'status' => 'pending']);
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        // 1. Metadata IP blocked by default.
        try {
            WebhookAction::make('imds')
                ->url('https://169.254.169.254/latest/meta-data/')
                ->execute($order, [], $request, $context);
            $this->fail('Expected metadata URL to be blocked.');
        } catch (UnsafeOutboundUrlException) {
            $this->addToAssertionCount(1);
        }

        // 2. Private DNS resolution blocked by default, allowed when opted in.
        $this->bindFakeDns(['10.0.0.5']);
        try {
            WebhookAction::make('priv_blocked')
                ->url('https://internal.example.test/hook')
                ->execute($order, [], $request, $context);
            $this->fail('Expected private IP resolution to be blocked.');
        } catch (UnsafeOutboundUrlException) {
            $this->addToAssertionCount(1);
        }

        $res = WebhookAction::make('priv_allowed')
            ->url('https://10.0.0.5/hook')
            ->allowPrivateNetwork(true)
            ->execute($order, [], $request, $context);
        $this->assertSame('success', $res->getStatus());

        // 3. Allowed hosts enforced.
        $this->bindFakeDns(['93.184.216.34']);
        try {
            WebhookAction::make('host_denied')
                ->url('https://hooks.other.test/hook')
                ->allowedHosts(['hooks.allowed.test'])
                ->execute($order, [], $request, $context);
            $this->fail('Expected disallowed host to throw.');
        } catch (UnsafeOutboundUrlException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_row_trigger_dsl_and_recursion_guard(): void
    {
        $trigger = RowTrigger::make('escalate_stale', 'Escalate Stale')
            ->on([RowTriggerEvent::FieldChanged, 'sla_elapsed'])
            ->watchColumns(['status'])
            ->olderThanHours(24)
            ->actions([
                RowTriggerAction::assignColumn('priority', 'urgent'),
                RowTriggerAction::runAction('notify_owner'),
                RowTriggerAction::escalateApproval('finance_chain', 'Overdue'),
                RowTriggerAction::deliver('slack', ['ops-alerts'], 'Escalated'),
            ])
            ->cooldownMinutes(30)
            ->deduplicateOncePerTransition(true);

        $this->assertSame('escalate_stale', $trigger->getKey());
        $this->assertTrue($trigger->listensTo(RowTriggerEvent::FieldChanged));
        $this->assertTrue($trigger->listensTo(RowTriggerEvent::SlaElapsed));
        $this->assertFalse($trigger->listensTo(RowTriggerEvent::Created));
        $this->assertSame(1440, $trigger->getSlaMinutes());
        $this->assertFalse($trigger->shouldFireOnImport());
        $this->assertSame(RowTriggerActionType::AssignColumn, $trigger->getActions()[0]->type);
        $this->assertSame('Set priority = urgent', $trigger->getActions()[0]->describe());

        $config = RowTriggerConfig::make()
            ->triggers([$trigger])
            ->maxDepth(99)
            ->executionMode(ExecutionMode::Sync);
        $this->assertSame(5, $config->getMaxDepth());
        $this->assertSame($trigger, $config->findTrigger('escalate_stale'));

        // Recursion guard cycle & depth protection with Request WeakMap scope.
        RowTriggerRecursionGuard::flush();
        $req = Request::create('/');

        $this->assertTrue(RowTriggerRecursionGuard::canEnter($req, EnterpriseChannelTestTable::class, '1', 'a', 2));
        RowTriggerRecursionGuard::run($req, EnterpriseChannelTestTable::class, '1', 'a', function () use ($req): void {
            $this->assertFalse(RowTriggerRecursionGuard::canEnter($req, EnterpriseChannelTestTable::class, '1', 'a', 5));
            $this->assertTrue(RowTriggerRecursionGuard::canEnter($req, EnterpriseChannelTestTable::class, '1', 'b', 2));

            RowTriggerRecursionGuard::run($req, EnterpriseChannelTestTable::class, '1', 'b', function () use ($req): void {
                $this->assertSame(2, RowTriggerRecursionGuard::currentDepth($req));
                $this->assertFalse(RowTriggerRecursionGuard::canEnter($req, EnterpriseChannelTestTable::class, '1', 'c', 2));
            });
        });

        $this->assertSame(0, RowTriggerRecursionGuard::currentDepth($req));
        RowTriggerRecursionGuard::flush($req);

        // CLI fallback stack handles null Request cleanly.
        RowTriggerRecursionGuard::run(null, EnterpriseChannelTestTable::class, '9', 't1', function (): void {
            $this->assertFalse(RowTriggerRecursionGuard::canEnter(null, EnterpriseChannelTestTable::class, '9', 't1', 3));
        });
        $this->assertSame(0, RowTriggerRecursionGuard::currentDepth(null));
    }

    public function test_row_trigger_stores_match_contract_and_tabula_trigger_runs_migration(): void
    {
        $nullStore = new NullRowTriggerStore;
        $this->assertFalse($nullStore->isServerBacked());
        $this->assertSame([], $nullStore->recentRuns('orders'));
        $this->assertSame(0, $nullStore->incrementConsecutiveFailures('orders', 't1'));

        $migration = require __DIR__.'/../../database/migrations/create_tabula_trigger_runs_table.php.stub';
        $migration->up();

        $stores = [
            new ArrayRowTriggerStore,
            new CacheRowTriggerStore(cacheStore: 'array', prefix: 'tabula:test:rt:'.uniqid('', true)),
            new DatabaseRowTriggerStore(cacheStore: 'array', cachePrefix: 'tabula:test:rtdb:'.uniqid('', true)),
        ];

        $now = CarbonImmutable::parse('2026-12-23T19:00:00Z');

        foreach ($stores as $store) {
            $this->assertTrue($store->isServerBacked());

            $old = new RowTriggerRunRecord(
                id: (string) Str::ulid(),
                tableName: 'orders',
                tableClass: EnterpriseChannelTestTable::class,
                triggerKey: 't1',
                tenantScope: null,
                rowId: '1',
                event: 'updated',
                dedupHash: 'hash_old',
                outcome: 'executed',
                depth: 0,
                actionsExecuted: [['type' => 'assign_column', 'summary' => 'Set status = urgent']],
                error: null,
                executedAt: $now->subDays(45),
            );
            $recent = new RowTriggerRunRecord(
                id: (string) Str::ulid(),
                tableName: 'orders',
                tableClass: EnterpriseChannelTestTable::class,
                triggerKey: 't1',
                tenantScope: null,
                rowId: '2',
                event: 'updated',
                dedupHash: 'hash_new',
                outcome: 'executed',
                depth: 1,
                actionsExecuted: [['type' => 'deliver', 'summary' => 'slack']],
                error: null,
                executedAt: $now,
            );
            $otherTenant = new RowTriggerRunRecord(
                id: (string) Str::ulid(),
                tableName: 'orders',
                tableClass: EnterpriseChannelTestTable::class,
                triggerKey: 't1',
                tenantScope: 'tenant_b',
                rowId: '3',
                event: 'updated',
                dedupHash: 'hash_b',
                outcome: 'executed',
                depth: 0,
                actionsExecuted: [],
                error: null,
                executedAt: $now,
            );

            $store->recordRun($old);
            $store->recordRun($recent);
            $store->recordRun($otherTenant);

            $nullTenantRuns = $store->recentRuns('orders', 't1', null, 10);
            $this->assertCount(2, $nullTenantRuns);
            $this->assertSame('2', $nullTenantRuns[0]->rowId);

            $this->assertTrue($store->wasDedupedSince('hash_new', $now->subMinute()));
            $this->assertFalse($store->wasDedupedSince('hash_old', $now->subDay()));

            $this->assertSame(1, $store->incrementConsecutiveFailures('orders', 't1', null));
            $this->assertSame(2, $store->incrementConsecutiveFailures('orders', 't1', null));
            $store->pauseTrigger('orders', 't1', 'Too many failures', $now, null);
            $this->assertTrue($store->isPaused('orders', 't1', null));
            $this->assertSame('Too many failures', $store->pausedReason('orders', 't1', null));
            $store->resumeTrigger('orders', 't1', null);
            $this->assertFalse($store->isPaused('orders', 't1', null));
            $this->assertSame(1, $store->incrementConsecutiveFailures('orders', 't1', null));
            $store->resetConsecutiveFailures('orders', 't1', null);
            $this->assertSame(1, $store->incrementConsecutiveFailures('orders', 't1', null));

            if (! $store instanceof CacheRowTriggerStore) {
                $this->assertSame(1, $store->pruneRuns($now->subDays(30)));
            }
        }

        $migration->down();
    }
}

final class EnterpriseChannelTestTable extends AbstractTable
{
    public function name(): string
    {
        return 'orders';
    }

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
}
