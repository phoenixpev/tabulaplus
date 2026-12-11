<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Ai\DTO\AiCompoundProposal;
use Tabula\Ai\DTO\AiFormattingProposal;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiSavedViewProposal;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\SupportsAiSavedViews;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;

/**
 * Orchestrates existing per-capability AI pipelines into a single validated AiCompoundProposal
 * without introducing a new driver contract, LLM schema, cache key, or automatic persistence.
 */
final class AiCompoundProposalComposer
{
    /** @var list<string> */
    private const array CANONICAL_SECTIONS = [
        AiCompoundProposal::SECTION_QUERY,
        AiCompoundProposal::SECTION_FORMATTING,
        AiCompoundProposal::SECTION_SAVED_VIEW,
    ];

    public function __construct(
        private readonly TableAiService $ai,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?AiFormattingSchemaBuilder $formattingSchemaBuilder = null,
        private readonly ?AiManager $aiManager = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     * @param  array<string, mixed>  $rawUiState
     * @param  list<string>  $requestedSections
     * @param  list<array<string, mixed>>  $rawHistory
     * @param  list<string>  $clientLinkedTables
     * @param  list<array{id: string, name: string, group?: string|null}>  $clientViews
     * @param  array{top?: list<string>, bottom?: list<string>}|array<mixed>  $clientPinnedRows
     */
    public function compose(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $rawPrompt,
        array $rawCurrentState = [],
        array $rawUiState = [],
        array $requestedSections = [AiCompoundProposal::SECTION_QUERY, AiCompoundProposal::SECTION_FORMATTING],
        ?string $mergeMode = null,
        ?string $formattingMergeMode = null,
        array $rawHistory = [],
        array $clientLinkedTables = [],
        ?string $activeViewId = null,
        array $clientViews = [],
        array $clientPinnedRows = ['top' => [], 'bottom' => []],
        ?string $rawResponseLocale = null,
    ): AiCompoundProposal {
        if (! $aiConfig->allowsCompoundProposals()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'compound_proposals', $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
        }

        if (AiQueryProposalValidator::hasPrototypePollutionKeys($rawCurrentState)
            || AiQueryProposalValidator::hasPrototypePollutionKeys($rawUiState)
        ) {
            throw ValidationException::withMessages([
                'state' => ['Invalid prototype key in compound AI request payload.'],
            ]);
        }

        $this->ai->sanitizePrompt($rawPrompt, $aiConfig, required: true);

        $normalizedRequested = $this->normalizeRequestedSections($requestedSections);

        if ($normalizedRequested === []) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $bridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $executableSections = [];
        /** @var list<array{key: string, reason: string}> $skippedSections */
        $skippedSections = [];

        foreach ($normalizedRequested as $section) {
            if ($section === AiCompoundProposal::SECTION_QUERY) {
                if (! $aiConfig->allowsQuery()) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_enabled'];
                } elseif (! PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request)) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_authorized'];
                } else {
                    $executableSections[] = $section;
                }

                continue;
            }

