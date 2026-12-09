<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use PDOException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\TableAiDriver;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Details\RowDetail;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiOutlierInvestigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_opt_in_default_and_outlier_only_serialization_embed_stripping_and_route_filters(): void
    {
        Order::create([
            'order_number' => 'ORD-OPT-1',
            'status' => 'paid',
            'amount_cents' => 2500,
            'currency' => 'USD',
        ]);

        Route::table('/orders-zero-ai', OutlierZeroAiTable::class)->name('orders.zero_ai');
        Route::table('/orders-query-only', OutlierQueryWithoutInvestigationTable::class)->name('orders.q_only');
        Route::table('/orders-outlier-only', OutlierOnlyInvestigationTable::class)->name('orders.out_only');
        Route::table('/orders-out-without-ai', OutlierOnlyInvestigationTable::class)->name('orders.out_no_ai')->withoutAi();
        Route::table('/orders-out-only-query', OutlierOnlyInvestigationTable::class)->name('orders.out_q_only')->only(['get', 'ai.query']);
        Route::table('/orders-out-except-inv', OutlierOnlyInvestigationTable::class)->name('orders.out_except')->except(['ai.investigate']);

        // Default off: schema.ai is null, capabilities & endpoints are disabled/null, POST -> 404 with 0 profiler SQL
        $zero = $this->getJson('/orders-zero-ai')->assertOk();
        $zero->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', false)
            ->assertJsonPath('endpoints.ai_investigate', null);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postJson('/orders-zero-ai/ai/investigate', ['state' => []])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // Query enabled but outlierInvestigation(false): schema.ai present with outlier_investigation: false
        $qOnly = $this->getJson('/orders-query-only')->assertOk();
        $qOnly->assertJsonPath('schema.ai.query', true)
            ->assertJsonPath('schema.ai.outlier_investigation', false)
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', false)
            ->assertJsonPath('endpoints.ai_investigate', null);
        $this->postJson('/orders-query-only/ai/investigate', ['state' => []])->assertStatus(404);

        // Outlier-only (query: false): schema.ai IS emitted (non-null) with outlier_investigation: true
        $outOnly = $this->getJson('/orders-outlier-only')->assertOk();
        $outOnly->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.summarize', false)
            ->assertJsonPath('schema.ai.import_assist', false)
            ->assertJsonPath('schema.ai.outlier_investigation', true)
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', true)
            ->assertJsonPath('endpoints.ai_query', null);
        $this->assertNotNull($outOnly->json('endpoints.ai_investigate'));

        // Public signed embed ALWAYS strips outlier investigation
        Tabula::fakeAi();
        $embed = $this->getJson(OutlierOnlyInvestigationTable::signedEmbedUrl(routePrefix: 'orders.out_only'))->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', false)
            ->assertJsonPath('endpoints.ai_investigate', null);

        // Route filters respect ai.investigate & scoped.ai.investigate
        $this->assertFalse(Route::has('orders.out_no_ai.ai.investigate'));
        $this->assertFalse(Route::has('orders.out_no_ai.scoped.ai.investigate'));
        $this->assertFalse(Route::has('orders.out_q_only.ai.investigate'));
        $this->assertFalse(Route::has('orders.out_except.ai.investigate'));
        $this->assertTrue(Route::has('orders.out_only.ai.investigate'));
        $this->assertTrue(Route::has('orders.out_only.scoped.ai.investigate'));

        // Outlier-only endpoint works end-to-end when driver responds clean
        $this->postJson('/orders-outlier-only/ai/investigate', ['state' => []])
            ->assertOk()
            ->assertJsonPath('status', 'clean')
            ->assertJsonPath('cards', []);
    }

    public function test_contract_mismatch_validation_fail_fast_null_driver_and_unsupported_driver(): void
    {
        Order::create(['order_number' => 'ORD-FF-1', 'status' => 'paid', 'amount_cents' => 1200, 'currency' => 'USD']);

        Route::table('/orders-ff-ai', OutlierFullOrdersTable::class)->name('orders.ff_ai');

        // Header mismatch -> 409 contract_mismatch
        $this->postJson('/orders-ff-ai/ai/investigate', ['state' => []], ['X-Tabula-Contract' => '99'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // Default NullAiDriver fails fast with 503 and ZERO DB profiler queries
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postJson('/orders-ff-ai/ai/investigate', ['state' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unconfigured_driver');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // Custom TableAiDriver that does NOT implement OutlierInvestigationAiDriver -> 503 with ZERO profiling SQL
        Tabula::extendAiDriver('legacy-no-outlier', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse([], 'ok');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('ok', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });
        config()->set('tabula.ai.driver', 'legacy-no-outlier');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postJson('/orders-ff-ai/ai/investigate', ['state' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        // Re-enable fake AI for validation checks
        Tabula::fakeAi();

        // Prompt over maxPromptLength (200) -> 422 validation_failed
        $this->postJson('/orders-ff-ai/ai/investigate', [
            'state' => [],
            'prompt' => str_repeat('x', 201),
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Invalid state filter value -> 422 validation_failed
        $this->postJson('/orders-ff-ai/ai/investigate', [
            'state' => ['filters' => ['amount' => ['min' => 'not-a-number']]],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Pagination keys in state are ignored cleanly
        $this->postJson('/orders-ff-ai/ai/investigate', [
            'state' => ['page' => 999, 'cursor' => 'bad', 'per_page' => 10],
        ])->assertOk()->assertJsonPath('status', 'clean');
    }

    public function test_authorization_callback_and_policy_matrix_including_fail_open(): void
    {
        Order::create(['order_number' => 'ORD-POL-1', 'status' => 'paid', 'amount_cents' => 1500, 'currency' => 'USD']);

        Route::table('/orders-auth-cb', OutlierCallbackAuthorizedTable::class)->name('orders.auth_cb');
        Route::table('/orders-auth-policy', OutlierPolicyAuthorizedTable::class)->name('orders.auth_pol');
        Route::table('/orders-fail-open-policy', OutlierFailOpenPolicyTable::class)->name('orders.auth_fo');

        Tabula::fakeAi();

        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $analyst = new GenericUser(['id' => 11, 'role' => 'analyst']);

        // Explicit callback authorization
        $this->actingAs($viewer)->getJson('/orders-auth-cb')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', false)
            ->assertJsonPath('endpoints.ai_investigate', null);
        $this->actingAs($viewer)->postJson('/orders-auth-cb/ai/investigate', ['state' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $this->actingAs($analyst)->getJson('/orders-auth-cb')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_outlier_investigation', true);
        $this->actingAs($analyst)->postJson('/orders-auth-cb/ai/investigate', ['state' => []])
            ->assertOk();

        // Explicit Policy::aiOutlierInvestigation()
        $this->actingAs($viewer)->postJson('/orders-auth-policy/ai/investigate', ['state' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
        $this->actingAs($analyst)->postJson('/orders-auth-policy/ai/investigate', ['state' => []])
            ->assertOk();

        // Fail-open when policy exists (with viewAny: true) but omits aiOutlierInvestigation()
        $this->actingAs($viewer)->postJson('/orders-fail-open-policy/ai/investigate', ['state' => []])
            ->assertOk();
    }

    public function test_end_to_end_investigation_zero_pii_applied_chips_exact_counts_and_audit_event(): void
    {
        $now = CarbonImmutable::now('UTC');

        for ($i = 1; $i <= 12; $i++) {
            Order::create([
                'order_number' => "E2E-{$i}",
                'status' => $i <= 9 ? 'paid' : 'refunded',
                'amount_cents' => $i >= 11 ? 450000 : ($i * 1500),
                'currency' => 'USD',
                'is_priority' => $i === 12,
                'shipped_at' => $i <= 9 ? $now->subDays(2) : null,
                'due_at' => $i === 1 ? $now->addDays(10) : $now->subDay(),
                'notes' => $i === 1 ? 'RAW_CUSTOMER_FREE_TEXT_DO_NOT_SEND' : 'normal',
                'internal_secret' => 'SECRET_TOKEN_XYZ_999',
            ]);
        }

        Route::table('/orders-e2e-inv', OutlierFullOrdersTable::class)->name('orders.e2e_inv');

        Event::fake([TableAiQueryExecuted::class]);

        $fake = Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Detected 2 high-value orders and 3 refunded orders missing shipment timestamps.',
            'cards' => [
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'critical',
                    'title' => 'High amount outliers (> $3,000)',
                    'explanation' => '2 orders sit well above the upper Tukey fence.',
                    'column_keys' => ['amount_cents'],
                    'metric_badge' => '> $3,000 · 2 rows',
                    'estimated_row_count' => 99, // Overwritten by exact server COUNT(*) = 2
                    'confidence' => 0.96,
                    'patch' => [
                        'filters' => [
                            'amount' => ['min' => 3000, 'max' => null],
                        ],
                        'sort' => [
                            ['column' => 'amount_cents', 'direction' => 'desc'],
                        ],
                    ],
                ],
                [
                    'category' => 'cross_column_inconsistency',
                    'severity' => 'warning',
                    'title' => 'Refunded orders missing shipped date',
                    'explanation' => 'All 3 refunded orders have NULL shipped_at.',
                    'column_keys' => ['status', 'shipped_at'],
                    'metric_badge' => '3 rows · 100%',
                    'estimated_row_count' => null,
                    'confidence' => 0.91,
                    'patch' => [
                        'filters' => [
                            'status' => 'refunded',
                            'rules' => [
                                'combinator' => 'and',
                                'rules' => [
                                    ['field' => 'shipped_at', 'operator' => 'is_empty', 'value' => null],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'usage' => new AiTokenUsage(300, 120, 420),
            'model' => 'fake-outlier-v1',
        ]);

        $res = $this->postJson('/orders-e2e-inv/ai/investigate', [
            'state' => ['filters' => ['currency' => 'USD']],
            'prompt' => 'Investigate spikes and missing timestamps',
        ])->assertOk();

        $res->assertJsonPath('status', 'findings')
            ->assertJsonPath('profiled_row_count', 12)
            ->assertJsonPath('profile_truncated', false)
            ->assertJsonPath('dropped_cards', [])
            ->assertJsonPath('cached', false)
            ->assertJsonPath('cards.0.id', 'inv_1')
            ->assertJsonPath('cards.0.category', 'numeric_outlier')
            ->assertJsonPath('cards.0.severity', 'critical')
            ->assertJsonPath('cards.0.estimated_row_count', 2)
            ->assertJsonPath('cards.0.estimated_row_count_is_exact', true)
            ->assertJsonPath('cards.0.validated_state.filters.currency', 'USD')
            ->assertJsonPath('cards.0.validated_state.filters.amount.min', 3000)
            ->assertJsonPath('cards.1.id', 'inv_2')
            ->assertJsonPath('cards.1.category', 'cross_column_inconsistency')
            ->assertJsonPath('cards.1.estimated_row_count', 3)
            ->assertJsonPath('cards.1.estimated_row_count_is_exact', true);

        $this->assertNotEmpty($res->json('cards.0.applied_chips'));
        $this->assertArrayNotHasKey('usage', $res->json());

        // Zero raw PII sent to driver & masked column completely absent
        $fake->assertOutlierProfileHasNoRawText(['RAW_CUSTOMER_FREE_TEXT_DO_NOT_SEND', 'SECRET_TOKEN_XYZ_999'])
            ->assertColumnExcludedFromSchema('internal_secret')
            ->assertColumnExcludedFromSchema('secret_excluded');

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'outlier_investigation'
                && $event->status === 'ok'
                && $event->cacheHit === false
                && $event->usage?->totalTokens === 420;
        });
    }

    public function test_validator_rejects_forbidden_unit_mismatch_zero_matches_and_throws_422_when_all_dropped(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'order_number' => "VAL-{$i}",
                'status' => 'paid',
                'amount_cents' => $i * 10000, // max = 50000 cents = $500
                'currency' => 'USD',
            ]);
        }

        Route::table('/orders-val-inv', OutlierFullOrdersTable::class)->name('orders.val_inv');

        $fake = Tabula::fakeAi();

        // Mixed: 1 valid card + 4 bad cards (masked column_keys, masked patch, unit mismatch, zero matches)
        $fake->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Mixed response',
            'cards' => [
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'info',
                    'title' => 'Forbidden column reference',
                    'explanation' => 'Should drop.',
                    'column_keys' => ['internal_secret'],
                    'metric_badge' => null,
                    'estimated_row_count' => 1,
                    'confidence' => 0.9,
                    'patch' => ['filters' => ['status' => 'paid']],
                ],
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'warning',
                    'title' => 'Unit confused cents as dollars',
                    'explanation' => 'Emits 400000 when multiplier=100 (40M cents > 50k * 10).',
                    'column_keys' => ['amount_cents'],
                    'metric_badge' => '> $400k',
                    'estimated_row_count' => 1,
                    'confidence' => 0.88,
                    'patch' => ['filters' => ['amount' => ['min' => 400000, 'max' => null]]],
                ],
                [
                    'category' => 'category_skew',
                    'severity' => 'info',
                    'title' => 'Hallucinated zero-match refund card',
                    'explanation' => 'No refunded rows exist.',
                    'column_keys' => ['status'],
                    'metric_badge' => '0 rows',
                    'estimated_row_count' => 3,
                    'confidence' => 0.7,
                    'patch' => ['filters' => ['status' => 'refunded']],
                ],
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'warning',
                    'title' => 'Valid top order (>= $450)',
                    'explanation' => '1 row >= $450.',
                    'column_keys' => ['amount_cents'],
                    'metric_badge' => '>= $450 · 1 row',
                    'estimated_row_count' => null,
                    'confidence' => 0.91,
                    'patch' => ['filters' => ['amount' => ['min' => 450, 'max' => null]]],
                ],
            ],
        ]);

        $mixed = $this->postJson('/orders-val-inv/ai/investigate', ['state' => []])->assertOk();
        $mixed->assertJsonPath('status', 'findings')
            ->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.id', 'inv_1')
            ->assertJsonPath('cards.0.estimated_row_count', 1)
            ->assertJsonPath('dropped_cards', [
                'card_0:forbidden_column',
                'card_1:unit_mismatch',
                'card_2:zero_matches',
            ]);

        // All cards rejected -> 422 ai_proposal_empty
        $fake->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'All bad',
            'cards' => [
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'warning',
                    'title' => 'Prototype pollution attempt',
                    'explanation' => 'Bad key.',
                    'column_keys' => ['amount_cents'],
                    'metric_badge' => null,
                    'estimated_row_count' => 1,
                    'confidence' => 0.8,
                    'patch' => ['filters' => ['__proto__' => ['pollute' => true]]],
                ],
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'warning',
                    'title' => 'Masked patch filter',
                    'explanation' => 'Forbidden filter.',
                    'column_keys' => ['amount_cents'],
                    'metric_badge' => null,
                    'estimated_row_count' => 1,
                    'confidence' => 0.8,
                    'patch' => ['filters' => ['internal_secret' => 'x']],
                ],
            ],
        ]);

        $this->postJson('/orders-val-inv/ai/investigate', ['state' => []])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('dropped_fields', [
                'card_0:invalid_card',
                'card_1:forbidden_column',
            ]);

        // Empty scoped dataset returns 200 clean WITHOUT invoking AI driver
        $countBefore = count($fake->recordedOutlierInvestigations());
        $this->postJson('/orders-val-inv/ai/investigate', [
            'state' => ['filters' => ['currency' => 'EUR']],
        ])->assertOk()->assertJsonPath('status', 'clean')->assertJsonPath('cards', []);
        $this->assertCount($countBefore, $fake->recordedOutlierInvestigations());
    }

    public function test_database_timeout_returns_504_without_invoking_driver_or_consuming_daily_quota(): void
    {
        Order::create(['order_number' => 'TO-1', 'status' => 'paid', 'amount_cents' => 2500, 'currency' => 'USD']);

        Route::table('/orders-to-inv', OutlierQuotaAndCacheOrdersTable::class)->name('orders.to_inv');
        $fake = Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'clean',
            'summary' => 'Clean after retry.',
            'cards' => [],
        ]);

        $connection = DB::connection();
        $throwNext = true;
        $connection->beforeExecuting(static function (string $query) use (&$throwNext): void {
            if ($throwNext && str_contains($query, 'tabula_prof_total')) {
                $throwNext = false;

                throw new QueryException(
                    'pgsql',
                    $query,
                    [],
                    new PDOException('canceling statement due to statement timeout'),
                );
            }
        });

        try {
            $this->postJson('/orders-to-inv/ai/investigate', ['state' => []])
                ->assertStatus(504)
                ->assertJsonPath('code', 'query_timeout');

            // Driver was NEVER called and dailyLimit(1) was NOT consumed
            $this->assertCount(0, $fake->recordedOutlierInvestigations());

            $this->postJson('/orders-to-inv/ai/investigate', ['state' => []])
                ->assertOk()
                ->assertJsonPath('status', 'clean');
            $this->assertCount(1, $fake->recordedOutlierInvestigations());
        } finally {
            // Ensure no lingering hook if supported by Connection
            $throwNext = false;
        }
    }

    public function test_caching_isolates_actor_and_canonical_state_auto_invalidates_on_data_mutation_and_enforces_daily_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'order_number' => "CACHE-{$i}",
                'status' => $i === 5 ? 'refunded' : 'paid',
                'amount_cents' => $i * 1000,
                'currency' => 'USD',
            ]);
        }

        Route::table('/orders-cache-inv', OutlierQuotaAndCacheOrdersTable::class)->name('orders.cache_inv');

        $fake = Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Cached finding.',
            'cards' => [[
                'category' => 'category_skew',
                'severity' => 'info',
                'title' => 'Refunded row',
                'explanation' => 'Single refunded row.',
                'column_keys' => ['status'],
                'metric_badge' => '1 row',
                'estimated_row_count' => 1,
                'confidence' => 0.9,
                'patch' => ['filters' => ['status' => 'refunded']],
            ]],
        ]);

        $actorA = new GenericUser(['id' => 101]);
        $actorB = new GenericUser(['id' => 102]);

        Event::fake([TableAiQueryExecuted::class]);

        // Call #1 by Actor A
        $res1 = $this->actingAs($actorA)->postJson('/orders-cache-inv/ai/investigate', [
            'state' => [
                'filters' => ['currency' => 'USD', 'status' => 'paid'],
                'now' => '2026-12-09T01:00:00Z',
                'page' => 1,
            ],
            'prompt' => 'Check status',
        ])->assertOk();
        $res1->assertJsonPath('cached', false);
        $this->assertCount(1, $fake->recordedOutlierInvestigations());

        // Call #2 by Actor A with reordered filter keys, different now & page -> CACHE HIT (does NOT consume dailyLimit(1)!)
        $res2 = $this->actingAs($actorA)->postJson('/orders-cache-inv/ai/investigate', [
            'state' => [
                'filters' => ['status' => 'paid', 'currency' => 'USD'],
                'now' => '2026-12-09T05:00:00Z',
                'page' => 4,
            ],
            'prompt' => 'Check status',
        ])->assertOk();
        $res2->assertJsonPath('cached', true);
        $this->assertCount(1, $fake->recordedOutlierInvestigations());

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'outlier_investigation' && $e->cacheHit === true);

        // Mutate underlying DB row -> profile.fingerprint() changes -> cache auto-invalidates -> hits dailyLimit(1) for Actor A!
        Order::where('order_number', 'CACHE-1')->update(['amount_cents' => 999999]);
        $this->actingAs($actorA)->postJson('/orders-cache-inv/ai/investigate', [
            'state' => [
                'filters' => ['currency' => 'USD', 'status' => 'paid'],
            ],
            'prompt' => 'Check status',
        ])->assertStatus(429)->assertJsonPath('code', 'ai_rate_limited');

        // Different Actor B has isolated cache & quota -> misses Actor A's cache & runs cleanly
        $resB = $this->actingAs($actorB)->postJson('/orders-cache-inv/ai/investigate', [
            'state' => [
                'filters' => ['currency' => 'USD', 'status' => 'paid'],
            ],
            'prompt' => 'Check status',
        ])->assertOk();
        $resB->assertJsonPath('cached', false);
        $this->assertCount(2, $fake->recordedOutlierInvestigations());
    }

    public function test_scoped_sub_table_investigate_and_secret_scrubbed_driver_error(): void
    {
        $order1 = Order::create(['order_number' => 'SUB-1', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD']);
        $order2 = Order::create(['order_number' => 'SUB-2', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD']);

        OrderItem::create(['order_id' => $order1->id, 'sku' => 'SKU-NORMAL', 'qty' => 2]);
        OrderItem::create(['order_id' => $order1->id, 'sku' => 'SKU-SPIKE', 'qty' => 500]);
        OrderItem::create(['order_id' => $order2->id, 'sku' => 'SKU-OTHER-ORDER', 'qty' => 9999]);

        Route::table('/orders-sub-out', OutlierParentWithSubTable::class)->name('orders.sub_out');

        $fake = Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Sub-table outlier found.',
            'cards' => [[
                'category' => 'numeric_outlier',
                'severity' => 'warning',
                'title' => 'High item quantity',
                'explanation' => 'SKU qty >= 100.',
                'column_keys' => ['qty'],
                'metric_badge' => '>= 100',
                'estimated_row_count' => 1,
                'confidence' => 0.9,
                'patch' => ['filters' => ['qty' => ['min' => 100, 'max' => null]]],
            ]],
        ]);

        // Fetch row detail payload for $order1 to obtain scoped sub-table endpoint URL
        $parentRes = $this->getJson('/orders-sub-out')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');
        $detail = $this->getJson("/orders-sub-out/row/{$rowKey}/details")->assertOk();
        $investigateUrl = $detail->json('sub_tables.items.endpoints.ai_investigate');
        $this->assertIsString($investigateUrl);
        $this->assertStringContainsString('/scoped/', $investigateUrl);
        $this->assertStringContainsString('/ai/investigate', $investigateUrl);
        $this->assertTrue((bool) $detail->json('sub_tables.items.schema.capabilities.ai_outlier_investigation'));

        $subRes = $this->postJson($investigateUrl, ['state' => []])->assertOk();
        $subRes->assertJsonPath('status', 'findings')
            ->assertJsonPath('profiled_row_count', 2) // ONLY $order1's 2 items, not $order2's!
            ->assertJsonPath('cards.0.estimated_row_count', 1);

        $lastProfile = $fake->lastOutlierInvestigationRequest()?->profile;
        $this->assertNotNull($lastProfile);
        $qtyDist = $lastProfile->columns[0];
        $this->assertSame(500, $qtyDist->max); // $order2's 9999 did NOT leak!

        // Upstream driver exception returns sanitized 502 ai_driver_error without secrets
        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);
        $fake->failWith(new RuntimeException('Upstream error AIzaSecretKey999 in /srv/app/secret.php'), 'outlier_investigation');

        $err = $this->postJson($investigateUrl, ['state' => []])->assertStatus(502);
        $err->assertJsonPath('code', 'ai_driver_error');
        $this->assertStringNotContainsString('AIzaSecretKey999', json_encode($err->json(), JSON_THROW_ON_ERROR));
    }

    public function test_collection_and_query_builder_datasources_work_end_to_end_via_http(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            Order::create([
                'order_number' => "DS-{$i}",
                'status' => $i === 4 ? 'refunded' : 'paid',
                'amount_cents' => $i === 4 ? 250000 : ($i * 1000),
                'currency' => 'USD',
            ]);
        }

        Route::table('/orders-col-inv', OutlierCollectionOrdersTable::class)->name('orders.col_inv');
        Route::table('/orders-qb-inv', OutlierQueryBuilderOrdersTable::class)->name('orders.qb_inv');

        Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Spike found.',
            'cards' => [[
                'category' => 'numeric_outlier',
                'severity' => 'critical',
                'title' => 'High amount (>= $2,000)',
                'explanation' => 'One order above $2,000.',
                'column_keys' => ['amount_cents'],
                'metric_badge' => '>= $2,000 · 1 row',
                'estimated_row_count' => 1,
                'confidence' => 0.95,
                'patch' => ['filters' => ['amount' => ['min' => 2000, 'max' => null]]],
            ]],
        ]);

        foreach (['/orders-col-inv/ai/investigate', '/orders-qb-inv/ai/investigate'] as $endpoint) {
            $res = $this->postJson($endpoint, ['state' => []])->assertOk();
            $res->assertJsonPath('status', 'findings')
                ->assertJsonPath('profiled_row_count', 4)
                ->assertJsonPath('cards.0.estimated_row_count', 1)
                ->assertJsonPath('cards.0.estimated_row_count_is_exact', true);
        }
    }

    public function test_shared_attribute_on_allowed_column_is_not_falsely_blacklisted_and_distinct_virtual_table_succeeds(): void
    {
        $o1 = Order::create([
            'order_number' => 'SH-1',
            'status' => 'paid',
            'amount_cents' => 1500,
            'currency' => 'USD',
            'notes' => null,
            'metadata' => ['score' => 10],
        ]);
        $o2 = Order::create([
            'order_number' => 'SH-2',
            'status' => 'paid',
            'amount_cents' => 500000,
            'currency' => 'USD',
            'notes' => 'high value',
            'metadata' => ['score' => 95],
        ]);
        $o3 = Order::create([
            'order_number' => 'SH-3',
            'status' => 'paid',
            'amount_cents' => 2500,
            'currency' => 'USD',
            'notes' => 'normal',
            'metadata' => ['score' => 20],
        ]);

        // Add multiple items to o1 & o2 so un-deduplicated join would have 5 rows instead of 3
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SKU-1', 'qty' => 1]);
        OrderItem::create(['order_id' => $o1->id, 'sku' => 'SKU-2', 'qty' => 2]);
        OrderItem::create(['order_id' => $o2->id, 'sku' => 'SKU-3', 'qty' => 1]);
        OrderItem::create(['order_id' => $o2->id, 'sku' => 'SKU-4', 'qty' => 4]);
        OrderItem::create(['order_id' => $o3->id, 'sku' => 'SKU-5', 'qty' => 1]);

        Route::table('/orders-shared-alias-inv', OutlierSharedAliasAndDistinctTable::class)->name('orders.shared_alias_inv');

        Tabula::fakeAi()->respondWithOutlierInvestigation([
            'status' => 'findings',
            'summary' => 'Missing notes and high order total.',
            'cards' => [
                [
                    'category' => 'missing_data',
                    'severity' => 'warning',
                    'title' => 'Orders missing notes',
                    'explanation' => '1 order has empty notes.',
                    'column_keys' => ['notes'],
                    'metric_badge' => '1 row',
                    'estimated_row_count' => 1,
                    'confidence' => 0.9,
                    'patch' => [
                        'filters' => [
                            'rules' => [
                                'combinator' => 'and',
                                'rules' => [
                                    ['field' => 'notes', 'operator' => 'is_empty', 'value' => null],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'category' => 'numeric_outlier',
                    'severity' => 'critical',
                    'title' => 'High order total',
                    'explanation' => '1 order above $1,000.',
                    'column_keys' => ['order_total'],
                    'metric_badge' => '>= $1,000',
                    'estimated_row_count' => 99,
                    'confidence' => 0.95,
                    'patch' => [
                        'filters' => [
                            'amount' => ['min' => 1000, 'max' => null],
                        ],
                    ],
                ],
                [
                    'category' => 'missing_data',
                    'severity' => 'info',
                    'title' => 'Attempted excluded alias',
                    'explanation' => 'Should be dropped.',
                    'column_keys' => ['secret_excluded'],
                    'metric_badge' => '1 row',
                    'estimated_row_count' => 1,
                    'confidence' => 0.8,
                    'patch' => [
                        'filters' => [
                            'status' => 'paid',
                        ],
                    ],
                ],
            ],
        ]);

        $res = $this->postJson('/orders-shared-alias-inv/ai/investigate', ['state' => []])->assertOk();
        $res->assertJsonPath('status', 'findings')
            ->assertJsonPath('profiled_row_count', 3)
            ->assertJsonCount(2, 'cards')
            ->assertJsonPath('cards.0.id', 'inv_1')
            ->assertJsonPath('cards.0.column_keys.0', 'notes')
            ->assertJsonPath('cards.0.estimated_row_count', 1)
            ->assertJsonPath('cards.0.estimated_row_count_is_exact', true)
            ->assertJsonPath('cards.1.id', 'inv_2')
            ->assertJsonPath('cards.1.column_keys.0', 'order_total')
            ->assertJsonPath('cards.1.estimated_row_count', 1)
            ->assertJsonPath('cards.1.estimated_row_count_is_exact', true)
            ->assertJsonPath('dropped_cards', ['card_2:forbidden_column']);
    }
}

final class OutlierZeroAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class OutlierQueryWithoutInvestigationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->outlierInvestigation(false));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class OutlierOnlyInvestigationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true)->ai(
            AiConfig::make()
                ->query(false)
                ->summarize(false)
                ->importAssist(false)
                ->outlierInvestigation(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
        ];
    }
}

