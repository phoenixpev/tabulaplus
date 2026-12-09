<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiAlertPrefill;
use Tabula\Ai\DTO\AiExportPrefill;
use Tabula\Ai\DTO\AiSchedulePrefill;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiWorkflowPrefill;
use Tabula\Exports\ExportConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless strict validator for untrusted LLM workflow pre-fill proposals (export, schedule, alert).
 * Enforces allowlists, prototype-pollution & DLP reason stripping, cadence floors, anti-SSRF recipient policies,
 * metric/operator/cooldown invariants, and produces sanitized human review chips.
 */
final class AiPrefillProposalValidator
{
    /** @var array<string, int> */
    private const array PRESET_INTERVAL_MINUTES = [
        'hourly' => 60,
        'daily' => 1440,
        'weekdays' => 1440,
        'weekly' => 10080,
        'monthly' => 40320,
    ];

    /** @var array<string, string> */
    private const array OPERATOR_ALIASES = [
        '>' => 'gt',
        '>=' => 'gte',
        '<' => 'lt',
        '<=' => 'lte',
        '=' => 'eq',
        '==' => 'eq',
        '!=' => 'neq',
        '<>' => 'neq',
    ];

    /** @var array<string, string> */
    private const array FORMAT_ALIASES = [
        'excel' => 'xlsx',
        '.xlsx' => 'xlsx',
        '.csv' => 'csv',
    ];

