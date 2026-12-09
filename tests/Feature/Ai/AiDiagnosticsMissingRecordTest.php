<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\TableView;

final class AiDiagnosticsMissingRecordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_anti_oracle_parity_across_nonexistent_cross_tenant_before_query_and_unauthorized_soft_deleted(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-A-1', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'USD']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-BEFORE-EXCLUDED', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'ZZZ']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TENANT-B', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'USD']);
        $trashedA = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TRASHED-A', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'USD']);
        $trashedA->delete();

        Route::table('/diag-anti-oracle-no-trash', AntiOracleNoTrashOrdersTable::class)->name('diag.anti_oracle_no_trash');
        Route::table('/diag-anti-oracle-hidden-trash', AntiOracleHiddenTrashOrdersTable::class)->name('diag.anti_oracle_hidden_trash');
        Route::table('/diag-anti-oracle-excl-trash', AntiOracleExcludedTrashOrdersTable::class)->name('diag.anti_oracle_excl_trash');

        $actor = new GenericUser(['id' => 10, 'team_id' => $teamA->id]);

        $normalize = static function (array $payload): array {
            unset($payload['diagnostic_id'], $payload['generated_at'], $payload['resolved_lookup']);

            return $payload;
        };

        $nonExistent = $this->actingAs($actor)->postJson('/diag-anti-oracle-no-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-DOES-NOT-EXIST']],
        ])->assertOk()->json();

        $crossTenant = $this->actingAs($actor)->postJson('/diag-anti-oracle-no-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TENANT-B']],
        ])->assertOk()->json();

        $beforeQueryExcluded = $this->actingAs($actor)->postJson('/diag-anti-oracle-no-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-BEFORE-EXCLUDED']],
        ])->assertOk()->json();

        $trashedNoFilter = $this->actingAs($actor)->postJson('/diag-anti-oracle-no-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TRASHED-A']],
        ])->assertOk()->json();

        $trashedHiddenFilter = $this->actingAs($actor)->postJson('/diag-anti-oracle-hidden-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TRASHED-A']],
        ])->assertOk()->json();

        $trashedExcludedFilter = $this->actingAs($actor)->postJson('/diag-anti-oracle-excl-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TRASHED-A']],
        ])->assertOk()->json();

        $expectedShape = $normalize($nonExistent);

        $this->assertSame('not_found_in_scope', $expectedShape['status']);
        $this->assertSame(0, $expectedShape['matched_count']);
        $this->assertSame([], $expectedShape['blockers']);
        $this->assertSame([], $expectedShape['remediations']);
        $this->assertSame([], $expectedShape['row_diagnostics']);

        $this->assertSame($expectedShape, $normalize($crossTenant));
        $this->assertSame($expectedShape, $normalize($beforeQueryExcluded));
        $this->assertSame($expectedShape, $normalize($trashedNoFilter));
        $this->assertSame($expectedShape, $normalize($trashedHiddenFilter));
        $this->assertSame($expectedShape, $normalize($trashedExcludedFilter));
    }

    public function test_authorized_trashed_filter_diagnoses_soft_deleted_in_tenant_but_still_hides_cross_tenant(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $trashedA = Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TRASH-A', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 1500]);
        $trashedA->delete();

        $trashedB = Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TRASH-B', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 1500]);
        $trashedB->delete();

        Route::table('/diag-with-trash', MultiBlockerDiagnosticsOrdersTable::class)->name('diag.with_trash');
        $actor = new GenericUser(['id' => 11, 'team_id' => $teamA->id]);

        // In-scope trashed record blocked by trashed + active currency filter gets both blockers and verified patch!
        $inScope = $this->actingAs($actor)->postJson('/diag-with-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TRASH-A']],
            'state' => [
                'filters' => ['currency' => 'USD'],
            ],
        ])->assertOk();

        $inScope->assertJsonPath('status', 'blocked')
            ->assertJsonPath('matched_count', 1);

        $categories = array_column($inScope->json('blockers'), 'category');
        $this->assertContains('trashed', $categories);
        $this->assertContains('filter', $categories);

        $primaryRem = $inScope->json('remediations.0');
        $this->assertTrue($primaryRem['primary']);
        $this->assertTrue($primaryRem['verified']);
        $this->assertSame('with', $primaryRem['query_patch']['filters']['trashed']);
        $this->assertNull($primaryRem['query_patch']['filters']['currency']);

        // Cross-tenant soft-deleted record MUST still return opaque not_found_in_scope!
        $this->actingAs($actor)->postJson('/diag-with-trash/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-TRASH-B']],
        ])->assertOk()
            ->assertJsonPath('status', 'not_found_in_scope')
            ->assertJsonPath('matched_count', 0)
            ->assertJsonPath('blockers', []);
    }

    public function test_four_layer_masked_text_and_excluded_column_redaction(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-MASK-1',
            'status' => 'pending',
            'currency' => 'EUR',
            'amount_cents' => 2500,
            'notes' => 'CONFIDENTIAL_FLAG',
            'internal_secret' => '123-45-6789',
        ]);

        Route::table('/diag-redaction', RedactionDiagnosticsOrdersTable::class)->name('diag.redaction');
        $actor = new GenericUser(['id' => 12, 'team_id' => $teamA->id]);

        $fake = Tabula::fakeAi();
        $fake->respondWithDiagnostics([
            'mode' => 'missing_record',
            'lookup' => [
                // Driver hallucinated attempting to probe sensitive columns — must be dropped!
                ['column' => 'ssn', 'operator' => 'eq', 'value' => '123-45-6789'],
                ['column' => 'hidden_note', 'operator' => 'eq', 'value' => 'CONFIDENTIAL_FLAG'],
                ['column' => 'excluded_cost', 'operator' => 'eq', 'value' => '2500'],
            ],
        ]);

        // Layer 1 + Layer 2: NL prompt sends zero masked/hidden/excluded metadata & zero DB rows; driver attempt to probe them yields lookup_unresolved.
        $this->actingAs($actor)->postJson('/diag-redaction/ai/diagnose', [
            'mode' => 'missing_record',
            'prompt' => 'Find SSN 123-45-6789',
        ])->assertOk()
            ->assertJsonPath('status', 'lookup_unresolved')
            ->assertJsonPath('resolved_lookup', []);

        $fake->assertNoRowDataSent();
        $fake->assertColumnExcludedFromSchema('ssn');
        $fake->assertColumnExcludedFromSchema('hidden_note');
        $fake->assertColumnExcludedFromSchema('excluded_cost');

        $sentLookupKeys = array_column($fake->lastDiagnosticRequest()->lookupColumns, 'key');
        $this->assertSame(['order_number'], $sentLookupKeys);

        // Layer 2 direct lookup targeting ssn/hidden/excluded also rejected safely (0 LLM calls).
        $this->actingAs($actor)->postJson('/diag-redaction/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [
                ['column' => 'ssn', 'operator' => 'eq', 'value' => '123-45-6789'],
            ],
        ])->assertOk()
            ->assertJsonPath('status', 'lookup_unresolved');

        // Layer 3: Filter matching excluded/hidden target never leaks raw value.
        $res = $this->actingAs($actor)->postJson('/diag-redaction/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [
                ['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-MASK-1'],
            ],
            'state' => [
                'filters' => [
                    'excluded_cost' => ['min' => 5000, 'max' => null],
                    'ssn_filter' => '000-00-0000',
                ],
            ],
        ])->assertOk();

        $res->assertJsonPath('status', 'blocked');
        $json = (string) $res->getContent();
        $this->assertStringNotContainsString('123-45-6789', $json);
        $this->assertStringNotContainsString('CONFIDENTIAL_FLAG', $json);
        $this->assertStringNotContainsString('2500', $json);

        foreach ($res->json('blockers') as $blocker) {
            $this->assertTrue($blocker['redacted']);

            if ($blocker['target_key'] === 'excluded_cost') {
                $this->assertNull($blocker['actual_value']);
            } elseif ($blocker['target_key'] === 'ssn_filter') {
                $this->assertStringNotContainsString('123-45', (string) $blocker['actual_value']);
                $this->assertStringEndsWith('6789', (string) $blocker['actual_value']);
            }
        }
    }

    public function test_multi_blocker_isolation_query_builder_drilldown_date_window_and_remediation_verification(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-2026-0099',
            'status' => 'completed',
            'currency' => 'EUR',
            'amount_cents' => 14000,
            'is_priority' => false,
            'ordered_at' => CarbonImmutable::parse('2025-11-15 10:00:00', 'UTC'),
        ]);

        Route::table('/diag-multi', MultiBlockerDiagnosticsOrdersTable::class)->name('diag.multi');
        $actor = new GenericUser(['id' => 15, 'team_id' => $teamA->id]);

        $res = $this->actingAs($actor)->postJson('/diag-multi/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [
                ['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-2026-0099'],
            ],
            'state' => [
                'tab' => 'pending',
                'search' => 'ACME',
                'mode' => 'calendar',
                'date_start' => '2026-01-01',
                'date_end' => '2026-01-31',
                'filter_presets' => ['high_priority'],
                'filters' => [
                    'currency' => 'USD',
                    'qb' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'currency', 'operator' => 'equals', 'value' => 'EUR'], // passes!
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value' => 50000], // fails!
                        ],
                    ],
                ],
            ],
        ])->assertOk();

        $res->assertJsonPath('status', 'blocked')
            ->assertJsonPath('matched_count', 1)
            ->assertJsonPath('used_ai', false);

        $blockers = $res->json('blockers');
        $categories = array_column($blockers, 'category');

        $this->assertContains('tab', $categories);
        $this->assertContains('search', $categories);
        $this->assertContains('filter', $categories);
        $this->assertContains('query_builder_rule', $categories);
        $this->assertContains('filter_preset', $categories);
        $this->assertContains('date_window', $categories);

        // QueryBuilderFilter surgical drilldown isolated ONLY amount_cents rule while preserving passing currency rule!
        $qbBlocker = collect($blockers)->firstWhere('category', 'query_builder_rule');
        $this->assertSame('amount_cents', $qbBlocker['target_key']);
        $this->assertSame('14000', $qbBlocker['actual_value']);
        $this->assertFalse($qbBlocker['redacted']);

        $currencyBlocker = collect($blockers)->firstWhere('category', 'filter');
        $this->assertSame('currency', $currencyBlocker['target_key']);
        $this->assertSame('EUR', $currencyBlocker['actual_value']);

        $primary = $res->json('remediations.0');
        $this->assertTrue($primary['primary']);
        $this->assertTrue($primary['verified']);
        $this->assertSame('all', $primary['query_patch']['tab']);
        $this->assertSame('', $primary['query_patch']['search']);
        $this->assertSame('table', $primary['query_patch']['mode']);
        $this->assertCount(1, $primary['query_patch']['filters']['qb']['rules']);
        $this->assertSame('currency', $primary['query_patch']['filters']['qb']['rules'][0]['field']);

        // Verified combined state actually reveals ORD-2026-0099 when posted to GET endpoint!
        $getCheck = $this->actingAs($actor)->postJson('/diag-multi/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-2026-0099']],
            'state' => $primary['validated_state'],
        ])->assertOk();

        $getCheck->assertJsonPath('status', 'already_visible');
    }

    public function test_already_visible_ambiguous_lookup_and_short_wildcard_rejection(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'team_id' => $teamA->id,
                'order_number' => "ORD-BULK-0{$i}",
                'status' => 'pending',
                'currency' => 'USD',
                'amount_cents' => 1000 * $i,
            ]);
        }

        Route::table('/diag-edge', MultiBlockerDiagnosticsOrdersTable::class)->name('diag.edge');
        $actor = new GenericUser(['id' => 16, 'team_id' => $teamA->id]);

        // 1. Short (< 2 char) wildcard contains lookup is safely rejected.
        $this->actingAs($actor)->postJson('/diag-edge/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'contains', 'value' => 'O']],
        ])->assertOk()->assertJsonPath('status', 'lookup_unresolved');

        // 2. Broad lookup exceeding diagnosticsMaxMatches (3) stops cleanly at LIMIT + 1 with zero leaked values.
        $ambig = $this->actingAs($actor)->postJson('/diag-edge/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'starts_with', 'value' => 'ORD-BULK']],
        ])->assertOk();

        $ambig->assertJsonPath('status', 'ambiguous_lookup')
            ->assertJsonPath('blockers', [])
            ->assertJsonPath('remediations', []);
        $this->assertStringNotContainsString('ORD-BULK-01', (string) $ambig->getContent());

        // 3. Record visible on later page returns already_visible with isolate remediation patch.
        $visible = $this->actingAs($actor)->postJson('/diag-edge/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-BULK-05']],
            'state' => ['per_page' => 2, 'page' => 1],
        ])->assertOk();

        $visible->assertJsonPath('status', 'already_visible')
            ->assertJsonPath('remediations.0.query_patch.search', 'ORD-BULK-05')
            ->assertJsonPath('remediations.0.verified', true);
    }

    public function test_collection_data_source_parity_and_sql_timeout_returns_504(): void
    {
        Route::table('/diag-collection', CollectionDiagnosticsTable::class)->name('diag.collection');
        Route::table('/diag-timeout', TimeoutDiagnosticsOrdersTable::class)->name('diag.timeout');

        $colRes = $this->postJson('/diag-collection/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-COL-2']],
            'state' => [
                'tab' => 'pending',
                'filters' => ['currency' => 'USD'],
            ],
        ])->assertOk();

        $colRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('matched_count', 1);
        $colCategories = array_column($colRes->json('blockers'), 'category');
        $this->assertContains('tab', $colCategories);
        $this->assertContains('filter', $colCategories);
        $this->assertTrue($colRes->json('remediations.0.verified'));

        $this->postJson('/diag-timeout/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-1']],
        ])->assertStatus(504)
            ->assertJsonPath('code', 'query_timeout');
    }

    public function test_intent_cache_runs_live_db_probe_scoped_by_actor_daily_limit_and_audit_event(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-CACHE-1', 'status' => 'completed', 'currency' => 'EUR', 'amount_cents' => 3000]);

        Route::table('/diag-cache', CacheQuotaDiagnosticsTable::class)->name('diag.cache');
        $fake = Tabula::fakeAi();
        $fake->respondWithDiagnostics([
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CACHE-1']],
        ]);

        $actor1 = new GenericUser(['id' => 101, 'team_id' => $teamA->id]);
        $actor2 = new GenericUser(['id' => 102, 'team_id' => $teamA->id]);

        // Call 1 (NL prompt, USD filter): driver invoked once; quota decremented (1 of 2 used).
        $first = $this->actingAs($actor1)->postJson('/diag-cache/ai/diagnose', [
            'prompt' => 'Why is ORD-CACHE-1 secret value missing?',
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();

        $first->assertJsonPath('status', 'blocked')
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('cached', false);
        $this->assertCount(1, $fake->recordedDiagnostics());

        // Call 2 (Actor 1 repeats SAME prompt, now with NO currency filter):
        // Hits intent cache (cached: true, still 1 driver call!), YET live DB probe reflects already_visible!
        $second = $this->actingAs($actor1)->postJson('/diag-cache/ai/diagnose', [
            'prompt' => 'Why is ORD-CACHE-1 secret value missing?',
            'state' => ['filters' => []],
        ])->assertOk();

        $second->assertJsonPath('status', 'already_visible')
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('cached', true);
        $this->assertCount(1, $fake->recordedDiagnostics());

        // Call 3 (Actor 2 sends same prompt): must NOT share Actor 1's intent cache!
        $third = $this->actingAs($actor2)->postJson('/diag-cache/ai/diagnose', [
            'prompt' => 'Why is ORD-CACHE-1 secret value missing?',
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();

        $third->assertJsonPath('cached', false);
        $this->assertCount(2, $fake->recordedDiagnostics());

        // Direct 0-LLM lookup does NOT consume Actor 1's remaining daily quota even after 3 calls.
        $this->actingAs($actor1)->postJson('/diag-cache/ai/diagnose', [
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CACHE-1']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk()->assertJsonPath('used_ai', false);

        // Verify TableAiQueryExecuted event fired with capability: 'diagnostics' & hashed prompt (zero raw prompt/lookup leaks).
        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'diagnostics'
                && $event->promptHash !== ''
                && ! str_contains($event->promptHash, 'ORD-CACHE-1');
        });
    }

    public function test_default_filter_remediation_preserves_null_and_survives_validation(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-DEF-1',
            'status' => 'pending',
            'currency' => 'EUR',
            'is_priority' => false,
            'amount_cents' => 2000,
        ]);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-DEF-2',
            'status' => 'pending',
            'currency' => 'EUR',
            'is_priority' => true,
            'amount_cents' => 3000,
        ]);

        Route::table('/diag-default-filter', DefaultFilterDiagnosticsTable::class)->name('diag.default_filter');
        $actor = new GenericUser(['id' => 110, 'team_id' => $teamA->id]);

        // Empty state activates currency='USD', status=['pending'], is_priority=true defaults.
        // ORD-DEF-2 only fails currency='USD' (single blocker) — rem_filter_currency must NOT re-apply default('USD')!
        $singleRes = $this->actingAs($actor)->postJson('/diag-default-filter/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-DEF-2']],
            'state' => [],
        ])->assertOk();

        $singleRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('remediations.0.id', 'rem_filter_currency')
            ->assertJsonPath('remediations.0.verified', true)
            ->assertJsonPath('remediations.0.validated_state.filters.currency', null);

        // ORD-DEF-1 fails BOTH currency='USD' AND is_priority=true defaults -> rem_clear_all must keep both null & verify!
        $multiRes = $this->actingAs($actor)->postJson('/diag-default-filter/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-DEF-1']],
            'state' => [],
        ])->assertOk();

        $multiRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('remediations.0.id', 'rem_clear_all')
            ->assertJsonPath('remediations.0.verified', true)
            ->assertJsonPath('remediations.0.validated_state.filters.currency', null)
            ->assertJsonPath('remediations.0.validated_state.filters.is_priority', null);
    }

    public function test_cascading_filters_incompatible_mode_per_page_and_invalid_individual_patch_never_422(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-CASC-1',
            'status' => 'pending',
            'currency' => 'EUR',
            'notes' => 'SHARED_REGION',
            'amount_cents' => 4000,
            'ordered_at' => CarbonImmutable::parse('2025-05-15 10:00:00', 'UTC'),
        ]);

        Route::table('/diag-cascading-mode', CascadingAndModeDiagnosticsTable::class)->name('diag.cascading_mode');
        $actor = new GenericUser(['id' => 111, 'team_id' => $teamA->id]);

        // 1. Cascading SelectFilter with disabledWhenParentEmpty(): clearing parent currency='USD' while region='SHARED_REGION'
        // and city='SHARED_REGION' are active must drop dependent child filters cleanly & return HTTP 200 verified: true!
        $cascRes = $this->actingAs($actor)->postJson('/diag-cascading-mode/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CASC-1']],
            'state' => [
                'filters' => [
                    'currency' => 'USD',
                    'region' => 'SHARED_REGION',
                    'city' => 'SHARED_REGION',
                ],
            ],
        ])->assertOk();

        $cascRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('remediations.0.id', 'rem_filter_currency')
            ->assertJsonPath('remediations.0.verified', true)
            ->assertJsonPath('remediations.0.validated_state.filters.currency', null)
            ->assertJsonPath('remediations.0.validated_state.filters.region', null)
            ->assertJsonPath('remediations.0.validated_state.filters.city', null);

        // 2. Switching 'mode' => 'table' from a date-paginated GridView (per_page=12) drops incompatible per_page=12 cleanly!
        Route::table('/diag-mode-perpage', ModePerPageSwitchDiagnosticsTable::class)->name('diag.mode_perpage');
        $modeRes = $this->actingAs($actor)->postJson('/diag-mode-perpage/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CASC-1']],
            'state' => [
                'mode' => 'grid',
                'per_page' => 12,
                'date_start' => '2026-01-01',
                'date_end' => '2026-01-31',
            ],
        ])->assertOk();

        $modeRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('remediations.0.id', 'rem_date_window')
            ->assertJsonPath('remediations.0.verified', true)
            ->assertJsonPath('remediations.0.validated_state.mode', 'table')
            ->assertJsonPath('remediations.0.validated_state.per_page', 10);

        // 3. Individual patch that violates a custom non-nullable validation rule skips cleanly without throwing 422!
        Route::table('/diag-strict-patch', StrictPatchDiagnosticsTable::class)->name('diag.strict_patch');
        $strictRes = $this->actingAs($actor)->postJson('/diag-strict-patch/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CASC-1']],
            'state' => [
                'filters' => [
                    'currency' => 'USD',
                    'strict_non_nullable' => 'WRONG',
                ],
            ],
        ])->assertOk();

        $strictRes->assertJsonPath('status', 'blocked');
        $remIds = array_column($strictRes->json('remediations'), 'id');
        $this->assertNotContains('rem_filter_strict_non_nullable', $remIds);
        $this->assertContains('rem_filter_currency', $remIds);
    }

    public function test_mode1_table_authorize_many_denial_returns_opaque_not_found_in_scope(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        for ($i = 1; $i <= 4; $i++) {
            Order::create([
                'team_id' => $teamA->id,
                'order_number' => "ORD-SECRET-0{$i}",
                'status' => 'pending',
                'currency' => 'EUR',
                'amount_cents' => 1000 * $i,
            ]);
        }

        Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-OPEN-01',
            'status' => 'pending',
            'currency' => 'EUR',
            'amount_cents' => 2500,
        ]);

        Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'ORD-CROSS-01',
            'status' => 'pending',
            'currency' => 'EUR',
            'amount_cents' => 1000,
        ]);

        Route::table('/diag-mode1-authmany', Mode1AuthorizeManyDeniedOrdersTable::class)->name('diag.mode1_authmany');
        Route::table('/diag-mode1-col-authmany', Mode1CollectionAuthorizeManyTable::class)->name('diag.mode1_col_authmany');

        $actor = new GenericUser(['id' => 120, 'team_id' => $teamA->id]);

        $normalize = static function (array $payload): array {
            unset($payload['diagnostic_id'], $payload['generated_at'], $payload['resolved_lookup']);

            return $payload;
        };

        // Eloquent: missing, cross-tenant, single denied, and wildcard > maxMatches denied MUST match identically.
        $missing = $this->actingAs($actor)->postJson('/diag-mode1-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-DOES-NOT-EXIST']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk()->json();

        $cross = $this->actingAs($actor)->postJson('/diag-mode1-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-CROSS-01']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk()->json();

        $singleDenied = $this->actingAs($actor)->postJson('/diag-mode1-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-SECRET-01']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk()->json();

        $wildcardDenied = $this->actingAs($actor)->postJson('/diag-mode1-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'starts_with', 'value' => 'ORD-SECRET']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk()->json();

        $expectedShape = $normalize($missing);
        $this->assertSame('not_found_in_scope', $expectedShape['status']);
        $this->assertSame(0, $expectedShape['matched_count']);
        $this->assertSame([], $expectedShape['blockers']);
        $this->assertSame([], $expectedShape['remediations']);

        $this->assertSame($expectedShape, $normalize($cross));
        $this->assertSame($expectedShape, $normalize($singleDenied));
        $this->assertSame($expectedShape, $normalize($wildcardDenied));

        // Positive control (Eloquent): authorized record blocked by filter IS diagnosed normally.
        $openRes = $this->actingAs($actor)->postJson('/diag-mode1-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-OPEN-01']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();
        $openRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('matched_count', 1);
        $this->assertContains('filter', array_column($openRes->json('blockers'), 'category'));

        // CollectionDataSource: single denied and wildcard > maxMatches denied MUST return not_found_in_scope too.
        $colMissing = $this->actingAs($actor)->postJson('/diag-mode1-col-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-COL-MISSING']],
        ])->assertOk()->json();

        $colSingleDenied = $this->actingAs($actor)->postJson('/diag-mode1-col-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-COL-SECRET-01']],
        ])->assertOk()->json();

        $colWildcardDenied = $this->actingAs($actor)->postJson('/diag-mode1-col-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'starts_with', 'value' => 'ORD-COL-SECRET']],
        ])->assertOk()->json();

        $colExpected = $normalize($colMissing);
        $this->assertSame('not_found_in_scope', $colExpected['status']);
        $this->assertSame($colExpected, $normalize($colSingleDenied));
        $this->assertSame($colExpected, $normalize($colWildcardDenied));

        // Positive control (CollectionDataSource): authorized record blocked by filter IS diagnosed normally.
        $colOpenRes = $this->actingAs($actor)->postJson('/diag-mode1-col-authmany/ai/diagnose', [
            'mode' => 'missing_record',
            'lookup' => [['column' => 'order_number', 'operator' => 'eq', 'value' => 'ORD-COL-OPEN-01']],
            'state' => ['filters' => ['currency' => 'USD']],
        ])->assertOk();
        $colOpenRes->assertJsonPath('status', 'blocked')
            ->assertJsonPath('matched_count', 1);
        $this->assertContains('filter', array_column($colOpenRes->json('blockers'), 'category'));
    }
}

