<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Illuminate\Http\Request;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Throwable;

/**
 * Authoritative 4-layer guard computing visible, non-sensitive, non-masked, non-excluded commentable columns.
 */
final class CommentColumnGuard
{
    /**
     * Resolve allowed cell-commentable columns indexed by column key for the current actor.
     *
     * @return array<string, Column<mixed>>
     */
    public static function allowedColumnsMap(
        TableBuilder $builder,
        CommentsConfig $config,
        Request $request,
    ): array {
        if (! $config->allowsCellComments()) {
            return [];
        }

        $portal = PartnerPortalContext::fromRequest($request);
        $sensitiveAttributes = self::collectSensitiveTargets($builder, $request);
        $excluded = array_flip($config->getExcludedColumns());
        $only = $config->getOnlyColumns();
        $onlySet = $only !== null ? array_flip($only) : null;
        $allowed = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $key = $column->getKey();

            if ($portal !== null && ! $portal->allowsColumn($key)) {
                continue;
            }

            if (
                TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)
            ) {
                continue;
            }

            if ($column instanceof FormulaColumn && self::formulaReferencesBlockedColumn($column, $sensitiveAttributes)) {
                continue;
            }

            if (isset($excluded[$key])) {
                continue;
            }

            if ($onlySet !== null && ! isset($onlySet[$key])) {
                continue;
            }

            $allowed[$key] = $column;
        }

        return $allowed;
    }

    /**
     * @return list<string>
     */
    public static function allowedColumnKeys(
        TableBuilder $builder,
        CommentsConfig $config,
        Request $request,
    ): array {
        return array_keys(self::allowedColumnsMap($builder, $config, $request));
    }

    public static function isColumnCommentable(
        string $columnKey,
        TableBuilder $builder,
        CommentsConfig $config,
        Request $request,
    ): bool {
        if ($columnKey === '') {
            return false;
        }

        return isset(self::allowedColumnsMap($builder, $config, $request)[$columnKey]);
    }

    /**
     * @return array<string, true>
     */
    private static function collectSensitiveTargets(TableBuilder $builder, Request $request): array
    {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder)['attributes'];

        foreach ($builder->columns() as $column) {
            if (! $column->isSensitive() && $column->isVisible($request)) {
                continue;
            }

            $targets[$column->getKey()] = true;
            $targets[$column->getAttribute()] = true;

            if ($column->getJsonPath() !== null) {
                $targets[(string) $column->getJsonPath()] = true;
            }
        }

        return $targets;
    }

    /**
     * @param  array<string, true>  $blockedTargets
     */
    private static function formulaReferencesBlockedColumn(FormulaColumn $column, array $blockedTargets): bool
    {
        $expr = trim($column->getExpression());

        if ($expr === '') {
            return false;
        }

        try {
            $ast = $column->parsedAst();
        } catch (Throwable) {
            return true;
        }

        foreach ($ast->referencedColumns as $ref) {
            if (TableQueryEngine::matchesSensitiveTarget($ref, $blockedTargets)) {
                return true;
            }
        }

        return false;
    }
}
