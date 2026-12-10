<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Ai\TableAiService;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\TableAiDriver;
use Tabula\Details\RowDetail;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DetailPresentation;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableAiTokenUsageRecorded;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalAction;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalChain;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalFilter;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalManager;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalStage;
use Tabula\Tests\Fixtures\Approvals\FakeApprovalSupport;
use Tabula\Tests\Fixtures\Approvals\FakePendingApprovalTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAiEndpointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_zero_config_table_emits_null_ai_schema_skips_ai_services_and_returns_404(): void
    {
        Order::create(['order_number' => 'ORD-001', 'status' => 'paid', 'amount_cents' => 1500]);

        Route::table('/orders-no-ai', NoAiOrdersTable::class)->name('orders.no_ai');

        $res = $this->getJson('/orders-no-ai')->assertOk();
        $res->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('schema.capabilities.ai_import_assist', false)
            ->assertJsonPath('schema.capabilities.ai_diagnostics', false)
            ->assertJsonPath('schema.capabilities.ai_voice_input', false)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_summarize', null)
            ->assertJsonPath('endpoints.ai_import_assist', null)
            ->assertJsonPath('endpoints.ai_diagnose', null);

        $this->assertFalse($this->app->resolved(AiManager::class));
        $this->assertFalse($this->app->resolved(TableAiService::class));

        $this->postJson('/orders-no-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->postJson('/orders-no-ai/ai/summarize', ['state' => []])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->postJson('/orders-no-ai/ai/import-assist', ['import_token' => 'abc'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        $this->postJson('/orders-no-ai/ai/diagnose', ['prompt' => 'missing order'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_null_ai_driver_returns_503_and_public_embed_strips_ai_fields(): void
    {
        Order::create(['order_number' => 'ORD-E1', 'status' => 'paid', 'amount_cents' => 2500]);

        Route::table('/orders-embed-ai', FullAiOrdersTable::class)->name('orders.embed_ai');

        // Default global driver is 'null' -> 503 ai_driver_unavailable across all capabilities (zero DB queries on summarize).
        $this->postJson('/orders-embed-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'null')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'unconfigured_driver')
            ->assertJsonPath('message', "AI assistant is disabled: no AI driver is configured (active driver: 'null').")
            ->assertJsonPath('error', "AI assistant is disabled: no AI driver is configured (active driver: 'null').");

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postJson('/orders-embed-ai/ai/summarize', ['state' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'null')
            ->assertJsonPath('reason', 'unconfigured_driver');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $this->postJson('/orders-embed-ai/ai/import-assist', ['import_token' => 'tok_123'])
            ->assertStatus(404);

        $actor = new GenericUser(['id' => 77, 'role' => 'admin']);
        Storage::fake('local');
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "order_number\nORD-1\n");
        $preview = $this->actingAs($actor)->postJson('/orders-embed-ai/import/preview', ['file' => $csv])->assertOk();
        $this->actingAs($actor)->postJson('/orders-embed-ai/ai/import-assist', ['import_token' => (string) $preview->json('import_token')])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'null')
            ->assertJsonPath('reason', 'unconfigured_driver');

        // Even with fake AI active, public embed MUST strip schema.ai, capabilities.ai_*, and endpoints.ai_*.
        Tabula::fakeAi();
        $signedUrl = FullAiOrdersTable::signedEmbedUrl();

        $embed = $this->getJson($signedUrl)->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('schema.capabilities.ai_import_assist', false)
            ->assertJsonPath('schema.capabilities.ai_diagnostics', false)
            ->assertJsonPath('schema.capabilities.ai_voice_input', false)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_summarize', null)
            ->assertJsonPath('endpoints.ai_import_assist', null)
            ->assertJsonPath('endpoints.ai_diagnose', null);
    }

    public function test_route_exclusions_contract_mismatch_prompt_validation_and_sanitized_driver_errors(): void
    {
        Route::table('/orders-without-ai', FullAiOrdersTable::class)->name('orders.without_ai')->withoutAi();
        Route::table('/orders-only-query', FullAiOrdersTable::class)->name('orders.only_query')->only(['get', 'ai.query']);
        Route::table('/orders-err-ai', FullAiOrdersTable::class)->name('orders.err_ai');

        $this->assertFalse(Route::has('orders.without_ai.ai.query'));
        $this->assertFalse(Route::has('orders.without_ai.ai.diagnose'));
        $this->assertFalse(Route::has('orders.without_ai.scoped.ai.query'));
        $this->assertFalse(Route::has('orders.without_ai.scoped.ai.diagnose'));
        $this->assertTrue(Route::has('orders.only_query.ai.query'));
        $this->assertFalse(Route::has('orders.only_query.ai.summarize'));
        $this->assertFalse(Route::has('orders.only_query.ai.import_assist'));
        $this->assertFalse(Route::has('orders.only_query.ai.diagnose'));

        // Contract mismatch -> 409.
        $this->postJson('/orders-err-ai/ai/query', ['prompt' => 'paid'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $fake = Tabula::fakeAi();

        // Control-byte-only prompt -> 422 validation_failed.
        $this->postJson('/orders-err-ai/ai/query', ['prompt' => "\x00\x01   "])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        // Prompt exceeding maxPromptLength (200 on FullAiOrdersTable) -> 422 validation_failed.
        $this->postJson('/orders-err-ai/ai/query', ['prompt' => str_repeat('a', 201)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['prompt']);

        // Upstream driver failure leaks zero secrets or traces -> 502 ai_driver_error.
        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);
        $fake->failWith(new RuntimeException('Upstream error for sk-live-secret-1234567890 in /var/www/app.php:42'));

        $errRes = $this->postJson('/orders-err-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'upstream_error')
            ->assertJsonPath('message', "AI driver 'fake' encountered an error while processing your request.")
            ->assertJsonPath('error', "AI driver 'fake' encountered an error while processing your request.")
            ->assertJsonMissingPath('detail');

        $this->assertStringNotContainsString('sk-live-secret', (string) $errRes->getContent());
        $this->assertStringNotContainsString('/var/www/app.php', (string) $errRes->getContent());

        config()->set('tabula.ai.expose_error_details', true);
        $debugErrRes = $this->postJson('/orders-err-ai/ai/query', ['prompt' => 'paid orders debug'])
            ->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('reason', 'upstream_error');

        $detail = (string) $debugErrRes->json('detail');
        $this->assertNotSame('', $detail);
        $this->assertStringNotContainsString('sk-live-secret', $detail);
        $this->assertStringNotContainsString('/var/www/app.php', $detail);
        $this->assertStringContainsString('[REDACTED]', $detail);
        $this->assertStringContainsString('[path]', $detail);
    }

    public function test_query_endpoint_validates_proposals_drops_hallucinations_and_blocks_sql_injection(): void
    {
        Order::create(['order_number' => 'ORD-100', 'status' => 'paid', 'amount_cents' => 5000, 'internal_secret' => 'SECRET']);

        Route::table('/orders-query-ai', FullAiOrdersTable::class)->name('orders.query_ai');
        $fake = Tabula::fakeAi();

        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: [
                'filters' => [
                    'status' => 'paid',
                    'secret_filter' => 'SECRET',
                ],
                'sort' => [
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'internal_secret', 'direction' => 'asc'],
                ],
                'sql' => 'SELECT * FROM orders',
            ],
            explanation: 'Showing paid orders sorted by amount descending.',
            confidence: 0.94,
            usage: new AiTokenUsage(120, 45, 165, 0.0012),
        ));

        $res = $this->postJson('/orders-query-ai/ai/query', [
            'prompt' => 'Show paid orders sorted by amount',
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();

        $res->assertJsonPath('patch.filters.status', 'paid')
            ->assertJsonPath('validated_state.filters.status', 'paid')
            ->assertJsonPath('validated_state.filters.currency', 'USD')
            ->assertJsonPath('validated_state.sort.0.column', 'amount_cents')
            ->assertJsonPath('validated_state.sort.0.direction', 'desc')
            ->assertJsonPath('confidence', 0.94)
            ->assertJsonPath('cached', false);

        $dropped = $res->json('dropped_fields');
        $this->assertContains('filters.secret_filter', $dropped);
        $this->assertContains('sort.internal_secret', $dropped);
        $this->assertContains('sql', $dropped);

        $fake->assertColumnExcludedFromSchema('internal_secret');
        $fake->assertFilterExcludedFromSchema('secret_filter');

        // Driver yielding zero valid changes returns 422 ai_proposal_empty.
        $fake->respondWithQuery(new AiQueryDriverResponse(
            proposedState: ['sql' => 'DROP TABLE orders', 'filters' => ['secret_filter' => 'x']],
            explanation: 'SQL attempt',
            ambiguities: ['Could not map request'],
        ));

        $this->postJson('/orders-query-ai/ai/query', ['prompt' => 'drop table orders'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ai_proposal_empty')
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'empty_proposal')
            ->assertJsonPath('ambiguities.0', 'Could not map request');
    }

    public function test_summarize_endpoint_enforces_aggregates_only_default_and_redacted_sample_opt_in(): void
    {
        Order::create(['order_number' => 'ORD-S1', 'status' => 'paid', 'amount_cents' => 10000, 'internal_secret' => 'PII-SECRET-1']);
        Order::create(['order_number' => 'ORD-S2', 'status' => 'pending', 'amount_cents' => 2500, 'internal_secret' => 'PII-SECRET-2']);

        Route::table('/orders-sum-ai', FullAiOrdersTable::class)->name('orders.sum_ai');
        Route::table('/orders-sum-sample-ai', SampleRowAiOrdersTable::class)->name('orders.sum_sample_ai');

        $fake = Tabula::fakeAi();
        $fake->respondWithSummary(new AiSummaryDriverResponse(
            headline: '2 orders totaling $125.00',
            bullets: ['Paid orders represent 80% of volume.'],
            anomalies: [['severity' => 'warning', 'title' => 'Pending backlog', 'detail' => '1 order pending', 'metric' => '50%']],
            suggestedFollowUps: ['Show pending orders'],
        ));

        $res = $this->postJson('/orders-sum-ai/ai/summarize', [
            'state' => ['filters' => []],
            'prompt' => 'Highlight revenue anomalies',
        ])->assertOk();

        $res->assertJsonPath('headline', '2 orders totaling $125.00')
            ->assertJsonPath('based_on_row_count', 2)
            ->assertJsonPath('included_row_sample', false)
            ->assertJsonPath('cached', false);

        $fake->assertNoRowDataSent();
        $lastSummary = $fake->lastSummaryRequest();
        $this->assertNotNull($lastSummary);
        $this->assertArrayHasKey('amount_cents', $lastSummary->aggregates->summaries);
        $this->assertArrayNotHasKey('internal_secret', $lastSummary->aggregates->summaries);
        $this->assertArrayNotHasKey('by_secret', $lastSummary->aggregates->charts);

        // Invalid state rejected with 422 validation_failed.
        $this->postJson('/orders-sum-ai/ai/summarize', [
            'state' => ['filters' => ['status' => 'bogus']],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        // Opt-in row sample enforces maxRows and redaction without MaskedTextCell.
        $sampleRes = $this->postJson('/orders-sum-sample-ai/ai/summarize', [
            'state' => ['filters' => []],
        ])->assertOk();

        $sampleRes->assertJsonPath('included_row_sample', true);
        $sampleReq = $fake->lastSummaryRequest();
        $this->assertCount(1, $sampleReq->sampleRows);
        $this->assertArrayNotHasKey('internal_secret', $sampleReq->sampleRows[0]);
        $this->assertSame('[REDACTED]', $sampleReq->sampleRows[0]['order_number']);
    }

    public function test_import_assist_protects_csv_values_filters_hallucinations_and_enforces_token_isolation(): void
    {
        Storage::fake('local');

        Route::table('/orders-imp-ai', FullAiOrdersTable::class)->name('orders.imp_ai');
        Route::table('/orders-imp-other', OtherImportTable::class)->name('orders.imp_other');

        $userA = new GenericUser(['id' => 101, 'role' => 'admin']);
        $userB = new GenericUser(['id' => 202, 'role' => 'admin']);

        $csv = UploadedFile::fake()->createWithContent('orders.csv', "Ord Num,Amt Cents,State\nORD-1,500,paid\n");
        $preview = $this->actingAs($userA)->postJson('/orders-imp-ai/import/preview', ['file' => $csv])->assertOk();
        $token = (string) $preview->json('import_token');

        $fake = Tabula::fakeAi();
        $fake->respondWithImportAssist(new AiImportAssistDriverResponse(
            suggestions: [
                ['column_key' => 'status', 'suggested_header' => 'State', 'confidence' => 0.91, 'reason' => 'Synonym'],
                ['column_key' => 'hallucinated_col', 'suggested_header' => 'Ord Num', 'confidence' => 0.9, 'reason' => 'Bad key'],
                ['column_key' => 'order_number', 'suggested_header' => 'Nonexistent Header', 'confidence' => 0.85, 'reason' => 'Bad header'],
            ],
            normalizations: [
                ['column_key' => 'amount_cents', 'header' => 'Amt Cents', 'kind' => 'currency_strip', 'description' => 'Strip symbols', 'example_before' => '$5.00', 'example_after' => '500'],
                ['column_key' => 'bad_col', 'header' => 'Amt Cents', 'kind' => 'trim', 'description' => 'Drop me'],
            ],
            warnings: ['Review currency unit'],
        ));

        $assist = $this->actingAs($userA)->postJson('/orders-imp-ai/ai/import-assist', [
            'import_token' => $token,
        ])->assertOk();

        $fake->assertNoImportSampleValuesSent();
        $assist->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.column_key', 'status')
            ->assertJsonPath('suggestions.0.suggested_header', 'State')
            ->assertJsonPath('suggestions.0.source', 'ai')
            ->assertJsonCount(1, 'normalizations')
            ->assertJsonPath('normalizations.0.column_key', 'amount_cents');

        // Another actor cannot access User A's import token -> 403 unauthorized.
        $this->actingAs($userB)->postJson('/orders-imp-ai/ai/import-assist', [
            'import_token' => $token,
        ])->assertStatus(403)->assertJsonPath('code', 'unauthorized');

        // Wrong table or missing token -> 404 not_found.
        $this->actingAs($userA)->postJson('/orders-imp-other/ai/import-assist', [
            'import_token' => $token,
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');

        $this->actingAs($userA)->postJson('/orders-imp-ai/ai/import-assist', [
            'import_token' => 'missing_token_123',
        ])->assertStatus(404)->assertJsonPath('code', 'not_found');
    }

    public function test_per_capability_and_policy_authorization_enforces_403_and_filters_schema(): void
    {
        Route::table('/orders-policy-ai', PolicyAiOrdersTable::class)->name('orders.policy_ai');
        Tabula::fakeAi()->respondWithQuery(['filters' => ['status' => 'paid']]);

        $viewer = new GenericUser(['id' => 1, 'role' => 'viewer']);
        $analyst = new GenericUser(['id' => 2, 'role' => 'analyst']);

        // Viewer denied query/summarize/import_assist via policy & authorizeQuery/authorizeImport.
        $viewerPayload = $this->actingAs($viewer)->getJson('/orders-policy-ai')->assertOk();
        $viewerPayload->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('schema.capabilities.ai_import_assist', false)
            ->assertJsonPath('schema.capabilities.ai_voice_input', false)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_summarize', null);

        $this->actingAs($viewer)->postJson('/orders-policy-ai/ai/query', ['prompt' => 'paid'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $this->actingAs($viewer)->postJson('/orders-policy-ai/ai/summarize', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Analyst allowed query via policy aiQuery, denied summarize via authorizeSummarize, denied import_assist because Policy::import is false.
        $analystPayload = $this->actingAs($analyst)->getJson('/orders-policy-ai')->assertOk();
        $analystPayload->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_summarize', false)
            ->assertJsonPath('schema.capabilities.ai_import_assist', false)
            ->assertJsonPath('schema.capabilities.ai_voice_input', false)
            ->assertJsonPath('endpoints.ai_query', '/orders-policy-ai/ai/query')
            ->assertJsonPath('endpoints.ai_summarize', null)
            ->assertJsonPath('endpoints.ai_import_assist', null);

        $this->actingAs($analyst)->postJson('/orders-policy-ai/ai/query', ['prompt' => 'paid'])
            ->assertOk();

        $this->actingAs($analyst)->postJson('/orders-policy-ai/ai/import-assist', ['import_token' => 'tok'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');
    }

    public function test_daily_quota_role_cache_isolation_and_audit_events(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        Route::table('/orders-quota-ai', QuotaAndRoleOrdersTable::class)->name('orders.quota_ai');
        $fake = Tabula::fakeAi();
        $fake->respondWithQuery(static fn (AiQueryRequest $req): AiQueryDriverResponse => new AiQueryDriverResponse(
            proposedState: ['filters' => ['status' => 'paid']],
            explanation: "For {$req->prompt}",
            usage: new AiTokenUsage(50, 20, 70),
        ));

        $admin = new GenericUser(['id' => 11, 'role' => 'admin']);
        $viewer = new GenericUser(['id' => 22, 'role' => 'viewer']);

        // Request 1 (cache miss, quota 1/2).
        $first = $this->actingAs($admin)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertOk()
            ->assertJsonPath('cached', false);

        // Request 2 (identical prompt & actor -> cache hit, does NOT consume quota!).
        $this->actingAs($admin)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertOk()
            ->assertJsonPath('cached', true);

        $this->assertCount(1, $fake->recordedQueries());

        // Different role with different visible filters MUST NOT share admin's cached response!
        $viewerRes = $this->actingAs($viewer)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertOk()
            ->assertJsonPath('cached', false);
        $this->assertNotSame($first->json('schema_hash'), $viewerRes->json('schema_hash'));
        $this->assertCount(2, $fake->recordedQueries());

        // Request 3 for admin (distinct prompt, quota 2/2).
        $this->actingAs($admin)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'pending orders'])
            ->assertOk();

        // Request 4 for admin (distinct prompt -> 429 ai_rate_limited with Retry-After).
        $limited = $this->actingAs($admin)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'all orders'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'rate_limited');
        $this->assertStringContainsString("AI daily quota exceeded for 'fake'. Please retry in ", (string) $limited->json('message'));
        $this->assertSame($limited->json('message'), $limited->json('error'));
        $this->assertNotEmpty($limited->headers->get('Retry-After'));

        // Cache hit for prompt 1 still works even when daily quota is exhausted!
        $this->actingAs($admin)->postJson('/orders-quota-ai/ai/query', ['prompt' => 'paid orders'])
            ->assertOk()
            ->assertJsonPath('cached', true);

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->status === 'ok' && ! $e->cacheHit && $e->capability === 'query');
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->status === 'ok' && $e->cacheHit);
        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->status === 'rate_limited');
    }

    public function test_route_throttle_enforces_429(): void
    {
        Route::table('/orders-throttled-ai', ThrottledAiOrdersTable::class)->name('orders.throttled_ai');
        Tabula::fakeAi()->respondWithQuery(['filters' => ['status' => 'paid']]);

        $this->postJson('/orders-throttled-ai/ai/query', ['prompt' => 'p1'])->assertOk();
        $this->postJson('/orders-throttled-ai/ai/query', ['prompt' => 'p2'])->assertOk();
        $res = $this->postJson('/orders-throttled-ai/ai/query', ['prompt' => 'p3'])->assertStatus(429);
        $this->assertNotEmpty($res->headers->get('Retry-After'));
    }

    public function test_scoped_sub_table_ai_endpoints_and_custom_extend_ai_driver(): void
    {
        $order = Order::create(['order_number' => 'ORD-SUB-1', 'status' => 'paid', 'amount_cents' => 3000]);
        $order->items()->create(['sku' => 'SKU-1', 'qty' => 4]);

        Tabula::extendAiDriver('custom-test', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(
                    proposedState: ['search' => 'SKU-1'],
                    explanation: 'Custom driver search for SKU-1.',
                );
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse(
                    headline: "Total items: {$request->aggregates->totalRows}",
                    bullets: ['Scoped summary ok'],
                );
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });

        Route::table('/parent-ai-orders', ParentWithSubTableAiOrdersTable::class)->name('parent.ai_orders');

        $parentRes = $this->getJson('/parent-ai-orders')->assertOk();
        $rowKey = (string) $parentRes->json('data.0._key');

        $detail = $this->getJson("/parent-ai-orders/row/{$rowKey}/details")->assertOk();
        $subAiQuery = (string) $detail->json('sub_tables.items.endpoints.ai_query');
        $subAiSummary = (string) $detail->json('sub_tables.items.endpoints.ai_summarize');

        $this->assertStringContainsString('/scoped/', $subAiQuery);
        $this->assertStringContainsString('/ai/query', $subAiQuery);

        $this->postJson($subAiQuery, ['prompt' => 'Find SKU-1'])
            ->assertOk()
            ->assertJsonPath('validated_state.search', 'SKU-1');

        $this->postJson($subAiSummary, ['state' => []])
            ->assertOk()
            ->assertJsonPath('headline', 'Total items: 1');
    }

    public function test_gemini_driver_fails_closed_without_api_key(): void
    {
        Order::create(['order_number' => 'ORD-G0', 'status' => 'paid', 'amount_cents' => 1500]);
        Route::table('/orders-gemini-unconfigured', FullAiOrdersTable::class)->name('orders.gemini_unconfigured');

        Storage::fake('local');
        $actor = new GenericUser(['id' => 500, 'role' => 'admin']);
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "Ord Num,Amt Cents,State\nORD-1,500,paid\n");
        $preview = $this->actingAs($actor)->postJson('/orders-gemini-unconfigured/import/preview', ['file' => $csv])->assertOk();
        $importToken = (string) $preview->json('import_token');

        Http::fake();
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', '');

        $this->actingAs($actor)->postJson('/orders-gemini-unconfigured/ai/query', ['prompt' => 'paid orders'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'missing_api_key')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) is unavailable: GEMINI_API_KEY is not configured.')
            ->assertJsonPath('error', 'Gemini (gemini-3.5-flash-lite) is unavailable: GEMINI_API_KEY is not configured.');

        $this->actingAs($actor)->postJson('/orders-gemini-unconfigured/ai/summarize', ['state' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'missing_api_key');

        $this->actingAs($actor)->postJson('/orders-gemini-unconfigured/ai/import-assist', ['import_token' => $importToken])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'missing_api_key');

        Http::assertNothingSent();
    }

    public function test_gemini_driver_executes_end_to_end_via_http_fake(): void
    {
        Order::create(['order_number' => 'ORD-G1', 'status' => 'paid', 'amount_cents' => 4500, 'internal_secret' => 'SECRET-ROW']);
        Route::table('/orders-gemini-ai', FullAiOrdersTable::class)->name('orders.gemini_ai');

        Storage::fake('local');
        $actor = new GenericUser(['id' => 501, 'role' => 'admin']);
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "Ord Num,Amt Cents,State\nORD-1,500,paid\n");
        $preview = $this->actingAs($actor)->postJson('/orders-gemini-ai/import/preview', ['file' => $csv])->assertOk();
        $importToken = (string) $preview->json('import_token');

        Event::fake([TableAiQueryExecuted::class]);
        $secretKey = 'gemini-e2e-secret-key-999';
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', $secretKey);
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'proposed_state' => [
                                'filters' => ['status' => 'paid', 'secret_filter' => 'bad'],
                                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                                'sql' => 'SELECT * FROM orders',
                            ],
                            'explanation' => 'Paid orders sorted by amount.',
                            'confidence' => 0.95,
                            'ambiguities' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 40, 'totalTokenCount' => 160],
                'modelVersion' => 'gemini-3.5-flash-lite-001',
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'headline' => '1 order totaling $45.00',
                            'bullets' => ['All orders are paid.'],
                            'anomalies' => [],
                            'suggested_follow_ups' => ['Show pending orders'],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 90, 'candidatesTokenCount' => 30, 'totalTokenCount' => 120],
            ], 200)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'suggestions' => [
                                ['column_key' => 'status', 'suggested_header' => 'State', 'confidence' => 0.93, 'reason' => 'Synonym match'],
                                ['column_key' => 'hallucinated', 'suggested_header' => 'Ord Num', 'confidence' => 0.9, 'reason' => 'Drop me'],
                            ],
                            'normalizations' => [
                                ['column_key' => 'amount_cents', 'header' => 'Amt Cents', 'kind' => 'currency_strip', 'description' => 'Strip symbols', 'example_before' => '$5.00', 'example_after' => '500'],
                            ],
                            'warnings' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 80, 'candidatesTokenCount' => 35, 'totalTokenCount' => 115],
            ], 200)
            ->push(['error' => ['message' => 'Rate limited']], 429, ['Retry-After' => '17'])
            ->push(['error' => ['message' => "Upstream error with {$secretKey}"]], 500);

        $queryRes = $this->actingAs($actor)->postJson('/orders-gemini-ai/ai/query', [
            'prompt' => 'Show paid orders by amount',
        ])->assertOk();

        $queryRes->assertJsonPath('validated_state.filters.status', 'paid')
            ->assertJsonPath('validated_state.sort.0.column', 'amount_cents')
            ->assertJsonPath('explanation', 'Paid orders sorted by amount.');

        $this->assertContains('filters.secret_filter', $queryRes->json('dropped_fields'));
        $this->assertContains('sql', $queryRes->json('dropped_fields'));

        $summaryRes = $this->actingAs($actor)->postJson('/orders-gemini-ai/ai/summarize', [
            'state' => [],
        ])->assertOk();

        $summaryRes->assertJsonPath('headline', '1 order totaling $45.00')
            ->assertJsonPath('based_on_row_count', 1)
            ->assertJsonPath('included_row_sample', false);

        $importRes = $this->actingAs($actor)->postJson('/orders-gemini-ai/ai/import-assist', [
            'import_token' => $importToken,
        ])->assertOk();

        $importRes->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.column_key', 'status')
            ->assertJsonPath('suggestions.0.suggested_header', 'State')
            ->assertJsonCount(1, 'normalizations');

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->driver === 'gemini'
            && $e->capability === 'query'
            && $e->status === 'ok'
            && $e->usage?->inputTokens === 120
            && $e->usage->outputTokens === 40
            && $e->usage->totalTokens === 160);

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->driver === 'gemini'
            && $e->capability === 'summarize'
            && $e->status === 'ok'
            && $e->usage?->totalTokens === 120);

        Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->driver === 'gemini'
            && $e->capability === 'import_assist'
            && $e->status === 'ok'
            && $e->usage?->totalTokens === 115);

        // 3. Upstream 429 -> 429 ai_rate_limited with Retry-After, upstream 500 -> 502 with secret scrubbed and detail gated.
        $rateLimited = $this->actingAs($actor)->postJson('/orders-gemini-ai/ai/query', [
            'prompt' => 'different prompt triggers upstream 429',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'rate_limited')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry in 17s.')
            ->assertJsonPath('retry_after', 17);
        $this->assertSame('17', $rateLimited->headers->get('Retry-After'));

        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);

        $errorRes = $this->actingAs($actor)->postJson('/orders-gemini-ai/ai/query', [
            'prompt' => 'another prompt triggers upstream 500',
        ])->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'upstream_error')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) returned HTTP 500.')
            ->assertJsonPath('error', 'Gemini (gemini-3.5-flash-lite) returned HTTP 500.')
            ->assertJsonMissingPath('detail');

        $this->assertStringNotContainsString($secretKey, (string) $errorRes->getContent());
    }

    public function test_structured_ai_error_diagnostics_and_debug_detail_gating_across_endpoints(): void
    {
        Order::create(['order_number' => 'ORD-DIAG', 'status' => 'paid', 'amount_cents' => 2200]);
        Route::table('/orders-diag-ai', FullAiOrdersTable::class)->name('orders.diag_ai');

        $actor = new GenericUser(['id' => 610, 'role' => 'admin']);
        Storage::fake('local');
        $csv = UploadedFile::fake()->createWithContent('orders.csv', "Ord Num,Amt Cents,State\nORD-1,500,paid\n");
        $preview = $this->actingAs($actor)->postJson('/orders-diag-ai/import/preview', ['file' => $csv])->assertOk();
        $importToken = (string) $preview->json('import_token');

        config()->set('app.debug', false);
        config()->set('tabula.ai.expose_error_details', false);

        // Unconfigured unknown driver -> 503 unconfigured_driver with requested driver name.
        config()->set('tabula.ai.driver', 'unknown-provider');
        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'paid'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('provider', 'unknown-provider')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'unconfigured_driver')
            ->assertJsonPath('message', "AI assistant is disabled: no AI driver is configured (active driver: 'unknown-provider').");

        // Gemini structured HTTP & transport diagnostics across query, summarize, and import-assist.
        $secretKey = 'gemini-diag-secret-999';
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', $secretKey);
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('tabula.ai.drivers.gemini.timeout_seconds', 12);

        Http::fakeSequence()
            ->push([
                'error' => [
                    'status' => 'PERMISSION_DENIED',
                    'message' => 'Prepayment credits exhausted.',
                    'details' => [['reason' => 'BILLING_DISABLED']],
                ],
            ], 403)
            ->push(['error' => ['message' => "Invalid key {$secretKey}"]], 401)
            ->push(['error' => ['status' => 'NOT_FOUND', 'message' => 'Model not found']], 404)
            ->push(['error' => ['message' => 'Too many requests']], 429)
            ->push([
                'candidates' => [[
                    'finishReason' => 'SAFETY',
                    'content' => ['parts' => [['text' => '{}']]],
                ]],
            ], 200)
            ->push('not-json', 200)
            ->push(['error' => ['message' => "Server error leaking {$secretKey}"]], 500);

        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'diag billing'])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'billing_depleted')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.')
            ->assertJsonMissingPath('detail');

        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/summarize', ['state' => []])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'auth_failed')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) authentication failed: verify GEMINI_API_KEY and API permissions.')
            ->assertJsonMissingPath('detail');

        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/import-assist', ['import_token' => $importToken])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'model_not_found')
            ->assertJsonPath('message', "Gemini model 'gemini-3.5-flash-lite' was not found or is not available for this API key.")
            ->assertJsonMissingPath('detail');

        $rateRes = $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'diag rate limit'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'rate_limited')
            ->assertJsonPath('retry_after', 60)
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) rate limit exceeded. Please retry shortly.');
        $this->assertSame('60', $rateRes->headers->get('Retry-After'));

        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'diag safety'])
            ->assertStatus(502)
            ->assertJsonPath('reason', 'safety_blocked')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) blocked the response (SAFETY).');

        $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'diag invalid json'])
            ->assertStatus(502)
            ->assertJsonPath('reason', 'invalid_response')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) returned an invalid structured response.');

        // When app.debug is true, scrubbed detail is emitted without leaking secretKey.
        config()->set('app.debug', true);
        $debugUpstream = $this->actingAs($actor)->postJson('/orders-diag-ai/ai/query', ['prompt' => 'diag debug upstream'])
            ->assertStatus(502)
            ->assertJsonPath('reason', 'upstream_error')
            ->assertJsonPath('message', 'Gemini (gemini-3.5-flash-lite) returned HTTP 500.');

        $this->assertStringNotContainsString($secretKey, (string) $debugUpstream->getContent());
        $this->assertStringContainsString('[REDACTED]', (string) $debugUpstream->json('detail'));

        // Generic Throwable on summarize/import-assist preserves provider/model/reason=upstream_error and scrubs detail.
        $fake = Tabula::fakeAi();
        $fake->failWith(new RuntimeException("Crash with {$secretKey} at /srv/app/Runner.php:19 Stack trace: #0 /srv/app/x.php"));
        config()->set('tabula.ai.driver', 'fake');

        $sumErr = $this->actingAs($actor)->postJson('/orders-diag-ai/ai/summarize', ['state' => []])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'upstream_error')
            ->assertJsonPath('message', "AI driver 'fake' encountered an error while processing your request.");
        $this->assertStringNotContainsString('/srv/app/Runner.php', (string) $sumErr->getContent());
        $this->assertStringNotContainsString('Stack trace', (string) $sumErr->getContent());
        $this->assertStringContainsString('[path]', (string) $sumErr->json('detail'));

        $impErr = $this->actingAs($actor)->postJson('/orders-diag-ai/ai/import-assist', ['import_token' => $importToken])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'fake')
            ->assertJsonPath('model', null)
            ->assertJsonPath('reason', 'upstream_error');
        $this->assertStringContainsString('[path]', (string) $impErr->json('detail'));
    }

    public function test_gemini_timeout_endpoint_returns_structured_502_diagnostic(): void
    {
        Route::table('/orders-timeout-ai', FullAiOrdersTable::class)->name('orders.timeout_ai');
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', 'secret-timeout-key');
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('tabula.ai.drivers.gemini.timeout_seconds', 12);

        Http::fake([
            '*' => static function (): never {
                throw new ConnectionException('cURL error 28: Operation timed out after 12000 milliseconds');
            },
        ]);

        $this->postJson('/orders-timeout-ai/ai/query', ['prompt' => 'diag timeout'])
            ->assertStatus(502)
            ->assertJsonPath('code', 'ai_driver_error')
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'timeout')
            ->assertJsonPath('message', 'Could not reach Gemini (gemini-3.5-flash-lite): request timed out after 12s.');

        // TableAiService::resolveDriverModel('gemini') falls back to 'gemini-3.5-flash-lite' when model config is blank.
        $failingGemini = Tabula::fakeAi();
        $failingGemini->failWith(new RuntimeException('Empty model fallback test'));
        Tabula::extendAiDriver('gemini', static fn (): TableAiDriver => $failingGemini);
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.model', '');

        $this->postJson('/orders-timeout-ai/ai/query', ['prompt' => 'fallback model check'])
            ->assertStatus(502)
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-3.5-flash-lite')
            ->assertJsonPath('reason', 'upstream_error');
    }

    public function test_diagnostics_endpoint_gating_policy_validation_unsupported_driver_scoped_and_gemini_intent(): void
    {
        $order = Order::create(['order_number' => 'ORD-D-1', 'status' => 'paid', 'amount_cents' => 2500]);
        $order->items()->create(['sku' => 'SKU-DIAG-1', 'qty' => 2]);

        Route::table('/orders-diag-only', DiagnosticsOnlyOrdersTable::class)->name('orders.diag_only');
        Route::table('/orders-diag-policy', DiagnosticsPolicyOrdersTable::class)->name('orders.diag_policy');
        Route::table('/parent-diag-sub', ParentWithDiagnosticsSubTable::class)->name('parent.diag_sub');

        // 1. Diagnostics-only table (query=false, diagnostics=true) emits non-null schema.ai with diagnostics=true.
        $payload = $this->getJson('/orders-diag-only')->assertOk();
        $payload->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_diagnostics', true)
            ->assertJsonPath('schema.ai.query', false)
            ->assertJsonPath('schema.ai.diagnostics', true)
            ->assertJsonPath('endpoints.ai_query', null)
            ->assertJsonPath('endpoints.ai_diagnose', '/orders-diag-only/ai/diagnose');

        // 2. Contract mismatch -> 409; empty input -> 422; prototype pollution -> 422; maxRowKeys overflow -> 422.
        $this->postJson('/orders-diag-only/ai/diagnose', ['prompt' => 'missing'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $this->postJson('/orders-diag-only/ai/diagnose', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->postJson('/orders-diag-only/ai/diagnose', [
            'mode' => 'missing_record',
            'state' => ['__proto__' => ['polluted' => true]],
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-D-1']],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->postJson('/orders-diag-only/ai/diagnose', [
            'mode' => 'action_eligibility',
            'row_keys' => ['tb1_a', 'tb1_b', 'tb1_c'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['row_keys']);

        // 3. Policy enforcement + fail-open when aiDiagnostics is omitted on policy object.
        $guest = new GenericUser(['id' => 1, 'role' => 'guest']);
        $analyst = new GenericUser(['id' => 2, 'role' => 'analyst']);

        $this->actingAs($guest)->getJson('/orders-diag-policy')
            ->assertOk()
            ->assertJsonPath('schema.capabilities.ai_diagnostics', false)
            ->assertJsonPath('endpoints.ai_diagnose', null);

        $this->actingAs($guest)->postJson('/orders-diag-policy/ai/diagnose', [
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-D-1']],
        ])->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $this->actingAs($analyst)->postJson('/orders-diag-policy/ai/diagnose', [
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-D-1']],
        ])->assertOk()
            ->assertJsonPath('status', 'already_visible');

        // Policy without aiDiagnostics method fails open matching aiQuery/aiSummarize convention.
        Route::table('/orders-diag-failopen', DiagnosticsFailOpenPolicyTable::class)->name('orders.diag_failopen');
        $this->actingAs($guest)->postJson('/orders-diag-failopen/ai/diagnose', [
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-D-1']],
        ])->assertOk()->assertJsonPath('status', 'already_visible');

        // 4. NullAiDriver on NL prompt throws 503 unsupported_capability, while direct lookup works!
        config()->set('tabula.ai.driver', 'null');
        $this->postJson('/orders-diag-only/ai/diagnose', [
            'prompt' => 'Why is ORD-D-1 missing?',
        ])->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');

        // 5. Custom TableAiDriver that does NOT implement DiagnosticsAiDriver -> 503 on NL prompt, 200 on direct lookup + scoped route!
        Tabula::extendAiDriver('legacy-no-diag', static fn (): TableAiDriver => new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse([], 'noop');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('noop', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        });

        $parentPayload = $this->getJson('/parent-diag-sub')->assertOk();
        $parentKey = (string) $parentPayload->json('data.0._key');
        $detailPayload = $this->getJson("/parent-diag-sub/row/{$parentKey}/details")->assertOk();
        $scopedDiagnoseUrl = (string) $detailPayload->json('sub_tables.items.endpoints.ai_diagnose');
        $this->assertStringContainsString('/scoped/', $scopedDiagnoseUrl);
        $this->assertStringContainsString('/ai/diagnose', $scopedDiagnoseUrl);

        $this->postJson($scopedDiagnoseUrl, ['prompt' => 'Why is SKU-DIAG-1 missing?'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');

        $this->postJson($scopedDiagnoseUrl, [
            'lookup' => [['column' => 'sku', 'operator' => 'eq', 'value' => 'SKU-DIAG-1']],
        ])->assertOk()->assertJsonPath('status', 'already_visible');

        // 6. GeminiAiDriver::extractDiagnosticIntent end-to-end with Http::fake and zero API key leak on error.
        $secretKey = 'gemini-diag-intent-key-xyz';
        config()->set('tabula.ai.driver', 'gemini');
        config()->set('tabula.ai.drivers.gemini.api_key', $secretKey);
        config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'mode' => 'missing_record',
                            'lookup' => [
                                ['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-D-1'],
                            ],
                            'action_key' => null,
                            'action_scope' => null,
                            'confidence' => 0.96,
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 45, 'candidatesTokenCount' => 20, 'totalTokenCount' => 65],
            ], 200)
            ->push(['error' => ['message' => "Fail {$secretKey}"]], 500);

        $gemOk = $this->postJson('/orders-diag-only/ai/diagnose', [
            'prompt' => 'Why is ORD-D-1 missing from paid orders?',
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertOk();

        $gemOk->assertJsonPath('status', 'blocked')
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('blockers.0.category', 'filter');

        $gemErr = $this->postJson('/orders-diag-only/ai/diagnose', [
            'prompt' => 'Another diagnostic prompt',
        ])->assertStatus(502)->assertJsonPath('code', 'ai_driver_error');

        $this->assertStringNotContainsString($secretKey, (string) $gemErr->getContent());
    }

    public function test_voice_input_opt_in_emits_schema_flags_and_is_stripped_in_public_embed(): void
    {
        Order::create(['order_number' => 'ORD-V1', 'status' => 'paid', 'amount_cents' => 3200]);

        Route::table('/orders-voice-ai', VoiceAiOrdersTable::class)->name('orders.voice_ai');
        Tabula::fakeAi();

        $res = $this->getJson('/orders-voice-ai')->assertOk();
        $res->assertJsonPath('schema.capabilities.ai_query', true)
            ->assertJsonPath('schema.capabilities.ai_voice_input', true)
            ->assertJsonPath('schema.ai.voice_input', true)
            ->assertJsonPath('schema.ai.voice_auto_submit_to_preview', true)
            ->assertJsonPath('schema.ai.voice_max_duration_seconds', 45);

        $embed = $this->getJson(VoiceAiOrdersTable::signedEmbedUrl())->assertOk();
        $embed->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_query', false)
            ->assertJsonPath('schema.capabilities.ai_voice_input', false)
            ->assertJsonPath('endpoints.ai_query', null);
    }

    public function test_merged_all_eight_ai_features_wire_envelope_budget_metering_and_zero_llm_parity(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        TablePayloadSerializer::flushRequestCache();
        AllMergedAiFixtures::reset();

        try {
            $order = Order::create([
                'order_number' => 'ORD-M1',
                'status' => 'pending',
                'amount_cents' => 150000,
                'currency' => 'USD',
            ]);
            OrderItem::create(['order_id' => $order->id, 'sku' => 'MERGED-SKU-1', 'qty' => 2]);

            $chain = FakeApprovalChain::make('merged_chain')
                ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
            AllMergedAiFixtures::$chain = $chain;

            FakeApprovalSupport::seedPendingDbRequest($order, 'merged_chain', 'finance', [
                'stage_due_at' => CarbonImmutable::now('UTC')->subHours(2)->toDateTimeString(),
            ]);
            FakeApprovalSupport::activate(
                new FakeApprovalManager,
                static fn ($t, $c, $ai, $req, $action): bool => $action->isAiCallable(),
            );

            $fake = Tabula::fakeAi();
            $budgetStore = Tabula::fakeAiTokenBudgetStore();
            Event::fake([TableAiQueryExecuted::class, TableAiTokenUsageRecorded::class]);

            Route::table('/orders-all-merged', AllMergedFeaturesOrdersTable::class)->name('orders.all_merged');

            $actorA = new GenericUser(['id' => 801, 'role' => 'admin']);
            $actorB = new GenericUser(['id' => 802, 'role' => 'admin']);

            // 1. Wire payload emits all 10 capabilities, all 8 endpoints, and strips all of them on public embed.
            $payload = $this->actingAs($actorA)->getJson('/orders-all-merged')->assertOk();
            foreach ([
                'ai_query',
                'ai_summarize',
                'ai_import_assist',
                'ai_row_drill_down',
                'ai_approval_triage',
                'ai_diagnostics',
                'ai_chart_composer',
                'ai_copyable_brief',
                'ai_voice_input',
                'ai_prompt_library',
            ] as $cap) {
                $payload->assertJsonPath("schema.capabilities.{$cap}", true);
            }
            foreach ([
                'ai_query',
                'ai_chart_resolve',
                'ai_summarize',
                'ai_import_assist',
                'ai_approval_triage',
                'ai_diagnose',
                'ai_prompts',
                'ai_prompt_item',
            ] as $ep) {
                $this->assertNotNull($payload->json("endpoints.{$ep}"), "Expected endpoint [{$ep}] to be non-null.");
            }
            $payload->assertJsonPath('schema.ai.brief_title', 'Ops Brief')
                ->assertJsonPath('schema.ai.voice_max_duration_seconds', 45)
                ->assertJsonPath('schema.ai.prompt_library.code_prompt_count', 1)
                ->assertJsonPath('schema.ai.chart_composer', true)
                ->assertJsonPath('schema.ai.diagnostics', true)
                ->assertJsonPath('schema.ai.approval_triage', true)
                ->assertJsonPath('schema.ai.row_drill_down.enabled', true);

            $embed = $this->getJson(AllMergedFeaturesOrdersTable::signedEmbedUrl())->assertOk();
            $embed->assertJsonPath('schema.ai', null);
            foreach ([
                'ai_query',
                'ai_summarize',
                'ai_import_assist',
                'ai_row_drill_down',
                'ai_approval_triage',
                'ai_diagnostics',
                'ai_chart_composer',
                'ai_copyable_brief',
                'ai_voice_input',
                'ai_prompt_library',
            ] as $cap) {
                $embed->assertJsonPath("schema.capabilities.{$cap}", false);
            }
            foreach ([
                'ai_query',
                'ai_chart_resolve',
                'ai_summarize',
                'ai_import_assist',
                'ai_approval_triage',
                'ai_diagnose',
                'ai_prompts',
                'ai_prompt_item',
            ] as $ep) {
                $embed->assertJsonPath("endpoints.{$ep}", null);
            }

            // 2. Query combining prompt library (FEAT-31) + row drill-down (FEAT-26) + chart composer (FEAT-32) + token budget (FEAT-35).
            $fake->respondWithQuery([
                'proposed_state' => ['filters' => ['status' => 'pending']],
                'row_drill_down' => [
                    'action' => 'both',
                    'filter_state' => ['status' => 'pending'],
                    'detail_tab' => 'overview',
                    'target_linked_tables' => ['invoices'],
                ],
                'chart_proposal' => [
                    'chart_type' => 'bar',
                    'x_column' => 'status',
                    'aggregate' => 'count',
                    'title' => 'Pending Orders',
                ],
                'explanation' => 'Focused pending order with chart.',
                'usage' => ['input_tokens' => 200, 'output_tokens' => 100, 'total_tokens' => 300],
            ]);

            $queryRes = $this->actingAs($actorA)->postJson('/orders-all-merged/ai/query', [
                'template_id' => 'code:tpl_status',
                'template_params' => ['status' => 'pending'],
                'linked_tables' => ['invoices'],
            ])->assertOk();
            $queryRes->assertJsonPath('patch.filters.status', 'pending')
                ->assertJsonPath('row_drill_down.matched', true)
                ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-M1')
                ->assertJsonPath('chart_proposal.title', 'Pending Orders')
                ->assertJsonPath('chart_preview.series.points.0.key', 'pending')
                ->assertJsonPath('chart_preview.series.points.0.value', 1);

            Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'query'
                && $e->promptTemplateId === 'code:tpl_status'
                && $e->usage?->totalTokens === 300);

            // 3. Approval triage (FEAT-27) meters array-shaped usage (2700 tokens -> 3000/3000) and fast-fails next uncached call with 0 SQL queries.
            $fake->respondWithApprovalTriage([
                'headline' => '1 pending approval',
                'bullets' => ['ORD-M1 awaiting review'],
                'usage' => ['input_tokens' => 2000, 'output_tokens' => 700, 'total_tokens' => 2700],
            ]);

            $this->actingAs($actorA)->postJson('/orders-all-merged/ai/approval-triage', [
                'prompt' => 'Triage my queue',
            ])->assertOk()->assertJsonPath('headline', '1 pending approval');

            Event::assertDispatched(TableAiQueryExecuted::class, static fn (TableAiQueryExecuted $e): bool => $e->capability === 'approval_triage'
                && $e->usage?->totalTokens === 2700);

            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($actorA)->postJson('/orders-all-merged/ai/approval-triage', [
                'prompt' => 'Triage again',
            ])->assertStatus(429)
                ->assertJsonPath('code', 'ai_token_budget_exceeded')
                ->assertJsonPath('scope', 'user_daily');
            $this->assertSame([], DB::getQueryLog());
            DB::disableQueryLog();

            // 4. Diagnostics (FEAT-28): 0-LLM lookup still succeeds when budget exhausted; NL prompt blocks pre-flight; fresh actor meters NL usage.
            $this->actingAs($actorA)->postJson('/orders-all-merged/ai/diagnose', [
                'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-M1']],
            ])->assertOk()
                ->assertJsonPath('status', 'already_visible')
                ->assertJsonPath('used_ai', false);

            $this->actingAs($actorA)->postJson('/orders-all-merged/ai/diagnose', [
                'prompt' => 'Why is ORD-M1 missing?',
            ])->assertStatus(429)
                ->assertJsonPath('code', 'ai_token_budget_exceeded')
                ->assertJsonPath('scope', 'user_daily');

            $fake->respondWithDiagnostics([
                'mode' => 'missing_record',
                'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-M1']],
                'usage' => ['input_tokens' => 80, 'output_tokens' => 20, 'total_tokens' => 100],
            ]);

            $this->actingAs($actorB)->postJson('/orders-all-merged/ai/diagnose', [
                'prompt' => 'Why is ORD-M1 missing?',
            ])->assertOk()->assertJsonPath('used_ai', true);

            Event::assertDispatched(TableAiTokenUsageRecorded::class, static fn (TableAiTokenUsageRecorded $e): bool => $e->capability === 'diagnostics'
                && $e->billableTokens === 100
                && $e->actorId === 'user:802');
            $this->assertSame(0, $budgetStore->activeReservationsCount());
        } finally {
            DB::disableQueryLog();
            CarbonImmutable::setTestNow();
            AiApprovalBridge::resetForTesting();
            TablePayloadSerializer::flushRequestCache();
            AllMergedAiFixtures::reset();
        }
    }

    public function test_gemini_driver_end_to_end_simplifies_merged_schema_and_recovers_from_http_400_state_explosion(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
        FakeApprovalSupport::migrateApprovalTables();
        AiApprovalBridge::resetForTesting();
        TablePayloadSerializer::flushRequestCache();
        AllMergedAiFixtures::reset();

        try {
            $order = Order::create([
                'order_number' => 'ORD-GEM-1',
                'status' => 'pending',
                'amount_cents' => 150000,
                'currency' => 'USD',
            ]);

            $chain = FakeApprovalChain::make('merged_chain')
                ->stages([FakeApprovalStage::make('finance', 'Finance')->authorize(static fn (): bool => true)]);
            AllMergedAiFixtures::$chain = $chain;
            FakeApprovalSupport::seedPendingDbRequest($order, 'merged_chain', 'finance');
            FakeApprovalSupport::activate(
                new FakeApprovalManager,
                static fn ($t, $c, $ai, $req, $action): bool => $action->isAiCallable(),
            );

            $secretKey = 'secret-merged-gemini-e2e-key';
            config()->set('tabula.ai.driver', 'gemini');
            config()->set('tabula.ai.drivers.gemini.api_key', $secretKey);
            config()->set('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite');

            $budgetStore = Tabula::fakeAiTokenBudgetStore();
            Event::fake([TableAiQueryExecuted::class, TableAiTokenUsageRecorded::class]);

            Http::fakeSequence()
                // Call 1: succeeds on simplified schema.
                ->push([
                    'modelVersion' => 'gemini-3.5-flash-lite-001',
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Focused pending order with chart.',
                                'proposed_state' => ['filters' => ['status' => 'pending']],
                                'row_drill_down' => [
                                    'action' => 'both',
                                    'filter_state' => ['status' => 'pending'],
                                    'detail_tab' => 'overview',
                                    'target_linked_tables' => ['invoices'],
                                ],
                                'chart_proposal' => [
                                    'chart_type' => 'bar',
                                    'x_column' => 'status',
                                    'aggregate' => 'count',
                                    'title' => 'Pending Orders',
                                ],
                                'confidence' => 0.94,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 60, 'totalTokenCount' => 180],
                ], 200)
                // Call 2 attempt 1: HTTP 400 schema state explosion -> triggers plain JSON fallback.
                ->push([
                    'error' => [
                        'code' => 400,
                        'status' => 'INVALID_ARGUMENT',
                        'message' => 'The specified schema produces a constraint that has too many states for serving.',
                    ],
                    'usageMetadata' => ['promptTokenCount' => 40, 'candidatesTokenCount' => 0, 'totalTokenCount' => 40],
                ], 400)
                // Call 2 attempt 2: succeeds without responseJsonSchema.
                ->push([
                    'modelVersion' => 'gemini-3.5-flash-lite-001',
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'explanation' => 'Filtered paid orders via JSON fallback.',
                                'proposed_state' => ['filters' => ['status' => 'paid']],
                                'confidence' => 0.89,
                                'ambiguities' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 110, 'candidatesTokenCount' => 50, 'totalTokenCount' => 160],
                ], 200);

            Route::table('/orders-all-merged-gemini', AllMergedFeaturesOrdersTable::class)->name('orders.all_merged_gemini');
            $actor = new GenericUser(['id' => 901, 'role' => 'admin']);

            $res1 = $this->actingAs($actor)->postJson('/orders-all-merged-gemini/ai/query', [
                'prompt' => 'Show pending orders and focus row with chart',
                'linked_tables' => ['invoices'],
            ])->assertOk();

            $res1->assertJsonPath('patch.filters.status', 'pending')
                ->assertJsonPath('row_drill_down.matched', true)
                ->assertJsonPath('row_drill_down.target.primary_label', 'ORD-GEM-1')
                ->assertJsonPath('chart_proposal.title', 'Pending Orders');

            $res2 = $this->actingAs($actor)->postJson('/orders-all-merged-gemini/ai/query', [
                'prompt' => 'Show paid orders',
            ])->assertOk();

            $res2->assertJsonPath('patch.filters.status', 'paid');

            Event::assertDispatched(TableAiTokenUsageRecorded::class, static fn (TableAiTokenUsageRecorded $e): bool => $e->capability === 'query'
                && $e->billableTokens === 200
                && $e->actorId === 'user:901');
            $this->assertSame(0, $budgetStore->activeReservationsCount());

            $recorded = Http::recorded();
            $this->assertCount(3, $recorded);

            $sentSchema1 = $recorded[0][0]->data()['generationConfig']['responseJsonSchema'] ?? [];
            $this->assertSame(['type' => 'object'], $sentSchema1['properties']['row_drill_down']['properties']['filter_state'] ?? null);
            $this->assertSame(['type' => 'array'], $sentSchema1['properties']['row_drill_down']['properties']['sort'] ?? null);
            $this->assertArrayNotHasKey('maxItems', $sentSchema1['properties']['proposed_state']['properties']['sort'] ?? []);

            $fallbackAttempt1 = $recorded[1][0]->data()['generationConfig'] ?? [];
            $fallbackAttempt2 = $recorded[2][0]->data()['generationConfig'] ?? [];
            $this->assertSame('application/json', $fallbackAttempt1['responseMimeType'] ?? null);
            $this->assertArrayHasKey('responseJsonSchema', $fallbackAttempt1);
            $this->assertSame('application/json', $fallbackAttempt2['responseMimeType'] ?? null);
            $this->assertArrayNotHasKey('responseJsonSchema', $fallbackAttempt2);
        } finally {
            DB::disableQueryLog();
            CarbonImmutable::setTestNow();
            AiApprovalBridge::resetForTesting();
            TablePayloadSerializer::flushRequestCache();
            AllMergedAiFixtures::reset();
        }
    }
}