    /** @var list<string> */
    private const array WEEKDAY_ABBR = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: ?AiWorkflowPrefill, 1: list<string>, 2: list<string>}
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        mixed $proposedPrefill,
        Request $request,
        string $intent = 'auto',
    ): array {
        if ($proposedPrefill === null) {
            return [null, [], []];
        }

        $droppedFields = [];
        $ambiguities = [];

        if (! is_array($proposedPrefill)) {
            return [null, ['prefill'], []];
        }

        $clean = $this->stripPrototypePollution($proposedPrefill, 'prefill', $droppedFields);

        if ($clean === []) {
            return [null, array_values(array_unique([...$droppedFields, 'prefill.kind'])), []];
        }

        $kind = is_string($clean['kind'] ?? null) ? strtolower(trim($clean['kind'])) : '';

        if (! in_array($kind, ['export', 'schedule', 'alert'], true)) {
            return [null, array_values(array_unique([...$droppedFields, 'prefill.kind'])), []];
        }

        $normalizedIntent = in_array($intent, ['auto', 'query', 'export', 'schedule', 'alert'], true)
            ? $intent
            : 'auto';

        if ($normalizedIntent === 'query' || ($normalizedIntent !== 'auto' && $normalizedIntent !== $kind)) {
            return [null, array_values(array_unique([...$droppedFields, "prefill.{$kind}"])), []];
        }

        foreach (['reason', 'reason_code', 'reason_note'] as $reasonKey) {
            if (array_key_exists($reasonKey, $clean)) {
                unset($clean[$reasonKey]);
                $droppedFields[] = 'prefill.reason';
            }
        }

        if ($kind !== 'export') {
            foreach (['cron', 'cron_expression'] as $cronKey) {
                if (array_key_exists($cronKey, $clean)) {
                    unset($clean[$cronKey]);
                    $droppedFields[] = 'prefill.cron';
                }
            }

            if (is_array($clean['cadence'] ?? null)) {
                foreach (['cron', 'cron_expression'] as $cronKey) {
                    if (array_key_exists($cronKey, $clean['cadence'])) {
                        unset($clean['cadence'][$cronKey]);
                        $droppedFields[] = 'prefill.cron';
                    }
                }
            }
        }

        $prefill = match ($kind) {
            'export' => $this->validateExport($table, $schema->exportPrefillSchema, $clean, $droppedFields, $ambiguities),
            'schedule' => $this->validateSchedule($table, $schema->schedulePrefillSchema, $clean, $request, $droppedFields, $ambiguities),
            'alert' => $this->validateAlert($table, $schema->alertPrefillSchema, $clean, $request, $droppedFields, $ambiguities),
        };

        return [
            $prefill,
            array_values(array_unique($droppedFields)),
            array_values(array_slice(array_unique($ambiguities), 0, 10)),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $exportSchema
     * @param  array<string, mixed>  $clean
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateExport(
        AbstractTable $table,
        ?array $exportSchema,
        array $clean,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiWorkflowPrefill {
        if ($exportSchema === null) {
            $droppedFields[] = 'prefill.export';

            return null;
        }

        $exportConfig = $table->export();
        $formatsMap = $this->mapLabels($exportSchema['formats'] ?? []);

        if ($exportConfig instanceof ExportConfig) {
            $configFormats = array_flip($exportConfig->getFormatKeys());
            $formatsMap = array_intersect_key($formatsMap, $configFormats);
        }

        if ($formatsMap === []) {
            $droppedFields[] = 'prefill.export';

            return null;
        }

        $format = $this->validateFormat($clean['format'] ?? null, array_key_exists('format', $clean), $formatsMap, $droppedFields, $ambiguities);

        if ($format === null) {
            return null;
        }

        $allowScopeSelection = (bool) ($exportSchema['allow_scope_selection'] ?? ($exportConfig?->allowsScopeSelection() ?? true));
        $scope = 'filtered';

        if (array_key_exists('scope', $clean) && $clean['scope'] !== null && $clean['scope'] !== '') {
            $rawScope = is_string($clean['scope']) ? strtolower(trim($clean['scope'])) : '';

            if (! $allowScopeSelection) {
                if ($rawScope !== 'filtered') {
                    $droppedFields[] = 'prefill.scope';
                }
            } elseif (in_array($rawScope, ['filtered', 'selected', 'page'], true)) {
                $scope = $rawScope;
            } else {
                $droppedFields[] = 'prefill.scope';
            }
        }

        $allowColumnSelection = (bool) ($exportSchema['allow_column_selection'] ?? ($exportConfig?->allowsColumnSelection() ?? true));
        $allowedColumns = $this->mapLabels($exportSchema['columns'] ?? []);
        $columns = $this->validateColumns($clean['columns'] ?? null, $allowColumnSelection, $allowedColumns, $droppedFields, $ambiguities);

        $xlsxLayout = null;
        $rawLayout = $clean['xlsx_layout'] ?? null;
        $layoutMap = $this->mapLabels($exportSchema['xlsx_layouts'] ?? []);

        if ($exportConfig !== null && method_exists($exportConfig, 'getAllowedMultiSelectModeValues')) {
            try {
                $allowedModes = $exportConfig->getAllowedMultiSelectModeValues();
                if (is_array($allowedModes)) {
                    $modeSet = array_flip(array_map('strval', $allowedModes));
                    $layoutMap = array_intersect_key($layoutMap, $modeSet);
                }
            } catch (Throwable) {
                // Keep schema-resolved layouts on bridge exception.
            }
        }

        if ($rawLayout !== null && $rawLayout !== '') {
            if ($format !== 'xlsx' || $layoutMap === [] || ! is_string($rawLayout)) {
                $droppedFields[] = 'prefill.xlsx_layout';
            } else {
                $normalizedLayout = strtolower(trim($rawLayout));

                if (isset($layoutMap[$normalizedLayout])) {
                    $xlsxLayout = $normalizedLayout;
                } else {
                    $droppedFields[] = 'prefill.xlsx_layout';
                    $ambiguities[] = 'Requested Excel layout is not available on this table.';
                }
            }
        }

        $chips = [
            [
                'key' => 'format',
                'label' => 'Format',
                'value_label' => $formatsMap[$format],
            ],
            [
                'key' => 'scope',
                'label' => 'Rows',
                'value_label' => match ($scope) {
                    'selected' => 'Selected rows',
                    'page' => 'Current page',
                    default => 'All filtered rows',
                },
            ],
        ];

        if ($xlsxLayout !== null) {
            $chips[] = [
                'key' => 'xlsx_layout',
                'label' => 'Excel layout',
                'value_label' => $this->formatLayoutChipValue($xlsxLayout, $layoutMap[$xlsxLayout] ?? null),
            ];
        }

        if ($columns !== null) {
            $count = count($columns);
            $chips[] = [
                'key' => 'columns',
                'label' => 'Columns',
                'value_label' => $count === 1 ? '1 selected' : "{$count} selected",
            ];
        }

        return new AiWorkflowPrefill(
            kind: 'export',
            chips: $chips,
            export: new AiExportPrefill(
                format: $format,
                scope: $scope,
                columns: $columns,
                xlsxLayout: $xlsxLayout,
            ),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $scheduleSchema
     * @param  array<string, mixed>  $clean
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateSchedule(
        AbstractTable $table,
        ?array $scheduleSchema,
        array $clean,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiWorkflowPrefill {
        if ($scheduleSchema === null) {
            $droppedFields[] = 'prefill.schedule';

            return null;
        }

        $exportConfig = $table->export();
        $scheduleConfig = ($exportConfig instanceof ExportConfig && method_exists($exportConfig, 'getScheduledReportConfig'))
            ? $exportConfig->getScheduledReportConfig()
            : null;

        $formatsMap = $this->mapLabels($scheduleSchema['formats'] ?? []);

        if ($formatsMap === []) {
            $droppedFields[] = 'prefill.schedule';

            return null;
        }

        $format = $this->validateFormat($clean['format'] ?? null, array_key_exists('format', $clean), $formatsMap, $droppedFields, $ambiguities);

        if ($format === null) {
            return null;
        }

        $allowColumnSelection = (bool) ($scheduleSchema['allow_column_selection'] ?? false);
        $allowedColumns = $this->mapLabels($scheduleSchema['columns'] ?? []);
        $columns = $this->validateColumns($clean['columns'] ?? null, $allowColumnSelection, $allowedColumns, $droppedFields, $ambiguities);

        $cadence = $this->validateCadence($clean['cadence'] ?? null, $scheduleSchema, $droppedFields, $ambiguities);

        if ($cadence === null) {
            return null;
        }

        $name = $this->sanitizeOptionalName($clean['name'] ?? null);
        $timezone = $this->validateTimezone($clean['timezone'] ?? null, $scheduleSchema, $droppedFields, $ambiguities);
        [$channel, $channelLabel, $recipients] = $this->validateChannelAndRecipients(
            rawChannel: $clean['channel'] ?? null,
            rawRecipients: $clean['recipients'] ?? null,
            prefillSchema: $scheduleSchema,
            configObject: is_object($scheduleConfig) ? $scheduleConfig : null,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        if ($channel === null) {
            return null;
        }

        $chips = [
            [
                'key' => 'cadence',
                'label' => 'Cadence',
                'value_label' => $this->formatCadenceChipValue($cadence),
            ],
            [
                'key' => 'timezone',
                'label' => 'Timezone',
                'value_label' => $timezone,
            ],
            [
                'key' => 'format',
                'label' => 'Format',
                'value_label' => $formatsMap[$format],
            ],
            [
                'key' => 'delivery',
                'label' => 'Delivery',
                'value_label' => $this->formatDeliveryChipValue($channel, $channelLabel, $recipients),
            ],
        ];

        return new AiWorkflowPrefill(
            kind: 'schedule',
            chips: $chips,
            schedule: new AiSchedulePrefill(
                name: $name,
                format: $format,
                columns: $columns,
                cadence: $cadence,
                timezone: $timezone,
                channel: $channel,
                recipients: $recipients,
            ),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $alertSchema
     * @param  array<string, mixed>  $clean
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateAlert(
        AbstractTable $table,
        ?array $alertSchema,
        array $clean,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiWorkflowPrefill {
        if ($alertSchema === null) {
            $droppedFields[] = 'prefill.alert';

            return null;
        }

        $alertConfig = method_exists($table, 'alerts') ? $table->alerts() : null;
        $rawCondition = $clean['condition'] ?? null;

        if (! is_array($rawCondition)) {
            $droppedFields[] = 'prefill.condition';
            $ambiguities[] = 'Alert condition is required.';

            return null;
        }

        $metricsByKey = [];
        foreach (is_array($alertSchema['metrics'] ?? null) ? $alertSchema['metrics'] : [] as $metric) {
            if (is_array($metric) && is_string($metric['key'] ?? null) && $metric['key'] !== '') {
                $metricsByKey[$metric['key']] = $metric;
            }
        }

        $metricKey = is_string($rawCondition['metric'] ?? null) ? trim($rawCondition['metric']) : '';

        if ($metricKey === '' || ! isset($metricsByKey[$metricKey])) {
            $droppedFields[] = 'prefill.condition.metric';
            $ambiguities[] = 'Could not map alert condition to a declared metric on this table.';

            return null;
        }

        $metricSchema = $metricsByKey[$metricKey];
        $allowedOperators = is_array($alertSchema['operators'] ?? null) ? array_map('strval', $alertSchema['operators']) : [];
        $allowDelta = (bool) ($alertSchema['allow_delta_conditions'] ?? false);

        $rawOp = is_string($rawCondition['operator'] ?? null) ? strtolower(trim($rawCondition['operator'])) : '';
        $operator = self::OPERATOR_ALIASES[$rawOp] ?? $rawOp;

        if ($operator === ''
            || ! in_array($operator, $allowedOperators, true)
            || (! $allowDelta && str_starts_with($operator, 'delta_'))
        ) {
            $droppedFields[] = 'prefill.condition.operator';
            $ambiguities[] = 'Requested alert operator is not allowed on this table.';

            return null;
        }

        $rawThreshold = $rawCondition['threshold'] ?? null;

        if (is_bool($rawThreshold) || ! is_numeric($rawThreshold) || ! is_finite((float) $rawThreshold)) {
            $droppedFields[] = 'prefill.condition.threshold';
            $ambiguities[] = 'Alert threshold must be a finite numeric value.';

            return null;
        }

        $threshold = (is_int($rawThreshold) || (is_string($rawThreshold) && preg_match('/^-?\d+$/', trim($rawThreshold)) === 1))
            ? (int) $rawThreshold
            : (float) $rawThreshold;

        $onlyOnStateChange = array_key_exists('only_on_state_change', $rawCondition)
            ? (bool) $rawCondition['only_on_state_change']
            : true;

        $allowRecovery = (bool) ($alertSchema['allow_recovery_notification'] ?? false);
        $rawRecovery = (bool) ($rawCondition['notify_on_recovery'] ?? false);
        $notifyOnRecovery = false;

        if ($rawRecovery) {
            if ($allowRecovery) {
                $notifyOnRecovery = true;
            } else {
                $droppedFields[] = 'prefill.condition.notify_on_recovery';
            }
        }

        $minCooldown = max(1, (int) ($alertSchema['min_cooldown_minutes'] ?? 15));
        $defaultCooldown = max($minCooldown, min(10080, (int) ($alertSchema['default_cooldown_minutes'] ?? 60)));
        $rawCooldown = $rawCondition['cooldown_minutes'] ?? null;

        if ($rawCooldown === null) {
            $cooldownMinutes = $defaultCooldown;
        } elseif (is_bool($rawCooldown) || ! is_numeric($rawCooldown)) {
            $droppedFields[] = 'prefill.condition.cooldown_minutes';
            $cooldownMinutes = $defaultCooldown;
        } else {
            $cd = (int) $rawCooldown;

            if ($cd < $minCooldown) {
                $cooldownMinutes = $minCooldown;
                $ambiguities[] = "Cooldown adjusted to minimum {$minCooldown} minutes.";
            } elseif ($cd > 10080) {
                $cooldownMinutes = 10080;
                $ambiguities[] = 'Cooldown capped at maximum 10080 minutes (7 days).';
            } else {
                $cooldownMinutes = $cd;
            }
        }

        $cadence = $this->validateCadence($clean['cadence'] ?? null, $alertSchema, $droppedFields, $ambiguities);

        if ($cadence === null) {
            return null;
        }

        $name = $this->sanitizeOptionalName($clean['name'] ?? null);
        $timezone = $this->validateTimezone($clean['timezone'] ?? null, $alertSchema, $droppedFields, $ambiguities);
        [$channel, $channelLabel, $recipients] = $this->validateChannelAndRecipients(
            rawChannel: $clean['channel'] ?? null,
            rawRecipients: $clean['recipients'] ?? null,
            prefillSchema: $alertSchema,
            configObject: is_object($alertConfig) ? $alertConfig : null,
            request: $request,
            droppedFields: $droppedFields,
            ambiguities: $ambiguities,
        );

        if ($channel === null) {
            return null;
        }

        $condition = [
            'metric' => $metricKey,
            'operator' => $operator,
            'threshold' => $threshold,
            'only_on_state_change' => $onlyOnStateChange,
            'notify_on_recovery' => $notifyOnRecovery,
            'cooldown_minutes' => $cooldownMinutes,
        ];

        $chips = [
            [
                'key' => 'condition',
                'label' => 'Condition',
                'value_label' => $this->formatAlertConditionChipValue($metricSchema, $operator, $threshold),
            ],
            [
                'key' => 'cadence',
                'label' => 'Check',
                'value_label' => $this->formatCadenceChipValue($cadence),
            ],
            [
                'key' => 'cooldown',
                'label' => 'Cooldown',
                'value_label' => "{$cooldownMinutes} min",
            ],
            [
                'key' => 'delivery',
                'label' => 'Delivery',
                'value_label' => $this->formatDeliveryChipValue($channel, $channelLabel, $recipients),
            ],
        ];

        return new AiWorkflowPrefill(
            kind: 'alert',
            chips: $chips,
            alert: new AiAlertPrefill(
                name: $name,
                condition: $condition,
                cadence: $cadence,
                timezone: $timezone,
                channel: $channel,
                recipients: $recipients,
            ),
        );
    }

    /**
     * @param  array<string, string>  $formatsMap
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateFormat(
        mixed $rawFormat,
        bool $formatKeyPresent,
        array $formatsMap,
        array &$droppedFields,
        array &$ambiguities,
    ): ?string {
        $allowedKeys = array_keys($formatsMap);

        if (! $formatKeyPresent || $rawFormat === null || $rawFormat === '') {
            $droppedFields[] = 'prefill.format';

            return null;
        }

        if (! is_string($rawFormat)) {
            $droppedFields[] = 'prefill.format';
            $ambiguities[] = "Requested export format is not supported; defaulted to {$allowedKeys[0]}.";

            return $allowedKeys[0];
        }

        $norm = strtolower(trim($rawFormat));
        $norm = self::FORMAT_ALIASES[$norm] ?? ltrim($norm, '.');

        if (isset($formatsMap[$norm])) {
            return $norm;
        }

        $droppedFields[] = 'prefill.format';
        $ambiguities[] = "Requested export format '{$norm}' is not enabled; defaulted to {$allowedKeys[0]}.";

        return $allowedKeys[0];
    }

    /**
     * @param  array<string, string>  $allowedColumns
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return list<string>|null
     */
    private function validateColumns(
        mixed $rawColumns,
        bool $allowColumnSelection,
        array $allowedColumns,
        array &$droppedFields,
        array &$ambiguities,
    ): ?array {
        if ($rawColumns === null) {
            return null;
        }

        if (! $allowColumnSelection) {
            $droppedFields[] = 'prefill.columns';

            return null;
        }

        if (! is_array($rawColumns)) {
            $droppedFields[] = 'prefill.columns';

            return null;
        }

        if ($rawColumns === []) {
            return null;
        }

        $valid = [];

        foreach ($rawColumns as $colKey) {
            if (! is_string($colKey) || trim($colKey) === '') {
                $droppedFields[] = 'prefill.columns';

                continue;
            }

            $key = trim($colKey);

            if (! isset($allowedColumns[$key])) {
                $droppedFields[] = "prefill.columns.{$key}";

                continue;
            }

            if (! in_array($key, $valid, true)) {
                $valid[] = $key;
            }
        }

        if ($valid === []) {
            $ambiguities[] = 'None of the requested export columns are available; using default columns.';

            return null;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $prefillSchema
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int}|null
     */
    private function validateCadence(
        mixed $rawCadence,
        array $prefillSchema,
        array &$droppedFields,
        array &$ambiguities,
    ): ?array {
        $minInterval = max(1, (int) ($prefillSchema['min_interval_minutes'] ?? 60));
        $allowCustomTime = (bool) ($prefillSchema['allow_custom_time'] ?? true);
        $rawPresets = is_array($prefillSchema['presets'] ?? null) ? $prefillSchema['presets'] : [];
        $allowedPresets = [];

        foreach ($rawPresets as $p) {
            if (is_string($p) && isset(self::PRESET_INTERVAL_MINUTES[$p]) && self::PRESET_INTERVAL_MINUTES[$p] >= $minInterval) {
                $allowedPresets[] = $p;
            }
        }

        if ($allowedPresets === []) {
            return null;
        }

        if (! is_array($rawCadence)) {
            $droppedFields[] = 'prefill.cadence';
            $ambiguities[] = "Schedule cadence defaulted to {$allowedPresets[0]}.";

            return $this->defaultCadenceForPreset($allowedPresets[0]);
        }

        $rawPreset = is_string($rawCadence['preset'] ?? null) ? strtolower(trim($rawCadence['preset'])) : '';
        $preset = $rawPreset;

        if ($preset === '' || ! in_array($preset, $allowedPresets, true)) {
            $droppedFields[] = 'prefill.cadence.preset';
            $preset = $allowedPresets[0];
            $ambiguities[] = "Requested cadence '{$rawPreset}' is unavailable or below the {$minInterval}-minute interval floor; adjusted to {$preset}.";
        }

        if (! $allowCustomTime) {
            if (isset($rawCadence['hour']) && $rawCadence['hour'] !== null && (int) $rawCadence['hour'] !== 0) {
                $droppedFields[] = 'prefill.cadence.hour';
            }

            if (isset($rawCadence['minute']) && (int) $rawCadence['minute'] !== 0) {
                $droppedFields[] = 'prefill.cadence.minute';
            }

            $hour = $preset === 'hourly' ? null : 0;
            $minute = 0;
        } else {
            $rawMinute = $rawCadence['minute'] ?? 0;
            $minute = is_numeric($rawMinute) ? (int) $rawMinute : 0;
            if ($minute < 0 || $minute > 59) {
                $minute = max(0, min(59, $minute));
                $ambiguities[] = "Cadence minute adjusted to {$minute} (valid range 0–59).";
            }

            if ($preset === 'hourly') {
                $hour = null;
            } else {
                $rawHour = $rawCadence['hour'] ?? 8;
                $hour = is_numeric($rawHour) ? (int) $rawHour : 8;
                if ($hour < 0 || $hour > 23) {
                    $hour = max(0, min(23, $hour));
                    $ambiguities[] = "Cadence hour adjusted to {$hour} (valid range 0–23).";
                }
            }
        }

        $cadence = [
            'preset' => $preset,
        ];

        if ($preset !== 'hourly') {
            $cadence['hour'] = $hour;
        }

        $cadence['minute'] = $minute;

        if ($preset === 'weekly') {
            $rawDow = $rawCadence['day_of_week'] ?? 1;
            $dow = is_numeric($rawDow) ? (int) $rawDow : 1;
            if ($dow < 0 || $dow > 6) {
                $dow = max(0, min(6, $dow));
                $ambiguities[] = "Weekly day adjusted to {$dow} (valid range 0–6).";
            }
            $cadence['day_of_week'] = $dow;
        }

        if ($preset === 'monthly') {
            $rawDom = $rawCadence['day_of_month'] ?? 1;
            $dom = is_numeric($rawDom) ? (int) $rawDom : 1;
            if ($dom < 1 || $dom > 28) {
                $dom = max(1, min(28, $dom));
                $ambiguities[] = "Monthly day adjusted to {$dom} (valid range 1–28).";
            }
            $cadence['day_of_month'] = $dom;
        }

        return $cadence;
    }

    /**
     * @return array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int}
     */
    private function defaultCadenceForPreset(string $preset): array
    {
        return match ($preset) {
            'hourly' => ['preset' => 'hourly', 'minute' => 0],
            'weekly' => ['preset' => 'weekly', 'hour' => 8, 'minute' => 0, 'day_of_week' => 1],
            'monthly' => ['preset' => 'monthly', 'hour' => 8, 'minute' => 0, 'day_of_month' => 1],
            default => ['preset' => $preset, 'hour' => 8, 'minute' => 0],
        };
    }

    /**
     * @param  array<string, mixed>  $prefillSchema
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    private function validateTimezone(
        mixed $rawTimezone,
        array $prefillSchema,
        array &$droppedFields,
        array &$ambiguities,
    ): string {
        $defaultTz = is_string($prefillSchema['default_timezone'] ?? null)
            && in_array($prefillSchema['default_timezone'], DateTimeZone::listIdentifiers(), true)
            ? $prefillSchema['default_timezone']
            : 'UTC';

        if ($rawTimezone === null || $rawTimezone === '') {
            return $defaultTz;
        }

        if (! is_string($rawTimezone)) {
            $droppedFields[] = 'prefill.timezone';
            $ambiguities[] = "Invalid timezone; defaulted to {$defaultTz}.";

            return $defaultTz;
        }

        $trimmed = trim($this->stripControlBytes($rawTimezone));

        if (! in_array($trimmed, DateTimeZone::listIdentifiers(), true)) {
            $droppedFields[] = 'prefill.timezone';
            $ambiguities[] = "Unrecognized timezone '{$trimmed}'; defaulted to {$defaultTz}.";

            return $defaultTz;
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $prefillSchema
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array{0: ?string, 1: string, 2: list<string>}
     */
    private function validateChannelAndRecipients(
        mixed $rawChannel,
        mixed $rawRecipients,
        array $prefillSchema,
        ?object $configObject,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
    ): array {
        $channelsByKey = [];
        foreach (is_array($prefillSchema['channels'] ?? null) ? $prefillSchema['channels'] : [] as $ch) {
            if (is_array($ch) && is_string($ch['key'] ?? null) && $ch['key'] !== '') {
                $channelsByKey[$ch['key']] = $ch;
            }
        }

        if ($channelsByKey === []) {
            return [null, '', ['self']];
        }

        $firstChannelKey = array_key_first($channelsByKey);
        $defaultChannelKey = isset($channelsByKey['mail']) ? 'mail' : $firstChannelKey;

        if ($rawChannel === null || $rawChannel === '') {
            $channelKey = $defaultChannelKey;
        } else {
            $candidateChannel = is_string($rawChannel) ? strtolower(trim($rawChannel)) : '';

            if ($candidateChannel === 'email' && isset($channelsByKey['mail'])) {
                $candidateChannel = 'mail';
            }

            if (isset($channelsByKey[$candidateChannel])) {
                $channelKey = $candidateChannel;
            } else {
                $droppedFields[] = 'prefill.channel';
                $ambiguities[] = "Delivery channel '{$candidateChannel}' is not enabled; defaulted to {$defaultChannelKey}.";
                $channelKey = $defaultChannelKey;
            }
        }

        $channelSchema = $channelsByKey[$channelKey];
        $channelLabel = is_string($channelSchema['label'] ?? null) && $channelSchema['label'] !== ''
            ? $channelSchema['label']
            : Str::headline($channelKey);
        $targetMode = is_string($channelSchema['target_mode'] ?? null) ? $channelSchema['target_mode'] : 'emails';

        $allowTeamRecipients = (bool) ($prefillSchema['allow_team_recipients'] ?? false);

        if (! $allowTeamRecipients || $targetMode === 'self_only') {
            if (is_array($rawRecipients)) {
                foreach ($rawRecipients as $entry) {
                    if (! is_string($entry) || strtolower(trim($entry)) !== 'self') {
                        $droppedFields[] = 'prefill.recipients';

                        break;
                    }
                }
            } elseif ($rawRecipients !== null && $rawRecipients !== '') {
                $droppedFields[] = 'prefill.recipients';
            }

            return [$channelKey, $channelLabel, ['self']];
        }

        if ($rawRecipients === null || $rawRecipients === [] || ! is_array($rawRecipients)) {
            if ($rawRecipients !== null && ! is_array($rawRecipients)) {
                $droppedFields[] = 'prefill.recipients';
            }

            return [$channelKey, $channelLabel, ['self']];
        }

        $allowedDomains = array_values(array_filter(array_map(
            static fn (mixed $d): string => is_string($d) ? strtolower(ltrim(trim($d), '@')) : '',
            is_array($prefillSchema['allowed_recipient_domains'] ?? null) ? $prefillSchema['allowed_recipient_domains'] : [],
        )));
        $maxRecipients = max(1, (int) ($prefillSchema['max_recipients'] ?? 10));
        $allowedTargetKeys = [];

        if ($targetMode === 'select_targets' && is_array($channelSchema['targets'] ?? null)) {
            foreach ($channelSchema['targets'] as $t) {
                if (is_array($t) && is_string($t['key'] ?? null) && $t['key'] !== '') {
                    $allowedTargetKeys[$t['key']] = true;
                }
            }
        }

        $driverContext = $this->resolveChannelDriverAndPolicy($channelKey, $prefillSchema, $configObject);
        $validateClosure = $this->extractValidateRecipientClosure($configObject);

        $valid = [];

        foreach ($rawRecipients as $rawRecipient) {
            if (! is_string($rawRecipient)) {
                $droppedFields[] = 'prefill.recipients';

                continue;
            }

            $candidate = trim($this->stripControlBytes($rawRecipient));

            if ($candidate === '') {
                continue;
            }

            if (preg_match('/^https?:\/\//i', $candidate) === 1 || str_contains($candidate, '://')) {
                $droppedFields[] = 'prefill.recipients';

                continue;
            }

            if (strtolower($candidate) === 'self') {
                if (! in_array('self', $valid, true)) {
                    $valid[] = 'self';
                }

                continue;
            }

            if ($targetMode === 'select_targets') {
                if (! isset($allowedTargetKeys[$candidate])) {
                    $droppedFields[] = 'prefill.recipients';

                    continue;
                }
            } elseif (filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                $candidate = strtolower($candidate);
                $atPos = strrpos($candidate, '@');
                $domain = $atPos !== false ? substr($candidate, $atPos + 1) : '';

                if ($allowedDomains === [] || ! in_array($domain, $allowedDomains, true)) {
                    $droppedFields[] = 'prefill.recipients';

                    continue;
                }
            } elseif ($targetMode === 'emails') {
                $droppedFields[] = 'prefill.recipients';

                continue;
            } elseif (preg_match('/^[A-Za-z0-9._:@-]{1,128}$/', $candidate) !== 1) {
                $droppedFields[] = 'prefill.recipients';

                continue;
            }

            if ($validateClosure !== null && ! $this->invokeValidateRecipientClosure($validateClosure, $candidate, $request)) {
                $droppedFields[] = 'prefill.recipients';

                continue;
            }

            if ($driverContext !== null) {
                [$channelDriver, $recipientPolicy] = $driverContext;
                try {
                    $validatedBatch = $channelDriver->validateRecipients([$candidate], $request, $recipientPolicy);
                    if (is_array($validatedBatch) && $validatedBatch !== []) {
                        $candidate = (string) $validatedBatch[0];
                    }
                } catch (Throwable) {
                    $droppedFields[] = 'prefill.recipients';

                    continue;
                }
            }

            if (! in_array($candidate, $valid, true)) {
                $valid[] = $candidate;
            }
        }

        if (count($valid) > $maxRecipients) {
            $valid = array_slice($valid, 0, $maxRecipients);
            $droppedFields[] = 'prefill.recipients';
            $ambiguities[] = "Recipients capped at {$maxRecipients} entries.";
        }

        if ($valid === []) {
            $valid = ['self'];
            $ambiguities[] = 'No proposed recipients matched policy; defaulted to self.';
        }

        return [$channelKey, $channelLabel, $valid];
    }

    /**
     * @param  array<string, mixed>  $prefillSchema
     * @return array{0: object, 1: object}|null
     */
    private function resolveChannelDriverAndPolicy(string $channelKey, array $prefillSchema, ?object $configObject): ?array
    {
        $managerClass = 'Tabula\\Automations\\DeliveryChannelManager';
        $policyClass = 'Tabula\\Automations\\RecipientPolicy';

        if (! class_exists($managerClass) || ! class_exists($policyClass)) {
            return null;
        }

        try {
            $container = Container::getInstance();

            if (! $container->bound($managerClass)) {
                return null;
            }

            $manager = $container->make($managerClass);

            if (! is_object($manager) || ! method_exists($manager, 'driver')) {
                return null;
            }

            $driver = $manager->driver($channelKey);

            if (! is_object($driver) || ! method_exists($driver, 'validateRecipients')) {
                return null;
            }

            if (is_object($configObject) && method_exists($configObject, 'toRecipientPolicy')) {
                $policy = $configObject->toRecipientPolicy();
                if (is_object($policy)) {
                    return [$driver, $policy];
                }
            }

            $policy = new $policyClass(
                allowTeamRecipients: (bool) ($prefillSchema['allow_team_recipients'] ?? false),
                allowedDomains: is_array($prefillSchema['allowed_recipient_domains'] ?? null) ? $prefillSchema['allowed_recipient_domains'] : [],
                maxRecipients: max(1, (int) ($prefillSchema['max_recipients'] ?? 10)),
            );

            return [$driver, $policy];
        } catch (Throwable) {
            return null;
        }
    }

    private function extractValidateRecipientClosure(?object $configObject): ?Closure
    {
        if (! is_object($configObject)) {
            return null;
        }

        foreach (['getValidateRecipient', 'getRecipientValidator'] as $method) {
            if (! method_exists($configObject, $method)) {
                continue;
            }

            try {
                $ref = new ReflectionMethod($configObject, $method);
                if ($ref->getNumberOfRequiredParameters() === 0) {
                    $result = $configObject->{$method}();
                    if ($result instanceof Closure) {
                        return $result;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        if (isset($configObject->validateRecipient) && $configObject->validateRecipient instanceof Closure) {
            return $configObject->validateRecipient;
        }

        return null;
    }

    private function invokeValidateRecipientClosure(Closure $closure, string $recipient, Request $request): bool
    {
        try {
            $ref = new ReflectionFunction($closure);
            $params = $ref->getParameters();

            if ($params === []) {
                return (bool) $closure();
            }

            if (count($params) === 1) {
                return (bool) $closure($recipient);
            }

            $secondType = $params[1]->getType();
            if ($secondType instanceof ReflectionNamedType && $secondType->getName() === Request::class) {
                return (bool) $closure($recipient, $request);
            }

            return (bool) $closure($recipient, $request);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $metricSchema
     */
    private function formatAlertConditionChipValue(array $metricSchema, string $operator, int|float $threshold): string
    {
        $metricLabel = is_string($metricSchema['label'] ?? null) && $metricSchema['label'] !== ''
            ? $metricSchema['label']
            : Str::headline((string) ($metricSchema['key'] ?? 'Metric'));

        $opSymbol = match ($operator) {
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            'eq' => '=',
            'neq' => '!=',
            'delta_gt' => 'delta >',
            'delta_lt' => 'delta <',
            'delta_pct_gt' => 'delta % >',
            'delta_pct_lt' => 'delta % <',
            default => $operator,
        };

        $format = is_array($metricSchema['format'] ?? null) ? $metricSchema['format'] : null;
        $divisor = ($format !== null && is_numeric($format['divisor'] ?? null) && (float) $format['divisor'] > 0)
            ? (float) $format['divisor']
            : 1.0;
        $scaled = $threshold / $divisor;

        if ($format !== null && ($format['type'] ?? null) === 'money') {
            $currency = strtoupper((string) ($format['currency'] ?? 'USD'));
            $symbol = match ($currency) {
                'USD' => '$',
                'EUR' => '€',
                'GBP' => '£',
                default => "{$currency} ",
            };
            $decimals = ($divisor > 1.0 || fmod((float) $scaled, 1.0) !== 0.0) ? 2 : 0;
            $formattedThreshold = $symbol.number_format((float) $scaled, $decimals, '.', ',');
        } elseif ($format !== null && ($format['type'] ?? null) === 'percent') {
            $formattedThreshold = $this->formatPlainNumber($scaled).'%';
        } else {
            $formattedThreshold = $this->formatPlainNumber($scaled);
        }

        if (str_starts_with($operator, 'delta_pct_') && ! str_ends_with($formattedThreshold, '%')) {
            $formattedThreshold .= '%';
        }

        return "{$metricLabel} {$opSymbol} {$formattedThreshold}";
    }

    private function formatPlainNumber(float $value): string
    {
        if (fmod($value, 1.0) === 0.0) {
            return number_format($value, 0, '.', ',');
        }

        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }

    /**
     * @param  array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int}  $cadence
     */
    private function formatCadenceChipValue(array $cadence): string
    {
        $preset = $cadence['preset'];
        $minute = (int) $cadence['minute'];
        $hour = (int) ($cadence['hour'] ?? 0);

        return match ($preset) {
            'hourly' => $minute === 0 ? 'Hourly' : sprintf('Hourly (:%02d)', $minute),
            'daily' => sprintf('Daily (%02d:%02d)', $hour, $minute),
            'weekdays' => sprintf('Weekdays (%02d:%02d)', $hour, $minute),
            'weekly' => sprintf(
                'Weekly (%s %02d:%02d)',
                self::WEEKDAY_ABBR[(int) ($cadence['day_of_week'] ?? 1)] ?? 'Mon',
                $hour,
                $minute,
            ),
            'monthly' => sprintf('Monthly (Day %d %02d:%02d)', (int) ($cadence['day_of_month'] ?? 1), $hour, $minute),
            default => Str::headline($preset),
        };
    }

    /**
     * @param  list<string>  $recipients
     */
    private function formatDeliveryChipValue(string $channelKey, string $channelLabel, array $recipients): string
    {
        $displayChannel = match ($channelKey) {
            'mail' => 'Email',
            'notification' => 'Notification',
            'slack' => 'Slack',
            default => $channelLabel,
        };

        if ($recipients === ['self']) {
            return "{$displayChannel} (Self)";
        }

        if (count($recipients) === 1) {
            return "{$displayChannel} ({$recipients[0]})";
        }

        return sprintf('%s (%d recipients)', $displayChannel, count($recipients));
    }

    private function formatLayoutChipValue(string $layout, ?string $schemaLabel): string
    {
        return match ($layout) {
            'child_sheet' => 'Separate sheet',
            'slots' => 'Multi-slot columns',
            'matrix' => 'Toggle matrix',
            'delimited' => 'Delimited cell',
            default => $schemaLabel ?? Str::headline($layout),
        };
    }

    private function sanitizeOptionalName(mixed $rawName): ?string
    {
        if (! is_string($rawName)) {
            return null;
        }

        $clean = trim($this->stripControlBytes($rawName));

        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, 120);
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $droppedFields
     * @return array<mixed>
     */
    private function stripPrototypePollution(array $data, string $path, array &$droppedFields): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $strKey = (string) $key;

            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                $droppedFields[] = "{$path}.{$strKey}";

                continue;
            }

            $clean[$key] = is_array($value)
                ? $this->stripPrototypePollution($value, "{$path}.{$strKey}", $droppedFields)
                : $value;
        }

        return $clean;
    }

    /**
     * @return array<string, string>
     */
    private function mapLabels(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $map = [];

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['key'] ?? null) && $item['key'] !== '') {
                $map[$item['key']] = is_string($item['label'] ?? null) && $item['label'] !== ''
                    ? $item['label']
                    : $item['key'];
            }
        }

        return $map;
    }
}
