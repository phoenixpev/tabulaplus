<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\AiChartPreviewResult;
use Tabula\Ai\DTO\AiCompareRowsProposal;
use Tabula\Ai\DTO\AiCompareRowsRule;
use Tabula\Ai\DTO\AiFormattingProposal;
use Tabula\Ai\DTO\AiProposalImpactPreview;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiRowDrillDownProposal;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiRowPinProposal;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Ai\Enums\AiImpactPreviewStatus;
use Tabula\Query\TableQueryState;
use Tabula\Tests\TestCase;

final class AiProposalImpactPreviewDtoTest extends TestCase
{
    public function test_dto_factories_to_array_shape_and_delta_invariant(): void
    {
        $ready = new AiProposalImpactPreview(
            kind: 'query',
            status: AiImpactPreviewStatus::Ready,
            matchedCount: 412,
            totalCount: 1873,
            deltaVsCurrent: 412 - 1873,
        );

        $arr = $ready->toArray();
        $this->assertSame('query', $arr['kind']);
        $this->assertSame('ready', $arr['status']);
        $this->assertSame(412, $arr['matched_count']);
        $this->assertSame(1873, $arr['total_count']);
        $this->assertSame(-1461, $arr['delta_vs_current']);
        $this->assertSame($arr['matched_count'] - $arr['total_count'], $arr['delta_vs_current']);
        $this->assertSame([], $arr['per_rule_counts']);
        $this->assertSame([], $arr['affected_column_summary']);
        $this->assertFalse($arr['truncated']);
        $this->assertNull($arr['unavailable_reason']);
        $this->assertFalse($arr['cached']);
        $this->assertIsString($arr['computed_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $arr['computed_at']);

        $cached = $ready->withCached(true);
        $this->assertTrue($cached->cached);
        $this->assertFalse($ready->cached);

        $redacted = AiProposalImpactPreview::redacted('query')->toArray();
        $this->assertSame('redacted', $redacted['status']);
        $this->assertNull($redacted['matched_count']);
        $this->assertNull($redacted['total_count']);
        $this->assertNull($redacted['delta_vs_current']);
        $this->assertSame('sensitive_predicate', $redacted['unavailable_reason']);
        $this->assertIsString($redacted['computed_at']);

        $timeout = AiProposalImpactPreview::timeout('conditional_formatting')->toArray();
        $this->assertSame('conditional_formatting', $timeout['kind']);
        $this->assertSame('timeout', $timeout['status']);
        $this->assertSame('timeout', $timeout['unavailable_reason']);
        $this->assertIsString($timeout['computed_at']);

        $unavailable = AiProposalImpactPreview::unavailable('query', 'data_source_unsupported')->toArray();
        $this->assertSame('unavailable', $unavailable['status']);
        $this->assertSame('data_source_unsupported', $unavailable['unavailable_reason']);
        $this->assertIsString($unavailable['computed_at']);
    }

    public function test_ai_config_dry_run_preview_defaults_clamping_and_guardrail_inheritance(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsDryRunPreview());
        $this->assertFalse($default->isCapabilityEnabled('dry_run_preview'));
        $this->assertSame(5000, $default->getDryRunPreviewMaxScanRows());
        $this->assertNull($default->getDryRunPreviewMaxExecutionMs());
        $this->assertSame(0, $default->getDryRunPreviewCacheTtlSeconds());

        // Deliberately does NOT inherit cache_ttl_seconds.
        $default->cacheTtlSeconds(300);
        $this->assertSame(0, $default->getDryRunPreviewCacheTtlSeconds());

        // Inherits global guardrails max_execution_ms when no per-table override is given.
        config()->set('tabula.guardrails.max_execution_ms', 1200);
        $inherited = AiConfig::make()->dryRunPreview(true);
        $this->assertTrue($inherited->allowsDryRunPreview());
        $this->assertTrue($inherited->isCapabilityEnabled('dry_run_preview'));
        $this->assertSame(1200, $inherited->getDryRunPreviewMaxExecutionMs());

        // Clamping lower and upper bounds.
        $clampedLow = AiConfig::make()->dryRunPreview(
            enabled: true,
            maxScanRows: 10,
            maxExecutionMs: 10,
            cacheTtlSeconds: -5,
        );
        $this->assertSame(100, $clampedLow->getDryRunPreviewMaxScanRows());
        $this->assertSame(100, $clampedLow->getDryRunPreviewMaxExecutionMs());
        $this->assertSame(0, $clampedLow->getDryRunPreviewCacheTtlSeconds());

        $clampedHigh = AiConfig::make()->dryRunPreview(
            enabled: true,
            maxScanRows: 999_999,
            maxExecutionMs: 99_999,
            cacheTtlSeconds: 99_999,
        );
        $this->assertSame(50_000, $clampedHigh->getDryRunPreviewMaxScanRows());
        $this->assertSame(5_000, $clampedHigh->getDryRunPreviewMaxExecutionMs());
        $this->assertSame(600, $clampedHigh->getDryRunPreviewCacheTtlSeconds());
    }

    public function test_query_and_formatting_proposals_preserve_impact_preview_across_every_with_copier(): void
    {
        $preview = new AiProposalImpactPreview(
            kind: 'query',
            status: AiImpactPreviewStatus::Ready,
            matchedCount: 10,
            totalCount: 25,
            deltaVsCurrent: -15,
            computedAt: '2026-12-10T09:14:02Z',
        );

        $baseQueryProposal = new AiQueryProposal(
            proposalId: 'prop_1',
            validatedState: new TableQueryState,
            patch: ['search' => 'paid'],
            appliedChips: [],
            explanation: 'Matched paid orders',
            confidence: 0.95,
            ambiguities: [],
            droppedFields: [],
            cached: false,
            schemaHash: 'hash_1',
        );

        // Disabled / absent: no impact_preview key on toArray().
        $this->assertArrayNotHasKey('impact_preview', $baseQueryProposal->toArray());
        $this->assertArrayNotHasKey('impact_preview', $baseQueryProposal->toCacheArray());

        $withPreview = $baseQueryProposal->withImpactPreview($preview);
        $this->assertSame($preview, $withPreview->impactPreview);
        $this->assertArrayHasKey('impact_preview', $withPreview->toArray());
        $this->assertArrayNotHasKey('impact_preview', $withPreview->toCacheArray());

        $pinRule = new AiRowPinRule(false, false, 'top', 5, 5, false, [], new TableQueryState, []);
        $compareRule = new AiCompareRowsRule([], null, [], [], null, [], null, null, null, 2, 2, 2, 4, false, false, [], []);
        $drillRule = new AiRowDrillDownRule('open_detail', null, null, [], [], new TableQueryState, []);

        $this->assertSame($preview, $withPreview->withCached(true)->impactPreview);
        $this->assertSame($preview, $withPreview->withRowPinning(new AiRowPinProposal($pinRule, [], 0, false, 10))->impactPreview);
        $this->assertSame($preview, $withPreview->withCompareRows(new AiCompareRowsProposal('ready', $compareRule, [], 0, false))->impactPreview);
        $this->assertSame($preview, $withPreview->withRowDrillDown(new AiRowDrillDownProposal($drillRule, false))->impactPreview);
        $this->assertSame($preview, $withPreview->withChartPreview(new AiChartPreviewResult(null))->impactPreview);

        $fmtPreview = new AiProposalImpactPreview(
            kind: 'conditional_formatting',
            status: AiImpactPreviewStatus::Ready,
            matchedCount: 4,
            totalCount: 10,
            deltaVsCurrent: -6,
            computedAt: '2026-12-10T09:15:00Z',
        );

        $fmtProposal = new AiFormattingProposal(
            proposalId: 'fmt_1',
            schemaHash: 'hash_1',
            mergeMode: 'merge',
            proposedRules: [],
            explanation: 'Fmt',
            confidence: 0.9,
            ambiguities: [],
            droppedRules: [],
            cached: false,
        );

        $this->assertArrayNotHasKey('impact_preview', $fmtProposal->toArray());
        $fmtWithPreview = $fmtProposal->withImpactPreview($fmtPreview);
        $this->assertSame($fmtPreview, $fmtWithPreview->withCached(true)->impactPreview);
        $this->assertArrayHasKey('impact_preview', $fmtWithPreview->toArray());
    }
}
