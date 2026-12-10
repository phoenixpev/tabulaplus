<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableAiProposalApplied;
use Tabula\Events\TableAiProposalGenerated;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableAiSchemaFallbackTriggered;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiTelemetryEventsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_telemetry_disabled_dispatches_zero_telemetry_events_and_keeps_query_executed(): void
    {
        config()->set('tabula.ai.telemetry.enabled', false);
        config()->set('tabula.ai.telemetry.feedback', false);

        Event::fake([
            TableAiQueryExecuted::class,
            TableAiProposalGenerated::class,
            TableAiSchemaFallbackTriggered::class,
        ]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/telemetry-off', TelemetryOrdersTable::class)->name('telemetry.off')->register();

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-off/ai/query', ['prompt' => 'Pending orders'])
            ->assertOk();

        Event::assertDispatched(TableAiQueryExecuted::class, 1);
        Event::assertNotDispatched(TableAiProposalGenerated::class);
        Event::assertNotDispatched(TableAiSchemaFallbackTriggered::class);
    }

    public function test_telemetry_enabled_dispatches_proposal_generated_without_leaking_prompt_or_secrets(): void
    {
        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.model_tiers.tiers.routing', 'gemini-routing-tier');

        Event::fake([
            TableAiQueryExecuted::class,
            TableAiProposalGenerated::class,
            TableAiSchemaFallbackTriggered::class,
        ]);

        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
            'usage' => new AiTokenUsage(inputTokens: 120, outputTokens: 45, totalTokens: 165),
            'model' => 'gemini-routing-tier',
        ]);

        Route::table('/telemetry-on', TelemetryOrdersTable::class)->name('telemetry.on')->register();

        $rawPrompt = 'Show pending orders with secret-token-abc-123';
        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-on/ai/query', ['prompt' => $rawPrompt])
            ->assertOk();

        Event::assertDispatched(TableAiProposalGenerated::class, function (TableAiProposalGenerated $event) use ($rawPrompt): bool {
            $serialized = json_encode(get_object_vars($event), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($rawPrompt, $serialized);
            $this->assertStringNotContainsString('secret-token-abc-123', $serialized);

            return $event->capability === 'query'
                && $event->driver === 'fake'
                && $event->model === 'gemini-routing-tier'
                && $event->modelTier === 'routing'
                && $event->promptHash === hash('sha256', $rawPrompt)
                && $event->schemaFallback === false
                && $event->usage?->totalTokens === 165;
        });

        Event::assertNotDispatched(TableAiSchemaFallbackTriggered::class);
    }

    public function test_gemini_schema_state_explosion_triggers_fallback_event_once(): void
    {
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'fake-gemini-secret-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('tabula.ai.telemetry.enabled', true);

        Event::fake([
            TableAiProposalGenerated::class,
            TableAiSchemaFallbackTriggered::class,
        ]);

        Http::fakeSequence()
            ->push([
                'error' => [
                    'code' => 400,
                    'message' => 'The specified schema produces a constraint that has too many states for serving.',
                ],
            ], 400)
            ->push([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'proposed_state' => ['filters' => ['status' => 'pending']],
                                'explanation' => 'Pending orders.',
                                'confidence' => 0.9,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 100,
                    'candidatesTokenCount' => 30,
                    'totalTokenCount' => 130,
                ],
                'modelVersion' => 'gemini-3.5-flash-lite',
            ], 200);

        Route::table('/telemetry-fallback', TelemetryOrdersTable::class)->name('telemetry.fallback')->register();

        $rawPrompt = 'Show pending orders please';
        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-fallback/ai/query', ['prompt' => $rawPrompt])
            ->assertOk();

        Http::assertSentCount(2);

        Event::assertDispatched(TableAiProposalGenerated::class, static function (TableAiProposalGenerated $event): bool {
            return $event->schemaFallback === true
                && $event->model === 'gemini-3.5-flash-lite';
        });

        Event::assertDispatched(TableAiSchemaFallbackTriggered::class, function (TableAiSchemaFallbackTriggered $event) use ($rawPrompt): bool {
            $serialized = json_encode(get_object_vars($event), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($rawPrompt, $serialized);
            $this->assertStringNotContainsString('fake-gemini-secret-key', $serialized);

            return $event->capability === 'query'
                && $event->driver === 'gemini'
                && $event->fallbackReason === 'schema_state_explosion';
        });
    }

    public function test_chart_composer_telemetry_and_feedback_record_actual_model_and_tier_consistently(): void
    {
        Cache::store()->clear();

        config()->set('tabula.ai.telemetry.enabled', true);
        config()->set('tabula.ai.telemetry.feedback', true);
        config()->set('tabula.ai.model_tiers.tiers.routing', 'gemini-routing-tier');
        config()->set('tabula.ai.model_tiers.tiers.reasoning', 'gemini-reasoning-tier');

        Order::query()->create([
            'order_number' => 'ORD-CHART-1',
            'status' => 'paid',
            'amount_cents' => 2500,
            'currency' => 'USD',
        ]);

        Event::fake([
            TableAiQueryExecuted::class,
            TableAiProposalGenerated::class,
            TableAiProposalApplied::class,
        ]);

        Route::table('/telemetry-chart', TelemetryChartOrdersTable::class)->name('telemetry.chart')->register();

        $actor = new GenericUser(['id' => 777]);

        // 1. Driver returns explicit actual model override -> both generated and applied events keep that exact model & initial tier
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => [],
            'chart_proposal' => [
                'chart_type' => 'bar',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
                'title' => 'Amount by Status',
            ],
            'explanation' => 'Chart total amount by status.',
            'model' => 'driver-actual-chart-model',
        ]);

        $proposalId1 = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-chart/ai/query', ['prompt' => 'Chart total amount by status'])
            ->assertOk()
            ->json('proposal_id');

        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-chart/ai/feedback', ['proposal_id' => $proposalId1, 'outcome' => 'applied'])
            ->assertNoContent();

        Event::assertDispatched(
            TableAiProposalGenerated::class,
            static fn (TableAiProposalGenerated $e): bool => $e->model === 'driver-actual-chart-model'
                && $e->modelTier === 'routing',
        );
        Event::assertDispatched(
            TableAiProposalApplied::class,
            static fn (TableAiProposalApplied $e): bool => $e->proposalId === $proposalId1
                && $e->capability === 'chart_composer'
                && $e->model === 'driver-actual-chart-model'
                && $e->modelTier === 'routing',
        );

        // 2. Driver returns null model -> both generated and applied events resolve to initialCapability ('query') tier ('routing'), not 'reasoning'
        $fake->respondWithQuery([
            'proposed_state' => [],
            'chart_proposal' => [
                'chart_type' => 'pie',
                'x_column' => 'status',
                'aggregate' => 'count',
                'title' => 'Orders by Status',
            ],
            'explanation' => 'Count orders by status.',
            'model' => null,
        ]);

        $proposalId2 = $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-chart/ai/query', ['prompt' => 'Pie chart of orders by status'])
            ->assertOk()
            ->json('proposal_id');

        $this->actingAs($actor)
            ->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/telemetry-chart/ai/feedback', ['proposal_id' => $proposalId2, 'outcome' => 'applied'])
            ->assertNoContent();

        Event::assertDispatched(
            TableAiProposalGenerated::class,
            static fn (TableAiProposalGenerated $e): bool => $e->model === 'gemini-routing-tier'
                && $e->modelTier === 'routing',
        );
        Event::assertDispatched(
            TableAiProposalApplied::class,
            static fn (TableAiProposalApplied $e): bool => $e->proposalId === $proposalId2
                && $e->capability === 'chart_composer'
                && $e->model === 'gemini-routing-tier'
                && $e->modelTier === 'routing',
        );
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class TelemetryChartOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true)->chartComposer(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class TelemetryOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(static function (AiConfig $ai): void {
            $ai->query(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'paid' => 'Paid',
            ]),
        ];
    }
}