            if ($section === AiCompoundProposal::SECTION_FORMATTING) {
                if (! $bridge->isFeaturePresent()
                    || ! $aiConfig->allowsConditionalFormatting()
                    || ! $bridge->allowsConditionalFormatting($config)
                    || $this->formattingSchemaBuilder === null
                ) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_enabled'];
                } elseif (! $bridge->canManageConditionalFormatting($config, $request)
                    || ! PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request)
                ) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_authorized'];
                } else {
                    try {
                        $this->formattingSchemaBuilder->build($table, $config, $aiConfig, $request);
                        $executableSections[] = $section;
                    } catch (NotFoundHttpException) {
                        $skippedSections[] = ['key' => $section, 'reason' => 'not_enabled'];
                    }
                }

                continue;
            }

            if ($section === AiCompoundProposal::SECTION_SAVED_VIEW) {
                if (! $aiConfig->allowsSavedViews()
                    || ! $config->allowsSavedViews()
                    || $config->getPreferenceDriver() === 'null'
                ) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_enabled'];
                } elseif (($config->getPreferenceDriver() === 'database' && $request->user() === null)
                    || ! PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request)
                ) {
                    $skippedSections[] = ['key' => $section, 'reason' => 'not_authorized'];
                } else {
                    $driverCheck = $this->checkSavedViewDriverSupport($config);

                    if ($driverCheck === 'unsupported') {
                        $skippedSections[] = ['key' => $section, 'reason' => 'not_enabled'];
                    } else {
                        $executableSections[] = $section;
                    }
                }
            }
        }

        if ($executableSections === []) {
            $hasUnauthorized = false;

            foreach ($skippedSections as $entry) {
                if ($entry['reason'] === 'not_authorized') {
                    $hasUnauthorized = true;

                    break;
                }
            }

            if ($hasUnauthorized) {
                throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
            }

            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $query = null;
        $formatting = null;
        $savedView = null;
        $warnings = [];
        $ambiguities = [];
        $droppedFields = [];

        if (in_array(AiCompoundProposal::SECTION_QUERY, $executableSections, true)) {
            try {
                $query = $this->ai->query(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    rawPrompt: $rawPrompt,
                    rawCurrentState: $rawCurrentState,
                    mergeMode: $mergeMode,
                    rawUiState: $rawUiState,
                    clientPinnedRows: $clientPinnedRows,
                    rawResponseLocale: $rawResponseLocale,
                    rawHistory: $rawHistory,
                    clientLinkedTables: $clientLinkedTables,
                );
            } catch (AiProposalException|TableQueryTimeoutException $e) {
                if (! $this->shouldDegradeQuery($e)) {
                    throw $e;
                }

                $query = null;
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_QUERY, 'reason' => 'empty'];

                if ($e instanceof AiProposalException) {
                    $ambiguities = [...$ambiguities, ...$e->ambiguities];
                    $droppedFields = [...$droppedFields, ...$e->droppedFields];
                }
            } catch (ValidationException) {
                $query = null;
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_QUERY, 'reason' => 'validation_failed'];
            }
        }

        if (in_array(AiCompoundProposal::SECTION_FORMATTING, $executableSections, true)) {
            try {
                $formatting = $this->ai->proposeFormattingRules(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    rawPrompt: $rawPrompt,
                    rawExistingRules: [],
                    mergeMode: $formattingMergeMode ?? $aiConfig->getFormattingMergeMode(),
                );
            } catch (NotFoundHttpException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_FORMATTING, 'reason' => 'not_enabled'];
            } catch (AiDriverUnavailableException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_FORMATTING, 'reason' => 'driver_unavailable'];
            } catch (ValidationException $e) {
                $reason = $this->isCapacityException($e) ? 'capacity_exceeded' : 'validation_failed';
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_FORMATTING, 'reason' => $reason];
            } catch (AiProposalException $e) {
                if ($e->errorCode !== 'ai_proposal_empty') {
                    throw $e;
                }

                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_FORMATTING, 'reason' => 'empty'];
                $ambiguities = [...$ambiguities, ...$e->ambiguities];
                $droppedFields = [...$droppedFields, ...$e->droppedFields];
            } catch (TableQueryTimeoutException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_FORMATTING, 'reason' => 'empty'];
            }
        }

        if (in_array(AiCompoundProposal::SECTION_SAVED_VIEW, $executableSections, true)) {
            try {
                $savedView = $this->ai->proposeSavedView(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    request: $request,
                    rawPrompt: $rawPrompt,
                    activeViewId: $activeViewId,
                    rawCurrentState: $rawCurrentState,
                    rawCurrentUiState: $this->normalizeUiStateForSavedView($rawUiState),
                    clientViews: $clientViews,
                );
            } catch (NotFoundHttpException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_SAVED_VIEW, 'reason' => 'not_enabled'];
            } catch (AiDriverUnavailableException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_SAVED_VIEW, 'reason' => 'driver_unavailable'];
            } catch (AiProposalException $e) {
                if ($e->errorCode !== 'ai_proposal_empty') {
                    throw $e;
                }

                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_SAVED_VIEW, 'reason' => 'empty'];
                $ambiguities = [...$ambiguities, ...$e->ambiguities];
                $droppedFields = [...$droppedFields, ...$e->droppedFields];
            } catch (TableQueryTimeoutException) {
                $skippedSections[] = ['key' => AiCompoundProposal::SECTION_SAVED_VIEW, 'reason' => 'empty'];
            }
        }

        $ambiguities = $this->sanitizeStringList($ambiguities, 240, 6);
        $droppedFields = array_slice(array_values(array_unique(array_merge(
            $droppedFields,
            $this->collectSectionDroppedFields($query, $formatting, $savedView),
        ))), 0, 50);

        if ($query === null && $formatting === null && $savedView === null) {
            throw AiProposalException::emptyProposal(
                ambiguities: $ambiguities,
                droppedFields: $droppedFields,
                message: trans('tabula::tabula.ai.compound.proposal_empty'),
            );
        }

        $availableSections = [];
        if ($query !== null) {
            $availableSections[] = AiCompoundProposal::SECTION_QUERY;
        }
        if ($formatting !== null) {
            $availableSections[] = AiCompoundProposal::SECTION_FORMATTING;
        }
        if ($savedView !== null) {
            $availableSections[] = AiCompoundProposal::SECTION_SAVED_VIEW;
        }
        if ($query !== null && $query->chartProposal !== null) {
            $availableSections[] = AiCompoundProposal::SECTION_CHART;
        }

        $schemaHash = $this->resolveSchemaHash($query, $formatting, $savedView);
        $explanation = $this->resolveExplanation($query, $formatting, $savedView);
        $confidence = $this->resolveConfidence($query, $formatting, $savedView);

        if ($savedView !== null && $savedView->warnings !== []) {
            $warnings = [...$warnings, ...$savedView->warnings];
        }

        $warnings = $this->sanitizeStringList($warnings, 240, 10);
        $usage = $this->sumUsagesIfAllPresent($query, $formatting, $savedView);
        $cached = ($query?->cached ?? false) || ($formatting?->cached ?? false) || ($savedView?->cached ?? false);

        return new AiCompoundProposal(
            proposalId: 'tb_ai_cmp_'.(string) Str::ulid(),
            schemaHash: $schemaHash,
            query: $query,
            formatting: $formatting,
            savedView: $savedView,
            availableSections: $availableSections,
            skippedSections: $skippedSections,
            explanation: $explanation,
            confidence: $confidence,
            warnings: $warnings,
            droppedFields: $droppedFields,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  list<string>  $requestedSections
     * @return list<string>
     */
    private function normalizeRequestedSections(array $requestedSections): array
    {
        $requestedLookup = [];

        foreach ($requestedSections as $section) {
            if (is_string($section)) {
                $clean = strtolower(trim($section));

                if ($clean !== '') {
                    $requestedLookup[$clean] = true;
                }
            }
        }

        $normalized = [];

        foreach (self::CANONICAL_SECTIONS as $canonical) {
            if (isset($requestedLookup[$canonical])) {
                $normalized[] = $canonical;
            }
        }

        return $normalized;
    }

    /**
     * @return 'supported'|'unsupported'|'null_or_unavailable'
     */
    private function checkSavedViewDriverSupport(TableConfig $config): string
    {
        $manager = $this->aiManager ?? (Container::getInstance()->bound(AiManager::class)
            ? Container::getInstance()->make(AiManager::class)
            : null);

        if ($manager === null) {
            return 'supported';
        }

        try {
            $driverName = $manager->resolveDriverName($config);
            $driver = $manager->driver($driverName);
        } catch (AiDriverUnavailableException) {
            return 'null_or_unavailable';
        }

        if ($driver instanceof NullAiDriver) {
            return 'null_or_unavailable';
        }

        return $driver instanceof SupportsAiSavedViews ? 'supported' : 'unsupported';
    }

    private function shouldDegradeQuery(AiProposalException|TableQueryTimeoutException $e): bool
    {
        if ($e instanceof TableQueryTimeoutException) {
            return true;
        }

        return $e->errorCode === 'ai_proposal_empty';
    }

    private function isCapacityException(ValidationException $e): bool
    {
        foreach ($e->errors() as $messages) {
            foreach (is_array($messages) ? $messages : [] as $msg) {
                $lower = strtolower((string) $msg);
                if (str_contains($lower, 'maximum') || str_contains($lower, 'limit') || str_contains($lower, 'exceed')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function resolveSchemaHash(
        ?AiQueryProposal $query,
        ?AiFormattingProposal $formatting,
        ?AiSavedViewProposal $savedView,
    ): string {
        foreach ([$query?->schemaHash, $formatting?->schemaHash, $savedView?->schemaHash] as $hash) {
            if (is_string($hash) && $hash !== '') {
                return $hash;
            }
        }

        return '';
    }

    private function resolveExplanation(
        ?AiQueryProposal $query,
        ?AiFormattingProposal $formatting,
        ?AiSavedViewProposal $savedView,
    ): string {
        foreach ([$query?->explanation, $formatting?->explanation, $savedView?->explanation] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return AiQueryProposalValidator::sanitizePlainText($candidate, 500);
            }
        }

        return AiQueryProposalValidator::sanitizePlainText(
            (string) trans('tabula::tabula.ai.compound.explanation_fallback'),
            500,
        );
    }

    private function resolveConfidence(
        ?AiQueryProposal $query,
        ?AiFormattingProposal $formatting,
        ?AiSavedViewProposal $savedView,
    ): float {
        $confidences = [];

        if ($query !== null) {
            $confidences[] = $query->confidence;
        }
        if ($formatting !== null) {
            $confidences[] = $formatting->confidence;
        }
        if ($savedView !== null) {
            $confidences[] = $savedView->confidence;
        }

        if ($confidences === []) {
            return 0.0;
        }

        return round(max(0.0, min(1.0, min($confidences))), 2);
    }

    /**
     * @return list<string>
     */
    private function collectSectionDroppedFields(
        ?AiQueryProposal $query,
        ?AiFormattingProposal $formatting,
        ?AiSavedViewProposal $savedView,
    ): array {
        $tokens = [];

        if ($query !== null) {
            foreach ($query->droppedFields as $field) {
                $tokens[] = $field;
            }
        }

        if ($formatting !== null) {
            foreach ($formatting->droppedRules as $entry) {
                $tokens[] = "rule_{$entry['index']}:{$entry['reason']}";
            }
        }

        if ($savedView !== null) {
            foreach ($savedView->droppedFields as $field) {
                $tokens[] = $field;
            }
            foreach ($savedView->formattingDroppedRules as $entry) {
                $tokens[] = "formatting_rules.{$entry['index']}:{$entry['reason']}";
            }
        }

        return $tokens;
    }

    private function sumUsagesIfAllPresent(
        ?AiQueryProposal $query,
        ?AiFormattingProposal $formatting,
        ?AiSavedViewProposal $savedView,
    ): ?AiTokenUsage {
        $present = array_values(array_filter([$query, $formatting, $savedView], static fn (mixed $s): bool => $s !== null));

        if ($present === []) {
            return null;
        }

        $usages = [];

        foreach ($present as $section) {
            if ($section->usage === null) {
                return null;
            }

            $usages[] = $section->usage;
        }

        $inputTokens = 0;
        $outputTokens = 0;
        $totalTokens = 0;
        $thoughtTokens = 0;
        $cachedTokens = 0;
        $estimatedCostUsd = null;
        $estimated = false;

        foreach ($usages as $u) {
            $inputTokens += $u->inputTokens;
            $outputTokens += $u->outputTokens;
            $totalTokens += $u->totalTokens;
            $thoughtTokens += $u->thoughtTokens;
            $cachedTokens += $u->cachedTokens;

            if ($u->estimatedCostUsd !== null) {
                $estimatedCostUsd = ($estimatedCostUsd ?? 0.0) + $u->estimatedCostUsd;
            }

            if ($u->estimated) {
                $estimated = true;
            }
        }

        return new AiTokenUsage(
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            totalTokens: $totalTokens,
            estimatedCostUsd: $estimatedCostUsd,
            thoughtTokens: $thoughtTokens,
            cachedTokens: $cachedTokens,
            estimated: $estimated,
        );
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function sanitizeStringList(array $items, int $maxLength, int $limit): array
    {
        $clean = [];

        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = AiQueryProposalValidator::sanitizePlainText((string) $item, $maxLength);

            if ($text !== '' && ! in_array($text, $clean, true)) {
                $clean[] = $text;
            }

            if (count($clean) >= $limit) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Translate query-shaped ui_state into the saved-view ['columns' => ...] shape expected by proposeSavedView().
     *
     * @param  array<string, mixed>  $rawUiState
     * @return array<string, mixed>
     */
    private function normalizeUiStateForSavedView(array $rawUiState): array
    {
        $columns = is_array($rawUiState['columns'] ?? null) ? $rawUiState['columns'] : [];

        if (! array_key_exists('visible', $columns)
            && is_array($rawUiState['column_visibility'] ?? null)
            && $rawUiState['column_visibility'] !== []
        ) {
            $visible = [];

            foreach ($rawUiState['column_visibility'] as $colKey => $isVisible) {
                if (filter_var($isVisible, FILTER_VALIDATE_BOOLEAN)) {
                    $visible[] = (string) $colKey;
                }
            }

            $columns['visible'] = $visible;
        }

        if (! array_key_exists('order', $columns)
            && is_array($rawUiState['column_order'] ?? null)
            && $rawUiState['column_order'] !== []
        ) {
            $order = array_values(array_filter(
                $rawUiState['column_order'],
                static fn (mixed $item): bool => is_string($item) && $item !== '',
            ));

            if ($order !== []) {
                $columns['order'] = $order;
            }
        }

        if (! array_key_exists('pinned', $columns)
            && is_array($rawUiState['column_pinning'] ?? null)
            && $rawUiState['column_pinning'] !== []
        ) {
            $pinning = $rawUiState['column_pinning'];
            $left = is_array($pinning['left'] ?? null)
                ? array_values(array_filter($pinning['left'], static fn (mixed $item): bool => is_string($item) && $item !== ''))
                : [];
            $right = is_array($pinning['right'] ?? null)
                ? array_values(array_filter($pinning['right'], static fn (mixed $item): bool => is_string($item) && $item !== ''))
                : [];

            if (is_array($pinning['left'] ?? null) || is_array($pinning['right'] ?? null)) {
                $columns['pinned'] = [
                    'left' => $left,
                    'right' => $right,
                ];
            }
        }

        if (! array_key_exists('widths', $columns)
            && is_array($rawUiState['column_widths'] ?? null)
            && $rawUiState['column_widths'] !== []
        ) {
            $widths = [];

            foreach ($rawUiState['column_widths'] as $colKey => $width) {
                if (is_int($width) || (is_float($width) && is_finite($width))) {
                    $widths[(string) $colKey] = $width;
                }
            }

            if ($widths !== []) {
                $columns['widths'] = $widths;
            }
        }

        return $columns !== [] ? ['columns' => $columns] : [];
    }
}
