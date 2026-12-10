<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\AiFormattingFieldResolver;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use WeakMap;

/**
 * Builds actor-authorized, sensitivity-stripped conditional formatting schemas from FEAT-06 field resolvers
 * with Octane-safe WeakMap memoization and zero row data collection.
 */
final class AiFormattingSchemaBuilder
{
    /** @var WeakMap<Request, array<string, AiFormattingSchema>>|null */
    private static ?WeakMap $requestSchemaCache = null;

    public function __construct(
        private readonly ?AiFormattingFieldResolver $fieldResolver = null,
        private readonly ?ConditionalFormattingBridge $bridge = null,
        private readonly ?AiUnitGroundingResolver $unitGroundingResolver = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestSchemaCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestSchemaCache = null;

            return;
        }

        unset(self::$requestSchemaCache[$request]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function build(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): AiFormattingSchema {
        $bridge = $this->bridge ?? new ConditionalFormattingBridge;
        $resolver = $bridge->resolveFieldResolver($this->fieldResolver);

        if ($resolver === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        self::$requestSchemaCache ??= new WeakMap;

        $locale = app()->getLocale();
        $timezone = $config->resolveTimezone($request);
        $currentDate = CarbonImmutable::now($timezone)->toDateString();
        $user = $request->user();
        $userKey = $user !== null
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $unitGroundingEnabled = $aiConfig->allowsUnitGrounding()
            && PolicyResolver::authorizeAi($aiConfig, 'unit_grounding', $table, $config, $request);

        $cacheKey = implode("\0", [
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($aiConfig),
            spl_object_id($resolver),
            $locale,
            $timezone,
            $currentDate,
            $userKey,
            $unitGroundingEnabled ? 'ug1' : 'ug0',
        ]);

        $bucket = self::$requestSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $eligibleColumnKeys = [];

        foreach ($visibleColumns as $column) {
            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            if (method_exists($column, 'isConditionallyFormattable') && ! $column->isConditionallyFormattable()) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || ($column->getJsonPath() !== null && TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes))) {
                continue;
            }

            $eligibleColumnKeys[$colKey] = true;
        }

        $allowRowScope = $bridge->allowsFormattingRowScope($config);
        $allowCellScope = $bridge->allowsFormattingCellScope($config);
        $allowColumnComparison = $bridge->allowsFormattingColumnComparison($config);
        $allowCuratedPalette = $bridge->allowsFormattingCuratedPalette($config);
        $maxRules = $bridge->getFormattingMaxRules($config);
        $maxConditionDepth = $bridge->getFormattingMaxConditionDepth($config);
        $maxPredicatesPerRule = $bridge->getFormattingMaxPredicatesPerRule($config);

        /** @var array<string, Column<mixed>> $columnsByKey */
        $columnsByKey = [];

        foreach ($visibleColumns as $column) {
            $columnsByKey[$column->getKey()] = $column;
        }

        $unitGroundingResolver = $this->unitGroundingResolver ?? new AiUnitGroundingResolver;
        $rawFields = $resolver->resolve($visibleColumns, $builder, $request);
        $fields = [];
        $maxEnumOptions = $aiConfig->getMaxEnumOptions();

        foreach ($rawFields as $rawField) {
            if (! is_array($rawField)) {
                continue;
            }

            $key = $rawField['key'] ?? null;

            if (! is_string($key) || $key === '' || ! isset($eligibleColumnKeys[$key])) {
                continue;
            }

            $field = $rawField;
            $field['operators'] = $this->normalizeOperatorList($field['operators'] ?? []);
            $field['column_compare_operators'] = $allowColumnComparison
                ? $this->normalizeOperatorList($field['column_compare_operators'] ?? [])
                : [];

            if (isset($field['options']) && is_array($field['options'])) {
                $field['options'] = array_slice(array_values($field['options']), 0, $maxEnumOptions);
            }

            if ($unitGroundingEnabled && isset($columnsByKey[$key]) && ! isset($field['minor_unit_scale'])) {
                $grounding = $unitGroundingResolver->resolve($columnsByKey[$key]);
                if ($grounding !== null) {
                    $cc = $grounding['currency_column'] ?? null;

                    if (is_string($cc) && (
                        isset($excludedColumns[$cc])
                        || isset($sensitiveKeys[$cc])
                        || TableQueryEngine::matchesSensitiveTarget($cc, $sensitiveAttributes)
                    )) {
                        unset($grounding['currency_column']);
                    }

                    $field = array_merge($field, $grounding);
                }
            }

            $fields[] = $field;
        }

        $allowedTones = AiFormattingSchema::DEFAULT_TONES;
        $allowedPalettes = $allowCuratedPalette ? AiFormattingSchema::DEFAULT_PALETTES : [];
        $allowedEmphases = AiFormattingSchema::DEFAULT_EMPHASES;
        $allowedFontWeights = AiFormattingSchema::DEFAULT_FONT_WEIGHTS;
        $allowedTextDecorations = AiFormattingSchema::DEFAULT_TEXT_DECORATIONS;
        $allowedIndicatorTypes = AiFormattingSchema::DEFAULT_INDICATOR_TYPES;
        $allowedIndicatorIcons = AiFormattingSchema::DEFAULT_INDICATOR_ICONS;
        $systemContext = $aiConfig->getSystemContext();

        $schemaHash = hash('sha256', json_encode([
            'table_name' => $table->name(),
            'locale' => $locale,
            'timezone' => $timezone,
            'current_date' => $currentDate,
            'fields' => $fields,
            'allowed_tones' => $allowedTones,
            'allowed_palettes' => $allowedPalettes,
            'allowed_emphases' => $allowedEmphases,
            'allowed_font_weights' => $allowedFontWeights,
            'allowed_text_decorations' => $allowedTextDecorations,
            'allowed_indicator_types' => $allowedIndicatorTypes,
            'allowed_indicator_icons' => $allowedIndicatorIcons,
            'allow_row_scope' => $allowRowScope,
            'allow_cell_scope' => $allowCellScope,
            'allow_column_comparison' => $allowColumnComparison,
            'allow_curated_palette' => $allowCuratedPalette,
            'max_rules' => $maxRules,
            'max_condition_depth' => $maxConditionDepth,
            'max_predicates_per_rule' => $maxPredicatesPerRule,
            'system_context' => $systemContext,
        ], JSON_THROW_ON_ERROR));

        $schema = new AiFormattingSchema(
            tableName: $table->name(),
            locale: $locale,
            timezone: $timezone,
            currentDate: $currentDate,
            fields: $fields,
            allowedTones: $allowedTones,
            allowedPalettes: $allowedPalettes,
            allowedEmphases: $allowedEmphases,
            allowedFontWeights: $allowedFontWeights,
            allowedTextDecorations: $allowedTextDecorations,
            allowedIndicatorTypes: $allowedIndicatorTypes,
            allowedIndicatorIcons: $allowedIndicatorIcons,
            allowRowScope: $allowRowScope,
            allowCellScope: $allowCellScope,
            allowColumnComparison: $allowColumnComparison,
            allowCuratedPalette: $allowCuratedPalette,
            maxRules: $maxRules,
            maxConditionDepth: $maxConditionDepth,
            maxPredicatesPerRule: $maxPredicatesPerRule,
            systemContext: $systemContext,
            schemaHash: $schemaHash,
        );

        $bucket = self::$requestSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestSchemaCache[$request] = $bucket;

        return $schema;
    }

    /**
     * @return list<string>
     */
    private function normalizeOperatorList(mixed $operators): array
    {
        if (! is_array($operators)) {
            return [];
        }

        $normalized = [];

        foreach ($operators as $operator) {
            if (is_string($operator) && $operator !== '' && ! in_array($operator, $normalized, true)) {
                $normalized[] = $operator;
            }
        }

        return $normalized;
    }
}
