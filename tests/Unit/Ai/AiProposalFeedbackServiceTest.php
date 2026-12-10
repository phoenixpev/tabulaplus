<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiProposalFeedbackService;
use Tabula\Columns\TextColumn;
use Tabula\Events\TableAiProposalApplied;
use Tabula\Events\TableAiProposalRejected;
use Tabula\Events\TableAiProposalUndone;
use Tabula\Exports\ExportConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Tables\OrdersTable;
use Tabula\Tests\TestCase;

final class AiProposalFeedbackServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow();
        Cache::store()->clear();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_disabled_fast_path_writes_and_dispatches_nothing(): void
    {
        config()->set('tabula.ai.telemetry.enabled', false);
        config()->set('tabula.ai.telemetry.feedback', false);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new OrdersTable;
        $aiConfig = $table->resolveConfig()->getAiConfig();
        $this->assertInstanceOf(AiConfig::class, $aiConfig);

        $request = Request::create('/');
        $proposalId = (string) Str::ulid();

        $this->assertFalse($service->isEnabled());

        $service->remember(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'query',
            driver: 'fake',
            model: 'gemini-3.5-flash-lite',
            modelTier: 'routing',
            promptHash: hash('sha256', 'secret prompt'),
            proposalId: $proposalId,
        );

        $this->assertNull(Cache::store()->get($service->cacheKey($proposalId)));
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));
        Event::assertNothingDispatched();
    }

    public function test_applied_to_undone_lifecycle_and_replay_protection(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);
        config()->set('tabula.ai.telemetry.feedback_ttl_minutes', 30);

        $now = CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new OrdersTable;
        $aiConfig = AiConfig::make()
            ->query(true)
            ->tenantResolver(static fn (Request $req, mixed $user): ?string => $req->header('X-Tenant'));

        $request = Request::create('/', 'POST', server: ['HTTP_X_TENANT' => 'tenant-two-arg']);
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 77]));

        $proposalId = (string) Str::ulid();
        $service->remember($table, $aiConfig, $request, 'query', 'fake', 'gemini-model', 'routing', hash('sha256', 'p'), $proposalId);

        // 1. applied succeeds once
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));
        // 2. duplicate applied fails
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));
        // 3. discarded after applied fails
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'discarded'));

        // 4. undone after applied succeeds once
        CarbonImmutable::setTestNow($now->addSeconds(3));
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'undone'));

        // 5. undone replay fails and applied after undone fails
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'undone'));
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));

        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);
        Event::assertDispatchedTimes(TableAiProposalUndone::class, 1);
        Event::assertNotDispatched(TableAiProposalRejected::class);
    }

    public function test_unauthorized_capability_throws_without_consuming_proposal(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([TableAiProposalApplied::class]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new OrdersTable;
        $allow = true;
        $aiConfig = AiConfig::make()
            ->query(true)
            ->authorizeQuery(static function () use (&$allow): bool {
                return $allow;
            });

        $request = Request::create('/');
        $proposalId = (string) Str::ulid();
        $service->remember($table, $aiConfig, $request, 'query', 'fake', null, null, hash('sha256', 'p'), $proposalId);

        $allow = false;

        try {
            $service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied');
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            // Expected
        }

        // Proposal was not consumed on 403
        $allow = true;
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));
        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);
    }

    public function test_remembers_hashed_privacy_safe_context_and_consumes_single_fire(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);
        config()->set('tabula.ai.telemetry.feedback_ttl_minutes', 30);

        $now = CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new OrdersTable;
        $aiConfig = AiConfig::make()
            ->query(true)
            ->tenantResolver(static fn (Request $req): ?string => $req->header('X-Tenant'));

        $requestA = Request::create('/', 'POST', server: ['HTTP_X_TENANT' => 'tenant-alpha']);
        $requestA->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 42]));

        $proposalId = (string) Str::ulid();
        $rawPrompt = 'Show secret order SSN-999-88-7777';
        $promptHash = hash('sha256', $rawPrompt);

        $service->remember(
            table: $table,
            aiConfig: $aiConfig,
            request: $requestA,
            capability: 'query',
            driver: 'fake',
            model: 'gemini-test-model',
            modelTier: 'routing',
            promptHash: $promptHash,
            proposalId: $proposalId,
        );

        $cached = Cache::store()->get($service->cacheKey($proposalId));
        $this->assertIsArray($cached);
        $this->assertSame(1, $cached['v']);
        $this->assertSame(OrdersTable::class, $cached['table_class']);
        $this->assertSame('query', $cached['capability']);
        $this->assertSame($promptHash, $cached['prompt_hash']);
        $this->assertSame(hash('sha256', 'user:42'), $cached['actor_hash']);
        $this->assertSame(hash('sha256', 'tenant-alpha'), $cached['tenant_hash']);

        $serialized = json_encode($cached, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($rawPrompt, $serialized);
        $this->assertStringNotContainsString('SSN-999-88-7777', $serialized);
        $this->assertStringNotContainsString('tenant-alpha', $serialized);
        $this->assertStringNotContainsString('user:42', $serialized);

        // Wrong actor fails
        $otherActor = Request::create('/', 'POST', server: ['HTTP_X_TENANT' => 'tenant-alpha']);
        $otherActor->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 99]));
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $otherActor, $proposalId, 'applied'));

        // Wrong tenant same actor fails
        $otherTenant = Request::create('/', 'POST', server: ['HTTP_X_TENANT' => 'tenant-beta']);
        $otherTenant->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 42]));
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $otherTenant, $proposalId, 'applied'));

        // Correct actor + tenant succeeds and measures latency
        CarbonImmutable::setTestNow($now->addSeconds(5));
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $requestA, $proposalId, 'applied'));

        Event::assertDispatched(TableAiProposalApplied::class, static function (TableAiProposalApplied $event) use ($proposalId): bool {
            return $event->proposalId === $proposalId
                && $event->outcome === 'applied'
                && $event->latencyMs === 5000.0
                && $event->model === 'gemini-test-model'
                && $event->modelTier === 'routing';
        });

        // Replay returns false and dispatches no second event
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $requestA, $proposalId, 'applied'));
        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);
    }

    public function test_ttl_expiration_and_outcome_event_mapping(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);
        config()->set('tabula.ai.telemetry.feedback_ttl_minutes', 5);

        $now = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        Event::fake([
            TableAiProposalApplied::class,
            TableAiProposalUndone::class,
            TableAiProposalRejected::class,
        ]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new OrdersTable;
        $aiConfig = AiConfig::make()->query(true);
        $request = Request::create('/');

        $expiredId = (string) Str::ulid();
        $service->remember($table, $aiConfig, $request, 'query', 'fake', null, null, hash('sha256', 'p1'), $expiredId);

        CarbonImmutable::setTestNow($now->addMinutes(6));
        $this->assertFalse($service->recordOutcome($table, $aiConfig, $request, $expiredId, 'applied'));

        $undoneId = (string) Str::ulid();
        $rejectedId = (string) Str::ulid();
        $service->remember($table, $aiConfig, $request, 'query', 'fake', null, null, hash('sha256', 'p2'), $undoneId);
        $service->remember($table, $aiConfig, $request, 'query', 'fake', null, null, hash('sha256', 'p3'), $rejectedId);

        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $undoneId, 'undone'));
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $rejectedId, 'discarded'));

        Event::assertDispatched(TableAiProposalUndone::class);
        Event::assertDispatched(TableAiProposalRejected::class, static fn (TableAiProposalRejected $e): bool => $e->outcome === 'discarded');
    }

    public function test_prefill_fallback_authorization_and_chart_composer_gate(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);

        Event::fake([TableAiProposalApplied::class]);

        $service = $this->app->make(AiProposalFeedbackService::class);
        $table = new class extends AbstractTable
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
                return [TextColumn::make('order_number')];
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make();
            }
        };

        $allowExportPrefill = true;
        $aiConfig = AiConfig::make()
            ->query(true)
            ->authorizeQuery(static fn (): bool => false)
            ->exportPrefill(true)
            ->authorizeExportPrefill(static function () use (&$allowExportPrefill): bool {
                return $allowExportPrefill;
            });

        $request = Request::create('/');
        $proposalId = (string) Str::ulid();

        $service->remember(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'query',
            driver: 'fake',
            model: 'gemini-3.5-flash',
            modelTier: 'routing',
            promptHash: hash('sha256', 'export csv'),
            proposalId: $proposalId,
            prefillKind: 'export',
        );

        // 'query' is denied, but prefill_kind='export' falls back to 'export_prefill' and succeeds
        $this->assertTrue($service->recordOutcome($table, $aiConfig, $request, $proposalId, 'applied'));
        Event::assertDispatchedTimes(TableAiProposalApplied::class, 1);

        // When both query and export_prefill are denied -> AuthorizationException without consuming
        $proposalId2 = (string) Str::ulid();
        $service->remember(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'query',
            driver: 'fake',
            model: 'gemini-3.5-flash',
            modelTier: 'routing',
            promptHash: hash('sha256', 'export csv 2'),
            proposalId: $proposalId2,
            prefillKind: 'export',
        );

        $allowExportPrefill = false;

        try {
            $service->recordOutcome($table, $aiConfig, $request, $proposalId2, 'applied');
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            // Expected
        }

        // chart_composer uses AiChartCapabilityGate::isEnabled() (rejects when query is denied even if chart_composer is allowed)
        $chartAiConfig = AiConfig::make()->query(false)->chartComposer(true);
        $chartProposalId = (string) Str::ulid();

        $service->remember(
            table: $table,
            aiConfig: $chartAiConfig,
            request: $request,
            capability: 'chart_composer',
            driver: 'fake',
            model: 'gemini-3.5-flash',
            modelTier: 'routing',
            promptHash: hash('sha256', 'chart'),
            proposalId: $chartProposalId,
        );

        $this->expectException(AuthorizationException::class);
        $service->recordOutcome($table, $chartAiConfig, $request, $chartProposalId, 'applied');
    }
}
