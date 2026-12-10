<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiImpactPreviewFormattingEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        AiFormattingSchemaBuilder::flushRequestCache();
        Cache::flush();
    }

    public function test_conditional_formatting_endpoint_respects_include_impact_preview_flag_and_union_counts(): void
    {
        // 5 rows:
        // R1: status=pending, amount=500 -> matches Rule A only
        // R2: status=pending, amount=2000 -> matches Rule A AND Rule B (union overlap!)
        // R3: status=paid, amount=2000 -> matches Rule B only
        // R4: status=paid, amount=100 -> matches neither
        // R5: status=cancelled, amount=100 -> matches neither
        Order::create(['order_number' => 'O1', 'status' => 'pending', 'amount_cents' => 500]);
        Order::create(['order_number' => 'O2', 'status' => 'pending', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'O3', 'status' => 'paid', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'O4', 'status' => 'paid', 'amount_cents' => 100]);
        Order::create(['order_number' => 'O5', 'status' => 'cancelled', 'amount_cents' => 100]);

        Route::table('/ip-fmt', ImpactPreviewFormattingTable::class)->name('ip.fmt');

        $fake = Tabula::fakeAi();
        $ruleA = $this->rowRule('r_pending', 'Pending rows', 'status', 'equals', 'pending');
        $ruleB = $this->rowRule('r_high', 'High amount', 'amount_cents', 'gte', 1500);

        $fake->respondWithFormatting([
            'proposed_rules' => [$ruleA, $ruleB],
            'explanation' => 'Highlight pending or high-value orders',
        ]);

        // 1. include_impact_preview omitted/false -> key omitted and 0 scan queries.
        $selectQueries = [];
        DB::listen(static function ($q) use (&$selectQueries): void {
            if (str_contains(strtolower($q->sql), 'from "orders"')) {
                $selectQueries[] = $q->sql;
            }
        });

        $noPreviewRes = $this->postJson('/ip-fmt/ai/conditional-formatting', [
            'prompt' => 'highlight pending or high value',
            'include_impact_preview' => false,
        ])->assertOk();

        $this->assertArrayNotHasKey('impact_preview', $noPreviewRes->json());
        $this->assertSame([], $selectQueries);

        // 2. include_impact_preview: true -> union matched_count = 3 (not 2+2=4), per_rule_counts has 2 entries, total_count = 5.
        $selectQueries = [];
        $withPreviewRes = $this->postJson('/ip-fmt/ai/conditional-formatting', [
            'prompt' => 'highlight pending or high value',
            'include_impact_preview' => true,
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => []],
        ])->assertOk();

        $withPreviewRes->assertJsonPath('impact_preview.kind', 'conditional_formatting')
            ->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 3)
            ->assertJsonPath('impact_preview.total_count', 5)
            ->assertJsonPath('impact_preview.delta_vs_current', -2)
            ->assertJsonPath('impact_preview.truncated', false)
            ->assertJsonPath('impact_preview.per_rule_counts.0.key', 'r_pending')
            ->assertJsonPath('impact_preview.per_rule_counts.0.matched', 2)
            ->assertJsonPath('impact_preview.per_rule_counts.0.total', 5)
            ->assertJsonPath('impact_preview.per_rule_counts.1.key', 'r_high')
            ->assertJsonPath('impact_preview.per_rule_counts.1.matched', 2)
            ->assertJsonPath('impact_preview.per_rule_counts.1.total', 5);

        // Verify narrow column selection: selected order id + referenced columns only, not unrelated columns like internal_secret.
        $this->assertCount(1, $selectQueries);
        $this->assertStringNotContainsString('internal_secret', strtolower($selectQueries[0]));
        $this->assertStringNotContainsString('select *', strtolower($selectQueries[0]));
    }

    public function test_conditional_formatting_endpoint_evaluates_existing_and_proposed_rules_in_merge_mode(): void
    {
        Order::create(['order_number' => 'O1', 'status' => 'pending', 'amount_cents' => 500]);
        Order::create(['order_number' => 'O2', 'status' => 'pending', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'O3', 'status' => 'paid', 'amount_cents' => 2000]);
        Order::create(['order_number' => 'O4', 'status' => 'paid', 'amount_cents' => 100]);
        Order::create(['order_number' => 'O5', 'status' => 'cancelled', 'amount_cents' => 100]);

        Route::table('/ip-fmt-merge', ImpactPreviewFormattingTable::class)->name('ip.fmt_merge');

        $existingRule = $this->rowRule('r_pending', 'Pending rows', 'status', 'equals', 'pending');
        $proposedRule = $this->rowRule('r_high', 'High amount', 'amount_cents', 'gte', 1500);

        $fake = Tabula::fakeAi();
        $fake->respondWithFormatting([
            'proposed_rules' => [$proposedRule],
            'explanation' => 'Highlight high-value orders',
        ]);

        // Uncached merge mode evaluates [...existing_rules, ...proposed_rules].
        $mergeRes = $this->postJson('/ip-fmt-merge/ai/conditional-formatting', [
            'prompt' => 'highlight high value',
            'merge_mode' => 'merge',
            'existing_rules' => [$existingRule],
            'include_impact_preview' => true,
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => []],
        ])->assertOk();

        $mergeRes->assertJsonPath('cached', false)
            ->assertJsonPath('impact_preview.kind', 'conditional_formatting')
            ->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 3)
            ->assertJsonPath('impact_preview.total_count', 5)
            ->assertJsonPath('impact_preview.delta_vs_current', -2)
            ->assertJsonPath('impact_preview.per_rule_counts.0.key', 'r_pending')
            ->assertJsonPath('impact_preview.per_rule_counts.0.matched', 2)
            ->assertJsonPath('impact_preview.per_rule_counts.1.key', 'r_high')
            ->assertJsonPath('impact_preview.per_rule_counts.1.matched', 2);

        // Cache-hit merge mode also evaluates [...existing_rules, ...proposed_rules].
        $cachedMergeRes = $this->postJson('/ip-fmt-merge/ai/conditional-formatting', [
            'prompt' => 'highlight high value',
            'merge_mode' => 'merge',
            'existing_rules' => [$existingRule],
            'include_impact_preview' => true,
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => []],
        ])->assertOk();

        $cachedMergeRes->assertJsonPath('cached', true)
            ->assertJsonPath('impact_preview.matched_count', 3)
            ->assertJsonPath('impact_preview.per_rule_counts.0.key', 'r_pending')
            ->assertJsonPath('impact_preview.per_rule_counts.1.key', 'r_high');

        // Replace mode ignores existing_rules and evaluates only proposed_rules.
        $replaceRes = $this->postJson('/ip-fmt-merge/ai/conditional-formatting', [
            'prompt' => 'highlight high value',
            'merge_mode' => 'replace',
            'existing_rules' => [$existingRule],
            'include_impact_preview' => true,
            'state' => ['page' => 1, 'per_page' => 10, 'filters' => []],
        ])->assertOk();

        $replaceRes->assertJsonPath('impact_preview.matched_count', 2)
            ->assertJsonCount(1, 'impact_preview.per_rule_counts')
            ->assertJsonPath('impact_preview.per_rule_counts.0.key', 'r_high')
            ->assertJsonPath('impact_preview.per_rule_counts.0.matched', 2);
    }

    public function test_impact_preview_endpoint_scan_cap_truncation_cell_scope_json_path_and_state_filter(): void
    {
        for ($i = 1; $i <= 250; $i++) {
            Order::create([
                'order_number' => "ORD-{$i}",
                'status' => $i <= 60 ? 'pending' : 'paid',
                'amount_cents' => $i * 100,
                'metadata' => ['tier' => $i % 2 === 0 ? 'enterprise' : 'starter'],
            ]);
        }

        Route::table('/ip-fmt-capped', ImpactPreviewFormattingCappedTable::class)->name('ip.fmt_capped');

        // 1. Scan cap = 100 on 250 rows -> truncated: true, total_count: 100.
        $cellRule = [
            'id' => 'cf_cell_1',
            'name' => 'Pending status cell',
            'enabled' => true,
            'priority' => 0,
            'scope' => 'cell',
            'target_column' => 'status',
            'condition' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => 'status',
                    'operator' => 'equals',
                    'value_type' => 'literal',
                    'value' => 'pending',
                ]],
            ],
            'style' => ['tone' => 'warning'],
        ];

        $cappedRes = $this->postJson('/ip-fmt-capped/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'rules' => [$cellRule],
        ])->assertOk();

        $cappedRes->assertJsonPath('impact_preview.kind', 'conditional_formatting')
            ->assertJsonPath('impact_preview.status', 'ready')
            ->assertJsonPath('impact_preview.matched_count', 60)
            ->assertJsonPath('impact_preview.total_count', 100)
            ->assertJsonPath('impact_preview.delta_vs_current', -40)
            ->assertJsonPath('impact_preview.truncated', true)
            ->assertJsonPath('impact_preview.per_rule_counts.0.matched', 60)
            ->assertJsonPath('impact_preview.per_rule_counts.0.total', 100);

        // 2. Scoped by active table state filter + JSON path column rule.
        $jsonRule = $this->rowRule('cf_json', 'Enterprise tier', 'tier_json', 'equals', 'enterprise');

        $filteredRes = $this->postJson('/ip-fmt-capped/ai/impact-preview', [
            'kind' => 'conditional_formatting',
            'state' => ['filters' => ['status' => 'pending']],
            'rules' => [$jsonRule],
        ])->assertOk();

        // 60 pending rows total (under cap 100 -> truncated: false); half have even $i -> 30 enterprise.
        $filteredRes->assertJsonPath('impact_preview.matched_count', 30)
            ->assertJsonPath('impact_preview.total_count', 60)
            ->assertJsonPath('impact_preview.delta_vs_current', -30)
            ->assertJsonPath('impact_preview.truncated', false);
    }

    public function test_route_only_and_except_exclusions_apply_to_impact_preview_routes(): void
    {
        Route::table('/ip-no-ai', ImpactPreviewFormattingTable::class)->name('ip.no_ai')->withoutAi();
        Route::table('/ip-only-preview', ImpactPreviewFormattingTable::class)->name('ip.only_prev')->only(['get', 'ai.impact_preview']);
        Route::table('/ip-except-preview', ImpactPreviewFormattingTable::class)->name('ip.exc_prev')->except(['ai.impact_preview']);

        $this->assertFalse(Route::has('ip.no_ai.ai.impact_preview'));
        $this->assertFalse(Route::has('ip.no_ai.scoped.ai.impact_preview'));
        $this->assertTrue(Route::has('ip.only_prev.ai.impact_preview'));
        $this->assertFalse(Route::has('ip.only_prev.ai.query'));
        $this->assertFalse(Route::has('ip.exc_prev.ai.impact_preview'));
        $this->assertTrue(Route::has('ip.exc_prev.ai.query'));

        Route::table('/ip-fmt-url', ImpactPreviewFormattingTable::class)->name('ip.fmt_url');
        $this->getJson('/ip-fmt-url')
            ->assertOk()
            ->assertJsonPath('endpoints.ai_impact_preview', '/ip-fmt-url/ai/impact-preview');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowRule(string $id, string $name, string $field, string $operator, mixed $value): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'enabled' => true,
            'priority' => 0,
            'scope' => 'row',
            'condition' => [
                'combinator' => 'and',
                'rules' => [[
                    'field' => $field,
                    'operator' => $operator,
                    'value_type' => 'literal',
                    'value' => $value,
                ]],
            ],
            'style' => ['tone' => 'warning'],
        ];
    }
}

final class ImpactPreviewFormattingTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            NumberColumn::make('amount_cents'),
            TextColumn::make('internal_secret'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid', 'cancelled' => 'Cancelled']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->conditionalFormatting(true)
                ->dryRunPreview(true),
        );
    }
}

final class ImpactPreviewFormattingCappedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('tier_json')->jsonPath('metadata->tier'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowConditionalFormatting(true);
        $config->ai(
            AiConfig::make()
                ->query(true)
                ->conditionalFormatting(true)
                ->dryRunPreview(true, maxScanRows: 100),
        );
    }
}
