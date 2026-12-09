<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Stateless validator sanitizing untrusted LLM row_drill_down rules through TableRequestValidator,
 * enforcing capability/action auto-gating, tab/sub-table allowlists, and prototype-pollution rejection.
 */
final class AiRowDrillDownProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'action',
        'filter_state',
        'search',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
        'detail_tab',
        'sub_table_key',
        'target_linked_tables',
    ];

    /** @var list<string> */
    private const array QUERY_RULE_KEYS = [
        'filter_state',
        'search',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
        private readonly ?AiProposalFieldSanitizer $fieldSanitizer = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $rawDrillDown
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @param  array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     sortableSet: array<string, int>,
     *     tabLabels: array<string, string>,
     *     presetLabels: array<string, string>,
     *     groupLabels: array<string, string>,
     *     modeLabels: array<string, string>,
     *     colLabels: array<string, string>,
     * }|null  $schemaContext
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        mixed $rawDrillDown,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
        ?array $schemaContext = null,
    ): ?AiRowDrillDownRule {
        if ($rawDrillDown === null) {
            return null;
        }

        if (! $schema->rowDrillDownEnabled) {
            $droppedFields[] = 'row_drill_down';

            return null;
        }

        if (! is_array($rawDrillDown) || ($rawDrillDown !== [] && array_is_list($rawDrillDown))) {
            $droppedFields[] = 'row_drill_down';

            return null;
        }

        $sanitizer = $this->fieldSanitizer ?? new AiProposalFieldSanitizer;

        foreach (array_keys($rawDrillDown) as $rawKey) {
            $key = (string) $rawKey;

            if (AiProposalFieldSanitizer::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = "row_drill_down.{$key}";
            }
        }

        $rawAction = $rawDrillDown['action'] ?? null;
        $action = is_string($rawAction) ? strtolower(trim($rawAction)) : null;

        if (! in_array($action, ['open_detail', 'focus_link_bus', 'both'], true)) {
            $droppedFields[] = 'row_drill_down.action';

            return null;
        }

        if ($action === 'open_detail' && ! $schema->canOpenDetail) {
            $droppedFields[] = 'row_drill_down.action';

            return null;
        }

        if ($action === 'focus_link_bus' && ! $schema->canFocusLinkBus) {
            $droppedFields[] = 'row_drill_down.action';

            return null;
        }

        if ($action === 'both') {
            if (! $schema->canOpenDetail && ! $schema->canFocusLinkBus) {
                $droppedFields[] = 'row_drill_down.action';

                return null;
            }

            if ($schema->canOpenDetail && ! $schema->canFocusLinkBus) {
                $action = 'open_detail';
                $droppedFields[] = 'row_drill_down.action_downgraded';
                $ambiguities = $sanitizer->sanitizeAmbiguities([
                    ...$ambiguities,
                    'Cross-table link focus is unavailable on this table; downgraded action to open_detail.',
                ]);
            } elseif (! $schema->canOpenDetail && $schema->canFocusLinkBus) {
                $action = 'focus_link_bus';
                $droppedFields[] = 'row_drill_down.action_downgraded';
                $ambiguities = $sanitizer->sanitizeAmbiguities([
                    ...$ambiguities,
                    'Row detail panel is unavailable on this table; downgraded action to focus_link_bus.',
                ]);
            }
        }

        $allowsDetailTargets = $action === 'open_detail' || $action === 'both';
        $detailTab = $this->sanitizeDetailTarget(
            rawValue: $rawDrillDown['detail_tab'] ?? null,
            allowed: $allowsDetailTargets,
            allowlist: $schema->detailTabs,
            dropKey: 'row_drill_down.detail_tab',
            droppedFields: $droppedFields,
            sanitizer: $sanitizer,
        );
        $subTableKey = $this->sanitizeDetailTarget(
            rawValue: $rawDrillDown['sub_table_key'] ?? null,
            allowed: $allowsDetailTargets,
            allowlist: $schema->subTables,
            dropKey: 'row_drill_down.sub_table_key',
            droppedFields: $droppedFields,
            sanitizer: $sanitizer,
        );

        $allowsLinkTargets = $action === 'focus_link_bus' || $action === 'both';
        $targetLinkedTables = $this->sanitizeTargetLinkedTables(
            rawValue: $rawDrillDown['target_linked_tables'] ?? null,
            allowed: $allowsLinkTargets,
            schemaLinkedTables: $schema->linkedTables,
            droppedFields: $droppedFields,
        );

        $rawQueryFields = [];

        foreach (self::QUERY_RULE_KEYS as $qKey) {
            if (! array_key_exists($qKey, $rawDrillDown)) {
                continue;
            }

            if ($qKey === 'filter_state') {
                $rawQueryFields['filters'] = $rawDrillDown['filter_state'];
            } else {
                $rawQueryFields[$qKey] = $rawDrillDown[$qKey];
            }
        }

        $context = $schemaContext ?? $sanitizer->buildSchemaContext($schema);
        $rulePatch = $sanitizer->sanitizeQueryFields(
            rawInput: $rawQueryFields,
            schema: $schema,
            schemaContext: $context,
            mergeMode: 'replace',
            currentState: [],
            allowedKeys: AiProposalFieldSanitizer::DRILL_DOWN_QUERY_KEYS,
            droppedFields: $droppedFields,
            dropPrefix: 'row_drill_down.',
            filtersDropKey: 'filter_state',
            reportUnknownKeys: false,
        );

        if ($rulePatch === []) {
            $droppedFields[] = 'row_drill_down';

            return null;
        }

        $strictConfig = (clone $config)->strictApiValidation(true);
        $validatedQueryState = $sanitizer->validateIteratively(
            requestValidator: $this->requestValidator,
            table: $table,
            strictConfig: $strictConfig,
            baseState: [],
            patch: $rulePatch,
            mergeMode: 'replace',
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
            dropPrefix: 'row_drill_down.',
            filtersDropKey: 'filter_state',
            throwOnEmpty: false,
        );

        if ($validatedQueryState === null || $rulePatch === []) {
            $droppedFields[] = 'row_drill_down';

            return null;
        }

        $ruleChips = $sanitizer->buildChips($rulePatch, $context);

        return new AiRowDrillDownRule(
            action: $action,
            detailTab: $detailTab,
            subTableKey: $subTableKey,
            targetLinkedTables: $targetLinkedTables,
            rulePatch: $rulePatch,
            validatedQueryState: $validatedQueryState,
            ruleChips: $ruleChips,
        );
    }

    /**
     * @param  list<array{key: string, label: string}>  $allowlist
     * @param  list<string>  $droppedFields
     */
    private function sanitizeDetailTarget(
        mixed $rawValue,
        bool $allowed,
        array $allowlist,
        string $dropKey,
        array &$droppedFields,
        AiProposalFieldSanitizer $sanitizer,
    ): ?string {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        if (! $allowed || ! is_string($rawValue)) {
            $droppedFields[] = $dropKey;

            return null;
        }

        $clean = trim($sanitizer->stripControlBytes($rawValue));

        if ($clean === '') {
            return null;
        }

        if ($allowlist !== []) {
            foreach ($allowlist as $option) {
                if ($option['key'] === $clean) {
                    return $option['key'];
                }
            }

            $lower = mb_strtolower($clean);

            foreach ($allowlist as $option) {
                if (mb_strtolower($option['key']) === $lower || mb_strtolower($option['label']) === $lower) {
                    return $option['key'];
                }
            }

            $droppedFields[] = $dropKey;

            return null;
        }

        if (preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $clean) !== 1) {
            $droppedFields[] = $dropKey;

            return null;
        }

        return $clean;
    }

    /**
     * @param  list<array{key: string, label: string}>  $schemaLinkedTables
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    private function sanitizeTargetLinkedTables(
        mixed $rawValue,
        bool $allowed,
        array $schemaLinkedTables,
        array &$droppedFields,
    ): array {
        if ($rawValue === null) {
            return [];
        }

        if (! $allowed) {
            if ($rawValue !== []) {
                $droppedFields[] = 'row_drill_down.target_linked_tables';
            }

            return [];
        }

        if (! is_array($rawValue) || AiProposalFieldSanitizer::hasPrototypePollutionKeys($rawValue)) {
            $droppedFields[] = 'row_drill_down.target_linked_tables';

            return [];
        }

        $allowedKeys = [];

        foreach ($schemaLinkedTables as $entry) {
            $allowedKeys[$entry['key']] = true;
        }

        $selected = [];

        foreach ($rawValue as $item) {
            if (! is_string($item) || $item === '' || ! isset($allowedKeys[$item])) {
                $suffix = is_scalar($item) && (string) $item !== '' ? '.'.(string) $item : '';
                $droppedFields[] = "row_drill_down.target_linked_tables{$suffix}";

                continue;
            }

            if (! in_array($item, $selected, true)) {
                $selected[] = $item;
            }
        }

        return $selected;
    }
}
