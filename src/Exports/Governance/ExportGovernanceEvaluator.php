<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use ReflectionFunction;
use ReflectionNamedType;
use Stringable;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxWorkbookPlanner;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\ContainerConfig;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\Support\ScalarNormalizer;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Stateless Octane-safe orchestrator evaluating export governance config, reason validation, redaction plans, approval triggers, and audit context.
 */
final class ExportGovernanceEvaluator
{
    /** @var WeakMap<Request, array<int, array{config: ExportGovernanceConfig, profile: ?ExportRedactionProfile}>>|null */
    private static ?WeakMap $profileCache = null;

    public function __construct(
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$profileCache === null) {
            return;
        }

        if ($request === null) {
            self::$profileCache = null;

            return;
        }

        unset(self::$profileCache[$request]);
    }

    public function resolveConfig(ExportConfig $exportConfig, AbstractTable $table): ?ExportGovernanceConfig
    {
        if ($exportConfig->isGovernanceDisabled()) {
            return null;
        }

        $explicit = $exportConfig->getGovernance();

        if ($explicit !== null) {
            return $explicit;
        }

        if (! ContainerConfig::bool('tabula.exports.governance.enabled', false)) {
            return null;
        }

        $defaults = ContainerConfig::array('tabula.exports.governance.defaults');
        $config = ExportGovernanceConfig::make();

        $reasonDefault = $this->resolveDefaultEntry($defaults['reason'] ?? null);

        if ($reasonDefault instanceof ExportReasonConfig) {
            $config->reason($reasonDefault);
        } elseif (is_array($reasonDefault)) {
            $config->reason(ExportReasonConfig::fromArray($reasonDefault));
        }

        $quotaDefault = $this->resolveDefaultEntry($defaults['quota'] ?? null);

        if ($quotaDefault instanceof ExportQuotaConfig) {
            $config->quota($quotaDefault);
        } elseif (is_array($quotaDefault)) {
            $config->quota(ExportQuotaConfig::fromArray($quotaDefault));
        }

        $approvalDefault = $this->resolveDefaultEntry($defaults['approval'] ?? null);

        if ($approvalDefault instanceof ExportApprovalConfig) {
            $config->approval($approvalDefault);
        } elseif (is_array($approvalDefault)) {
            $config->approval(ExportApprovalConfig::fromArray($approvalDefault));
        }

        $auditStore = ContainerConfig::string('tabula.exports.governance.audit_store', 'event_only');
        $config->audit(enabled: true, store: $auditStore);

        return $config;
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $resolver = ContainerConfig::get('tabula.exports.governance.tenant_resolver');

        if ($resolver !== null) {
            $value = null;

            if ($resolver instanceof Closure) {
                $value = $resolver($request);
            } elseif (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);
                $value = is_callable($instance) ? $instance($request) : null;
            } elseif (is_callable($resolver)) {
                $value = $resolver($request);
            }

            $normalized = ScalarNormalizer::toNullableString($value);

            return $normalized !== null && $normalized !== '' ? $normalized : null;
        }

        return $this->resolvePreferenceManager()->resolveTenantScope($request);
    }

    /**
     * Normalize host route parameters into a canonical scope string matching RowKeyEncoderManager::routeScope().
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveRouteScope(AbstractTable $table): string
    {
        $params = $table->context()->routeParameters();

        if ($params === []) {
            return '';
        }

        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[(string) $key] = $this->normalizeScopeValue($value, parentMode: false);
        }

        ksort($normalized);

        return json_encode($normalized, JSON_THROW_ON_ERROR);
    }

    /**
     * Normalize parent models and scope chain keys into a user-independent canonical parent scope string.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveParentScope(AbstractTable $table): string
    {
        $context = $table->context();
        $parents = $context->parents();
        $scopeChain = $context->scopeChain();
        $rootTableClass = $context->rootTableClass();

        if ($parents === [] && $scopeChain === [] && $rootTableClass === null) {
            return '';
        }

        $normalizedParents = [];

        foreach ($parents as $key => $value) {
            $normalizedParents[(string) $key] = $this->normalizeScopeValue($value, parentMode: true);
        }

        ksort($normalizedParents);

        $normalizedChain = [];

        foreach ($scopeChain as $link) {
            $normalizedChain[] = [
                'type' => (string) ($link['type'] ?? ''),
                'key' => (string) ($link['key'] ?? ''),
            ];
        }

        return json_encode([
            'root' => $rootTableClass,
            'chain' => $normalizedChain,
            'parents' => $normalizedParents,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Verify whether a persisted status or approval record matches the resolved HTTP table and request scope.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $record
     */
    public function matchesStatusScope(array $record, AbstractTable $table): bool
    {
        if (($record['table_name'] ?? null) !== $table->name()) {
            return false;
        }

        if (array_key_exists('table_class', $record) && $record['table_class'] !== $table::class) {
            return false;
        }

        if (array_key_exists('route_scope', $record) && $record['route_scope'] !== $this->resolveRouteScope($table)) {
            return false;
        }

        if (array_key_exists('parent_scope', $record) && $record['parent_scope'] !== $this->resolveParentScope($table)) {
            return false;
        }

        return true;
    }

    /**
     * Verify whether a persisted approval record strictly matches the resolved HTTP table and tenant scope.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function matchesApprovalScope(ExportApprovalRecord $record, AbstractTable $table, Request $request): bool
    {
        return $record->tableClass === $table::class
            && $record->tableName === $table->name()
            && $record->tenantScope === $this->resolveTenantScope($request)
            && $record->routeScope === $this->resolveRouteScope($table)
            && $record->parentScope === $this->resolveParentScope($table);
    }

    /**
     * @return array{code: ?string, note: ?string}
     */
    public function validateReason(Request $request, ExportGovernanceConfig $governance): array
    {
        $reasonConfig = $governance->getReason();

        if ($reasonConfig === null) {
            return ['code' => null, 'note' => null];
        }

        $rawCode = $request->input('reason_code');
        $rawNote = $request->input('reason_note');

        $code = is_string($rawCode) ? (trim($rawCode) !== '' ? trim($rawCode) : null) : $rawCode;
        $note = is_string($rawNote) ? (trim($rawNote) !== '' ? trim($rawNote) : null) : $rawNote;

        $presets = $reasonConfig->getPresets();
        $presetCodes = array_keys($presets);
        $required = $reasonConfig->isRequired();
        $allowCustom = $reasonConfig->allowsCustomReason();
        $requireNoteWhenPreset = $reasonConfig->getRequireNoteWhenPreset();
        $minLength = $reasonConfig->getMinLength();
        $maxLength = $reasonConfig->getMaxLength();

        $codeRules = [];

        if ($presets !== [] && $required) {
            $allowed = $allowCustom ? array_values(array_unique([...$presetCodes, 'other'])) : $presetCodes;
            $codeRules = ['required', 'string', 'max:128', Rule::in($allowed)];
        } else {
            $codeRules = ['nullable', 'string', 'max:128'];

            if (! $allowCustom && $presets !== [] && $code !== null && $code !== '') {
                $codeRules[] = Rule::in($presetCodes);
            }
        }

        $codeStr = is_string($code) ? $code : null;
        $noteRequired = ($required && $presets === [])
            || ($required && ($codeStr === null || $codeStr === '' || $codeStr === 'other'))
            || ($codeStr !== null && in_array($codeStr, $requireNoteWhenPreset, true));

        $noteRules = [
            $noteRequired ? 'required' : 'nullable',
            'string',
            "max:{$maxLength}",
        ];

        $noteFilled = is_string($note) && $note !== '';

        if (($noteRequired || $noteFilled) && $minLength > 0) {
            $noteRules[] = "min:{$minLength}";
        }

        $rules = [
            'reason_code' => $codeRules,
            'reason_note' => $noteRules,
        ];

        $messages = FriendlyValidationMessages::forRules($rules, [], [
            'reason_code' => 'Export reason',
            'reason_note' => 'Justification note',
        ]);

        Validator::make(
            [
                'reason_code' => $code,
                'reason_note' => $note,
            ],
            $rules,
            $messages,
        )->validate();

        return [
            'code' => is_string($code) ? $code : null,
            'note' => is_string($note) ? $note : null,
        ];
    }

    public function resolveActiveProfile(ExportGovernanceConfig $governance, Request $request): ?ExportRedactionProfile
    {
        self::$profileCache ??= new WeakMap;

        $bucket = self::$profileCache[$request] ?? [];
        $objId = spl_object_id($governance);

        if (isset($bucket[$objId]) && $bucket[$objId]['config'] === $governance) {
            return $bucket[$objId]['profile'];
        }

        $profile = $this->evaluateActiveProfile($governance, $request);

        $bucket = self::$profileCache[$request] ?? [];
        $bucket[$objId] = [
            'config' => $governance,
            'profile' => $profile,
        ];
        self::$profileCache[$request] = $bucket;

        return $profile;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $requestedKeys
     * @param  list<Column<mixed>>  $allColumns
     */
    public function resolveRedactionPlan(
        array $visibleColumns,
        array $requestedKeys,
        ExportGovernanceConfig $governance,
        Request $request,
        array $allColumns = [],
    ): ExportRedactionPlan {
        $profile = $this->resolveActiveProfile($governance, $request);
        $columnStrategies = [];
        $omittedColumns = [];
        $permittedMaskedColumns = [];
        $unmaskedSensitiveColumns = [];
        $sensitiveColumns = [];
        /** @var array<string, Column<mixed>> $visibleByKey */
        $visibleByKey = [];
        /** @var array<string, array{column: Column<mixed>, is_masked_cell: bool, masked_allows_unmasked: bool, is_sensitive: bool}> $visibleMeta */
        $visibleMeta = [];

        $requestedSet = $requestedKeys !== [] ? array_flip($requestedKeys) : null;

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $visibleByKey[$key] = $column;
            $component = $column->getComponent();
            $isMaskedCell = $component instanceof MaskedTextCell;
            $maskedAllowsUnmasked = $isMaskedCell && $component->allowsExportUnmasked($request);
            $isSensitive = $column->isSensitive();

            if ($isSensitive || $isMaskedCell) {
                $sensitiveColumns[] = $key;
            }

            $childSheetKey = $column->getExportChildSheet()?->getKey();
            $profileRule = $profile?->getColumnRule($key)
                ?? ($childSheetKey !== null ? $profile?->getColumnRule($childSheetKey) : null);
            $profileDefault = $isSensitive ? $profile?->getDefaultForSensitive() : null;
            $columnRule = $column->getExportRedaction();
            $candidate = $profileRule ?? $profileDefault ?? $columnRule;

            $strategy = RedactionStrategy::Allow->value;

            if ($isMaskedCell && ! $maskedAllowsUnmasked) {
                if ($candidate === RedactionStrategy::Omit) {
                    $strategy = RedactionStrategy::Omit->value;
                } elseif (
                    $profile !== null
                    && $profile->allowsUnmaskingMaskedCells()
                    && $profile->isAuthorized($request)
                    && $candidate === RedactionStrategy::Allow
                ) {
                    $strategy = RedactionStrategy::Allow->value;
                    $permittedMaskedColumns[] = $key;
                } elseif ($profile !== null && $profile->shouldMaskMaskedCells()) {
                    $permittedMaskedColumns[] = $key;

                    if ($candidate instanceof Closure) {
                        $strategy = 'custom';
                    } elseif ($candidate instanceof RedactionStrategy && $candidate !== RedactionStrategy::Allow) {
                        $strategy = $candidate->value;
                    } else {
                        $strategy = RedactionStrategy::Mask->value;
                    }
                } else {
                    $strategy = RedactionStrategy::Omit->value;
                }
            } elseif ($isMaskedCell && $maskedAllowsUnmasked) {
                $permittedMaskedColumns[] = $key;

                if ($candidate instanceof Closure) {
                    $strategy = 'custom';
                } elseif ($candidate instanceof RedactionStrategy) {
                    $strategy = $candidate->value;
                } else {
                    $strategy = RedactionStrategy::Allow->value;
                }
            } else {
                if ($candidate instanceof Closure) {
                    $strategy = 'custom';
                } elseif ($candidate instanceof RedactionStrategy) {
                    $strategy = $candidate->value;
                } elseif ($isSensitive) {
                    $strategy = RedactionStrategy::Mask->value;
                } else {
                    $strategy = RedactionStrategy::Allow->value;
                }
            }

            $columnStrategies[$key] = $strategy;
            $visibleMeta[$key] = [
                'column' => $column,
                'is_masked_cell' => $isMaskedCell,
                'masked_allows_unmasked' => $maskedAllowsUnmasked,
                'is_sensitive' => $isSensitive,
            ];

            if ($strategy === RedactionStrategy::Omit->value) {
                $omittedColumns[] = $key;
            }
        }

        if ($profile !== null) {
            foreach ($profile->getColumnRules() as $ruleKey => $rule) {
                if (isset($columnStrategies[$ruleKey])) {
                    continue;
                }

                $strategy = $rule instanceof Closure
                    ? 'custom'
                    : $rule->value;

                $columnStrategies[$ruleKey] = $strategy;

                if ($strategy === RedactionStrategy::Omit->value) {
                    $omittedColumns[] = $ruleKey;
                }
            }
        }

        $preliminaryPlan = new ExportRedactionPlan(
            profileName: $profile?->getName(),
            profileLabel: $profile?->getLabel(),
            columnStrategies: $columnStrategies,
            omittedColumns: $omittedColumns,
            unmaskedSensitiveColumns: [],
            permittedMaskedColumns: $permittedMaskedColumns,
            hashLength: $profile?->getHashLength() ?? 16,
            placeholder: $profile?->getPlaceholder() ?? '[REDACTED]',
        );

        $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey(
            $allColumns !== [] ? $allColumns : $visibleColumns,
            $visibleColumns,
        );

        /** @var array<string, string> $resolvedRuleKeys */
        $resolvedRuleKeys = [];

        foreach ($visibleColumns as $column) {
            if ($column->getExportChildSheet() === null) {
                continue;
            }

            $key = $column->getKey();
            $meta = $visibleMeta[$key];
            $baseStrategy = $columnStrategies[$key];

            if ($baseStrategy === RedactionStrategy::Omit->value) {
                continue;
            }

            $childRedaction = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction(
                column: $column,
                allColumnsByKey: $allColumnsByKey,
                request: $request,
                redactionPlan: $preliminaryPlan,
            );

            if ($childRedaction['strategy'] === RedactionStrategy::Omit->value) {
                $columnStrategies[$key] = RedactionStrategy::Omit->value;

                if (! in_array($key, $omittedColumns, true)) {
                    $omittedColumns[] = $key;
                }

                $permittedMaskedColumns = array_values(array_filter(
                    $permittedMaskedColumns,
                    static fn (string $k): bool => $k !== $key,
                ));
            } elseif ($childRedaction['is_composite_override']) {
                if (
                    ! ($meta['is_masked_cell']
                        && ! $meta['masked_allows_unmasked']
                        && $childRedaction['strategy'] === RedactionStrategy::Allow->value)
                ) {
                    $columnStrategies[$key] = $childRedaction['strategy'];
                    $resolvedRuleKeys[$key] = $childRedaction['rule_key'];
                }
            } elseif (
                $baseStrategy === RedactionStrategy::Allow->value
                && $childRedaction['strategy'] !== RedactionStrategy::Allow->value
            ) {
                $columnStrategies[$key] = $childRedaction['strategy'];
                $resolvedRuleKeys[$key] = $childRedaction['rule_key'];
            }
        }

        $this->applyFormulaColumnGovernance(
            allColumnsByKey: $allColumnsByKey,
            visibleByKey: $visibleByKey,
            profile: $profile,
            request: $request,
            columnStrategies: $columnStrategies,
            omittedColumns: $omittedColumns,
            permittedMaskedColumns: $permittedMaskedColumns,
            sensitiveColumns: $sensitiveColumns,
            visibleMeta: $visibleMeta,
        );

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $strategy = $columnStrategies[$key];

            if ($strategy === RedactionStrategy::Omit->value) {
                continue;
            }

            $meta = $visibleMeta[$key];
            $isSelected = $requestedSet !== null
                ? isset($requestedSet[$key])
                : ($column->isExportable() && (! $meta['is_masked_cell'] || in_array($key, $permittedMaskedColumns, true)));

            if ($isSelected && $meta['is_sensitive'] && $strategy === RedactionStrategy::Allow->value) {
                $unmaskedSensitiveColumns[] = $key;
            }
        }

        return new ExportRedactionPlan(
            profileName: $profile?->getName(),
            profileLabel: $profile?->getLabel(),
            columnStrategies: $columnStrategies,
            omittedColumns: $omittedColumns,
            unmaskedSensitiveColumns: $unmaskedSensitiveColumns,
            permittedMaskedColumns: $permittedMaskedColumns,
            hashLength: $profile?->getHashLength() ?? 16,
            placeholder: $profile?->getPlaceholder() ?? '[REDACTED]',
            resolvedRuleKeys: $resolvedRuleKeys,
            sensitiveColumns: array_values(array_unique($sensitiveColumns)),
        );
    }

    /**
     * Enforce fail-closed redaction and sensitivity propagation on every FormulaColumn across visible and all columns.
     *
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, Column<mixed>>  $visibleByKey
     * @param  array<string, string>  $columnStrategies
     * @param  list<string>  $omittedColumns
     * @param  list<string>  $permittedMaskedColumns
     * @param  list<string>  $sensitiveColumns
     * @param  array<string, array{column: Column<mixed>, is_masked_cell: bool, masked_allows_unmasked: bool, is_sensitive: bool}>  $visibleMeta
     */
    private function applyFormulaColumnGovernance(
        array $allColumnsByKey,
        array $visibleByKey,
        ?ExportRedactionProfile $profile,
        Request $request,
        array &$columnStrategies,
        array &$omittedColumns,
        array &$permittedMaskedColumns,
        array &$sensitiveColumns,
        array &$visibleMeta,
    ): void {
        $forceOmit = static function (string $key) use (&$columnStrategies, &$omittedColumns, &$permittedMaskedColumns): void {
            $columnStrategies[$key] = RedactionStrategy::Omit->value;

            if (! in_array($key, $omittedColumns, true)) {
                $omittedColumns[] = $key;
            }

            $permittedMaskedColumns = array_values(array_filter(
                $permittedMaskedColumns,
                static fn (string $k): bool => $k !== $key,
            ));
        };

        foreach ($allColumnsByKey as $key => $col) {
            if (! $col instanceof FormulaColumn) {
                continue;
            }

            try {
                $ast = $col->parsedAst();
            } catch (Throwable) {
                $forceOmit($key);

                continue;
            }

            $hasHardBlockedDep = false;
            $hasSensitiveDep = false;
            $hasNonAllowDep = false;

            foreach ($ast->referencedColumns as $refKey) {
                $refCol = $allColumnsByKey[$refKey] ?? null;
                $refStrategy = $this->resolveFormulaDependencyStrategy($refKey, $refCol, $profile, $columnStrategies);

                $refIsVisible = isset($visibleByKey[$refKey]) && $refCol !== null && $refCol->isVisible($request);
                $refIsExportable = $refCol !== null && $refCol->isExportable();
                $refIsFormula = $refCol instanceof FormulaColumn;
                $refIsMaskedCell = $refCol !== null && $refCol->getComponent() instanceof MaskedTextCell;
                $refMaskedPermitted = $refIsMaskedCell && (
                    $refCol->getComponent()->allowsExportUnmasked($request)
                    || in_array($refKey, $permittedMaskedColumns, true)
                );

                if (
                    $refCol === null
                    || ! $refIsVisible
                    || ! $refIsExportable
                    || $refIsFormula
                    || $refStrategy === RedactionStrategy::Omit->value
                    || ($refIsMaskedCell && ! $refMaskedPermitted)
                ) {
                    $hasHardBlockedDep = true;
                }

                if (
                    ($refCol !== null && $refCol->isSensitive())
                    || $refIsMaskedCell
                    || in_array($refKey, $sensitiveColumns, true)
                ) {
                    $hasSensitiveDep = true;
                }

                if ($refStrategy !== RedactionStrategy::Allow->value) {
                    $hasNonAllowDep = true;
                }
            }

            $profileRule = $profile?->getColumnRule($key);

            if ($hasHardBlockedDep) {
                if (! ($profileRule instanceof Closure)) {
                    $forceOmit($key);

                    continue;
                }

                if ($hasSensitiveDep && ! in_array($key, $sensitiveColumns, true)) {
                    $sensitiveColumns[] = $key;
                }

                continue;
            }

            if ($hasSensitiveDep || $hasNonAllowDep) {
                $currentStrategy = $columnStrategies[$key] ?? RedactionStrategy::Allow->value;

                if ($currentStrategy === RedactionStrategy::Allow->value && $profileRule !== RedactionStrategy::Allow) {
                    $forceOmit($key);

                    continue;
                }

                if (
                    $currentStrategy !== RedactionStrategy::Omit->value
                    && ($hasSensitiveDep || ($currentStrategy === RedactionStrategy::Allow->value && $hasNonAllowDep))
                ) {
                    if (! in_array($key, $sensitiveColumns, true)) {
                        $sensitiveColumns[] = $key;
                    }

                    if (isset($visibleMeta[$key])) {
                        $visibleMeta[$key]['is_sensitive'] = true;
                    }
                }
            }
        }
    }

    /**
     * @param  Column<mixed>|null  $refCol
     * @param  array<string, string>  $columnStrategies
     */
    private function resolveFormulaDependencyStrategy(
        string $refKey,
        ?Column $refCol,
        ?ExportRedactionProfile $profile,
        array $columnStrategies,
    ): string {
        if (isset($columnStrategies[$refKey])) {
            return $columnStrategies[$refKey];
        }

        if ($refCol === null) {
            return RedactionStrategy::Omit->value;
        }

        $childSheetKey = $refCol->getExportChildSheet()?->getKey();
        $profileRule = $profile?->getColumnRule($refKey)
            ?? ($childSheetKey !== null ? $profile?->getColumnRule($childSheetKey) : null);
        $profileDefault = $refCol->isSensitive() ? $profile?->getDefaultForSensitive() : null;
        $candidate = $profileRule ?? $profileDefault ?? $refCol->getExportRedaction();

        if ($candidate instanceof Closure) {
            return 'custom';
        }

        if ($candidate instanceof RedactionStrategy) {
            return $candidate->value;
        }

        return $refCol->isSensitive()
            ? RedactionStrategy::Mask->value
            : RedactionStrategy::Allow->value;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Column<mixed>>  $allColumns
     * @return array<string, mixed>
     */
    public function buildSchema(
        ExportGovernanceConfig $governance,
        array $visibleColumns,
        Request $request,
        array $allColumns = [],
    ): array {
        $reasonSchema = $governance->getReason()?->toSchema();

        try {
            $plan = $this->resolveRedactionPlan($visibleColumns, [], $governance, $request, $allColumns);
            $profileName = $plan->profileName;
            $profileLabel = $plan->profileLabel;
            $columnRedactions = $plan->toSchemaColumnRedactions();
        } catch (ExportGovernanceException) {
            $profileName = null;
            $profileLabel = null;
            $columnRedactions = [];

            foreach ($visibleColumns as $col) {
                if ($col->isSensitive() || $col->getExportRedaction() !== null) {
                    $columnRedactions[$col->getKey()] = RedactionStrategy::Omit->value;
                }
            }
        }

        $quotaLimits = $governance->getQuota()?->toSchemaLimits();
        $approvalHints = $governance->getApproval()?->toSchemaHints();

        return [
            'reason' => $reasonSchema,
            'redaction_profile' => $profileName,
            'redaction_profile_label' => $profileLabel,
            'column_redactions' => $columnRedactions,
            'quota_limits' => $quotaLimits,
            'approval' => $approvalHints,
        ];
    }

    /**
     * @param  list<Column<mixed>>  $exportColumns
     */
    public function requiresApproval(
        ExportGovernanceConfig $governance,
        Request $request,
        int $rowCount,
        ExportRedactionPlan $plan,
        array $exportColumns,
    ): bool {
        $approval = $governance->getApproval();

        if ($approval === null) {
            return false;
        }

        $threshold = $approval->getRowThreshold();

        if ($threshold !== null && $rowCount > $threshold) {
            return true;
        }

        if ($approval->triggersOnSensitiveColumns()) {
            foreach ($exportColumns as $column) {
                if ($column->isSensitive() || in_array($column->getKey(), $plan->sensitiveColumns, true)) {
                    return true;
                }
            }
        }

        if ($approval->triggersOnUnmaskedSensitiveColumns() && $plan->unmaskedSensitiveColumns !== []) {
            return true;
        }

        $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);

        return $approval->evaluateCustomTrigger($request, $rowCount, $columnKeys);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $columnKeys
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     */
    public function computeFingerprint(
        AbstractTable $table,
        ?string $tenantScope,
        string $format,
        string $scope,
        array $columnKeys,
        ExportRedactionPlan $plan,
        TableQueryState $state,
        array $rawIds = [],
        array $excludedIds = [],
        ?XlsxMultiSelectMode $xlsxLayout = null,
    ): string {
        $sorts = array_map(
            static fn (mixed $clause): array => is_object($clause) && method_exists($clause, 'toArray')
                ? $clause->toArray()
                : (array) $clause,
            $state->sort,
        );

        $scopePayload = match ($scope) {
            'selected' => ['raw_ids' => array_values(array_map('strval', $rawIds))],
            'page' => ['page' => $state->page, 'per_page' => $state->perPage],
            default => ['excluded_ids' => array_values(array_map('strval', $excludedIds))],
        };

        $payload = [
            'table' => $table::class,
            'table_name' => $table->name(),
            'tenant_scope' => $tenantScope,
            'format' => $format,
            'scope' => $scope,
            'columns' => array_values($columnKeys),
            'redaction_profile' => $plan->profileName,
            'redacted_columns' => $plan->redactedColumnsForExport($columnKeys),
            'filters' => $state->filters,
            'filter_presets' => $state->filterPresets,
            'search' => $state->search,
            'tab' => $state->tab,
            'group_by' => $state->groupBy,
            'sort' => $sorts,
            'date_start' => $state->dateStart,
            'date_end' => $state->dateEnd,
            'date_period' => $state->datePeriod,
            'scope_params' => $scopePayload,
        ];

        if ($xlsxLayout !== null) {
            $payload['xlsx_layout'] = $xlsxLayout->value;
        }

        $canonical = $this->sortRecursive($payload);

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<string>  $columnKeys
     */
    public function buildAuditContext(
        string $exportId,
        string $fingerprint,
        AbstractTable $table,
        ?string $tenantScope,
        string $actorId,
        Request $request,
        string $format,
        string $scope,
        string $mode,
        int $rowCount,
        array $columnKeys,
        ExportRedactionPlan $plan,
        ExportGovernanceConfig $governance,
        TableQueryState $state,
        array $visibleColumns,
        array $visibleFilters,
        ?string $reasonCode,
        ?string $reasonNote,
        string $approvalStatus,
    ): ExportAuditContext {
        $user = $request->user();
        $actorType = null;
        $actorIdentifier = null;

        if ($user !== null) {
            $actorType = $user instanceof Model ? $user->getMorphClass() : $user::class;
            $rawIdent = $user->email ?? $user->name ?? $user->getAuthIdentifier();
            $actorIdentifier = is_scalar($rawIdent) ? (string) $rawIdent : null;
        }

        $ua = $request->userAgent();
        $uaHash = is_string($ua) && $ua !== '' ? hash('sha256', $ua) : null;

        $includeFilters = $governance->shouldIncludeAuditFilterSnapshot();
        $activeFilters = $includeFilters
            ? $this->sanitizeFilters($state->filters, $visibleColumns, $visibleFilters)
            : [];

        return new ExportAuditContext(
            exportId: $exportId,
            fingerprint: $fingerprint,
            tableClass: $table::class,
            tableName: $table->name(),
            tenantScope: $tenantScope,
            actorId: $actorId,
            actorType: $actorType,
            actorIdentifier: $actorIdentifier,
            ip: $request->ip(),
            userAgentHash: $uaHash,
            format: $format,
            scope: $scope,
            mode: $mode,
            rowCount: $rowCount,
            columns: array_values($columnKeys),
            redactionProfile: $plan->profileName,
            redactedColumns: $plan->redactedColumnsForExport($columnKeys),
            activeFilters: $activeFilters,
            search: $includeFilters ? $state->search : '',
            tab: $includeFilters ? $state->tab : null,
            reasonCode: $reasonCode,
            reasonNote: $reasonNote,
            approvalStatus: $approvalStatus,
            auditStore: $governance->getAuditStore(),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    public function sanitizeFilters(
        array $filters,
        array $visibleColumns,
        array $visibleFilters,
    ): array {
        if ($filters === []) {
            return [];
        }

        $sensitiveTargets = [];

        foreach ($visibleColumns as $column) {
            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
                $sensitiveTargets[$column->getKey()] = true;
                $sensitiveTargets[$column->getAttribute()] = true;

                if ($column->getJsonPath() !== null) {
                    $sensitiveTargets[$column->getJsonPath()] = true;
                }
            }
        }

        $filtersByKey = [];

        foreach ($visibleFilters as $filter) {
            $filtersByKey[$filter->getKey()] = $filter;
        }

        $sanitized = [];

        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $keyStr = (string) $key;
            $filterObj = $filtersByKey[$keyStr] ?? null;

            if ($filterObj instanceof QueryBuilderFilter && is_array($value)) {
                $sanitized[$keyStr] = $this->redactQueryBuilderFilter($value, $sensitiveTargets);

                continue;
            }

            $isSensitiveFilter = TableQueryEngine::matchesSensitiveTarget($keyStr, $sensitiveTargets)
                || ($filterObj !== null && (
                    TableQueryEngine::matchesSensitiveTarget($filterObj->getColumn(), $sensitiveTargets)
                    || TableQueryEngine::matchesSensitiveTarget($filterObj->getJsonPath(), $sensitiveTargets)
                ));

            $sanitized[$keyStr] = $isSensitiveFilter ? '[REDACTED]' : $value;
        }

        return $sanitized;
    }

    /**
     * @param  array<string|int, mixed>  $node
     * @param  array<string, true>  $sensitiveTargets
     * @return array<string|int, mixed>
     */
    private function redactQueryBuilderFilter(array $node, array $sensitiveTargets): array
    {
        if (isset($node['field']) && is_string($node['field'])) {
            if (TableQueryEngine::matchesSensitiveTarget($node['field'], $sensitiveTargets) && array_key_exists('value', $node)) {
                $node['value'] = '[REDACTED]';
            }

            return $node;
        }

        foreach ($node as $k => $v) {
            if (is_array($v)) {
                $node[$k] = $this->redactQueryBuilderFilter($v, $sensitiveTargets);
            }
        }

        return $node;
    }

    private function evaluateActiveProfile(ExportGovernanceConfig $governance, Request $request): ?ExportRedactionProfile
    {
        $profiles = $governance->getRedactionProfiles();
        $resolver = $governance->getRedactionProfileResolver();

        if ($resolver !== null) {
            try {
                if (is_string($resolver)) {
                    $profileName = $resolver;
                } else {
                    $profileName = $this->invokeProfileResolver($resolver, $request);
                }
            } catch (Throwable $e) {
                throw new ExportGovernanceException(
                    trans('tabula::tabula.errors.export_governance_forbidden'),
                    'export_governance_forbidden',
                    403,
                    $e,
                );
            }

            if (! is_string($profileName) || $profileName === '' || ! isset($profiles[$profileName])) {
                throw new ExportGovernanceException(
                    trans('tabula::tabula.errors.export_governance_forbidden'),
                    'export_governance_forbidden',
                    403,
                );
            }

            $profile = $profiles[$profileName];

            if (! $profile->isAuthorized($request)) {
                throw new ExportGovernanceException(
                    trans('tabula::tabula.errors.export_governance_forbidden'),
                    'export_governance_forbidden',
                    403,
                );
            }

            return $profile;
        }

        if ($profiles !== []) {
            foreach ($profiles as $profile) {
                if ($profile->isAuthorized($request)) {
                    return $profile;
                }
            }

            throw new ExportGovernanceException(
                trans('tabula::tabula.errors.export_governance_forbidden'),
                'export_governance_forbidden',
                403,
            );
        }

        return null;
    }

    private function invokeProfileResolver(Closure $resolver, Request $request): mixed
    {
        $reflection = new ReflectionFunction($resolver);
        $params = $reflection->getParameters();

        if ($params === []) {
            return $resolver();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return $resolver($request->user(), $request);
        }

        return $resolver($request);
    }

    private function resolveDefaultEntry(mixed $entry): mixed
    {
        return $entry instanceof Closure ? $entry() : $entry;
    }

    private function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = $this->sortRecursive($v);
        }

        return $value;
    }

    private function normalizeScopeValue(mixed $value, bool $parentMode): mixed
    {
        if ($value instanceof Model) {
            return $parentMode
                ? ['__model' => $value::class, 'key' => ScalarNormalizer::enumValue($value->getKey())]
                : $value->getRouteKey();
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalizeScopeValue($v, $parentMode);
            }

            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }

        if ($parentMode && is_object($value)) {
            if ($value instanceof UnitEnum) {
                return ScalarNormalizer::enumValue($value);
            }

            if ($value instanceof Stringable) {
                return (string) $value;
            }

            return ['__object' => $value::class];
        }

        return ScalarNormalizer::enumValue($value);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }
}