final class OutlierFullOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->outlierInvestigation(true)
                ->outlierMaxCards(5)
                ->maxPromptLength(200)
                ->excludeColumns(['secret_excluded']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true)->sortable(),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            BooleanColumn::make('is_priority'),
            DateColumn::make('shipped_at'),
            DateColumn::make('due_at'),
            TextColumn::make('notes'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('secret_excluded')->attribute('notes'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'refunded' => 'Refunded', 'pending' => 'Pending']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            NumberRangeFilter::make('amount')->column('amount_cents')->multiplier(100),
            QueryBuilderFilter::make('rules')->fields([
                RuleField::date('shipped_at'),
                RuleField::number('amount_cents')->multiplier(100),
            ]),
        ];
    }
}

final class OutlierCallbackAuthorizedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->outlierInvestigation(true)
                ->authorizeOutlierInvestigation(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'analyst'),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class OrdersOutlierPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiOutlierInvestigation(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class OrdersOutlierFailOpenPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }
}

final class OutlierPolicyAuthorizedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(OrdersOutlierPolicy::class)->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class OutlierFailOpenPolicyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(OrdersOutlierFailOpenPolicy::class)->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class OutlierQuotaAndCacheOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->guardrails(static fn (TableGuardrails $g) => $g->maxExecutionMs(1500))
            ->ai(
                AiConfig::make()
                    ->outlierInvestigation(true)
                    ->dailyLimit(1)
                    ->outlierCacheTtlSeconds(300)
                    ->outlierMaxExecutionMs(900),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
            TextColumn::make('status'),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'refunded' => 'Refunded']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }
}

