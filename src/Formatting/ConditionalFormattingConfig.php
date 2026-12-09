<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;

/**
 * Immutable per-table conditional formatting configuration snapshot and schema serializer.
 */
final readonly class ConditionalFormattingConfig
{
    public const int MAX_RULES_CEILING = 50;

    public const int MAX_DEPTH_CEILING = 3;

    public const int MAX_PREDICATES_CEILING = 25;

    public const int MAX_IN_VALUES_CEILING = 100;

    public int $maxRules;

    public int $maxConditionDepth;

    public int $maxPredicatesPerRule;

    public int $maxInValues;

    public function __construct(
        public bool $enabled = false,
        int $maxRules = 20,
        int $maxConditionDepth = 2,
        int $maxPredicatesPerRule = 10,
        int $maxInValues = 50,
        public FormattingPrecedence $precedence = FormattingPrecedence::PhpWins,
        public FormattingMergeStrategy $mergeStrategy = FormattingMergeStrategy::FirstMatch,
        public bool $allowRowScope = true,
        public bool $allowCellScope = true,
        public bool $allowColumnComparison = true,
        public bool $allowCuratedPalette = true,
        public bool $allowExportStyling = false,
    ) {
        $this->maxRules = max(1, min(self::MAX_RULES_CEILING, $maxRules));
        $this->maxConditionDepth = max(1, min(self::MAX_DEPTH_CEILING, $maxConditionDepth));
        $this->maxPredicatesPerRule = max(1, min(self::MAX_PREDICATES_CEILING, $maxPredicatesPerRule));
        $this->maxInValues = max(1, min(self::MAX_IN_VALUES_CEILING, $maxInValues));
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public function toSchemaArray(bool $canManage, array $fields): array
    {
        return [
            'can_manage' => $canManage,
            'max_rules' => $this->maxRules,
            'max_condition_depth' => $this->maxConditionDepth,
            'max_predicates_per_rule' => $this->maxPredicatesPerRule,
            'max_in_values' => $this->maxInValues,
            'precedence' => $this->precedence->value,
            'merge_strategy' => $this->mergeStrategy->value,
            'allow_row_scope' => $this->allowRowScope,
            'allow_cell_scope' => $this->allowCellScope,
            'allow_column_comparison' => $this->allowColumnComparison,
            'allow_curated_palette' => $this->allowCuratedPalette,
            'allow_export_styling' => $this->allowExportStyling,
            'fields' => array_values($fields),
        ];
    }
}
