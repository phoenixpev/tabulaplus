<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Illuminate\Http\Request;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\CustomCell;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Formulas\Ast\BinaryOpNode;
use Tabula\Formulas\Ast\ColumnRefNode;
use Tabula\Formulas\Ast\FormulaNode;
use Tabula\Formulas\Ast\FunctionCallNode;
use Tabula\Formulas\Ast\NullCoalesceNode;
use Tabula\Formulas\Ast\UnaryOpNode;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;

/**
 * Builds the fail-closed per-request column allowlist for formulas, excluding hidden, MaskedTextCell, sensitive, and formula columns.
 */
final class FormulaReferenceResolver
{
    public static function resolve(
        TableBuilder $builder,
        Request $request,
        ?FormulaColumnsConfig $config = null,
        bool $excludeFlaggedSensitive = true,
    ): FormulaReferenceContext {
        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, $excludeFlaggedSensitive);
        $sensitiveAttributes = $sensitiveTargets['attributes'];

        $allowedOverride = $config?->getAllowedReferenceColumns();
        $allowedSet = $allowedOverride !== null ? array_flip($allowedOverride) : null;
        $excludedSet = $config !== null ? array_flip($config->getExcludedColumns()) : [];

        $allowedColumns = [];
        $columnMetadata = [];
        $metadataByKey = [];

        foreach ($builder->columns() as $column) {
            if ($column instanceof FormulaColumn) {
                continue;
            }

            if (! $column->isVisible($request)) {
                continue;
            }

            if (($excludeFlaggedSensitive && $column->isSensitive()) || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $key = $column->getKey();

            if (isset($excludedSet[$key])) {
                continue;
            }

            if ($allowedSet !== null && ! isset($allowedSet[$key])) {
                continue;
            }

            if (TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)) {
                continue;
            }

            $meta = [
                'key' => $key,
                'label' => $column->getLabel(),
                'value_type' => self::inferValueType($column),
                'sql_compilable' => self::isColumnSqlCompilable($column),
            ];

            $allowedColumns[$key] = $column;
            $columnMetadata[] = $meta;
            $metadataByKey[$key] = $meta;
        }

        return new FormulaReferenceContext($allowedColumns, $columnMetadata, $metadataByKey);
    }

    public static function validateAst(FormulaAst $ast, FormulaReferenceContext $context): void
    {
        self::assertNodeAllowed($ast->root, $context);
    }

    private static function assertNodeAllowed(FormulaNode $node, FormulaReferenceContext $context): void
    {
        if ($node instanceof ColumnRefNode) {
            if (! $context->allowsColumn($node->columnKey)) {
                throw FormulaSecurityException::disallowedColumn($node->columnKey, $node->offset, $node->length);
            }

            return;
        }

        if ($node instanceof UnaryOpNode) {
            self::assertNodeAllowed($node->operand, $context);

            return;
        }

        if ($node instanceof NullCoalesceNode) {
            self::assertNodeAllowed($node->left, $context);
            self::assertNodeAllowed($node->right, $context);

            return;
        }

        if ($node instanceof BinaryOpNode) {
            self::assertNodeAllowed($node->left, $context);
            self::assertNodeAllowed($node->right, $context);

            return;
        }

        if ($node instanceof FunctionCallNode) {
            foreach ($node->arguments as $arg) {
                self::assertNodeAllowed($arg, $context);
            }
        }
    }

    /**
     * @param  Column<mixed>  $column
     */
    public static function isColumnSqlCompilable(Column $column): bool
    {
        $meta = $column->getMeta();

        if (($meta['custom_field_storage'] ?? null) === 'eav') {
            return false;
        }

        if ($column->getValueResolver() !== null) {
            return false;
        }

        if ($column->isRelationAggregate()) {
            return false;
        }

        if ($column->usesDotRelation()) {
            return false;
        }

        if ($column instanceof ComputedColumn) {
            return false;
        }

        return true;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function inferValueType(Column $column): string
    {
        $meta = $column->getMeta();
        $cfType = $meta['custom_field_type'] ?? null;

        if (is_string($cfType) && $cfType !== '') {
            return match ($cfType) {
                'money' => 'money',
                'number' => 'number',
                'date' => 'date',
                'boolean' => 'boolean',
                default => 'text',
            };
        }

        $component = $column->getComponent();

        if ($column instanceof MoneyColumn || $component instanceof MoneyCell) {
            return 'money';
        }

        if ($column instanceof NumberColumn || $component instanceof NumberCell) {
            return 'number';
        }

        if ($column instanceof DateColumn || $component instanceof DateCell) {
            return 'date';
        }

        if ($column instanceof BooleanColumn || $component instanceof BooleanCell) {
            return 'boolean';
        }

        if ($component instanceof CustomCell) {
            return 'unknown';
        }

        return 'text';
    }
}
