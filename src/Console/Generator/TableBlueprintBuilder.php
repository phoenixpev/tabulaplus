<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use Illuminate\Support\Str;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\ExportSelectedAction;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Console\Generator\Data\BlueprintColumn;
use Tabula\Console\Generator\Data\BlueprintFilter;
use Tabula\Console\Generator\Data\DiscoveredModel;
use Tabula\Console\Generator\Data\IntrospectedColumn;
use Tabula\Console\Generator\Data\TableBlueprint;
use Tabula\Console\Generator\Data\TableSchemaSnapshot;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Support\ContainerConfig;

/**
 * Infers columns, relations, index-safe sorting, search, filters, plugins, and actions from schema & model metadata.
 *
 * @internal
 */
final class TableBlueprintBuilder
{
    private const int MAX_SEARCH_COLUMNS = 5;

    private const int MAX_COUNT_COLUMNS = 5;

    /** @var list<string> */
    private const array TENANT_COLUMNS = [
        'tenant_id',
        'organization_id',
        'team_id',
        'workspace_id',
        'company_id',
    ];

    /** @var list<string> */
    private const array HIGH_UTILITY_SEARCH_NAMES = [
        'name',
        'full_name',
        'display_name',
        'title',
        'email',
        'username',
        'slug',
        'code',
        'sku',
        'order_number',
        'invoice_number',
        'reference',
        'event_type',
        'actor_email',
    ];

    public function __construct(
        private readonly SensitiveColumnClassifier $sensitiveClassifier,
        private readonly TableSchemaIntrospector $introspector,
    ) {}

