<?php

declare(strict_types=1);

namespace Tabula\Ai\Triage;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\DTO\AiApprovalTriageDriverResponse;
use Tabula\Ai\DTO\AiApprovalTriageResult;
use Tabula\Ai\DTO\AiApprovalTriageSnapshot;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\PromptAmountThreshold;
use Tabula\Ai\DTO\ResolvedApprovalTriageContext;
use Tabula\Exceptions\AiProposalException;
use Tabula\TableConfig;

/**
 * Validates AI triage briefs, callouts, and candidate filter chips against table schema/auth,
 * strips prototype-pollution/disallowed keys, synthesizes baseline chips, and mints signed handoffs.
 */
final class AiApprovalTriageValidator
{
    /** @var list<string> */
    private const array ALLOWED_CATEGORIES = [
        'sla_breach',
        'high_value',
        'quorum_waiting',
        'maker_checker_blocked',
        'delegated',
        'stage_bottleneck',
    ];

    /** @var list<string> */
    private const array ALLOWED_SEVERITIES = ['critical', 'warning', 'info'];

    /** @var list<string> */
    private const array ALLOWED_TONES = ['danger', 'warning', 'info', 'neutral'];

    public function __construct(
        private readonly AiQueryProposalValidator $proposalValidator,
        private readonly AiTriageHandoffTokenCodec $handoffTokenCodec,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        ResolvedApprovalTriageContext $context,
        AiApprovalTriageSnapshot $snapshot,
        AiApprovalTriageDriverResponse $response,
        array $currentState,
        ?PromptAmountThreshold $promptThreshold,
        ?string $prompt,
        string $actorId,
        ?string $tenantScope,
        Request $request,
        bool $cached = false,
    ): AiApprovalTriageResult {
        $droppedFields = [];

        $headline = $this->sanitizeSingleLine($response->headline, 240);

        if ($headline === '') {
            $headline = $this->fallbackHeadline($snapshot);
        }

        $bullets = [];

        foreach ($response->bullets as $bullet) {
            if (! is_scalar($bullet)) {
                continue;
            }

            $clean = $this->sanitizeText((string) $bullet, 280);

            if ($clean !== '') {
                $bullets[] = $clean;
            }

            if (count($bullets) >= 8) {
                break;
            }
        }

        $chipSchema = $schema->queryEnabled ? $schema : $schema->withQueryEnabled(true);

        $validChips = [];
        $seenPatchSignatures = [];
        $seenChipIds = [];

        foreach ($response->filterChips as $idx => $rawChip) {
            if (count($validChips) >= 6) {
                break;
            }

            if (! is_array($rawChip)) {
                $droppedFields[] = "filter_chips.{$idx}";

                continue;
            }

            $rawPatch = $rawChip['patch'] ?? null;

            if (! is_array($rawPatch) || $rawPatch === [] || self::hasPrototypePollutionKeys($rawPatch)) {
                $droppedFields[] = "filter_chips.{$idx}.patch";

                continue;
            }

            if (self::hasPrototypePollutionKeys($rawChip)) {
                $droppedFields[] = "filter_chips.{$idx}";

                continue;
            }

            $label = $this->sanitizeSingleLine((string) ($rawChip['label'] ?? ''), 80);

            if ($label === '') {
                $droppedFields[] = "filter_chips.{$idx}.label";

                continue;
            }

            $description = $this->sanitizeText((string) ($rawChip['description'] ?? ''), 200);
            $tone = strtolower(trim((string) ($rawChip['tone'] ?? 'neutral')));

            if (! in_array($tone, self::ALLOWED_TONES, true)) {
                $tone = 'neutral';
            }

            $mergeMode = strtolower(trim((string) ($rawChip['merge_mode'] ?? 'merge')));

            if (! in_array($mergeMode, ['merge', 'replace'], true)) {
                $mergeMode = 'merge';
            }

            $estimatedCount = null;

            if (isset($rawChip['estimated_count']) && (is_int($rawChip['estimated_count']) || is_numeric($rawChip['estimated_count']))) {
                $estimatedCount = max(0, (int) $rawChip['estimated_count']);
            }

            $chipId = $this->normalizeId($rawChip['id'] ?? null, "chip_{$idx}", $seenChipIds);

            $validatedChip = $this->validateSingleChip(
                idx: (string) $idx,
                chipId: $chipId,
                label: $label,
                description: $description,
                tone: $tone,
                estimatedCount: $estimatedCount,
                mergeMode: $mergeMode,
                rawPatch: $rawPatch,
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $chipSchema,
                currentState: $currentState,
                request: $request,
                droppedFields: $droppedFields,
            );

            if ($validatedChip === null) {
                continue;
            }

            $signature = $this->patchSignature($validatedChip['patch'], $validatedChip['merge_mode']);

            if (isset($seenPatchSignatures[$signature])) {
                continue;
            }

            $seenPatchSignatures[$signature] = true;
            $seenChipIds[$validatedChip['id']] = true;
            $validChips[] = $validatedChip;
        }

        // Validate deterministic baseline chips into a canonical lookup map independent of UI deduplication/cap,
        // then append non-duplicate baseline chips to $validChips up to the 6-chip UI cap.
        $canonicalChips = [];

        foreach ($this->buildBaselineCandidateChips($context, $snapshot, $schema, $promptThreshold) as $candidate) {
            $validatedCanonical = $this->validateSingleChip(
                idx: $candidate['id'],
                chipId: $candidate['id'],
                label: $candidate['label'],
                description: $candidate['description'],
                tone: $candidate['tone'],
                estimatedCount: $candidate['estimated_count'],
                mergeMode: 'merge',
                rawPatch: $candidate['patch'],
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $chipSchema,
                currentState: $currentState,
                request: $request,
                droppedFields: $droppedFields,
                recordDropped: false,
            );

            if ($validatedCanonical === null) {
                continue;
            }

            $canonicalChips[$candidate['id']] = $validatedCanonical;

            if (count($validChips) >= 6) {
                continue;
            }

            $signature = $this->patchSignature($validatedCanonical['patch'], $validatedCanonical['merge_mode']);

            if (isset($seenPatchSignatures[$signature])) {
                continue;
            }

            $uiChipId = $this->normalizeId($candidate['id'], $candidate['id'], $seenChipIds);
            $uiChip = $validatedCanonical;
            $uiChip['id'] = $uiChipId;

            $seenPatchSignatures[$signature] = true;
            $seenChipIds[$uiChipId] = true;
            $validChips[] = $uiChip;
        }

        $survivingChipIds = [];

        foreach ($validChips as $chip) {
            $survivingChipIds[$chip['id']] = true;
        }

        $priorityCallouts = [];
        $seenCalloutIds = [];

        foreach ($response->priorityCallouts as $idx => $rawCallout) {
            if (count($priorityCallouts) >= 6) {
                break;
            }

            if (! is_array($rawCallout) || self::hasPrototypePollutionKeys($rawCallout)) {
                $droppedFields[] = "priority_callouts.{$idx}";

                continue;
            }

            $category = strtolower(trim((string) ($rawCallout['category'] ?? '')));

            if (! in_array($category, self::ALLOWED_CATEGORIES, true)) {
                $droppedFields[] = "priority_callouts.{$idx}.category";

                continue;
            }

            $severity = strtolower(trim((string) ($rawCallout['severity'] ?? 'info')));

            if (! in_array($severity, self::ALLOWED_SEVERITIES, true)) {
                $severity = 'info';
            }

            $title = $this->sanitizeSingleLine((string) ($rawCallout['title'] ?? ''), 120);
            $detail = $this->sanitizeText((string) ($rawCallout['detail'] ?? ''), 300);

            if ($title === '' && $detail === '') {
                continue;
            }

            $rawMetric = $rawCallout['metric'] ?? null;
            $metric = is_scalar($rawMetric) ? $this->sanitizeSingleLine((string) $rawMetric, 80) : '';
            $rawChipId = $rawCallout['filter_chip_id'] ?? null;
            $resolvedChipId = is_string($rawChipId) && isset($survivingChipIds[$rawChipId]) ? $rawChipId : null;
            $calloutId = $this->normalizeId($rawCallout['id'] ?? null, "callout_{$idx}", $seenCalloutIds);
            $seenCalloutIds[$calloutId] = true;

            $priorityCallouts[] = [
                'id' => $calloutId,
                'category' => $category,
                'severity' => $severity,
                'title' => $title,
                'detail' => $detail,
                'metric' => $metric !== '' ? $metric : null,
                'filter_chip_id' => $resolvedChipId,
            ];
        }

        $handoff = $this->buildHandoff(
            table: $table,
            aiConfig: $aiConfig,
            context: $context,
            snapshot: $snapshot,
            validChips: $validChips,
            canonicalChips: $canonicalChips,
            currentState: $currentState,
            prompt: $prompt,
            actorId: $actorId,
            tenantScope: $tenantScope,
        );

        return new AiApprovalTriageResult(
            chainKey: $context->chainKey,
            headline: $headline,
            bullets: $bullets,
            priorityCallouts: $priorityCallouts,
            filterChips: $validChips,
            handoff: $handoff,
            metrics: $snapshot,
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: $response->usage,
        );
    }