final class AntiOracleNoTrashOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $query->where('currency', '!=', 'ZZZ');
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true)->query(false));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }
}

final class AntiOracleHiddenTrashOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true)->query(false));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function filters(): array
    {
        return [TrashedFilter::make('trashed')->visible(false)];
    }
}

final class AntiOracleExcludedTrashOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true)->query(false)->excludeFilters(['trashed']));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }

    public function filters(): array
    {
        return [TrashedFilter::make('trashed')];
    }
}

final class RedactionDiagnosticsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->diagnostics(true)
                ->excludeColumns(['excluded_cost'])
                ->excludeFilters(['excluded_cost']),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('ssn')->attribute('internal_secret')->searchable()->component(MaskedTextCell::make()),
            TextColumn::make('hidden_note')->attribute('notes')->visible(false)->searchable(),
            MoneyColumn::make('excluded_cost')->attribute('amount_cents')->searchable(),
        ];
    }

    public function filters(): array
    {
        return [
            NumberRangeFilter::make('excluded_cost')->column('amount_cents'),
            SelectFilter::make('ssn_filter')->column('internal_secret')->options(['000-00-0000' => 'Zeros']),
        ];
    }
}

final class MultiBlockerDiagnosticsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([2, 10, 25])
            ->ai(
                AiConfig::make()
                    ->diagnostics(true)
                    ->diagnosticsMaxMatches(3),
            );
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()->columns(['order_number']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('currency'),
            MoneyColumn::make('amount_cents'),
            DateColumn::make('ordered_at'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All Orders')->default(),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
        ];
    }

    public function filterPresets(): array
    {
        return [
            FilterPreset::make('high_priority', 'High Priority')
                ->query(static fn (Builder $q): Builder => $q->where('is_priority', true)),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            TrashedFilter::make('trashed'),
            QueryBuilderFilter::make('qb')->fields([
                RuleField::text('currency', 'Currency'),
                RuleField::number('amount_cents', 'Amount'),
            ]),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CalendarView::make()->dateColumn('ordered_at'),
        ];
    }
}