    /**
     * @param  array{
     *     namespace?: string,
     *     className?: string,
     *     targetPath?: string,
     *     withRelations?: bool,
     *     withRelationsExplicit?: bool,
     *     noRelations?: bool,
     *     withCounts?: bool,
     *     withFilters?: bool,
     *     withActions?: bool,
     *     includeForeignKeys?: bool,
     *     includeSensitive?: bool,
     *     excludedColumns?: list<string>,
     *     includedSensitiveColumns?: list<string>,
     *     selectedBelongsTo?: list<string>|null,
     *     selectedCounts?: list<string>|null,
     * }  $options
     */
    public function build(
        TableSchemaSnapshot $snapshot,
        ?DiscoveredModel $model,
        array $options = [],
    ): TableBlueprint {
        $namespace = (string) ($options['namespace'] ?? ContainerConfig::string('tabula.generator.table_namespace', 'App\\Tables'));
        $defaultClassName = Str::pluralStudly(Str::studly(str_replace('.', '_', $snapshot->displayTable))).'Table';
        $className = (string) ($options['className'] ?? $defaultClassName);
        $basePath = ContainerConfig::nullableString('tabula.generator.table_path') ?? app()->path('Tables');
        $targetPath = (string) ($options['targetPath'] ?? $basePath.'/'.$className.'.php');

        $extraPatterns = array_values(array_filter(array_map(
            'strval',
            ContainerConfig::array('tabula.generator.extra_sensitive_patterns'),
        )));

        $defaultPerPage = ContainerConfig::int('tabula.generator.default_per_page', 25, min: 1);
        $perPageOptions = array_values(array_filter(
            array_map('intval', ContainerConfig::array('tabula.generator.per_page_options', [10, 25, 50, 100])),
            static fn (int $n): bool => $n > 0,
        ));

        if ($perPageOptions === []) {
            $perPageOptions = [10, 25, 50, 100];
        }

        if (! in_array($defaultPerPage, $perPageOptions, true)) {
            $perPageOptions[] = $defaultPerPage;
            sort($perPageOptions);
        }

        $asyncRowThreshold = ContainerConfig::int('tabula.generator.async_options_row_threshold', 50, min: 1);

        $noRelations = (bool) ($options['noRelations'] ?? false);
        $withRelationsExplicit = (bool) ($options['withRelationsExplicit'] ?? false);
        $belongsToEnabled = ! $noRelations && (bool) ($options['withRelations'] ?? true);
        $countsEnabled = ! $noRelations && $model !== null && ((bool) ($options['withCounts'] ?? false) || $withRelationsExplicit);
        $withFilters = (bool) ($options['withFilters'] ?? false);
        $withActions = (bool) ($options['withActions'] ?? false);
        $includeForeignKeys = (bool) ($options['includeForeignKeys'] ?? false);
        $includeSensitive = (bool) ($options['includeSensitive'] ?? false);

        $excludedColumns = array_map('strtolower', (array) ($options['excludedColumns'] ?? []));
        $includedSensitiveColumns = array_map('strtolower', (array) ($options['includedSensitiveColumns'] ?? []));
        $selectedBelongsTo = $options['selectedBelongsTo'] ?? null;
        $selectedCounts = $options['selectedCounts'] ?? null;

        $usesQueryBuilder = $model === null;
        $primaryKeyColumns = $snapshot->primaryKeyColumns;
        $hasCompositePrimaryKey = count($primaryKeyColumns) > 1;
        $primaryKey = $primaryKeyColumns[0] ?? ($model?->primaryKey ?? 'id');

        $notices = [];
        $warnings = [];
        $skippedColumns = [];
        $jsonCommentHints = [];

        if ($hasCompositePrimaryKey) {
            $warnings[] = 'Composite primary key ('.implode(', ', $primaryKeyColumns).") detected on [{$snapshot->table}]; using [{$primaryKey}] as rowKey fallback.";
        }

        $tenantColumns = [];

        foreach ($snapshot->columns as $col) {
            if (in_array(strtolower($col->name), self::TENANT_COLUMNS, true)) {
                $tenantColumns[] = $col->name;
            }
        }

        if ($tenantColumns !== []) {
            $notices[] = 'Tenant scoping column(s) ['.implode(', ', $tenantColumns).'] detected; scope query()/dataSource() to the authenticated tenant before deploying.';
        }

        $dbFksByCol = [];

        foreach ($snapshot->foreignKeys as $fk) {
            if ($fk->isSimpleSingleColumn && isset($fk->columns[0])) {
                $dbFksByCol[$fk->columns[0]] = $fk;
            }
        }

        $belongsToByFk = [];

        if ($model !== null && $belongsToEnabled) {
            foreach ($model->belongsTo as $bt) {
                if ($selectedBelongsTo !== null && ! in_array($bt->method, $selectedBelongsTo, true)) {
                    continue;
                }

                $fkCol = $bt->foreignKey;

                if (! isset($belongsToByFk[$fkCol])) {
                    $belongsToByFk[$fkCol] = $bt;
                }
            }
        }

        $pairedCurrencyCol = $this->detectPairedCurrencyColumn($snapshot, $model, $extraPatterns, $excludedColumns);
        $hasNonTimestampDateCol = $this->hasNonTimestampDateColumn($snapshot, $model, $excludedColumns);

        $createdCol = in_array('created_at', $excludedColumns, true) ? null : $snapshot->findColumn('created_at');
        $updatedCol = in_array('updated_at', $excludedColumns, true) ? null : $snapshot->findColumn('updated_at');
        $deletedCol = in_array('deleted_at', $excludedColumns, true) ? null : $snapshot->findColumn('deleted_at');

        $softDeletesPlugin = $model !== null && $model->usesSoftDeletes;
        $extraTimestampColumns = [];
        $timestampsPlugin = $this->planTimestampsPlugin(
            $snapshot,
            $createdCol,
            $updatedCol,
            $extraTimestampColumns,
            $notices,
        );

        $columns = [];
        $filters = [];
        $seenColumnKeys = [];
        $seenFilterKeys = [];
        $eagerLoads = [];
        $searchColumns = [];

        foreach ($snapshot->columns as $col) {
            $lowerName = strtolower($col->name);

            if (in_array($lowerName, $excludedColumns, true)) {
                $skippedColumns[] = [
                    'name' => $col->name,
                    'reason' => 'excluded interactively',
                    'hint' => null,
                ];

                continue;
            }

            if ($lowerName === 'created_at' || $lowerName === 'updated_at') {
                continue;
            }

            if ($lowerName === 'deleted_at') {
                if ($softDeletesPlugin) {
                    continue;
                }

                if ($usesQueryBuilder) {
                    $columns[] = new BlueprintColumn(
                        key: 'deleted_at',
                        label: 'Deleted At',
                        columnClass: DateColumn::class,
                        attribute: 'deleted_at',
                        format: 'datetime',
                        sortable: $col->isLeadingIndexed,
                        nullsLast: $col->nullable && $col->isLeadingIndexed,
                        hiddenByDefault: true,
                        source: "{$snapshot->displayTable}.deleted_at",
                        sortableReason: $col->isLeadingIndexed ? 'yes (IDX)' : 'no',
                        notes: 'hiddenByDefault',
                        comment: 'Soft-delete column (Eloquent SoftDeletes only)',
                    );
                    $seenColumnKeys['deleted_at'] = true;
                } else {
                    $skippedColumns[] = [
                        'name' => 'deleted_at',
                        'reason' => 'SoftDeletes trait not enabled on model',
                        'hint' => null,
                    ];
                }

                continue;
            }

            $scalarCast = $model?->scalarCasts[$col->name] ?? null;

            // Priority 1 & 2: Hard-blocked and sensitive columns
            $sensitivity = $this->sensitiveClassifier->classify(
                $col->name,
                $model?->hidden ?? [],
                $scalarCast,
                $extraPatterns,
            );

            if ($sensitivity['status'] === SensitiveColumnClassifier::STATUS_HARD_BLOCKED) {
                $skippedColumns[] = [
                    'name' => $col->name,
                    'reason' => $sensitivity['reason'],
                    'hint' => 'permanently excluded for security',
                ];

                if ($includeSensitive) {
                    $warnings[] = "Hard-blocked credential column [{$col->name}] cannot be included even with --include-sensitive.";
                }

                continue;
            }

            if ($sensitivity['status'] === SensitiveColumnClassifier::STATUS_SENSITIVE) {
                if (! $includeSensitive && ! in_array($lowerName, $includedSensitiveColumns, true)) {
                    $skippedColumns[] = [
                        'name' => $col->name,
                        'reason' => $sensitivity['reason'],
                        'hint' => 'pass --include-sensitive for MaskedTextCell',
                    ];

                    continue;
                }

                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $this->formatLabel($col->name),
                    columnClass: TextColumn::class,
                    attribute: $col->name,
                    cellComponent: MaskedTextCell::class,
                    sortable: false,
                    searchable: false,
                    exportable: false,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: 'no',
                    notes: 'MaskedTextCell (redacted)',
                );
                $seenColumnKeys[$col->name] = true;

                continue;
            }

            // Priority 3: Binary / BLOB
            if ($col->typeName === 'blob') {
                $skippedColumns[] = [
                    'name' => $col->name,
                    'reason' => 'binary/blob column',
                    'hint' => 'unsupported binary payload',
                ];

                continue;
            }

            // Priority 6: Paired currency column
            if ($pairedCurrencyCol !== null && $col->name === $pairedCurrencyCol) {
                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $this->formatLabel($col->name),
                    columnClass: TextColumn::class,
                    attribute: $col->name,
                    sortable: false,
                    searchable: false,
                    hiddenByDefault: true,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: 'no',
                    notes: 'hiddenByDefault',
                );
                $seenColumnKeys[$col->name] = true;

                continue;
            }

