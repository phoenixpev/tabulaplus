<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionResult;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\ArtisanAction;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\FilterByRowAction;
use Tabula\Actions\JobAction;
use Tabula\Actions\MailAction;
use Tabula\Actions\NotificationAction;
use Tabula\Actions\PipelineAction;
use Tabula\Actions\PrintRowAction;
use Tabula\Actions\RelationAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\TransitionAction;
use Tabula\Actions\WebhookAction;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DnsResolver;
use Tabula\Enums\ActionType;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class OpsActionsAndM54ActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        if (! Schema::hasColumn('orders', 'rejection_reason')) {
            Schema::table('orders', static function (Blueprint $table): void {
                $table->string('rejection_reason')->nullable();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
            });
        }

        Schema::create('ops_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('ops_order_tag', static function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('ops_tag_id');
        });
    }

    public function test_clipboard_job_filter_by_row_and_print_row_actions(): void
    {
        Queue::fake();

        Route::get('/orders/{order}/print', static fn () => 'ok')->name('ops.orders.print');
        app('router')->getRoutes()->refreshNameLookups();

        $order = Order::create(['order_number' => 'ORD-55', 'notes' => 'Acme Co', 'status' => 'pending']);
        $table = new OpsMinimalTable;
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        // 1. Action::copy() + ClipboardAction
        $copyRow = RowAction::make('copy_num', 'Copy #')->copy(static fn (Order $o): string => $o->order_number, 'Copied!');
        $this->assertSame(ActionType::Frontend, $copyRow->getType());
        $this->assertSame('tabula:copy-to-clipboard', $copyRow->toSchema($request)['frontend']['event']);
        $this->assertSame(['value' => 'ORD-55', 'message' => 'Copied!'], $copyRow->resolveRowMeta($order, $request)['data']);

        $clipAction = ClipboardAction::make('clip', 'Copy #')->copyColumn('order_number');
        $this->assertSame('ORD-55', $clipAction->resolveRowMeta($order, $request)['data']['value']);

        // 2. Action::job() + JobAction
        $rowJob = RowAction::make('dispatch_one')->job(
            DummyQueuedOpsJob::class,
            static fn (Order $o, array $in): array => [$o->id, $in['note'] ?? 'default'],
            queue: 'emails',
        );
        $jobResult = $rowJob->execute(new Collection([$order]), ['note' => 'urgent'], $request, $context);
        $this->assertSame(1, $jobResult->getMeta()['dispatched']);

        $jobPreset = JobAction::make('dispatch_batch')
            ->job(DummyQueuedOpsJob::class)
            ->arguments(static fn (Order $o): array => [$o->id, 'preset']);
        $jobPreset->execute($order, [], $request, $context);

        Queue::assertPushed(DummyQueuedOpsJob::class, static fn (DummyQueuedOpsJob $j): bool => $j->orderId === $order->id && $j->note === 'urgent' && $j->queue === 'emails');
        Queue::assertPushed(DummyQueuedOpsJob::class, static fn (DummyQueuedOpsJob $j): bool => $j->orderId === $order->id && $j->note === 'preset');

        // 3. FilterByRowAction (zero round-trip)
        $filterAction = FilterByRowAction::make('similar', 'More Like This')->filterBy(['notes' => 'notes', 'status' => 'status']);
        $this->assertSame(ActionType::Frontend, $filterAction->getType());
        $this->assertSame('tabula:filter-by-row', $filterAction->toSchema($request)['frontend']['event']);
        $filterMeta = $filterAction->resolveRowMeta($order, $request);
        $this->assertSame(['notes' => 'Acme Co', 'status' => 'pending'], $filterMeta['filters']);

        // 4. PrintRowAction
        $printAction = PrintRowAction::make('print_slip', 'Print')->printRoute('ops.orders.print', static fn (Order $o): array => ['order' => $o->id]);
        $this->assertSame(ActionType::Frontend, $printAction->getType());
        $this->assertSame('tabula:print-row', $printAction->toSchema($request)['frontend']['event']);
        $printMeta = $printAction->resolveRowMeta($order, $request);
        $this->assertSame("/orders/{$order->id}/print", $printMeta['url']);
    }

    public function test_transition_and_approval_actions_enforce_state_constraints_and_audit(): void
    {
        Notification::fake();

        $pending = Order::create(['order_number' => 'TR-1', 'notes' => 'Jane', 'status' => 'pending', 'amount_cents' => 1000]);
        $shipped = Order::create(['order_number' => 'TR-2', 'notes' => 'Jane', 'status' => 'shipped', 'amount_cents' => 2000]);

        $table = new OpsMinimalTable;
        $config = $table->resolveConfig();
        $reviewer = new GenericUser(['id' => 99, 'name' => 'Reviewer']);
        $request = Request::create('/');
        $request->setUserResolver(static fn () => $reviewer);
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        $transition = TransitionAction::make('approve_order', 'Ship Order')
            ->column('status')
            ->from('pending')
            ->to('shipped')
            ->note(required: true, attribute: 'notes');

        $this->assertTrue($transition->isAuthorized($request, $pending));
        $this->assertFalse($transition->isAuthorized($request, $shipped));
        $this->assertTrue($transition->isRowEligible($pending, $request));
        $this->assertFalse($transition->isRowEligible($shipped, $request));
        $this->assertSame(['status'], $transition->getMatchColumns());

        $validated = $transition->validateInput(['note' => 'Ready'], $request);
        $res = $transition->execute($pending, $validated, $request, $context);
        $this->assertStringContainsString('shipped', (string) $res->getMessage());
        $this->assertSame('shipped', $pending->fresh()->status);
        $this->assertSame('Ready', $pending->fresh()->notes);

        // ApprovalAction with mandatory rejection reason when rejected
        $pending2 = Order::create(['order_number' => 'TR-3', 'notes' => 'NotifTarget', 'status' => 'pending']);
        $notifiable = new OpsNotifiableTarget('reviewer@example.com');
        $audited = [];

        $approval = ApprovalAction::make('review_order', 'Review')
            ->column('status')
            ->from('pending')
            ->approveTo('approved')
            ->rejectTo('rejected')
            ->reasonColumn('rejection_reason')
            ->reviewedByColumn('reviewed_by')
            ->reviewedAtColumn('reviewed_at')
            ->audit(static function (Order $m, string $decision, ?string $reason) use (&$audited): void {
                $audited[] = [$m->id, $decision, $reason];
            })
            ->notify(static fn (Order $m, string $decision, ?string $reason): BaseNotification => new DummyOpsNotification($decision, $reason), static fn () => $notifiable);

        // Reject without reason fails 422 validation via requiredWhen('decision', 'reject')
        $failedReasonValidation = false;

        try {
            $approval->validateInput(['decision' => 'reject', 'reason' => ''], $request);
        } catch (ValidationException) {
            $failedReasonValidation = true;
        }
        $this->assertTrue($failedReasonValidation);

        $validReject = $approval->validateInput(['decision' => 'reject', 'reason' => 'Missing PO'], $request);
        $approval->execute($pending2, $validReject, $request, $context);

        $fresh = $pending2->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame('Missing PO', $fresh->rejection_reason);
        $this->assertSame(99, (int) $fresh->reviewed_by);
        $this->assertNotNull($fresh->reviewed_at);
        $this->assertSame([[$pending2->id, 'reject', 'Missing PO']], $audited);
        Notification::assertSentTo($notifiable, DummyOpsNotification::class);
    }

    public function test_relation_notification_mail_and_webhook_actions(): void
    {
        Notification::fake();
        Mail::fake();
        Http::fake([
            'https://hooks.example.test/ok' => Http::response(['received' => true], 200),
            'https://hooks.example.test/fail' => Http::response(['err' => true], 500),
        ]);

        $tagA = DB::table('ops_tags')->insertGetId(['name' => 'VIP']);
        $tagB = DB::table('ops_tags')->insertGetId(['name' => 'Rush']);

        $taggedOrder = OpsTaggedOrder::create([
            'order_number' => 'REL-1',
            'internal_secret' => 'alice@example.test',
            'status' => 'paid',
        ]);

        $table = new OpsMinimalTable;
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        // 1. RelationAction (attach + detach + sync + validation)
        $rel = RelationAction::make('tags', 'Manage Tags')
            ->relation('tags')
            ->attach()
            ->options([(string) $tagA => 'VIP', (string) $tagB => 'Rush']);

        $badIdsRejected = false;

        try {
            $rel->validateInput(['ids' => ['9999']], $request);
        } catch (ValidationException) {
            $badIdsRejected = true;
        }
        $this->assertTrue($badIdsRejected);

        $rel->execute($taggedOrder, ['ids' => [$tagA]], $request, $context);
        $this->assertSame([$tagA], $taggedOrder->tags()->pluck('ops_tags.id')->all());

        $rel->sync()->execute($taggedOrder, ['ids' => [$tagB]], $request, $context);
        $this->assertSame([$tagB], $taggedOrder->tags()->pluck('ops_tags.id')->all());

        // 2. NotificationAction
        $recipient = new OpsNotifiableTarget('notify@example.test');
        NotificationAction::make('notify_customer')
            ->notification(static fn (OpsTaggedOrder $o): BaseNotification => new DummyOpsNotification('info', $o->order_number))
            ->to(static fn () => $recipient)
            ->execute($taggedOrder, [], $request, $context);

        Notification::assertSentTo($recipient, DummyOpsNotification::class);

        // 3. MailAction (send & queue)
        MailAction::make('email_customer')
            ->mailable(static fn (OpsTaggedOrder $o): Mailable => new DummyOpsMailable($o->order_number))
            ->to('internal_secret')
            ->execute($taggedOrder, [], $request, $context);

        Mail::assertSent(DummyOpsMailable::class, static fn (DummyOpsMailable $mail): bool => $mail->hasTo('alice@example.test'));

        MailAction::make('email_customer_queued')
            ->mailable(static fn (OpsTaggedOrder $o): Mailable => new DummyOpsMailable($o->order_number))
            ->to('internal_secret')
            ->queued(true)
            ->execute($taggedOrder, [], $request, $context);

        Mail::assertQueued(DummyOpsMailable::class);

        // 4. WebhookAction (HMAC signature + error status)
        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->app->forgetInstance(OutboundUrlGuard::class);

        $webhookRes = WebhookAction::make('ping_erp')
            ->url('https://hooks.example.test/ok', 'POST')
            ->secret('super-secret', 'X-Tabula-Signature')
            ->headers(['X-Custom' => 'yes'])
            ->execute($taggedOrder, ['reason' => 'sync'], $request, $context);

        $this->assertSame('success', $webhookRes->getStatus());

        Http::assertSent(static function (HttpClientRequest $req): bool {
            $body = $req->body();
            $expected = 'sha256='.hash_hmac('sha256', $body, 'super-secret');

            return $req->url() === 'https://hooks.example.test/ok'
                && $req->hasHeader('X-Tabula-Signature', $expected)
                && $req->hasHeader('X-Custom', 'yes');
        });

        $failRes = WebhookAction::make('ping_fail')
            ->webhookUrl('https://hooks.example.test/fail')
            ->execute($taggedOrder, [], $request, $context);
        $this->assertSame('error', $failRes->getStatus());
    }

    public function test_pipeline_action_rolls_back_transaction_on_step_failure_and_artisan_action_enforces_allowlist(): void
    {
        $order = Order::create(['order_number' => 'PIPE-1', 'notes' => 'Piped', 'status' => 'pending', 'amount_cents' => 100]);
        $table = new OpsMinimalTable;
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        // Failing step 2 MUST roll back step 1 inside PipelineAction DB::transaction()
        $pipeline = PipelineAction::make('process_order')
            ->steps([
                static function (Order $o): void {
                    $o->update(['status' => 'processing']);
                },
                static function (): ActionResult {
                    return ActionResult::error('Inventory check failed.');
                },
            ]);

        $failOutcome = $pipeline->execute($order, [], $request, $context);
        $this->assertSame('error', $failOutcome->getStatus());
        $order->refresh();
        $this->assertSame('pending', $order->status);

        // Passing pipeline commits both steps
        $okPipeline = PipelineAction::make('process_ok')
            ->steps([
                static fn (Order $o) => $o->update(['status' => 'processing']),
                static fn (Order $o) => $o->update(['amount_cents' => 999]),
            ]);

        $okOutcome = $okPipeline->execute($order, [], $request, $context);
        $this->assertSame('success', $okOutcome->getStatus());
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(999, $order->fresh()->amount_cents);

        // Register a harmless test Artisan command
        $ranWith = [];
        Artisan::command('tabula:test-ops-ping {target}', function (string $target) use (&$ranWith): void {
            $ranWith[] = $target;
            $this->info("Pong {$target}");
        });

        $artisan = ArtisanAction::make('ping_cmd')
            ->command('tabula:test-ops-ping')
            ->allowlist(['tabula:test-ops-ping'])
            ->parameters(static fn (Order $o): array => ['target' => $o->order_number]);

        $cmdResult = $artisan->execute($order, [], $request, $context);
        $this->assertSame(0, $cmdResult->getMeta()['exit_code']);
        $this->assertSame(['PIPE-1'], $ranWith);

        // Disallowed command throws AuthorizationException and never runs
        $blocked = ArtisanAction::make('blocked_cmd')
            ->command('migrate:fresh')
            ->allowlist(['tabula:test-ops-ping']);

        $this->expectException(AuthorizationException::class);
        $blocked->execute($order, [], $request, $context);
    }

    public function test_artisan_action_respects_global_config_allowlist_and_input_validation(): void
    {
        Artisan::command('tabula:test-safe', fn () => null);
        Artisan::command('tabula:test-forbidden', fn () => null);

        $table = new OpsMinimalTable;
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $context = new ActionContext($table, $config, $request, $this->app->make(RowKeyEncoderManager::class));

        config()->set('tabula.actions.allowed_artisan_commands', ['tabula:test-safe']);

        $action = ArtisanAction::make('run_input_cmd')
            ->allowlist(['tabula:test-safe', 'tabula:test-forbidden'])
            ->commandFromInput('cmd');

        $ok = $action->execute(null, ['cmd' => 'tabula:test-safe'], $request, $context);
        $this->assertSame('success', $ok->getStatus());

        $this->expectException(ValidationException::class);
        $action->execute(null, ['cmd' => 'tabula:test-forbidden'], $request, $context);
    }
}

final class OpsMinimalTable extends AbstractTable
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
}

final class OpsTaggedOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(OpsTagModel::class, 'ops_order_tag', 'order_id', 'ops_tag_id');
    }
}

final class OpsTagModel extends Model
{
    protected $table = 'ops_tags';

    public $timestamps = false;

    protected $guarded = [];
}

final class DummyQueuedOpsJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(
        public readonly int $orderId,
        public readonly string $note,
    ) {}
}

final class OpsNotifiableTarget
{
    use Notifiable;

    public function __construct(public readonly string $email) {}

    public function getKey(): string
    {
        return $this->email;
    }

    public function routeNotificationForMail(): string
    {
        return $this->email;
    }
}

final class DummyOpsNotification extends BaseNotification
{
    public function __construct(
        public readonly string $decision,
        public readonly ?string $reason,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}

final class DummyOpsMailable extends Mailable
{
    public function __construct(public readonly string $orderNumber) {}

    public function build(): static
    {
        return $this->html("<p>Order {$this->orderNumber}</p>");
    }
}