final class NoAiOrdersTable extends AbstractTable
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

final class AllMergedAiFixtures
{
    public static ?FakeApprovalChain $chain = null;

    public static function reset(): void
    {
        self::$chain = null;
    }
}

final class AllMergedFeaturesOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->shareableSnapshots(true)
            ->ai(static function (AiConfig $ai): void {
                $ai->query(true)
                    ->summarize(true)
                    ->importAssist(true)
                    ->rowDrillDown(true)
                    ->rowDrillDownDetailTabs(['overview' => 'Overview'])
                    ->rowDrillDownLinkBus(['invoices' => 'Invoices'])
                    ->approvalTriage(true, AllMergedAiFixtures::$chain)
                    ->approvalTriageCacheTtlSeconds(0)
                    ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
                    ->diagnostics(true)
                    ->diagnosticsCacheTtlSeconds(0)
                    ->chartComposer(true)
                    ->copyableBrief(enabled: true, defaultIncludeSnapshot: true, auditCopies: true)
                    ->briefTitle('Ops Brief')
                    ->voiceInput(true, autoSubmitToPreview: false, maxDurationSeconds: 45)
                    ->promptLibrary(true)
                    ->promptLibraryStore('array')
                    ->prompts([
                        AiPromptTemplate::make('tpl_status', 'Orders by status')
                            ->template('Show {status} orders')
                            ->parameters([AiPromptParameter::string('status', 'Status')->default('pending')]),
                    ])
                    ->tokenBudget(AiTokenBudgetConfig::make()->userDaily(3000)->reserveEstimatedTokens(true, 50));
            });
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::SlideOver)
            ->detail(static function (RowDetail $detail): void {
                $detail->tabs([
                    'overview' => static fn (RowDetail $t) => $t->keyValue(['Status' => 'Pending']),
                ]);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable()->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->currencyColumn('currency')->sortable(),
        ];
    }

    public function filters(): array
    {
        $filters = [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];

        if (AllMergedAiFixtures::$chain !== null) {
            $filters[] = FakeApprovalFilter::make('approval_status')->chain(AllMergedAiFixtures::$chain);
        }

        return $filters;
    }

    public function tabs(): array
    {
        return [
            FakePendingApprovalTab::make('pending_my_approval', 'Pending My Approval')->forPendingMyApproval(true),
        ];
    }

    public function bulkActions(): array
    {
        $action = FakeApprovalAction::make('review_approval')->aiCallable(true);

        if (AllMergedAiFixtures::$chain !== null) {
            $action->chain(AllMergedAiFixtures::$chain);
        }

        return [$action];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([ImportColumn::make('order_number')]);
    }
}