            // Priority 7: BelongsTo FK replacement on Eloquent model
            if ($model !== null && $belongsToEnabled && isset($belongsToByFk[$col->name])) {
                $bt = $belongsToByFk[$col->name];
                $relKey = "{$bt->method}_{$bt->displayColumn}";

                if (isset($seenColumnKeys[$relKey])) {
                    $relKey = "{$bt->method}_{$col->name}";
                }

                $relAttribute = "{$bt->method}.{$bt->displayColumn}";
                $canSearchRel = $bt->displayColumnIndexed && count($searchColumns) < self::MAX_SEARCH_COLUMNS;

                if ($canSearchRel) {
                    $searchColumns[] = $relAttribute;
                }

                $eagerLoads[$bt->method] = true;

                $columns[] = new BlueprintColumn(
                    key: $relKey,
                    label: Str::headline($bt->method),
                    columnClass: TextColumn::class,
                    attribute: $relAttribute,
                    eagerLoads: [$bt->method],
                    sortable: true,
                    sortByRelation: ['relation' => $bt->method, 'column' => $bt->displayColumn],
                    searchable: $canSearchRel,
                    source: $relAttribute,
                    sortableReason: 'yes (REL)',
                    notes: "BelongsTo {$bt->relatedModel}",
                );
                $seenColumnKeys[$relKey] = true;

                if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: Str::headline($bt->method),
                        filterClass: SelectFilter::class,
                        asyncModelClass: $bt->relatedModel,
                        asyncValueKey: $bt->ownerKey,
                        asyncLabelKey: $bt->displayColumn,
                        searchable: true,
                    );
                    $seenFilterKeys[$col->name] = true;
                }

                if (! $includeForeignKeys) {
                    continue;
                }
            }

            // Priority 8: Unmodeled DB FK notice / comment
            $dbFkComment = null;

            if (isset($dbFksByCol[$col->name]) && ! isset($belongsToByFk[$col->name])) {
                $fk = $dbFksByCol[$col->name];
                $targetRef = "{$fk->foreignTable}.".($fk->foreignColumns[0] ?? 'id');

                if ($model !== null && $belongsToEnabled) {
                    $dbFkComment = "FK to {$targetRef} detected; add BelongsTo relation on ".class_basename($model->fqcn).' to enable relation column';
                    $notices[] = "DB foreign key [{$col->name} -> {$targetRef}] has no matching BelongsTo method on [".class_basename($model->fqcn).'].';
                } elseif ($usesQueryBuilder) {
                    $dbFkComment = "FK to {$targetRef} detected (add ->leftJoin() in dataSource() if needed)";
                }
            }

            // Priority 9: PHP BackedEnum cast
            if ($model !== null && isset($model->enumCasts[$col->name])) {
                $enumClass = $model->enumCasts[$col->name];
                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $this->formatLabel($col->name),
                    columnClass: EnumColumn::class,
                    attribute: $col->name,
                    enumClass: $enumClass,
                    sortable: $col->isLeadingIndexed,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $col->isLeadingIndexed ? 'yes (IDX)' : 'no',
                    notes: $enumClass,
                    comment: $dbFkComment ?? ($col->isLeadingIndexed ? null : 'Add a DB index (or ->unindexedOk()) to enable sorting'),
                );
                $seenColumnKeys[$col->name] = true;

                if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $this->formatLabel($col->name),
                        filterClass: SelectFilter::class,
                        enumClass: $enumClass,
                    );
                    $seenFilterKeys[$col->name] = true;
                }

                continue;
            }

            // Priority 10: Money *_cents integer column
            if ($this->isMoneyCentsColumn($col, $scalarCast)) {
                $cleanLabel = $this->formatMoneyLabel($col->name);
                $notes = 'inCents';

                if ($pairedCurrencyCol !== null) {
                    $notes .= ' + currencyColumn';
                }

                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $cleanLabel,
                    columnClass: MoneyColumn::class,
                    attribute: $col->name,
                    inCents: true,
                    currencyColumn: $pairedCurrencyCol,
                    sortable: $col->isLeadingIndexed,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $col->isLeadingIndexed ? 'yes (IDX)' : 'no',
                    notes: $notes,
                    comment: $dbFkComment ?? ($col->isLeadingIndexed ? null : 'Add a DB index (or ->unindexedOk()) to enable sorting'),
                );
                $seenColumnKeys[$col->name] = true;

                if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $cleanLabel,
                        filterClass: NumberRangeFilter::class,
                        multiplier: 100,
                    );
                    $seenFilterKeys[$col->name] = true;
                }

                continue;
            }

            // Priority 11: Boolean
            if ($this->isBooleanColumn($col, $scalarCast)) {
                $boolLabel = $this->formatLabel($col->name);
                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $boolLabel,
                    columnClass: BooleanColumn::class,
                    attribute: $col->name,
                    sortable: $col->isLeadingIndexed,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $col->isLeadingIndexed ? 'yes (IDX)' : 'no',
                    comment: $dbFkComment,
                );
                $seenColumnKeys[$col->name] = true;

                if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $boolLabel,
                        filterClass: BooleanFilter::class,
                    );
                    $seenFilterKeys[$col->name] = true;
                }

                continue;
            }

            // Priority 12: Date / Datetime / Timestamp
            if ($this->isDateColumn($col, $scalarCast)) {
                $format = ($col->typeName === 'date' || in_array($scalarCast, ['date', 'immutable_date'], true))
                    ? 'date'
                    : 'datetime';
                $isSortable = $col->isLeadingIndexed;
                $nullsLast = $col->nullable && $isSortable;
                $dateLabel = $this->formatLabel($col->name);

                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $dateLabel,
                    columnClass: DateColumn::class,
                    attribute: $col->name,
                    format: $format,
                    sortable: $isSortable,
                    nullsLast: $nullsLast,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $isSortable ? 'yes (IDX)' : 'no',
                    notes: $nullsLast ? 'nullable (NullsPosition::Last)' : '',
                    comment: $dbFkComment ?? ($isSortable ? null : 'Add a DB index (or ->unindexedOk()) to enable sorting'),
                );
                $seenColumnKeys[$col->name] = true;

                if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $dateLabel,
                        filterClass: DateRangeFilter::class,
                        whereDate: $format === 'date',
                    );
                    $seenFilterKeys[$col->name] = true;
                }

                continue;
            }

            // Priority 13: Numeric
            if ($this->isNumericColumn($col, $scalarCast)) {
                $isPk = $col->name === $primaryKey;
                $isSortable = $col->isLeadingIndexed || $isPk;
                $decimals = ($col->decimalScale !== null && $col->decimalScale > 0) ? $col->decimalScale : null;
                $numLabel = $this->formatLabel($col->name);

                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $numLabel,
                    columnClass: NumberColumn::class,
                    attribute: $col->name,
                    decimals: $decimals,
                    sortable: $isSortable,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $isPk ? 'yes (PK)' : ($isSortable ? 'yes (IDX)' : 'no'),
                    notes: $decimals !== null ? "decimals({$decimals})" : '',
                    comment: $dbFkComment,
                );
                $seenColumnKeys[$col->name] = true;

                if ($withFilters && isset($dbFksByCol[$col->name]) && ! isset($seenFilterKeys[$col->name])) {
                    $fk = $dbFksByCol[$col->name];

                    if ($usesQueryBuilder || ! $this->safeExceedsRowThreshold($fk->foreignTable, $asyncRowThreshold, $snapshot->connection)) {
                        $filters[] = new BlueprintFilter(
                            key: $col->name,
                            label: $numLabel,
                            filterClass: SelectFilter::class,
                            optionsFromQuery: true,
                            searchable: true,
                        );
                        $seenFilterKeys[$col->name] = true;
                    }
                }

                continue;
            }

            // Priority 14: JSON / JSONB
            if ($this->isJsonColumn($col, $scalarCast)) {
                $lastCol = $columns !== [] ? $columns[count($columns) - 1]->key : null;
                $jsonCommentHints[] = [
                    'name' => $col->name,
                    'afterKey' => $lastCol,
                ];
                $skippedColumns[] = [
                    'name' => $col->name,
                    'reason' => 'JSON column',
                    'hint' => 'commented jsonPath() hint emitted',
                ];

                continue;
            }

            // Priority 15: Long text
            if ($col->typeName === 'text') {
                $isSearchable = $col->isLeadingIndexed && count($searchColumns) < self::MAX_SEARCH_COLUMNS;

                if ($isSearchable) {
                    $searchColumns[] = $col->name;
                }

                $columns[] = new BlueprintColumn(
                    key: $col->name,
                    label: $this->formatLabel($col->name),
                    columnClass: TextColumn::class,
                    attribute: $col->name,
                    cellComponent: TruncatedTextCell::class,
                    cellMaxLength: 80,
                    sortable: $col->isLeadingIndexed,
                    searchable: $isSearchable,
                    source: "{$snapshot->displayTable}.{$col->name}",
                    sortableReason: $col->isLeadingIndexed ? 'yes (IDX)' : 'no',
                    notes: 'TruncatedTextCell(80)',
                    comment: $dbFkComment,
                );
                $seenColumnKeys[$col->name] = true;

                continue;
            }

            // Priority 16: Short strings (varchar, uuid, ulid, MySQL enum, fallback)
            $isPk = $col->name === $primaryKey;
            $isSortable = $col->isLeadingIndexed || $isPk;
            $isMono = in_array($col->typeName, ['uuid', 'ulid'], true)
                || preg_match('/(^|_)(code|sku|number|slug|ref|reference|uuid|ulid|uid)$/i', $col->name) === 1;
            $strLabel = $this->formatLabel($col->name);

            $isHighUtility = in_array($lowerName, self::HIGH_UTILITY_SEARCH_NAMES, true)
                || preg_match('/_(name|title|email|slug|code|sku|number|reference)$/i', $col->name) === 1;
            $canSearch = ! $isPk
                && $col->sqlEnumValues === []
                && ($col->isLeadingIndexed || $isHighUtility)
                && count($searchColumns) < self::MAX_SEARCH_COLUMNS;

            if ($canSearch) {
                $searchColumns[] = $col->name;
            }

            $unindexedHint = (! $isSortable && $isHighUtility)
                ? 'Add a DB index (or ->unindexedOk()) to enable sorting'
                : null;

            $columns[] = new BlueprintColumn(
                key: $col->name,
                label: $strLabel,
                columnClass: TextColumn::class,
                attribute: $col->name,
                monospace: $isMono,
                sortable: $isSortable,
                searchable: $canSearch,
                source: "{$snapshot->displayTable}.{$col->name}",
                sortableReason: $isPk ? 'yes (PK)' : ($isSortable ? 'yes (IDX)' : 'no'),
                notes: $isMono ? 'monospace' : '',
                comment: $dbFkComment ?? $unindexedHint,
            );
            $seenColumnKeys[$col->name] = true;

            if ($withFilters && ! isset($seenFilterKeys[$col->name])) {
                if ($col->sqlEnumValues !== []) {
                    $enumOptions = [];

                    foreach ($col->sqlEnumValues as $val) {
                        $enumOptions[$val] = Str::headline($val);
                    }

                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $strLabel,
                        filterClass: SelectFilter::class,
                        staticOptions: $enumOptions,
                    );
                    $seenFilterKeys[$col->name] = true;
                } elseif (isset($dbFksByCol[$col->name]) || $this->isCategoricalStringColumn($col, $usesQueryBuilder)) {
                    $filters[] = new BlueprintFilter(
                        key: $col->name,
                        label: $strLabel,
                        filterClass: SelectFilter::class,
                        optionsFromQuery: true,
                        searchable: true,
                    );
                    $seenFilterKeys[$col->name] = true;
                }
            }
        }

        foreach ($extraTimestampColumns as $extraCol) {
            $columns[] = $extraCol;
            $seenColumnKeys[$extraCol->key] = true;
        }

        if ($withFilters && ! $hasNonTimestampDateCol && $createdCol !== null && ! isset($seenFilterKeys['created_at'])) {
            $filters[] = new BlueprintFilter(
                key: 'created_at',
                label: 'Created At',
                filterClass: DateRangeFilter::class,
                whereDate: false,
            );
            $seenFilterKeys['created_at'] = true;
        }

        // HasMany CountColumns (Eloquent only)
        if ($countsEnabled && $model !== null) {
            $countAdded = 0;
            $excessCounts = [];

            foreach ($model->hasMany as $hm) {
                if ($selectedCounts !== null && ! in_array($hm->method, $selectedCounts, true)) {
                    continue;
                }

                $countKey = "{$hm->method}_count";

                if (isset($seenColumnKeys[$countKey])) {
                    continue;
                }

                if ($countAdded >= self::MAX_COUNT_COLUMNS) {
                    $excessCounts[] = $hm->method;

                    continue;
                }

                $columns[] = new BlueprintColumn(
                    key: $countKey,
                    label: Str::headline($hm->method),
                    columnClass: CountColumn::class,
                    attribute: $countKey,
                    sortable: true,
                    relationAggregate: $hm->method,
                    source: "{$hm->method} (HasMany)",
                    sortableReason: 'yes (AGG)',
                    notes: '--with-counts / --with-relations',
                );
                $seenColumnKeys[$countKey] = true;
                $countAdded++;
            }

            if ($excessCounts !== []) {
                $notices[] = 'Additional HasMany relations omitted (cap '.self::MAX_COUNT_COLUMNS.'): '.implode(', ', $excessCounts).'.';
            }
        } elseif (! $noRelations && $usesQueryBuilder && $snapshot->incomingForeignKeys !== []) {
            $incomingNames = array_map(
                static fn ($fk): string => $fk->localTable,
                array_slice($snapshot->incomingForeignKeys, 0, 5),
            );
            $notices[] = 'Incoming foreign keys detected from ['.implode(', ', $incomingNames).']; CountColumn aggregates require an Eloquent model.';
        }

        $columns = $this->applyDefaultSort($columns, $snapshot, $primaryKey);

        $rowActions = [];
        $bulkActions = [];

        if ($withActions) {
            if (! $usesQueryBuilder) {
                $rowActions[] = [
                    'actionClass' => DeleteAction::class,
                    'undoable' => $softDeletesPlugin,
                ];
                $bulkActions[] = [
                    'actionClass' => DeleteAction::class,
                    'undoable' => $softDeletesPlugin,
                ];
                $bulkActions[] = [
                    'actionClass' => ExportSelectedAction::class,
                    'undoable' => false,
                ];
            } else {
                $bulkActions[] = [
                    'actionClass' => ExportSelectedAction::class,
                    'undoable' => false,
                ];
                $notices[] = "Skipped DeleteAction for [{$snapshot->table}]: QueryBuilderDataSource is read-only (capabilities->mutations = false).";
            }
        }

        $searchPlaceholder = 'Search '.strtolower(str_replace(['_', '.'], ' ', $snapshot->displayTable)).'...';

        return new TableBlueprint(
            namespace: $namespace,
            className: $className,
            targetPath: $targetPath,
            table: $snapshot->table,
            connection: $snapshot->connection,
            driver: $snapshot->driver,
            primaryKey: $primaryKey,
            hasCompositePrimaryKey: $hasCompositePrimaryKey,
            model: $model,
            usesQueryBuilder: $usesQueryBuilder,
            eagerLoads: array_keys($eagerLoads),
            searchColumns: $searchColumns,
            searchPlaceholder: $searchPlaceholder,
            perPageOptions: $perPageOptions,
            defaultPerPage: $defaultPerPage,
            timestampsPlugin: $timestampsPlugin,
            softDeletesPlugin: $softDeletesPlugin,
            usePolicyHint: $model?->hasPolicy ?? false,
            tenantColumns: $tenantColumns,
            columns: $columns,
            filters: $filters,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            skippedColumns: $skippedColumns,
            notices: array_values(array_unique($notices)),
            warnings: array_values(array_unique($warnings)),
            displayTable: $snapshot->displayTable,
            jsonCommentHints: $jsonCommentHints,
        );
    }

    /**
     * @param  list<string>  $extraPatterns
     * @param  list<string>  $excludedColumns
     */
    private function detectPairedCurrencyColumn(
        TableSchemaSnapshot $snapshot,
        ?DiscoveredModel $model,
        array $extraPatterns,
        array $excludedColumns,
    ): ?string {
        $hasMoney = false;

        foreach ($snapshot->columns as $col) {
            if (in_array(strtolower($col->name), $excludedColumns, true)) {
                continue;
            }

            $cast = $model?->scalarCasts[$col->name] ?? null;

            if ($this->isMoneyCentsColumn($col, $cast)) {
                $hasMoney = true;

                break;
            }
        }

        if (! $hasMoney) {
            return null;
        }

        foreach (['currency', 'currency_code'] as $candidate) {
            if (in_array($candidate, $excludedColumns, true)) {
                continue;
            }

            $col = $snapshot->findColumn($candidate);

            if ($col === null) {
                continue;
            }

            $cast = $model?->scalarCasts[$col->name] ?? null;
            $class = $this->sensitiveClassifier->classify($col->name, $model?->hidden ?? [], $cast, $extraPatterns);

            if ($class['status'] === SensitiveColumnClassifier::STATUS_ALLOWED) {
                return $col->name;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $excludedColumns
     */
    private function hasNonTimestampDateColumn(
        TableSchemaSnapshot $snapshot,
        ?DiscoveredModel $model,
        array $excludedColumns,
    ): bool {
        foreach ($snapshot->columns as $col) {
            $lower = strtolower($col->name);

            if (in_array($lower, ['created_at', 'updated_at', 'deleted_at'], true) || in_array($lower, $excludedColumns, true)) {
                continue;
            }

            $cast = $model?->scalarCasts[$col->name] ?? null;

            if ($this->isDateColumn($col, $cast)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<BlueprintColumn>  $extraColumns
     * @param  list<string>  $notices
     * @return array{created: bool, updated: bool, sortable: bool}|null
     */
    private function planTimestampsPlugin(
        TableSchemaSnapshot $snapshot,
        ?IntrospectedColumn $createdCol,
        ?IntrospectedColumn $updatedCol,
        array &$extraColumns,
        array &$notices,
    ): ?array {
        if ($createdCol === null && $updatedCol === null) {
            return null;
        }

        $hasCreated = $createdCol !== null;
        $hasUpdated = $updatedCol !== null;

        if ($hasCreated && $hasUpdated) {
            if ($createdCol->isLeadingIndexed && $updatedCol->isLeadingIndexed) {
                return ['created' => true, 'updated' => true, 'sortable' => true];
            }

            if (! $createdCol->isLeadingIndexed && ! $updatedCol->isLeadingIndexed) {
                return ['created' => true, 'updated' => true, 'sortable' => false];
            }

            if ($createdCol->isLeadingIndexed) {
                $extraColumns[] = new BlueprintColumn(
                    key: 'updated_at',
                    label: 'Updated At',
                    columnClass: DateColumn::class,
                    attribute: 'updated_at',
                    format: 'datetime',
                    sortable: false,
                    hiddenByDefault: true,
                    source: "{$snapshot->displayTable}.updated_at",
                    sortableReason: 'no',
                    notes: 'hiddenByDefault (unindexed timestamp)',
                    comment: 'Add a DB index (or ->unindexedOk()) to enable sorting',
                );
                $notices[] = 'Split unindexed [updated_at] from TimestampsPlugin to keep tabula:doctor --strict clean.';

                return ['created' => true, 'updated' => false, 'sortable' => true];
            }

            $extraColumns[] = new BlueprintColumn(
                key: 'created_at',
                label: 'Created At',
                columnClass: DateColumn::class,
                attribute: 'created_at',
                format: 'datetime',
                sortable: false,
                hiddenByDefault: true,
                source: "{$snapshot->displayTable}.created_at",
                sortableReason: 'no',
                notes: 'hiddenByDefault (unindexed timestamp)',
                comment: 'Add a DB index (or ->unindexedOk()) to enable sorting',
            );
            $notices[] = 'Split unindexed [created_at] from TimestampsPlugin to keep tabula:doctor --strict clean.';

            return ['created' => false, 'updated' => true, 'sortable' => true];
        }

        if ($hasCreated) {
            return ['created' => true, 'updated' => false, 'sortable' => $createdCol->isLeadingIndexed];
        }

        return ['created' => false, 'updated' => true, 'sortable' => $updatedCol->isLeadingIndexed];
    }

    /**
     * @param  list<BlueprintColumn>  $columns
     * @return list<BlueprintColumn>
     */
    private function applyDefaultSort(array $columns, TableSchemaSnapshot $snapshot, string $primaryKey): array
    {
        $pkCol = $snapshot->findColumn($primaryKey);
        $pkIsInteger = $pkCol !== null && ($pkCol->autoIncrement || $pkCol->typeName === 'integer');

        $chosenIdx = null;

        if (! $pkIsInteger) {
            foreach ($columns as $idx => $col) {
                if ($col->sortable
                    && $col->columnClass === DateColumn::class
                    && in_array($col->key, ['occurred_at', 'ordered_at', 'issued_at', 'published_at', 'created_at'], true)) {
                    $chosenIdx = $idx;

                    break;
                }
            }
        }

        if ($chosenIdx === null) {
            foreach ($columns as $idx => $col) {
                if ($col->sortable && $col->key === $primaryKey) {
                    $chosenIdx = $idx;

                    break;
                }
            }
        }

        if ($chosenIdx === null) {
            foreach ($columns as $idx => $col) {
                if ($col->sortable && $col->columnClass === DateColumn::class) {
                    $chosenIdx = $idx;

                    break;
                }
            }
        }

        if ($chosenIdx === null) {
            return $columns;
        }

        $target = $columns[$chosenIdx];
        $notes = $target->notes !== '' ? $target->notes."; defaultSort('desc')" : "defaultSort('desc')";
        $columns[$chosenIdx] = new BlueprintColumn(
            key: $target->key,
            label: $target->label,
            columnClass: $target->columnClass,
            attribute: $target->attribute,
            eagerLoads: $target->eagerLoads,
            cellComponent: $target->cellComponent,
            cellMaxLength: $target->cellMaxLength,
            format: $target->format,
            decimals: $target->decimals,
            inCents: $target->inCents,
            currencyColumn: $target->currencyColumn,
            enumClass: $target->enumClass,
            monospace: $target->monospace,
            sortable: $target->sortable,
            sortByRelation: $target->sortByRelation,
            defaultSort: 'desc',
            nullsLast: $target->nullsLast,
            searchable: $target->searchable,
            hiddenByDefault: $target->hiddenByDefault,
            exportable: $target->exportable,
            relationAggregate: $target->relationAggregate,
            source: $target->source,
            sortableReason: $target->sortableReason,
            notes: $notes,
            comment: $target->comment,
        );

        return $columns;
    }

    private function isMoneyCentsColumn(IntrospectedColumn $col, ?string $scalarCast): bool
    {
        if (preg_match('/_cents$/i', $col->name) !== 1) {
            return false;
        }

        return $col->typeName === 'integer' || in_array($scalarCast, ['int', 'integer'], true);
    }

    private function isBooleanColumn(IntrospectedColumn $col, ?string $scalarCast): bool
    {
        if ($col->typeName === 'boolean' || in_array($scalarCast, ['bool', 'boolean'], true)) {
            return true;
        }

        return $col->typeName === 'integer'
            && preg_match('/^(is|has|can|should|was|allow|enable)_/i', $col->name) === 1;
    }

    private function isDateColumn(IntrospectedColumn $col, ?string $scalarCast): bool
    {
        if (in_array($col->typeName, ['date', 'datetime'], true)) {
            return true;
        }

        return in_array($scalarCast, [
            'date',
            'datetime',
            'immutable_date',
            'immutable_datetime',
            'custom_datetime',
            'timestamp',
        ], true);
    }

    private function isNumericColumn(IntrospectedColumn $col, ?string $scalarCast): bool
    {
        if (in_array($col->typeName, ['integer', 'decimal'], true)) {
            return true;
        }

        return in_array($scalarCast, ['int', 'integer', 'float', 'double', 'real', 'decimal'], true);
    }

    private function isJsonColumn(IntrospectedColumn $col, ?string $scalarCast): bool
    {
        if (in_array($col->typeName, ['json', 'jsonb'], true)) {
            return true;
        }

        return in_array($scalarCast, ['array', 'json', 'collection', 'object', 'asarrayobject', 'ascollection'], true);
    }

    private function isCategoricalStringColumn(IntrospectedColumn $col, bool $usesQueryBuilder): bool
    {
        if (! in_array($col->typeName, ['varchar', 'uuid', 'ulid'], true)) {
            return false;
        }

        if (! $usesQueryBuilder && ! $col->isLeadingIndexed) {
            return false;
        }

        return preg_match('/^(status|type|category|kind|level|tier|channel|source|region|country|role|plan|priority|state)$/i', $col->name) === 1
            || preg_match('/_(status|type|category|kind|level|tier|state)$/i', $col->name) === 1;
    }

    private function safeExceedsRowThreshold(string $table, int $threshold, ?string $connection): bool
    {
        try {
            if (! $this->introspector->tableExists($table, $connection)) {
                return false;
            }

            return $this->introspector->exceedsRowThreshold($table, $threshold, $connection);
        } catch (\Throwable) {
            return false;
        }
    }

    private function formatLabel(string $columnName): string
    {
        if (strtolower($columnName) === 'id') {
            return 'ID';
        }

        $label = Str::headline($columnName);

        if (str_ends_with(strtolower($columnName), '_uuid')) {
            $label = preg_replace('/\bUuid$/', 'UUID', $label) ?? $label;
        }

        if (str_ends_with(strtolower($columnName), '_uid')) {
            $label = preg_replace('/\bUid$/', 'UID', $label) ?? $label;
        }

        if (str_ends_with(strtolower($columnName), '_url')) {
            $label = preg_replace('/\bUrl$/', 'URL', $label) ?? $label;
        }

        return $label;
    }

    private function formatMoneyLabel(string $columnName): string
    {
        $stripped = preg_replace('/_cents$/i', '', $columnName) ?: $columnName;

        return $this->formatLabel($stripped);
    }
}
