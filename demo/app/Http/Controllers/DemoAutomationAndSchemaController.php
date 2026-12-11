<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\AutomationOrdersTable;
use App\Tables\DynamicSchemaOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provides Inertia summaries for /demo/automation and /demo/dynamic-schema.
 */
final class DemoAutomationAndSchemaController extends Controller
{
    /**
     * @return array{automationSummary: array<string, mixed>}
     */
    public function automationProps(): array
    {
        return [
            'automationSummary' => $this->automationSummary(),
        ];
    }

    /**
     * @return array{dynamicSchemaSummary: array<string, mixed>}
     */
    public function dynamicSchemaProps(): array
    {
        return [
            'dynamicSchemaSummary' => $this->dynamicSchemaSummary(),
        ];
    }

    /**
     * @return array{
     *     scheduled_exports_count: int,
     *     alerts_count: int,
     *     recent_alert_runs: list<array<string, mixed>>,
     * }
     */
    public function automationSummary(): array
    {
        $tableName = AutomationOrdersTable::TABLE_NAME;

        $scheduledExportsCount = Schema::hasTable('tabula_scheduled_exports')
            ? (int) DB::table('tabula_scheduled_exports')->where('table_name', $tableName)->count()
            : 0;

        $alertsCount = Schema::hasTable('tabula_table_alerts')
            ? (int) DB::table('tabula_table_alerts')->where('table_name', $tableName)->count()
            : 0;

        $recentAlertRuns = [];

        if (Schema::hasTable('tabula_alert_runs') && Schema::hasTable('tabula_table_alerts')) {
            $rows = DB::table('tabula_alert_runs as runs')
                ->leftJoin('tabula_table_alerts as alerts', 'alerts.id', '=', 'runs.alert_id')
                ->where('runs.table_name', $tableName)
                ->orderByDesc('runs.evaluated_at')
                ->limit(10)
                ->get([
                    'runs.id',
                    'alerts.name as alert_name',
                    'alerts.metric_key',
                    'runs.outcome',
                    'runs.value',
                    'runs.evaluated_at',
                ]);

            foreach ($rows as $row) {
                $recentAlertRuns[] = [
                    'id' => (string) $row->id,
                    'alert_name' => (string) ($row->alert_name ?? 'Alert'),
                    'metric_key' => (string) ($row->metric_key ?? 'row_count'),
                    'outcome' => (string) $row->outcome,
                    'value' => $row->value !== null ? (float) $row->value : null,
                    'evaluated_at' => CarbonImmutable::parse((string) $row->evaluated_at, 'UTC')->toIso8601ZuluString(),
                ];
            }
        }

        return [
            'scheduled_exports_count' => $scheduledExportsCount,
            'alerts_count' => $alertsCount,
            'recent_alert_runs' => $recentAlertRuns,
        ];
    }

    /**
     * @return array{
     *     custom_fields: list<array<string, mixed>>,
     *     formula_columns: list<array<string, mixed>>,
     * }
     */
    public function dynamicSchemaSummary(): array
    {
        $tableName = DynamicSchemaOrdersTable::TABLE_NAME;
        $customFields = [];

        if (Schema::hasTable('tabula_custom_fields')) {
            $rows = DB::table('tabula_custom_fields')
                ->where('table_name', $tableName)
                ->where('is_active', true)
                ->orderBy('position')
                ->get();

            foreach ($rows as $row) {
                $customFields[] = [
                    'id' => (string) $row->id,
                    'key' => (string) $row->key,
                    'label' => (string) $row->label,
                    'type' => (string) $row->type,
                    'storage_mode' => (string) $row->storage_mode,
                    'storage_target' => (string) $row->storage_target,
                    'filterable' => (bool) $row->filterable,
                    'editable' => (bool) $row->editable,
                ];
            }
        }

        $formulaColumns = [];

        if (Schema::hasTable('tabula_formula_columns')) {
            $rows = DB::table('tabula_formula_columns')
                ->where('table_name', $tableName)
                ->where('is_active', true)
                ->orderBy('position')
                ->get();

            foreach ($rows as $row) {
                $formulaColumns[] = [
                    'id' => (string) $row->id,
                    'key' => (string) $row->key,
                    'label' => (string) $row->label,
                    'expression' => (string) $row->expression,
                    'format' => (string) $row->format,
                    'sql_sortable' => (bool) $row->sql_sortable,
                ];
            }
        }

        return [
            'custom_fields' => $customFields,
            'formula_columns' => $formulaColumns,
        ];
    }
}
