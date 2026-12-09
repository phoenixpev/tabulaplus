<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Charts\ChartSeries;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Grouping\RowGroup;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Single-source capability and auto-gating guard for opt-in AI chart composition.
 */
final readonly class AiChartCapabilityGate
{
    /**
     * @param  AbstractTable<mixed>  $table
     */
    public static function isEnabled(
        AbstractTable $table,
        TableConfig $config,
        ?AiConfig $aiConfig,
        Request $request,
        ?TableBuilder $builder = null,
    ): bool {
        if (! self::passesConfigAndCapabilityChecks($table, $config, $aiConfig, $request, $builder)) {
            return false;
        }

        return PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request)
            && PolicyResolver::authorizeAi($aiConfig, 'chart_composer', $table, $config, $request);
    }

    /**
     * Check non-policy structural gates (AiConfig opt-in, DataSourceCapabilities::$charts, optional declared charts/groups)
     * so HTTP controllers can cleanly distinguish 404 (not_found) from 403 (unauthorized).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function passesConfigAndCapabilityChecks(
        AbstractTable $table,
        TableConfig $config,
        ?AiConfig $aiConfig,
        Request $request,
        ?TableBuilder $builder = null,
    ): bool {
        if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsQuery() || ! $aiConfig->allowsChartComposer()) {
            return false;
        }

        $caps = $table->dataSource()?->capabilities() ?? DataSourceCapabilities::all();

        if (! $caps->charts) {
            return false;
        }

        if ($aiConfig->requiresDeclaredChartsOrGroups()) {
            $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $request);
            $hasAuthorizedChart = false;

            foreach ($resolvedBuilder->charts() as $chart) {
                if ($chart instanceof ChartSeries && $chart->isAuthorized($request)) {
                    $hasAuthorizedChart = true;

                    break;
                }
            }

            $hasAuthorizedGroup = false;

            foreach ($resolvedBuilder->groupByOptions() as $group) {
                if ($group instanceof RowGroup && $group->isAuthorized($request)) {
                    $hasAuthorizedGroup = true;

                    break;
                }
            }

            if (! $hasAuthorizedChart && ! $hasAuthorizedGroup) {
                return false;
            }
        }

        return true;
    }
}