final class CollectionDiagnosticsTable extends AbstractTable
{
    public function dataSource(): CollectionDataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'ORD-COL-1', 'status' => 'pending', 'currency' => 'USD'],
            ['id' => 2, 'order_number' => 'ORD-COL-2', 'status' => 'completed', 'currency' => 'EUR'],
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('currency'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }
}

final class TimeoutDiagnosticsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        /** @var Connection $conn */
        $conn = $query->getConnection();
        $prev = new \PDOException('canceling statement due to statement timeout', 0);

        throw new QueryException($conn->getName() ?? 'sqlite', 'select 1', [], $prev);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->guardrails(static fn (TableGuardrails $g): TableGuardrails => $g->maxExecutionMs(500))
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')->searchable()];
    }
}

final class CacheQuotaDiagnosticsTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(
            AiConfig::make()
                ->diagnostics(true)
                ->diagnosticsCacheTtlSeconds(60)
                ->dailyLimit(2),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }
}

final class DefaultFilterDiagnosticsTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR'])->default('USD'),
            SelectFilter::make('status')->multiple()->options(['pending' => 'Pending', 'completed' => 'Completed'])->default(['pending']),
            BooleanFilter::make('is_priority')->default(true),
        ];
    }
}

final class CascadingAndModeDiagnosticsTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([10, 25])
            ->defaultPerPage(10)
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
            TextColumn::make('status'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default()->viewMode('table'),
            TableTab::make('completed_grid', 'Completed Grid')->matchesValue('status', 'completed')->viewMode('grid'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            GridView::make()->itemsPerRow(3)->rowsPerPageOptions([4]),
            CalendarView::make()->dateColumn('ordered_at'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            SelectFilter::make('region')
                ->column('notes')
                ->options(['SHARED_REGION' => 'Shared', 'OTHER' => 'Other'])
                ->dependsOn('currency', static fn (Builder $q): Builder => $q)
                ->disabledWhenParentEmpty(),
            SelectFilter::make('city')
                ->column('notes')
                ->options(['SHARED_REGION' => 'Shared', 'OTHER' => 'Other'])
                ->dependsOn('region', static fn (Builder $q): Builder => $q)
                ->disabledWhenParentEmpty(),
        ];
    }
}

final class StrictPatchDiagnosticsTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
            CallbackFilter::make('strict_non_nullable')
                ->rules(['required', 'in:WRONG'])
                ->query(static fn (Builder $q, mixed $val): Builder => $q->where('order_number', (string) $val)),
        ];
    }
}

final class DatePaginatedGridView extends GridView
{
    public function isDatePaginated(): bool
    {
        return true;
    }

    public function modifyQuery(TableQueryContext $context): void
    {
        // Window bounds applied by DateWindowResolver::applyRangeToQuery().
    }

    public function schemaProps(Request $request, ?AbstractTable $table = null, ?TableConfig $config = null): array
    {
        return array_merge(parent::schemaProps($request, $table, $config), [
            'date_column' => 'ordered_at',
        ]);
    }
}

final class ModePerPageSwitchDiagnosticsTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->perPageOptions([10, 25])
            ->defaultPerPage(10)
            ->ai(AiConfig::make()->diagnostics(true));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            DateColumn::make('ordered_at'),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            DatePaginatedGridView::make()->itemsPerRow(3)->rowsPerPageOptions([4]),
        ];
    }
}

final class Mode1AuthorizeManyDeniedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamId = auth()->user()?->team_id ?? 0;

        return Order::query()->where('team_id', $teamId);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true)->diagnosticsMaxMatches(3));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        foreach ($rows as $row) {
            if ($row instanceof Order && str_starts_with($row->order_number, 'ORD-SECRET')) {
                throw new AuthorizationException('Restricted order batch.');
            }
        }
    }
}

final class Mode1CollectionAuthorizeManyTable extends AbstractTable
{
    public function dataSource(): CollectionDataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'ORD-COL-SECRET-01', 'currency' => 'EUR'],
            ['id' => 2, 'order_number' => 'ORD-COL-SECRET-02', 'currency' => 'EUR'],
            ['id' => 3, 'order_number' => 'ORD-COL-SECRET-03', 'currency' => 'EUR'],
            ['id' => 4, 'order_number' => 'ORD-COL-SECRET-04', 'currency' => 'EUR'],
            ['id' => 5, 'order_number' => 'ORD-COL-OPEN-01', 'currency' => 'EUR'],
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config->ai(AiConfig::make()->diagnostics(true)->diagnosticsMaxMatches(3));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable(),
            TextColumn::make('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
        ];
    }

    public function authorizeMany(Collection $rows, Request $request): void
    {
        foreach ($rows as $row) {
            $orderNumber = is_array($row) ? ($row['order_number'] ?? '') : '';

            if (is_string($orderNumber) && str_starts_with($orderNumber, 'ORD-COL-SECRET')) {
                throw new AuthorizationException('Restricted collection batch.');
            }
        }
    }
}
