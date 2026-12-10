<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum FeatureOrderStatus: string
{
    case AwaitingPayment = 'awaiting_payment';
    case Paid = 'paid';
}

final class AiClarificationQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Cache::flush();
    }

    public function test_end_to_end_ai_query_with_unit_grounding_value_hints_and_clarification_resolution(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'awaiting_payment', 'amount_cents' => 350000, 'currency' => 'USD']);
        Order::create(['order_number' => 'ORD-101', 'status' => 'paid', 'amount_cents' => 50000, 'currency' => 'USD']);

        Route::table('/orders-feat46', Feat46FullOrdersTable::class)->name('orders.feat46');

        // 1. Initial table payload includes new ai capabilities & ai schema flags
        $payload = $this->getJson('/orders-feat46')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_unit_grounding', true)
            ->assertJsonPath('schema.capabilities.ai_value_hints', true)
            ->assertJsonPath('schema.capabilities.ai_clarification_chips', true)
            ->assertJsonPath('schema.ai.unit_grounding', true)
            ->assertJsonPath('schema.ai.value_hints', true)
            ->assertJsonPath('schema.ai.clarification_chips', true)
            ->assertJsonPath('schema.ai.clarification_confidence_threshold', 0.6);

        // 2. Fake AI driver receives grounded column metadata & value hints, returns unscaled bound
        $fake = Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => [
                'filters' => [
                    'amount_cents' => ['min' => 3000, 'max' => null],
                ],
            ],
            'explanation' => 'Filtering orders over 3000.',
            'confidence' => 0.9,
            'ambiguities' => [],
        ]);

        $firstResponse = $this->postJson('/orders-feat46/ai/query', [
            'prompt' => 'orders over $3,000',
        ])->assertOk();

        $recorded = $fake->lastQueryRequest();
        $this->assertNotNull($recorded);
        $colsByKey = array_column($recorded->schema->columns, null, 'key');
        $this->assertSame(100, $colsByKey['amount_cents']['minor_unit_scale']);
        $this->assertSame('USD', $colsByKey['amount_cents']['currency_code']);
        $this->assertSame(['awaiting_payment', 'paid'], $colsByKey['status']['value_hints']);
        $this->assertArrayHasKey('clarifications', $recorded->schema->toOutputJsonSchema()['properties']);

        // Deterministic scale clarification returned + scale ambiguity appended for frontend gate parity
        $firstResponse->assertJsonPath('clarifications.0.id', 'clar-1')
            ->assertJsonPath('clarifications.0.options.0.id', 'clar-1-a')
            ->assertJsonPath('clarifications.0.options.0.state_override.filters.amount_cents.min', 300000)
            ->assertJsonPath('clarifications.0.options.1.id', 'clar-1-b');
        $this->assertNotEmpty($firstResponse->json('ambiguities'));

        $stateOverride = $firstResponse->json('clarifications.0.options.0.state_override');
        $this->assertIsArray($stateOverride);

        // 3. Clicking option 'a' re-submits POST /ai/query with merged state_override
        $fake->respondWithQuery([
            'proposed_state' => [
                'filters' => [
                    'amount_cents' => ['min' => 300000, 'max' => null],
                ],
            ],
            'explanation' => 'Filtering orders over $3,000 (300,000 cents).',
            'confidence' => 1.0,
            'ambiguities' => [],
        ]);

        $secondResponse = $this->postJson('/orders-feat46/ai/query', [
            'prompt' => 'orders over $3,000',
            'state' => $stateOverride,
        ])->assertOk();

        $secondResponse->assertJsonPath('patch.filters.amount_cents.min', 300000)
            ->assertJsonPath('validated_state.filters.amount_cents.min', 300000)
            ->assertJsonPath('ambiguities', []);
        $this->assertArrayNotHasKey('clarifications', $secondResponse->json());
    }

    public function test_cache_hit_preserves_clarifications_without_invoking_driver_twice(): void
    {
        Route::table('/orders-feat46-cache', Feat46FullOrdersTable::class)->name('orders.feat46_cache');

        $fake = Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Ambiguous query.',
            'confidence' => 0.4,
            'ambiguities' => ['Which status?'],
            'clarifications' => [[
                'question' => 'Filter by Paid or Awaiting Payment?',
                'options' => [
                    ['label' => 'Paid', 'state_patch' => ['filters' => ['status' => 'paid']]],
                    ['label' => 'Awaiting Payment', 'state_patch' => ['filters' => ['status' => 'awaiting_payment']]],
                ],
            ]],
        ]);

        $first = $this->postJson('/orders-feat46-cache/ai/query', ['prompt' => 'show invoices'])->assertOk();
        $first->assertJsonPath('cached', false)
            ->assertJsonPath('clarifications.0.id', 'clar-1')
            ->assertJsonPath('clarifications.0.options.0.label', 'Paid');

        $second = $this->postJson('/orders-feat46-cache/ai/query', ['prompt' => 'show invoices'])->assertOk();
        $second->assertJsonPath('cached', true)
            ->assertJsonPath('clarifications.0.id', 'clar-1')
            ->assertJsonPath('clarifications.0.options.0.label', 'Paid');

        $this->assertCount(1, $fake->recordedQueries());
    }

    public function test_public_embed_strips_unit_grounding_value_hints_and_clarification_chips(): void
    {
        Route::table('/orders-feat46-embed', Feat46FullOrdersTable::class)->name('orders.feat46_embed');
        Tabula::fakeAi();

        $regular = $this->getJson('/orders-feat46-embed')->assertOk();
        $regular->assertJsonPath('schema.capabilities.ai_unit_grounding', true)
            ->assertJsonPath('schema.capabilities.ai_value_hints', true)
            ->assertJsonPath('schema.capabilities.ai_clarification_chips', true);

        $embedUrl = URL::temporarySignedRoute('orders.feat46_embed.embed', now()->addMinutes(10));
        $embed = $this->getJson($embedUrl)->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_unit_grounding', false)
            ->assertJsonPath('schema.capabilities.ai_value_hints', false)
            ->assertJsonPath('schema.capabilities.ai_clarification_chips', false);

        // Direct TablePayloadSerializer::stripPayloadForEmbed() assertion
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $embedTable = new Feat46FullOrdersTable;
        $stripped = $serializer->stripPayloadForEmbed(
            $regular->json(),
            $embedTable,
            $embedTable->resolveConfig(),
            Request::create('/embed'),
        );
        $this->assertNull($stripped['schema']['ai']);
        $this->assertFalse($stripped['schema']['capabilities']['ai_unit_grounding']);
        $this->assertFalse($stripped['schema']['capabilities']['ai_value_hints']);
        $this->assertFalse($stripped['schema']['capabilities']['ai_clarification_chips']);
    }

    public function test_independent_authorization_gates_each_capability_separately(): void
    {
        Route::table('/orders-feat46-auth', Feat46GatedOrdersTable::class)->name('orders.feat46_auth');

        $fake = Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => ['filters' => ['amount_cents' => ['min' => 3000, 'max' => null]]],
            'explanation' => 'Filtered.',
            'confidence' => 0.4,
            'ambiguities' => ['unclear'],
            'clarifications' => [[
                'question' => 'Should be dropped when clarification_chips is unauthorized',
                'options' => [
                    ['label' => 'A', 'prompt_patch' => 'a'],
                    ['label' => 'B', 'prompt_patch' => 'b'],
                ],
            ]],
        ]);

        $payload = $this->getJson('/orders-feat46-auth')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_unit_grounding', true)
            ->assertJsonPath('schema.capabilities.ai_value_hints', false)
            ->assertJsonPath('schema.capabilities.ai_clarification_chips', false)
            ->assertJsonPath('schema.ai.unit_grounding', true)
            ->assertJsonPath('schema.ai.value_hints', false)
            ->assertJsonPath('schema.ai.clarification_chips', false);

        $res = $this->postJson('/orders-feat46-auth/ai/query', ['prompt' => 'orders over 3000'])->assertOk();
        $this->assertArrayNotHasKey('clarifications', $res->json());
        $this->assertContains('clarifications', $res->json('dropped_fields'));

        $recorded = $fake->lastQueryRequest();
        $this->assertNotNull($recorded);
        $colsByKey = array_column($recorded->schema->columns, null, 'key');
        $this->assertSame(100, $colsByKey['amount_cents']['minor_unit_scale']);
        $this->assertArrayNotHasKey('value_hints', $colsByKey['status']);
    }

    public function test_disabled_clarification_chips_drops_driver_clarifications_over_http(): void
    {
        Route::table('/orders-feat46-no-chips', Feat46NoChipsOrdersTable::class)->name('orders.feat46_no_chips');

        Tabula::fakeAi()->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'paid']],
            'explanation' => 'Paid orders.',
            'confidence' => 0.4,
            'ambiguities' => ['unclear'],
            'clarifications' => [[
                'question' => 'Should be dropped',
                'options' => [
                    ['label' => 'A', 'prompt_patch' => 'a'],
                    ['label' => 'B', 'prompt_patch' => 'b'],
                ],
            ]],
        ]);

        $res = $this->postJson('/orders-feat46-no-chips/ai/query', ['prompt' => 'paid orders'])->assertOk();
        $this->assertArrayNotHasKey('clarifications', $res->json());
        $this->assertContains('clarifications', $res->json('dropped_fields'));
    }

    public function test_gemini_http_end_to_end_clarification_chips(): void
    {
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-key-feat46');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Found orders, please confirm status.',
                                'proposed_state' => ['filters' => ['status' => 'paid']],
                                'confidence' => 0.5,
                                'ambiguities' => ['Pending vs paid'],
                                'clarifications' => [[
                                    'question' => 'Which payment status?',
                                    'options' => [
                                        ['label' => 'Paid', 'state_patch' => ['filters' => ['status' => 'paid']]],
                                        ['label' => 'Awaiting payment', 'state_patch' => ['filters' => ['status' => 'awaiting_payment']]],
                                    ],
                                ]],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        Route::table('/orders-feat46-gemini', Feat46FullOrdersTable::class)->name('orders.feat46_gemini');

        $res = $this->postJson('/orders-feat46-gemini/ai/query', ['prompt' => 'open invoices'])->assertOk();
        $res->assertJsonPath('clarifications.0.id', 'clar-1')
            ->assertJsonPath('clarifications.0.question', 'Which payment status?')
            ->assertJsonPath('clarifications.0.options.0.id', 'clar-1-a')
            ->assertJsonPath('clarifications.0.options.1.state_override.filters.status', 'awaiting_payment');
    }
}

final class Feat46FullOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed()
            ->ai(
                AiConfig::make()
                    ->query()
                    ->unitGrounding(true)
                    ->valueHints(true)
                    ->clarificationChips(true, 0.6)
                    ->cacheTtlSeconds(300)
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            EnumColumn::make('status', 'Status')->enum(FeatureOrderStatus::class),
            MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'awaiting_payment' => 'Awaiting Payment',
                'paid' => 'Paid',
            ]),
            NumberRangeFilter::make('amount_cents', 'Amount'),
        ];
    }
}

final class Feat46NoChipsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query()
                ->clarificationChips(false)
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'awaiting_payment' => 'Awaiting Payment']),
        ];
    }
}

final class Feat46GatedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query()
                ->unitGrounding(true)
                ->valueHints(true)
                ->clarificationChips(true)
                ->authorizeUnitGrounding(true)
                ->authorizeValueHints(false)
                ->authorizeClarificationChips(false)
        );
    }

    public function columns(): array
    {
        return [
            EnumColumn::make('status', 'Status')->enum(FeatureOrderStatus::class),
            MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD'),
        ];
    }

    public function filters(): array
    {
        return [
            NumberRangeFilter::make('amount_cents', 'Amount'),
        ];
    }
}