    /**
     * Re-mint a fresh signed handoff payload (e.g. when hydrating a cached triage response).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *     mode: 'feat14_confirm_modal'|'feat03_filter_and_select',
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     cta_label: string,
     *     eligible_count_estimate: int,
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     triage_handoff_token: string|null,
     * }|null  $existingHandoff
     * @return array{
     *     mode: 'feat14_confirm_modal'|'feat03_filter_and_select',
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     cta_label: string,
     *     eligible_count_estimate: int,
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     triage_handoff_token: string|null,
     * }|null
     */
    public function refreshHandoffToken(
        AbstractTable $table,
        AiConfig $aiConfig,
        ResolvedApprovalTriageContext $context,
        AiApprovalTriageSnapshot $snapshot,
        ?array $existingHandoff,
        string $actorId,
        ?string $tenantScope,
    ): ?array {
        if ($existingHandoff === null
            || $snapshot->pendingMyApproval <= 0
            || $context->handoffMode === null
            || $context->reviewBulkActionKey === null
        ) {
            return null;
        }

        $token = null;

        if ($context->handoffMode === 'feat14_confirm_modal') {
            $token = $this->handoffTokenCodec->encode(
                actorId: $actorId,
                tenantScope: $tenantScope,
                tableName: $table->name(),
                routeScope: $table->context()->scopeToken() ?? '',
                chainKey: $context->chainKey,
                actionKey: $context->reviewBulkActionKey,
                targetQuery: $existingHandoff['target_query'],
                ttlSeconds: $aiConfig->getApprovalTriageHandoffTtlSeconds(),
            );
        }

        $existingHandoff['mode'] = $context->handoffMode;
        $existingHandoff['action_key'] = $context->reviewBulkActionKey;
        $existingHandoff['action_label'] = $context->reviewBulkActionLabel ?? $existingHandoff['action_label'];
        $existingHandoff['allows_partial_failures'] = $context->reviewBulkAllowsPartialFailures;
        $existingHandoff['maker_checker_enforced'] = $context->hasMakerChecker;
        $existingHandoff['triage_handoff_token'] = $token;

        return $existingHandoff;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawPatch
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $droppedFields
     * @return array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     tone: 'danger'|'warning'|'info'|'neutral',
     *     estimated_count: int|null,
     *     merge_mode: 'merge'|'replace',
     *     patch: array<string, mixed>,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }|null
     */
    private function validateSingleChip(
        string $idx,
        string $chipId,
        string $label,
        string $description,
        string $tone,
        ?int $estimatedCount,
        string $mergeMode,
        array $rawPatch,
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $currentState,
        Request $request,
        array &$droppedFields,
        bool $recordDropped = true,
    ): ?array {
        try {
            $proposal = $this->proposalValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: $rawPatch,
                    explanation: $label,
                    confidence: 1.0,
                ),
                currentState: $currentState,
                mergeMode: $mergeMode,
                request: $request,
                cached: false,
                enforceQueryAuthorization: false,
            );
        } catch (AiProposalException $e) {
            if ($recordDropped) {
                if ($e->droppedFields !== []) {
                    foreach ($e->droppedFields as $df) {
                        $droppedFields[] = "filter_chips.{$idx}.{$df}";
                    }
                } else {
                    $droppedFields[] = "filter_chips.{$idx}.patch";
                }
            }

            return null;
        }

        if ($recordDropped) {
            foreach ($proposal->droppedFields as $df) {
                $droppedFields[] = "filter_chips.{$idx}.{$df}";
            }
        }

        if ($proposal->patch === []) {
            return null;
        }

        return [
            'id' => $chipId,
            'label' => $label,
            'description' => $description,
            'tone' => $tone,
            'estimated_count' => $estimatedCount,
            'merge_mode' => $mergeMode,
            'patch' => $proposal->patch,
            'applied_chips' => $proposal->appliedChips,
        ];
    }

    /**
     * @return list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     tone: 'danger'|'warning'|'info'|'neutral',
     *     estimated_count: int|null,
     *     patch: array<string, mixed>,
     * }>
     */
    private function buildBaselineCandidateChips(
        ResolvedApprovalTriageContext $context,
        AiApprovalTriageSnapshot $snapshot,
        AiTableSchema $schema,
        ?PromptAmountThreshold $promptThreshold,
    ): array {
        $candidates = [];
        $allowedTabs = array_flip(array_map(
            static fn (array $t): string => $t['key'],
            $schema->tabs,
        ));
        $allowedFilterKeys = array_flip(array_map(
            static fn (array $f): string => (string) ($f['key'] ?? ''),
            $schema->filters,
        ));
        $filterOptions = array_flip($context->approvalFilterOptions);

        $tabKey = ($context->pendingMyApprovalTabKey !== null && isset($allowedTabs[$context->pendingMyApprovalTabKey]))
            ? $context->pendingMyApprovalTabKey
            : null;
        $approvalFilterKey = ($context->approvalFilterKey !== null && isset($allowedFilterKeys[$context->approvalFilterKey]))
            ? $context->approvalFilterKey
            : null;
        $amountFilterKey = ($context->amountFilterKey !== null && isset($allowedFilterKeys[$context->amountFilterKey]))
            ? $context->amountFilterKey
            : null;

        // 1. Overdue & Waiting on Me.
        if ($snapshot->overdueSlaCount > 0 && $approvalFilterKey !== null && isset($filterOptions['overdue'])) {
            $patch = ['filters' => [$approvalFilterKey => 'overdue']];

            if ($tabKey !== null) {
                $patch['tab'] = $tabKey;
            }

            $candidates[] = [
                'id' => 'chip_overdue_mine',
                'label' => 'Pending My Approval & Overdue',
                'description' => "Focus on the {$snapshot->overdueSlaCount} SLA-breached item(s) awaiting your decision",
                'tone' => 'danger',
                'estimated_count' => $snapshot->overdueSlaCount,
                'patch' => $patch,
            ];
        }

        // 2. Pending My Approval.
        if ($snapshot->pendingMyApproval > 0) {
            $patch = [];

            if ($tabKey !== null) {
                $patch['tab'] = $tabKey;
            } elseif ($approvalFilterKey !== null && isset($filterOptions['pending_my_approval'])) {
                $patch['filters'][$approvalFilterKey] = 'pending_my_approval';
            }

            if ($patch !== []) {
                $candidates[] = [
                    'id' => 'chip_pending_mine',
                    'label' => 'Pending My Approval',
                    'description' => "View all {$snapshot->pendingMyApproval} actionable item(s) waiting on your decision",
                    'tone' => 'info',
                    'estimated_count' => $snapshot->pendingMyApproval,
                    'patch' => $patch,
                ];
            }
        }

        // 3. Prompt High-Value Slice.
        if ($promptThreshold !== null
            && $snapshot->promptThresholdBucket !== null
            && $snapshot->promptThresholdBucket['actionable_count'] > 0
            && $amountFilterKey !== null
        ) {
            $divisor = $context->amountDivisor > 0.0 ? $context->amountDivisor : 1.0;
            $multiplier = $context->amountFilterMultiplier > 0.0 ? $context->amountFilterMultiplier : 1.0;
            $rawBound = $promptThreshold->amountMajor * ($divisor / $multiplier);
            $normalizedBound = fmod($rawBound, 1.0) === 0.0 ? (int) $rawBound : round($rawBound, 4);
            $range = in_array($promptThreshold->operator, ['gte', 'gt'], true)
                ? ['min' => $normalizedBound]
                : ['max' => $normalizedBound];

            $patch = ['filters' => [$amountFilterKey => $range]];

            if ($tabKey !== null) {
                $patch['tab'] = $tabKey;
            } elseif ($approvalFilterKey !== null && isset($filterOptions['pending_my_approval'])) {
                $patch['filters'][$approvalFilterKey] = 'pending_my_approval';
            }

            $count = $snapshot->promptThresholdBucket['actionable_count'];
            $candidates[] = [
                'id' => 'chip_prompt_threshold',
                'label' => 'Waiting on Me · Amount Match',
                'description' => "Actionable items matching your amount constraint ({$count} item(s))",
                'tone' => 'warning',
                'estimated_count' => $count,
                'patch' => $patch,
            ];
        }

        // 4. Top Bottleneck Stage.
        if ($approvalFilterKey !== null && $snapshot->stageBreakdown !== []) {
            $bestStage = null;

            foreach ($snapshot->stageBreakdown as $stage) {
                $sKey = $stage['stage_key'];

                if ($stage['actionable_count'] <= 0 || ! isset($filterOptions["stage:{$sKey}"])) {
                    continue;
                }

                if ($bestStage === null
                    || $stage['overdue_count'] > $bestStage['overdue_count']
                    || ($stage['overdue_count'] === $bestStage['overdue_count'] && $stage['actionable_count'] > $bestStage['actionable_count'])
                ) {
                    $bestStage = $stage;
                }
            }

            if ($bestStage !== null) {
                $sKey = $bestStage['stage_key'];
                $sLabel = $bestStage['stage_label'];
                $patch = ['filters' => [$approvalFilterKey => "stage:{$sKey}"]];

                if ($tabKey !== null) {
                    $patch['tab'] = $tabKey;
                }

                $candidates[] = [
                    'id' => "chip_stage_{$sKey}",
                    'label' => $this->sanitizeSingleLine($sLabel, 80),
                    'description' => "Focus on {$bestStage['actionable_count']} actionable item(s) in {$sLabel}",
                    'tone' => $bestStage['overdue_count'] > 0 ? 'warning' : 'info',
                    'estimated_count' => $bestStage['actionable_count'],
                    'patch' => $patch,
                ];
            }
        }

        return $candidates;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     tone: 'danger'|'warning'|'info'|'neutral',
     *     estimated_count: int|null,
     *     merge_mode: 'merge'|'replace',
     *     patch: array<string, mixed>,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }>  $validChips
     * @param  array<string, array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     tone: 'danger'|'warning'|'info'|'neutral',
     *     estimated_count: int|null,
     *     merge_mode: 'merge'|'replace',
     *     patch: array<string, mixed>,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }>  $canonicalChips
     * @param  array<string, mixed>  $currentState
     * @return array{
     *     mode: 'feat14_confirm_modal'|'feat03_filter_and_select',
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     cta_label: string,
     *     eligible_count_estimate: int,
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     triage_handoff_token: string|null,
     * }|null
     */
    private function buildHandoff(
        AbstractTable $table,
        AiConfig $aiConfig,
        ResolvedApprovalTriageContext $context,
        AiApprovalTriageSnapshot $snapshot,
        array $validChips,
        array $canonicalChips,
        array $currentState,
        ?string $prompt,
        string $actorId,
        ?string $tenantScope,
    ): ?array {
        if ($snapshot->pendingMyApproval <= 0
            || $context->handoffMode === null
            || $context->reviewBulkActionKey === null
        ) {
            return null;
        }

        $focusOverdue = $prompt !== null
            && $snapshot->overdueSlaCount > 0
            && preg_match('/\b(overdue|breach|late|sla)\b/i', $prompt) === 1;

        $canonicalOverdueChip = $canonicalChips['chip_overdue_mine'] ?? null;
        $canonicalThresholdChip = $canonicalChips['chip_prompt_threshold'] ?? null;
        $canonicalPendingChip = $canonicalChips['chip_pending_mine'] ?? null;

        $selectedChip = null;

        if ($focusOverdue) {
            $selectedChip = $canonicalOverdueChip;
        }

        if ($selectedChip === null
            && $snapshot->promptThresholdBucket !== null
            && $snapshot->promptThresholdBucket['actionable_count'] > 0
        ) {
            $selectedChip = $canonicalThresholdChip;
        }

        if ($selectedChip === null) {
            $selectedChip = $canonicalPendingChip ?? ($validChips[0] ?? null);
        }

        $targetPatch = $selectedChip !== null ? $selectedChip['patch'] : [];
        $mergeMode = $selectedChip !== null ? $selectedChip['merge_mode'] : 'merge';
        $targetQuery = $this->mergeActiveStateWithPatch($currentState, $targetPatch, $mergeMode);

        if ($focusOverdue && $canonicalOverdueChip !== null && $selectedChip === $canonicalOverdueChip) {
            $estimate = $snapshot->overdueSlaCount;
            $ctaLabel = $estimate === 1
                ? 'Review 1 Overdue Item…'
                : "Review {$estimate} Overdue Items…";
        } elseif ($canonicalThresholdChip !== null && $selectedChip === $canonicalThresholdChip && $canonicalThresholdChip['estimated_count'] !== null) {
            $estimate = $canonicalThresholdChip['estimated_count'];
            $ctaLabel = $estimate === 1
                ? 'Review 1 Matching Item…'
                : "Review {$estimate} Matching Items…";
        } else {
            $estimate = $snapshot->pendingMyApproval;
            $ctaLabel = $estimate === 1
                ? 'Review 1 Pending Item…'
                : "Review {$estimate} Pending Items…";
        }

        $token = null;

        if ($context->handoffMode === 'feat14_confirm_modal') {
            $token = $this->handoffTokenCodec->encode(
                actorId: $actorId,
                tenantScope: $tenantScope,
                tableName: $table->name(),
                routeScope: $table->context()->scopeToken() ?? '',
                chainKey: $context->chainKey,
                actionKey: $context->reviewBulkActionKey,
                targetQuery: $targetQuery,
                ttlSeconds: $aiConfig->getApprovalTriageHandoffTtlSeconds(),
            );
        }

        return [
            'mode' => $context->handoffMode,
            'action_key' => $context->reviewBulkActionKey,
            'action_label' => $context->reviewBulkActionLabel ?? 'Review Approval',
            'scope' => 'bulk',
            'cta_label' => $ctaLabel,
            'eligible_count_estimate' => $estimate,
            'allows_partial_failures' => $context->reviewBulkAllowsPartialFailures,
            'maker_checker_enforced' => $context->hasMakerChecker,
            'target_query' => $targetQuery,
            'triage_handoff_token' => $token,
        ];
    }

    /**
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergeActiveStateWithPatch(array $currentState, array $patch, string $mergeMode = 'merge'): array
    {
        $merged = [];

        if ($mergeMode !== 'replace') {
            if (is_array($currentState['filters'] ?? null) && $currentState['filters'] !== []) {
                $merged['filters'] = $currentState['filters'];
            }

            if (is_array($currentState['filter_presets'] ?? null) && $currentState['filter_presets'] !== []) {
                $merged['filter_presets'] = $currentState['filter_presets'];
            }

            if (is_string($currentState['tab'] ?? null) && $currentState['tab'] !== '') {
                $merged['tab'] = $currentState['tab'];
            }

            if (is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                $merged['search'] = $currentState['search'];
            }

            foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
                if (is_string($currentState[$dateKey] ?? null) && $currentState[$dateKey] !== '') {
                    $merged[$dateKey] = $currentState[$dateKey];
                }
            }
        }

        foreach ($patch as $key => $val) {
            if ($key === 'filters' && is_array($val)) {
                $existing = is_array($merged['filters'] ?? null) ? $merged['filters'] : [];
                $combined = array_merge($existing, $val);

                foreach ($combined as $fKey => $fVal) {
                    if ($fVal === null || $fVal === '' || $fVal === []) {
                        unset($combined[$fKey]);
                    }
                }

                if ($combined !== []) {
                    $merged['filters'] = $combined;
                } else {
                    unset($merged['filters']);
                }

                continue;
            }

            if ($key === 'filter_presets' && is_array($val)) {
                $existing = is_array($merged['filter_presets'] ?? null) ? $merged['filter_presets'] : [];
                $combinedPresets = array_values(array_unique(array_merge($existing, $val)));

                if ($combinedPresets !== []) {
                    $merged['filter_presets'] = $combinedPresets;
                } else {
                    unset($merged['filter_presets']);
                }

                continue;
            }

            if ($val === null || $val === '') {
                unset($merged[$key]);
            } else {
                $merged[$key] = $val;
            }
        }

        return $merged;
    }

    private function fallbackHeadline(AiApprovalTriageSnapshot $snapshot): string
    {
        if ($snapshot->pendingMyApproval === 0) {
            return 'No approvals are currently waiting on your action.';
        }

        if ($snapshot->overdueSlaCount > 0) {
            return "{$snapshot->overdueSlaCount} overdue approval(s) and {$snapshot->pendingMyApproval} total item(s) are waiting on your review.";
        }

        return "{$snapshot->pendingMyApproval} approval item(s) are waiting on your review.";
    }

    /**
     * @param  array<string, true>  $seen
     */
    private function normalizeId(mixed $raw, string $fallback, array $seen): string
    {
        $clean = is_string($raw) ? preg_replace('/[^A-Za-z0-9_-]/', '_', trim($raw)) : '';
        $base = is_string($clean) && $clean !== '' ? mb_substr($clean, 0, 56) : $fallback;

        if (! isset($seen[$base])) {
            return $base;
        }

        $suffix = 2;

        while (isset($seen["{$base}_{$suffix}"])) {
            $suffix++;
        }

        return mb_substr("{$base}_{$suffix}", 0, 64);
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function patchSignature(array $patch, string $mergeMode): string
    {
        return $mergeMode.':'.hash('sha256', json_encode($this->canonicalizePatch($patch), JSON_THROW_ON_ERROR));
    }

    private function canonicalizePatch(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->canonicalizePatch(...), $value);
        }

        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        $sorted = [];

        foreach ($keys as $key) {
            $sorted[(string) $key] = $this->canonicalizePatch($value[$key]);
        }

        return $sorted;
    }

    private function sanitizeSingleLine(string $value, int $maxLength): string
    {
        $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $value);

        if ($withoutControl === null) {
            $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $value) ?? $value;
        }

        $singleLine = preg_replace('/[\r\n\t]+/u', ' ', $withoutControl) ?? $withoutControl;

        return mb_substr(trim($singleLine), 0, $maxLength);
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($clean === null) {
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return mb_substr(trim((string) $clean), 0, $maxLength);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