final class FullAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->summarize(true)
                    ->importAssist(true)
                    ->maxPromptLength(200)
                    ->excludeFilters(['secret_filter'])
                    ->examplePrompts(['Show paid orders']),
            );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            MoneyColumn::make('amount_cents')->sortable()->summarize([Sum::make(), Count::make()]),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make())->sortable()->summarize([Count::make()]),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            SelectFilter::make('secret_filter')->options(['x' => 'X']),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('by_status')->groupBy('status'),
            ChartSeries::make('by_secret')->groupBy('internal_secret')->aggregate(Aggregate::Count),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([
            ImportColumn::make('order_number')->required(),
            ImportColumn::make('amount_cents')->rules(['integer']),
            ImportColumn::make('status')->rules(['string']),
        ]);
    }
}

final class SampleRowAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->summarize(true)
                ->allowRowSample(true, maxRows: 1)
                ->redactSampleRow(static function (array $row): array {
                    $row['order_number'] = '[REDACTED]';
                    $row['_leak'] = 'should_strip';

                    return $row;
                }),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
        ];
    }
}

final class OtherImportTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->importAssist(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([
            ImportColumn::make('order_number'),
        ]);
    }
}

final class OrdersAiPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function import(?GenericUser $user): bool
    {
        return false;
    }

    public function aiQuery(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class PolicyAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(OrdersAiPolicy::class)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->summarize(true)
                    ->importAssist(true)
                    ->authorizeSummarize(static fn (?GenericUser $user, Request $req): bool => ($user?->role ?? null) === 'admin'),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()->columns([ImportColumn::make('order_number')]);
    }
}

