<?php

declare(strict_types=1);

namespace Tabula\Ai;

use BackedEnum;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exports\ExportConfig;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless zero-coupling builder generating actor-authorized, secret-free pre-fill schemas
 * across core ExportConfig and optional FEAT-01, FEAT-04, and FEAT-11 bridges.
 */
final class AiPrefillSchemaBuilder
{
    /** @var array<string, int> */
    private const array PRESET_INTERVAL_MINUTES = [
        'hourly' => 60,
        'daily' => 1440,
        'weekdays' => 1440,
        'weekly' => 10080,
        'monthly' => 40320,
    ];

    /** @var list<string> */
    private const array SCALAR_OPERATORS = ['gt', 'gte', 'lt', 'lte', 'eq', 'neq'];

    /** @var list<string> */
    private const array DELTA_OPERATORS = ['delta_gt', 'delta_lt', 'delta_pct_gt', 'delta_pct_lt'];

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>|null
     */
    public function buildExportSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        Request $request,
    ): ?array {
        if (! PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request)) {
            return null;
        }

        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return null;
        }

        $exportSchema = $exportConfig->toSchema();
        $governance = $this->resolveExportGovernance($exportConfig, $table, $builder, $request, $exportSchema);
        $formats = $this->normalizeFormats($exportSchema['formats'] ?? null, $exportConfig);

        if ($formats === []) {
            return null;
        }

        $columns = $this->resolveExportableColumns(
            builder: $builder,
            aiConfig: $aiConfig,
            request: $request,
            omittedColumns: $governance['omitted_columns'],
            columnStrategies: $governance['column_strategies'],
            table: $table,
            config: $config,
        );

        $schema = [
            'formats' => $formats,
            'allow_column_selection' => (bool) ($exportSchema['allow_column_selection'] ?? $exportConfig->allowsColumnSelection()),
            'allow_scope_selection' => (bool) ($exportSchema['allow_scope_selection'] ?? $exportConfig->allowsScopeSelection()),
            'columns' => $columns,
            'requires_human_reason' => $governance['requires_human_reason'],
        ];

        $formatKeys = array_column($formats, 'key');

        if (in_array('xlsx', $formatKeys, true)) {
            $xlsxLayouts = $this->resolveXlsxLayouts($exportConfig, $exportSchema);

            if ($xlsxLayouts !== []) {
                $schema['xlsx_layouts'] = $xlsxLayouts;

                $defaultLayout = $exportSchema['default_xlsx_layout'] ?? null;
                if ($defaultLayout instanceof BackedEnum) {
                    $defaultLayout = (string) $defaultLayout->value;
                }

                if (is_string($defaultLayout) && $defaultLayout !== '') {
                    $schema['default_xlsx_layout'] = $defaultLayout;
                }
            }

            $childSheets = $this->resolveChildSheets($exportConfig, $exportSchema, $request);

            if ($childSheets !== []) {
                $schema['child_sheets'] = $childSheets;
            }
        }

        return $schema;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>|null
     */
    public function buildScheduleSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        Request $request,
    ): ?array {
        if (! PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request)) {
            return null;
        }

        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig || ! method_exists($exportConfig, 'getScheduledReportConfig')) {
            return null;
        }

        $scheduleConfig = $exportConfig->getScheduledReportConfig();

        if (! is_object($scheduleConfig)) {
            return null;
        }

        $exportSchema = $exportConfig->toSchema();
        $formats = $this->normalizeFormats($exportSchema['formats'] ?? null, $exportConfig);

        if ($formats === []) {
            return null;
        }

        $configSchema = $this->tryZeroArgSchema($scheduleConfig);
        $allowColumnSelection = (bool) $this->readConfigValue(
            $scheduleConfig,
            ['allowsColumnSelection', 'getAllowColumnSelection'],
            ['allowColumnSelection'],
            $configSchema['allow_column_selection'] ?? $exportConfig->allowsColumnSelection(),
        );

        $columns = [];
        if ($allowColumnSelection) {
            $governance = $this->resolveExportGovernance($exportConfig, $table, $builder, $request, $exportSchema);
            $columns = $this->resolveExportableColumns(
                builder: $builder,
                aiConfig: $aiConfig,
                request: $request,
                omittedColumns: $governance['omitted_columns'],
                columnStrategies: $governance['column_strategies'],
                table: $table,
                config: $config,
            );
        }

        $minIntervalMinutes = max(1, (int) $this->readConfigValue(
            $scheduleConfig,
            ['getEffectiveMinIntervalMinutes', 'getMinIntervalMinutes'],
            ['minIntervalMinutes'],
            $configSchema['min_interval_minutes'] ?? 60,
        ));

        $rawPresets = $this->readConfigValue(
            $scheduleConfig,
            ['getEffectivePresets', 'getPresets'],
            ['presets'],
            $configSchema['presets'] ?? ['daily', 'weekly', 'monthly'],
        );
        $presets = $this->filterPresetsByInterval(is_array($rawPresets) ? $rawPresets : ['daily', 'weekly', 'monthly'], $minIntervalMinutes);

        $allowCustomTime = (bool) $this->readConfigValue(
            $scheduleConfig,
            ['allowsCustomTime', 'getAllowCustomTime'],
            ['allowCustomTime'],
            $configSchema['allow_custom_time'] ?? true,
        );

        $rawChannels = $this->readConfigValue(
            $scheduleConfig,
            ['getChannels'],
            ['channels'],
            $configSchema['channels'] ?? ['mail'],
        );
        $channels = $this->resolveChannels(
            is_array($rawChannels) ? $rawChannels : ['mail'],
            is_array($configSchema['channels'] ?? null) ? $configSchema['channels'] : null,
            forAlerts: false,
            request: $request,
        );

        $allowTeamRecipients = (bool) $this->readConfigValue(
            $scheduleConfig,
            ['allowsTeamRecipients', 'getAllowTeamRecipients'],
            ['allowTeamRecipients'],
            $configSchema['allow_team_recipients'] ?? false,
        );

        $rawDomains = $this->readConfigValue(
            $scheduleConfig,
            ['getAllowedRecipientDomains'],
            ['allowedRecipientDomains'],
            $configSchema['allowed_recipient_domains'] ?? [],
        );

        $maxRecipients = max(1, (int) $this->readConfigValue(
            $scheduleConfig,
            ['getMaxRecipients'],
            ['maxRecipients'],
            $configSchema['max_recipients'] ?? 10,
        ));

        if ($presets === [] || $channels === []) {
            return null;
        }

        return [
            'formats' => $formats,
            'allow_column_selection' => $allowColumnSelection,
            'columns' => $columns,
            'presets' => $presets,
            'min_interval_minutes' => $minIntervalMinutes,
            'allow_custom_time' => $allowCustomTime,
            'channels' => $channels,
            'allow_team_recipients' => $allowTeamRecipients,
            'allowed_recipient_domains' => $this->normalizeDomains(is_array($rawDomains) ? $rawDomains : []),
            'max_recipients' => $maxRecipients,
            'default_timezone' => $this->resolveDefaultTimezone($table, $config, $request),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>|null
     */
    public function buildAlertSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): ?array {
        if (! PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request)) {
            return null;
        }

        if (! method_exists($table, 'alerts')) {
            return null;
        }

        $alertConfig = $table->alerts();

        if (! is_object($alertConfig)) {
            return null;
        }

        $configSchema = $this->tryZeroArgSchema($alertConfig);
        $rawMetrics = $this->resolveAlertMetricsRaw($alertConfig, $table, $config, $request, $configSchema);
        $metrics = $this->normalizeAlertMetrics($rawMetrics, $aiConfig->getExcludedColumns());

        if ($metrics === []) {
            return null;
        }

        $allowDeltaConditions = (bool) $this->readConfigValue(
            $alertConfig,
            ['allowsDeltaConditions', 'getAllowDeltaConditions'],
            ['allowDeltaConditions'],
            $configSchema['allow_delta_conditions'] ?? false,
        );

        $rawOperators = $this->readConfigValue(
            $alertConfig,
            ['allowedOperators', 'getAllowedOperators', 'getOperators'],
            ['allowedOperators', 'operators'],
            $configSchema['operators'] ?? ($allowDeltaConditions ? [...self::SCALAR_OPERATORS, ...self::DELTA_OPERATORS] : self::SCALAR_OPERATORS),
        );
        $operators = $this->normalizeAlertOperators(
            is_array($rawOperators) ? $rawOperators : self::SCALAR_OPERATORS,
            $allowDeltaConditions,
        );

        if ($operators === []) {
            return null;
        }

        $allowRecovery = (bool) $this->readConfigValue(
            $alertConfig,
            ['allowsRecoveryNotification', 'getAllowRecoveryNotification'],
            ['allowRecoveryNotification'],
            $configSchema['allow_recovery_notification'] ?? false,
        );

        $minCooldown = max(1, (int) $this->readConfigValue(
            $alertConfig,
            ['getEffectiveMinCooldownMinutes', 'getMinCooldownMinutes'],
            ['minCooldownMinutes'],
            $configSchema['min_cooldown_minutes'] ?? 15,
        ));
        $minCooldown = min(10080, $minCooldown);

        $defaultCooldown = max($minCooldown, (int) $this->readConfigValue(
            $alertConfig,
            ['getEffectiveDefaultCooldownMinutes', 'getDefaultCooldownMinutes'],
            ['defaultCooldownMinutes'],
            $configSchema['default_cooldown_minutes'] ?? 60,
        ));
        $defaultCooldown = min(10080, $defaultCooldown);

        $minIntervalMinutes = max(1, (int) $this->readConfigValue(
            $alertConfig,
            ['getEffectiveMinIntervalMinutes', 'getMinIntervalMinutes'],
            ['minIntervalMinutes'],
            $configSchema['min_interval_minutes'] ?? 60,
        ));

        $rawPresets = $this->readConfigValue(
            $alertConfig,
            ['getEffectivePresets', 'getPresets'],
            ['presets'],
            $configSchema['presets'] ?? ['hourly', 'daily', 'weekdays', 'weekly'],
        );
        $presets = $this->filterPresetsByInterval(is_array($rawPresets) ? $rawPresets : ['hourly', 'daily', 'weekdays', 'weekly'], $minIntervalMinutes);

        $allowCustomTime = (bool) $this->readConfigValue(
            $alertConfig,
            ['allowsCustomTime', 'getAllowCustomTime'],
            ['allowCustomTime'],
            $configSchema['allow_custom_time'] ?? true,
        );

        $rawChannels = $this->readConfigValue(
            $alertConfig,
            ['getChannels'],
            ['channels'],
            $configSchema['channels'] ?? ['mail'],
        );
        $channels = $this->resolveChannels(
            is_array($rawChannels) ? $rawChannels : ['mail'],
            is_array($configSchema['channels'] ?? null) ? $configSchema['channels'] : null,
            forAlerts: true,
            request: $request,
        );

        if ($presets === [] || $channels === []) {
            return null;
        }

        $allowTeamRecipients = (bool) $this->readConfigValue(
            $alertConfig,
            ['allowsTeamRecipients', 'getAllowTeamRecipients'],
            ['allowTeamRecipients'],
            $configSchema['allow_team_recipients'] ?? false,
        );

        $rawDomains = $this->readConfigValue(
            $alertConfig,
            ['getAllowedRecipientDomains'],
            ['allowedRecipientDomains'],
            $configSchema['allowed_recipient_domains'] ?? [],
        );

        $maxRecipients = max(1, (int) $this->readConfigValue(
            $alertConfig,
            ['getMaxRecipients'],
            ['maxRecipients'],
            $configSchema['max_recipients'] ?? 10,
        ));

        return [
            'metrics' => $metrics,
            'operators' => $operators,
            'allow_delta_conditions' => $allowDeltaConditions,
            'allow_recovery_notification' => $allowRecovery,
            'default_cooldown_minutes' => $defaultCooldown,
            'min_cooldown_minutes' => $minCooldown,
            'presets' => $presets,
            'min_interval_minutes' => $minIntervalMinutes,
            'allow_custom_time' => $allowCustomTime,
            'channels' => $channels,
            'allow_team_recipients' => $allowTeamRecipients,
            'allowed_recipient_domains' => $this->normalizeDomains(is_array($rawDomains) ? $rawDomains : []),
            'max_recipients' => $maxRecipients,
            'default_timezone' => $this->resolveDefaultTimezone($table, $config, $request),
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $exportSchema
     * @return array{omitted_columns: array<string, true>, column_strategies: array<string, string>, requires_human_reason: bool}
     */
    private function resolveExportGovernance(
        ExportConfig $exportConfig,
        AbstractTable $table,
        TableBuilder $builder,
        Request $request,
        array $exportSchema,
    ): array {
        $omittedColumns = [];
        $columnStrategies = [];
        $requiresHumanReason = false;

        $evaluatorClass = 'Tabula\\Exports\\Governance\\ExportGovernanceEvaluator';

        if (class_exists($evaluatorClass)) {
            try {
                $container = Container::getInstance();
                $evaluator = $container->bound($evaluatorClass) ? $container->make($evaluatorClass) : null;

                if (is_object($evaluator) && method_exists($evaluator, 'resolveConfig')) {
                    $governanceConfig = $evaluator->resolveConfig($exportConfig, $table);

                    if (is_object($governanceConfig)) {
                        $reasonConfig = $this->readConfigValue($governanceConfig, ['getReasonConfig', 'getReason', 'reasonConfig'], ['reasonConfig', 'reason']);

                        if (is_object($reasonConfig)) {
                            $requiresHumanReason = (bool) $this->readConfigValue($reasonConfig, ['isRequired', 'getRequired'], ['required'], false);
                        }

                        if (method_exists($evaluator, 'resolveRedactionPlan')) {
                            $allColumns = $builder->columns();
                            $visibleColumns = array_values(array_filter(
                                $allColumns,
                                static fn (Column $col): bool => $col->isVisible($request),
                            ));
                            $plan = $evaluator->resolveRedactionPlan($visibleColumns, [], $governanceConfig, $request, $allColumns);

                            if (is_object($plan)) {
                                $rawOmitted = $this->readConfigValue($plan, ['getOmittedColumns'], ['omittedColumns'], []);
                                if (is_array($rawOmitted)) {
                                    foreach ($rawOmitted as $omittedKey) {
                                        if (is_string($omittedKey) && $omittedKey !== '') {
                                            $omittedColumns[$omittedKey] = true;
                                        }
                                    }
                                }

                                $rawStrategies = $this->readConfigValue($plan, ['getColumnStrategies'], ['columnStrategies'], []);
                                if (is_array($rawStrategies)) {
                                    foreach ($rawStrategies as $colKey => $strategy) {
                                        if ($strategy instanceof BackedEnum) {
                                            $strategy = (string) $strategy->value;
                                        }
                                        if (is_string($colKey) && is_string($strategy)) {
                                            $normalized = strtolower(trim($strategy));
                                            $columnStrategies[$colKey] = $normalized;
                                            if ($normalized === 'omit') {
                                                $omittedColumns[$colKey] = true;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (Throwable) {
                // Keep standalone fallback safe if FEAT-01 container bindings are unavailable.
            }
        }

        $govSchema = is_array($exportSchema['governance'] ?? null) ? $exportSchema['governance'] : null;

        if ($govSchema !== null) {
            if (is_array($govSchema['reason'] ?? null) && ($govSchema['reason']['required'] ?? false) === true) {
                $requiresHumanReason = true;
            }

            if (is_array($govSchema['column_redactions'] ?? null)) {
                foreach ($govSchema['column_redactions'] as $colKey => $strategy) {
                    if ($strategy instanceof BackedEnum) {
                        $strategy = (string) $strategy->value;
                    }

                    if (is_string($colKey) && is_string($strategy)) {
                        $normalized = strtolower(trim($strategy));
                        $columnStrategies[$colKey] = $normalized;

                        if ($normalized === 'omit') {
                            $omittedColumns[$colKey] = true;
                        }
                    }
                }
            }
        }

        return [
            'omitted_columns' => $omittedColumns,
            'column_strategies' => $columnStrategies,
            'requires_human_reason' => $requiresHumanReason,
        ];
    }

    /**
     * @param  array<string, true>  $omittedColumns
     * @param  array<string, string>  $columnStrategies
     * @param  AbstractTable<mixed>|null  $table
     * @return list<array{key: string, label: string}>
     */
    private function resolveExportableColumns(
        TableBuilder $builder,
        AiConfig $aiConfig,
        Request $request,
        array $omittedColumns,
        array $columnStrategies,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $columns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || ! $column->isExportable()) {
                continue;
            }

            $key = $column->getKey();

            if (isset($excludedColumns[$key]) || isset($omittedColumns[$key])) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell) {
                $permittedByRedactionPlan = isset($columnStrategies[$key]) && $columnStrategies[$key] !== 'omit';

                if (! $component->allowsExportUnmasked($request) && ! $permittedByRedactionPlan) {
                    continue;
                }
            }

            if ($component instanceof AttachmentCell
                && ($table === null || $config === null || ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request))
            ) {
                continue;
            }

            $columns[] = [
                'key' => $key,
                'label' => $column->getLabel(),
            ];
        }

        return $columns;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function normalizeFormats(mixed $rawFormats, ExportConfig $exportConfig): array
    {
        $source = is_array($rawFormats) ? $rawFormats : $exportConfig->toFormatsSchema();
        $normalized = [];

        foreach ($source as $item) {
            if (is_array($item) && is_string($item['key'] ?? null) && $item['key'] !== '') {
                $key = strtolower(trim($item['key']));
                $normalized[$key] = [
                    'key' => $key,
                    'label' => is_string($item['label'] ?? null) && $item['label'] !== ''
                        ? $item['label']
                        : Str::upper($key),
                ];
            }
        }

        return array_values($normalized);
    }

    /**
     * @param  array<string, mixed>  $exportSchema
     * @return list<array<string, string>>
     */
    private function resolveXlsxLayouts(ExportConfig $exportConfig, array $exportSchema): array
    {
        $rawLayouts = $exportSchema['xlsx_layouts'] ?? null;
        $layouts = [];

        if (is_array($rawLayouts) && $rawLayouts !== []) {
            foreach ($rawLayouts as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $key = $item['key'] ?? null;
                if ($key instanceof BackedEnum) {
                    $key = (string) $key->value;
                }

                if (! is_string($key) || trim($key) === '') {
                    continue;
                }

                $normKey = strtolower(trim($key));
                $entry = [
                    'key' => $normKey,
                    'label' => is_string($item['label'] ?? null) && $item['label'] !== ''
                        ? $item['label']
                        : $this->defaultLayoutLabel($normKey),
                ];

                if (is_string($item['description'] ?? null) && $item['description'] !== '') {
                    $entry['description'] = $item['description'];
                }

                $layouts[$normKey] = $entry;
            }

            return array_values($layouts);
        }

        if (method_exists($exportConfig, 'getAllowedMultiSelectModeValues')) {
            try {
                $modes = $exportConfig->getAllowedMultiSelectModeValues();

                if (is_array($modes)) {
                    $normalizedModes = [];

                    foreach ($modes as $mode) {
                        if ($mode instanceof BackedEnum) {
                            $mode = (string) $mode->value;
                        }

                        if (is_string($mode) && trim($mode) !== '') {
                            $norm = strtolower(trim($mode));
                            $normalizedModes[$norm] = [
                                'key' => $norm,
                                'label' => $this->defaultLayoutLabel($norm),
                            ];
                        }
                    }

                    if (count($normalizedModes) > 1 || (count($normalizedModes) === 1 && ! isset($normalizedModes['delimited']))) {
                        return array_values($normalizedModes);
                    }
                }
            } catch (Throwable) {
                return [];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $exportSchema
     * @return list<array{key: string, label: string}>
     */
    private function resolveChildSheets(ExportConfig $exportConfig, array $exportSchema, Request $request): array
    {
        $sheets = [];

        if (is_array($exportSchema['child_sheets'] ?? null)) {
            foreach ($exportSchema['child_sheets'] as $item) {
                if (is_array($item) && is_string($item['key'] ?? null) && $item['key'] !== '') {
                    $sheets[$item['key']] = [
                        'key' => $item['key'],
                        'label' => is_string($item['label'] ?? null) && $item['label'] !== ''
                            ? $item['label']
                            : Str::headline($item['key']),
                    ];
                }
            }
        }

        if (method_exists($exportConfig, 'resolveChildSheets')) {
            try {
                $resolved = $exportConfig->resolveChildSheets($request);

                if (is_array($resolved)) {
                    foreach ($resolved as $sheet) {
                        if (is_object($sheet)) {
                            $key = $this->readConfigValue($sheet, ['getKey', 'getRelation', 'getSheetName'], ['key', 'relation', 'sheetName']);
                            $label = $this->readConfigValue($sheet, ['getLabel', 'getSheetName'], ['label', 'sheetName']);

                            if (is_string($key) && $key !== '') {
                                $sheets[$key] = [
                                    'key' => $key,
                                    'label' => is_string($label) && $label !== '' ? $label : Str::headline($key),
                                ];
                            }
                        } elseif (is_array($sheet) && is_string($sheet['key'] ?? null) && $sheet['key'] !== '') {
                            $sheets[$sheet['key']] = [
                                'key' => $sheet['key'],
                                'label' => is_string($sheet['label'] ?? null) && $sheet['label'] !== ''
                                    ? $sheet['label']
                                    : Str::headline($sheet['key']),
                            ];
                        }
                    }
                }
            } catch (Throwable) {
                // Ignore child sheet errors when optional FEAT-11 class stubs fail.
            }
        }

        return array_values($sheets);
    }

    /**
     * @param  array<mixed>  $rawPresets
     * @return list<string>
     */
    private function filterPresetsByInterval(array $rawPresets, int $minIntervalMinutes): array
    {
        $presets = [];

        foreach ($rawPresets as $preset) {
            if ($preset instanceof BackedEnum) {
                $preset = (string) $preset->value;
            }

            if (! is_string($preset)) {
                continue;
            }

            $key = strtolower(trim($preset));

            if (! isset(self::PRESET_INTERVAL_MINUTES[$key])) {
                continue;
            }

            if (self::PRESET_INTERVAL_MINUTES[$key] < $minIntervalMinutes) {
                continue;
            }

            if (! in_array($key, $presets, true)) {
                $presets[] = $key;
            }
        }

        return $presets;
    }

    /**
     * @param  array<mixed>  $rawChannels
     * @param  array<mixed>|null  $schemaChannels
     * @return list<array<string, mixed>>
     */
    private function resolveChannels(
        array $rawChannels,
        ?array $schemaChannels,
        bool $forAlerts,
        Request $request,
    ): array {
        if ($schemaChannels !== null && $schemaChannels !== []) {
            $sanitizedFromSchema = $this->sanitizeChannelList($schemaChannels);
            if ($sanitizedFromSchema !== []) {
                return $sanitizedFromSchema;
            }
        }

        $managerClass = 'Tabula\\Automations\\DeliveryChannelManager';
        $channelManager = null;

        if (class_exists($managerClass)) {
            try {
                $container = Container::getInstance();
                if ($container->bound($managerClass)) {
                    $resolved = $container->make($managerClass);
                    if (is_object($resolved)) {
                        $channelManager = $resolved;
                    }
                }
            } catch (Throwable) {
                $channelManager = null;
            }
        }

        $channels = [];

        foreach ($rawChannels as $entry) {
            if (is_array($entry) && is_string($entry['key'] ?? null)) {
                $sanitized = $this->sanitizeChannelEntry($entry);
                if ($sanitized !== null) {
                    $channels[$sanitized['key']] = $sanitized;
                }

                continue;
            }

            $key = $entry instanceof BackedEnum ? (string) $entry->value : (is_string($entry) ? $entry : '');
            $key = strtolower(trim($key));

            if ($key === '') {
                continue;
            }

            if ($channelManager !== null && method_exists($channelManager, 'driver')) {
                try {
                    $driver = $channelManager->driver($key);

                    if (is_object($driver)) {
                        $supported = $forAlerts
                            ? (! method_exists($driver, 'supportsAlerts') || (bool) $driver->supportsAlerts())
                            : (! method_exists($driver, 'supportsSchedules') || (bool) $driver->supportsSchedules());

                        if (! $supported) {
                            continue;
                        }

                        $driverKey = method_exists($driver, 'key') ? strtolower(trim((string) $driver->key())) : $key;
                        $driverLabel = method_exists($driver, 'label') ? (string) $driver->label() : $this->defaultChannelLabel($driverKey);
                        $targetSchema = method_exists($driver, 'targetSchema') ? $driver->targetSchema($request) : [];
                        $mode = is_array($targetSchema) && is_string($targetSchema['mode'] ?? null)
                            ? $targetSchema['mode']
                            : $this->defaultChannelTargetMode($driverKey);

                        $item = [
                            'key' => $driverKey,
                            'label' => $driverLabel !== '' ? $driverLabel : $this->defaultChannelLabel($driverKey),
                            'target_mode' => $mode,
                        ];

                        if ($mode === 'select_targets' && is_array($targetSchema['targets'] ?? null)) {
                            $item['targets'] = $this->sanitizeChannelTargets($targetSchema['targets']);
                        }

                        $channels[$driverKey] = $item;

                        continue;
                    }
                } catch (Throwable) {
                    continue;
                }
            }

            $channels[$key] = [
                'key' => $key,
                'label' => $this->defaultChannelLabel($key),
                'target_mode' => $this->defaultChannelTargetMode($key),
            ];
        }

        return array_values($channels);
    }

    /**
     * @param  array<mixed>  $schemaChannels
     * @return list<array<string, mixed>>
     */
    private function sanitizeChannelList(array $schemaChannels): array
    {
        $channels = [];

        foreach ($schemaChannels as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $sanitized = $this->sanitizeChannelEntry($entry);
            if ($sanitized !== null) {
                $channels[$sanitized['key']] = $sanitized;
            }
        }

        return array_values($channels);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private function sanitizeChannelEntry(array $entry): ?array
    {
        $key = is_string($entry['key'] ?? null) ? strtolower(trim($entry['key'])) : '';

        if ($key === '') {
            return null;
        }

        $mode = is_string($entry['target_mode'] ?? null)
            ? $entry['target_mode']
            : (is_string($entry['mode'] ?? null) ? $entry['mode'] : $this->defaultChannelTargetMode($key));

        $clean = [
            'key' => $key,
            'label' => is_string($entry['label'] ?? null) && $entry['label'] !== ''
                ? $entry['label']
                : $this->defaultChannelLabel($key),
            'target_mode' => $mode,
        ];

        if ($mode === 'select_targets' && is_array($entry['targets'] ?? null)) {
            $clean['targets'] = $this->sanitizeChannelTargets($entry['targets']);
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $targets
     * @return list<array{key: string, label: string}>
     */
    private function sanitizeChannelTargets(array $targets): array
    {
        $sanitized = [];

        foreach ($targets as $target) {
            if (! is_array($target) || ! is_string($target['key'] ?? null)) {
                continue;
            }

            $key = trim($target['key']);

            if ($key === '' || preg_match('/^https?:\/\//i', $key) === 1 || str_contains($key, '://')) {
                continue;
            }

            $label = is_string($target['label'] ?? null) && trim($target['label']) !== ''
                ? trim($target['label'])
                : $key;

            $sanitized[] = [
                'key' => $key,
                'label' => $label,
            ];
        }

        return $sanitized;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $configSchema
     * @return array<mixed>
     */
    private function resolveAlertMetricsRaw(
        object $alertConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?array $configSchema,
    ): array {
        if (method_exists($alertConfig, 'resolveMetrics')) {
            try {
                $ref = new ReflectionMethod($alertConfig, 'resolveMetrics');
                $params = $ref->getParameters();

                if ($params === []) {
                    $res = $alertConfig->resolveMetrics();
                    if (is_array($res)) {
                        return $res;
                    }
                } elseif (count($params) >= 3) {
                    $firstType = $params[0]->getType();
                    if ($firstType instanceof ReflectionNamedType && $firstType->getName() === TableBuilder::class) {
                        $res = $alertConfig->resolveMetrics(TableBuilder::resolve($table, $config, $request), $config, $request);
                        if (is_array($res)) {
                            return $res;
                        }
                    } else {
                        $res = $alertConfig->resolveMetrics($table, $config, $request);
                        if (is_array($res)) {
                            return $res;
                        }
                    }
                } else {
                    $firstType = $params[0]->getType();
                    if ($firstType instanceof ReflectionNamedType && $firstType->getName() === TableBuilder::class) {
                        $res = $alertConfig->resolveMetrics(TableBuilder::resolve($table, $config, $request), $request);
                        if (is_array($res)) {
                            return $res;
                        }
                    } else {
                        $res = $alertConfig->resolveMetrics($table, $request);
                        if (is_array($res)) {
                            return $res;
                        }
                    }
                }
            } catch (Throwable) {
                // Fall back to getMetrics() / schema metrics.
            }
        }

        $raw = $this->readConfigValue(
            $alertConfig,
            ['getMetrics'],
            ['metrics'],
            $configSchema['metrics'] ?? [],
        );

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param  array<mixed>  $rawMetrics
     * @param  list<string>  $excludedColumns
     * @return list<array<string, mixed>>
     */
    private function normalizeAlertMetrics(array $rawMetrics, array $excludedColumns): array
    {
        $excludedMap = array_flip($excludedColumns);
        $metrics = [];

        foreach ($rawMetrics as $metric) {
            $entry = null;

            if (is_array($metric)) {
                $entry = $metric;
            } elseif (is_object($metric)) {
                $schema = $this->tryZeroArgSchema($metric);
                if ($schema !== null) {
                    $entry = $schema;
                } else {
                    $entry = [
                        'key' => $this->readConfigValue($metric, ['getKey'], ['key']),
                        'label' => $this->readConfigValue($metric, ['getLabel'], ['label']),
                        'aggregate' => $this->readConfigValue($metric, ['getAggregate'], ['aggregate'], 'custom'),
                        'column' => $this->readConfigValue($metric, ['getColumn'], ['column']),
                        'format' => $this->readConfigValue($metric, ['getFormat'], ['format']),
                    ];
                }
            }

            if (! is_array($entry)) {
                continue;
            }

            $key = is_string($entry['key'] ?? null) ? trim($entry['key']) : '';
            if ($key === '') {
                continue;
            }

            $column = is_string($entry['column'] ?? null) && $entry['column'] !== '' ? $entry['column'] : null;
            if ($column !== null && isset($excludedMap[$column])) {
                continue;
            }

            $aggregate = $entry['aggregate'] ?? 'custom';
            if ($aggregate instanceof BackedEnum) {
                $aggregate = (string) $aggregate->value;
            }

            $format = is_array($entry['format'] ?? null) ? $entry['format'] : null;
            $item = [
                'key' => $key,
                'label' => is_string($entry['label'] ?? null) && $entry['label'] !== ''
                    ? $entry['label']
                    : Str::headline($key),
                'aggregate' => is_string($aggregate) && $aggregate !== '' ? $aggregate : 'custom',
                'column' => $column,
                'format' => $format,
            ];

            if ($format !== null && is_numeric($format['divisor'] ?? null) && (float) $format['divisor'] > 1.0) {
                $divisor = (float) $format['divisor'];
                $divisorDisplay = fmod($divisor, 1.0) === 0.0 ? (string) (int) $divisor : (string) $divisor;

                if (($format['type'] ?? null) === 'money' && is_string($format['currency'] ?? null) && $format['currency'] !== '') {
                    $currency = strtoupper($format['currency']);
                    $item['threshold_unit_hint'] = $divisor === 100.0
                        ? "Values are stored in minor units (cents); multiply {$currency} amounts by 100."
                        : "Values are stored in minor units (divisor {$divisorDisplay}); multiply {$currency} amounts by {$divisorDisplay}.";
                } else {
                    $item['threshold_unit_hint'] = "Values are scaled by divisor {$divisorDisplay}; multiply human amounts by {$divisorDisplay}.";
                }
            }

            $metrics[$key] = $item;
        }

        return array_values($metrics);
    }

    /**
     * @param  array<mixed>  $rawOperators
     * @return list<string>
     */
    private function normalizeAlertOperators(array $rawOperators, bool $allowDeltaConditions): array
    {
        $allowedPool = $allowDeltaConditions
            ? [...self::SCALAR_OPERATORS, ...self::DELTA_OPERATORS]
            : self::SCALAR_OPERATORS;

        $operators = [];

        foreach ($rawOperators as $op) {
            if ($op instanceof BackedEnum) {
                $op = (string) $op->value;
            }

            if (! is_string($op)) {
                continue;
            }

            $norm = strtolower(trim($op));

            if (! in_array($norm, $allowedPool, true)) {
                continue;
            }

            if (! in_array($norm, $operators, true)) {
                $operators[] = $norm;
            }
        }

        return $operators;
    }

    /**
     * @param  array<mixed>  $domains
     * @return list<string>
     */
    private function normalizeDomains(array $domains): array
    {
        $normalized = [];

        foreach ($domains as $domain) {
            if (! is_string($domain)) {
                continue;
            }

            $clean = strtolower(ltrim(trim($domain), '@'));

            if ($clean !== '' && ! in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveDefaultTimezone(AbstractTable $table, TableConfig $config, Request $request): string
    {
        $tz = $config->resolveTimezone($request);

        return in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tryZeroArgSchema(object $object): ?array
    {
        foreach (['toSchema', 'toArray'] as $method) {
            if (! method_exists($object, $method)) {
                continue;
            }

            try {
                $ref = new ReflectionMethod($object, $method);

                if ($ref->getNumberOfRequiredParameters() === 0) {
                    $result = $object->{$method}();
                    if (is_array($result)) {
                        return $result;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $methods
     * @param  list<string>  $properties
     */
    private function readConfigValue(object $object, array $methods, array $properties, mixed $default = null): mixed
    {
        foreach ($methods as $method) {
            if (! method_exists($object, $method)) {
                continue;
            }

            try {
                $ref = new ReflectionMethod($object, $method);

                if ($ref->getNumberOfRequiredParameters() === 0) {
                    return $object->{$method}();
                }
            } catch (Throwable) {
                continue;
            }
        }

        foreach ($properties as $property) {
            if (isset($object->{$property})) {
                return $object->{$property};
            }
        }

        return $default;
    }

    private function defaultLayoutLabel(string $key): string
    {
        return match ($key) {
            'delimited' => 'Delimited cell (single column)',
            'slots' => 'Multi-slot dropdown columns',
            'child_sheet' => 'Separate child sheet',
            'matrix' => 'Toggle matrix sheet',
            default => Str::headline($key),
        };
    }

    private function defaultChannelLabel(string $key): string
    {
        return match ($key) {
            'mail' => 'Email',
            'notification' => 'In-App Notification',
            'slack' => 'Slack',
            'teams' => 'Microsoft Teams',
            default => Str::headline($key),
        };
    }

    private function defaultChannelTargetMode(string $key): string
    {
        return match ($key) {
            'notification' => 'self_only',
            'mail' => 'emails',
            default => 'select_targets',
        };
    }
}
