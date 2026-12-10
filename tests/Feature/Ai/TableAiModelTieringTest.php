<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiModelTier;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\TableAiDriver;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiModelTieringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_default_config_leaves_driver_model_and_wire_payload_untouched(): void
    {
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending orders.',
        ]);

        Route::table('/tier-default', TieredOrdersTable::class)->name('tier.default')->register();

        $getOff = $this->withHeaders(['X-Tabula-Contract' => '1'])->getJson('/tier-default')->assertOk()->json();
        $this->assertArrayNotHasKeyRecursive('model', $getOff['schema']);
        $this->assertArrayNotHasKeyRecursive('model_tier', $getOff['schema']);

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-default/ai/query', ['prompt' => 'Pending orders'])
            ->assertOk();

        $this->assertNull($fake->lastModelOverride());

        /** @var GeminiAiDriver $gemini */
        $gemini = $this->app->make(AiManager::class)->driver('gemini');
        $this->assertInstanceOf(GeminiAiDriver::class, $gemini);
    }

    public function test_tier_and_per_table_overrides_reach_driver_with_capability_isolation(): void
    {
        config()->set('tabula.ai.model_tiers', [
            'default' => null,
            'tiers' => [
                'routing' => null,
                'fast' => 'gemini-test-fast',
                'reasoning' => 'gemini-test-reasoning',
            ],
            'capabilities' => [
                'summarize' => 'fast',
            ],
        ]);

        $fake = Tabula::fakeAi();
        $fake->respondWithSummary(['headline' => 'Summary', 'bullets' => ['Ok']]);
        $fake->respondWithQuery([
            'proposed_state' => ['filters' => ['status' => 'pending']],
            'explanation' => 'Pending.',
        ]);

        Route::table('/tier-global', TieredOrdersTable::class)->name('tier.global')->register();
        Route::table('/tier-table', PerTableTieredOrdersTable::class)->name('tier.table')->register();

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-global/ai/summarize', ['prompt' => 'Summarize'])
            ->assertOk();

        $this->assertSame('gemini-test-fast', $fake->lastModelOverride());

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-global/ai/query', ['prompt' => 'Pending'])
            ->assertOk();

        $this->assertNull($fake->lastModelOverride());
        $this->assertSame(['gemini-test-fast'], $fake->recordedModelOverrides()['summarize']);
        $this->assertSame([null], $fake->recordedModelOverrides()['query']);

        // Per-table override sends reasoning model for query
        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-table/ai/query', ['prompt' => 'Pending'])
            ->assertOk();

        $this->assertSame('gemini-test-reasoning', $fake->lastModelOverride());

        // Wire schema/capabilities/endpoints never expose any model or tier fields
        $schemaPayload = $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->getJson('/tier-table')
            ->assertOk()
            ->json();

        $this->assertArrayNotHasKeyRecursive('model', $schemaPayload['schema']);
        $this->assertArrayNotHasKeyRecursive('model_tier', $schemaPayload['schema']);
        $this->assertArrayNotHasKeyRecursive('model', $schemaPayload['endpoints']);
    }

    public function test_gemini_driver_uses_overridden_model_in_outbound_http_url(): void
    {
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'test-gemini-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('tabula.ai.model_tiers.tiers.fast', 'gemini-3.5-flash-tiered');
        config()->set('tabula.ai.model_tiers.capabilities.summarize', 'fast');

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'headline' => 'Tiered summary',
                                'bullets' => ['All good'],
                                'anomalies' => [],
                                'suggested_follow_ups' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'modelVersion' => 'gemini-3.5-flash-tiered',
            ], 200),
        ]);

        Route::table('/tier-gemini', TieredOrdersTable::class)->name('tier.gemini')->register();

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-gemini/ai/summarize', ['prompt' => 'Summary'])
            ->assertOk();

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'models/gemini-3.5-flash-tiered:generateContent'));
    }

    public function test_custom_driver_without_overridable_contract_succeeds_and_doctor_warns(): void
    {
        Tabula::extendAiDriver('custom_fixed', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(
                    proposedState: ['filters' => ['status' => 'pending']],
                    explanation: 'Fixed model query.',
                    model: 'fixed-internal-model',
                );
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse(headline: 'Ok', bullets: []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse(suggestions: []);
            }
        });

        config()->set('tabula.ai.driver', 'custom_fixed');
        config()->set('tabula.ai.model_tiers.capabilities.query', 'gemini-override-ignored');
        config()->set('tabula.ai.model_tiers.default', 'bad model!');

        Route::table('/tier-custom', TieredOrdersTable::class)->name('tier.custom')->register();

        $this->withHeaders(['X-Tabula-Contract' => '1'])
            ->postJson('/tier-custom/ai/query', ['prompt' => 'Pending'])
            ->assertOk()
            ->assertJsonPath('explanation', 'Fixed model query.');

        $exitCode = Artisan::call('tabula:doctor', ['--strict' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('AiModelOverridable', $output);
        $this->assertStringContainsString('Invalid model id or tier', $output);
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertArrayNotHasKeyRecursive(string $forbiddenKey, array $data): void
    {
        $this->assertArrayNotHasKey($forbiddenKey, $data);

        foreach ($data as $value) {
            if (is_array($value)) {
                $this->assertArrayNotHasKeyRecursive($forbiddenKey, $value);
            }
        }
    }
}

/**
 * @extends AbstractTable<Order>
 */
final class TieredOrdersTable extends AbstractTable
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
            $ai->query(true)->summarize(true);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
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
final class PerTableTieredOrdersTable extends AbstractTable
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
            $ai->query(true)->modelTier('query', AiModelTier::Reasoning);
        });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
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