final class QuotaAndRoleOrdersTable extends AbstractTable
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
                ->dailyLimit(2)
                ->cacheTtlSeconds(300),
        );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            SelectFilter::make('admin_filter')->options(['a' => 'A'])->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
        ];
    }
}

final class ThrottledAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->query(true)->throttle('2,1'));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [SelectFilter::make('status')->options(['paid' => 'Paid'])];
    }
}

final class SubOrderItemsAiTable extends AbstractTable
{
    public function query(): Builder
    {
        $order = $this->context()->parent('order');

        return $order instanceof Order
            ? $order->items()->getQuery()
            : OrderItem::query()->whereRaw('1 = 0');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['sku']);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->driver('custom-test')
                ->query(true)
                ->summarize(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }
}

final class ParentWithSubTableAiOrdersTable extends AbstractTable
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
            $detail->subTable('items', SubOrderItemsAiTable::class);
        });
    }
}

final class DiagnosticsOnlyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->query(false)
                ->diagnostics(true)
                ->diagnosticsMaxRowKeys(2)
                ->diagnosticsCacheTtlSeconds(0),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }
}

final class DiagnosticsAiPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return true;
    }

    public function aiDiagnostics(?GenericUser $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class DiagnosticsFailOpenPolicyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(OrdersAiPolicy::class)
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }
}

final class DiagnosticsPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(DiagnosticsAiPolicy::class)
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }
}

final class SubOrderItemsDiagTable extends AbstractTable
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
        $config->ai(
            AiConfig::make()
                ->driver('legacy-no-diag')
                ->diagnostics(true),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku')->searchable(),
            TextColumn::make('qty'),
        ];
    }
}

final class ParentWithDiagnosticsSubTable extends AbstractTable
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
            $detail->subTable('items', SubOrderItemsDiagTable::class);
        });
    }
}

final class VoiceAiOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->ai(
                AiConfig::make()
                    ->query(true)
                    ->voiceInput(true, autoSubmitToPreview: true, maxDurationSeconds: 45),
            );
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}
