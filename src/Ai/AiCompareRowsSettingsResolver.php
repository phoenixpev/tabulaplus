<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\CompareRowsAction;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Stateless resolver auto-gating AI row comparison on authorized CompareRowsAction or TableConfig::allowRowComparison().
 */
final class AiCompareRowsSettingsResolver
{
    /**
     * Determine whether row comparison is configured on the table (independent of actor authorization).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function isConfigured(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?TableBuilder $builder = null,
    ): bool {
        if ($config->allowsRowComparison()) {
            return true;
        }

        $builder ??= TableBuilder::resolve($table, $config, $request);

        foreach (ActionGroup::flatten($builder->bulkActions()) as $action) {
            if ($action instanceof CompareRowsAction) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve effective comparison bounds and defaults for the active actor, or null when disabled/unauthorized.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?TableBuilder $builder = null,
    ): ?AiCompareRowsSettings {
        $builder ??= TableBuilder::resolve($table, $config, $request);

        $hasCompareAction = false;

        foreach ($builder->bulkActions() as $item) {
            if ($item instanceof ActionGroup) {
                $groupAuthorized = $item->isAuthorized($request);

                foreach ($item->getActions() as $child) {
                    if (! $child instanceof CompareRowsAction) {
                        continue;
                    }

                    $hasCompareAction = true;

                    if ($groupAuthorized && PolicyResolver::authorizeActionForSchema($child, $table, $config, $request)) {
                        return $this->settingsFromAction($child);
                    }
                }

                continue;
            }

            if ($item instanceof CompareRowsAction) {
                $hasCompareAction = true;

                if (PolicyResolver::authorizeActionForSchema($item, $table, $config, $request)) {
                    return $this->settingsFromAction($item);
                }
            }
        }

        if ($hasCompareAction && ! $config->allowsRowComparison()) {
            return null;
        }

        if ($config->allowsRowComparison()) {
            $minRows = max(2, $config->getCompareMinRows());
            $maxRows = max($minRows, min(AiConfig::HARD_MAX_COMPARE_ROWS, $config->getCompareMaxRows()));

            return new AiCompareRowsSettings(
                minRows: $minRows,
                maxRows: $maxRows,
                compareColumns: $config->getCompareColumns(),
                defaultHighlightDifferencesOnly: $config->compareHighlightsDifferencesOnly(),
                source: 'config',
                actionKey: null,
            );
        }

        return null;
    }

    private function settingsFromAction(CompareRowsAction $action): AiCompareRowsSettings
    {
        $minRows = max(2, $action->getMinRows());
        $rawMax = $action->hasExplicitMaxRows()
            ? $action->getMaxRows()
            : ContainerConfig::int('tabula.ai.max_compare_rows', 4);
        $maxRows = max($minRows, min(AiConfig::HARD_MAX_COMPARE_ROWS, $rawMax));

        return new AiCompareRowsSettings(
            minRows: $minRows,
            maxRows: $maxRows,
            compareColumns: $action->getCompareColumns(),
            defaultHighlightDifferencesOnly: $action->highlightsDifferencesOnly(),
            source: 'action',
            actionKey: $action->getKey(),
        );
    }
}