final class OutlierSubOrderItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function filters(): array
    {
        return [
            NumberRangeFilter::make('qty'),
        ];
    }
}

final class OutlierParentWithSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail): void {
            $detail->subTable('items', OutlierSubOrderItemsTable::class);
        });
    }
}

final class OutlierCollectionOrdersTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'DS-1', 'status' => 'paid', 'amount_cents' => 1000],
            ['id' => 2, 'order_number' => 'DS-2', 'status' => 'paid', 'amount_cents' => 2000],
            ['id' => 3, 'order_number' => 'DS-3', 'status' => 'paid', 'amount_cents' => 3000],
            ['id' => 4, 'order_number' => 'DS-4', 'status' => 'refunded', 'amount_cents' => 250000],
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currency('USD')->inCents(true),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            NumberRangeFilter::make('amount')->column('amount_cents')->multiplier(100),
            SelectFilter::make('status')->options(['paid' => 'Paid', 'refunded' => 'Refunded']),
        ];
    }
}

final class OutlierQueryBuilderOrdersTable extends AbstractTable
{
    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(DB::table('orders')->whereNull('deleted_at'));
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->outlierInvestigation(true));
    }

    public function columns(): array
    {
        return (new OutlierCollectionOrdersTable)->columns();
    }

    public function filters(): array
    {
        return (new OutlierCollectionOrdersTable)->filters();
    }
}

final class OutlierSharedAliasAndDistinctTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()
            ->join('order_items', 'orders.id', '=', 'order_items.order_id')
            ->distinct();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->outlierInvestigation(true)
                ->excludeColumns(['secret_excluded']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('order_total')->attribute('amount_cents')->currency('USD')->inCents(true),
            NumberColumn::make('json_score')->jsonPath('metadata->score'),
            TextColumn::make('status'),
            TextColumn::make('notes'),
            TextColumn::make('hidden_notes')->attribute('notes')->visible(false),
            TextColumn::make('secret_excluded')->attribute('notes'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            BooleanColumn::make('is_high_value')->value(static fn (Order $o): bool => $o->amount_cents > 10000),
            NumberColumn::make('fulfillment_pct')->value(static fn (): int => 100),
            TextColumn::make('actions')->component(ActionButtonCell::make()->label('View')),
            Column::make('tags')->component(TagListCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'refunded' => 'Refunded']),
            NumberRangeFilter::make('amount')->column('amount_cents')->multiplier(100),
            QueryBuilderFilter::make('rules')->fields([
                RuleField::text('notes'),
                RuleField::number('amount_cents')->multiplier(100),
            ]),
        ];
    }
}
