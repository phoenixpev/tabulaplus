<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiModelTier;
use Tabula\Ai\AiModelTierResolver;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Comments\CommentManager;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\AiModelOverridable;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\Enums\ActionType;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\BreakGlass\DatabasePiiRevealAuditStore;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Diagnostic health and schema validator across all discovered AbstractTable subclasses and host peer dependencies.
 */
final class DoctorCommand extends Command
{
    /** @var list<string> */
    private const array KNOWN_BUILTIN_COMPONENTS = [
        'tabula:text',
        'tabula:truncated-text',
        'tabula:stack',
        'tabula:avatar',
        'tabula:code',
        'tabula:link',
        'tabula:number',
        'tabula:money',
        'tabula:progress',
        'tabula:date',
        'tabula:boolean',
        'tabula:badge',
        'tabula:enum',
        'tabula:status-dot',
        'tabula:approval-status',
        'tabula:attachment',
        'tabula:tag-list',
        'tabula:editable-text',
        'tabula:editable-number',
        'tabula:editable-money',
        'tabula:editable-date',
        'tabula:toggle',
        'tabula:checkbox',
        'tabula:select',
        'tabula:action-button',
        'tabula:masked-text',
        'tabula:expandable-row',
        'tabula:table-modal',
        'tabula:compare-rows',
        'tabula:view-table',
        'tabula:view-list',
        'tabula:view-split',
        'tabula:view-grid',
        'tabula:view-kanban',
        'tabula:view-calendar',
        'tabula:view-timeline',
        'tabula:view-map',
        'tabula:view-gantt',
        'tabula:view-tree',
        'tabula:view-pivot',
    ];

    protected $signature = 'tabula:doctor
                            {--strict : Fail with non-zero exit code on any warning or error}
                            {--path=* : Directories to scan for AbstractTable subclasses}';

    protected $description = 'Inspect Tabula tables for index, eager-load, safety, policy, routing, and peer-dependency issues';

    public function __construct(
        private readonly Filesystem $files,
        private readonly TableDiscoverer $discoverer,
        private readonly TableRouteRegistry $registry,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $pathsOpt = $this->option('path');
        $paths = is_array($pathsOpt) && $pathsOpt !== []
            ? array_values(array_map('strval', $pathsOpt))
            : null;

        $classes = $this->discoverer->discover($paths);
        $errors = [];
        $warnings = [];
        $notices = [];

        foreach ($classes as $className) {
            $this->inspectTable($className, $errors, $warnings, $notices);
        }

        $this->checkGlobalCacheStores($classes, $warnings);
        $this->checkAiModelTiering($classes, $warnings);
        $this->checkBreakGlassAuditStore($classes, $warnings);
        $this->checkCommentsStorage($classes, $errors, $warnings);
        $this->checkPackageJsonPeerDeps($classes, $errors, $warnings);

        if ($classes === []) {
            $this->line('No concrete AbstractTable classes discovered.');
        } else {
            $this->info('Checked '.count($classes).' table(s).');
        }

        foreach ($notices as $notice) {
            $this->line("[notice] {$notice}");
        }

        foreach ($warnings as $warning) {
            $this->warn("[warning] {$warning}");
        }

        foreach ($errors as $error) {
            $this->error("[error] {$error}");
        }

        if ($errors !== []) {
            return self::FAILURE;
        }

        if ((bool) $this->option('strict') && $warnings !== []) {
            return self::FAILURE;
        }

        $this->info('Tabula doctor check completed.');

        return self::SUCCESS;
    }

    /**
     * @param  class-string<AbstractTable>  $className
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @param  list<string>  $notices
     */
    private function inspectTable(string $className, array &$errors, array &$warnings, array &$notices): void
    {
        /** @var AbstractTable<mixed> $table */
        $table = $this->laravel->make($className);
        $config = $table->resolveConfig();
        $request = Request::create('/');
        $builder = TableBuilder::resolveForDiagnostics($table, $config, $request);
        $short = class_basename($className);

        // 1. Check pagination & config basics
        if ($config->getPaginationMode() !== PaginationMode::None
            && ! in_array($config->getDefaultPerPage(), $config->getPerPageOptions(), true)) {
            $errors[] = "{$short}: defaultPerPage ({$config->getDefaultPerPage()}) is not included in perPageOptions.";
        }

        foreach ($builder->columns() as $column) {
            if ($column->hasDefaultSort() && ! $column->isSortable()) {
                $warnings[] = "{$short}: column [{$column->getKey()}] sets defaultSort() without sortable().";
            }
        }

        // 2. Check custom DataSource capabilities & Eloquent schema checks
        $customDs = $table->dataSource();

        if ($customDs !== null) {
            $caps = $customDs->capabilities();
            $mode = $config->getPaginationMode();

            if (in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true) && ! $caps->cursorPagination) {
                $errors[] = "{$short}: PaginationMode::{$mode->name} requires DataSource::capabilities()->cursorPagination = true.";
            }

            foreach ($builder->columns() as $column) {
                if ($column->hasSummarizers() && ! $caps->summaries) {
                    $warnings[] = "{$short}: column [{$column->getKey()}] defines summarizers while DataSource capabilities->summaries is false.";
                }
            }

            if ($builder->tabs() !== [] && ! $caps->tabCounts && $config->getTabCountsMode()->value !== 'none') {
                $warnings[] = "{$short}: tabs() defined while DataSource capabilities->tabCounts is false.";
            }

            if ($builder->groupByOptions() !== [] && ! $caps->grouping) {
                $warnings[] = "{$short}: groupByOptions() defined while DataSource capabilities->grouping is false.";
            }

            if ($builder->charts() !== [] && ! $caps->charts) {
                $warnings[] = "{$short}: charts() defined while DataSource capabilities->charts is false.";
            }
        } else {
            $this->inspectEloquentTable($table, $config, $builder, $short, $errors, $warnings, $notices);
        }

        // 3. Check editable configuration & mutator saveUsing()
        $modelInstance = null;

        if ($customDs === null) {
            try {
                $modelInstance = $table->query()->getModel();
            } catch (Throwable) {
                $modelInstance = null;
            }
        }

        foreach ($builder->columns() as $column) {
            $this->checkEditableColumn($column, $modelInstance, $short, $errors);
            $this->checkComponentKey($column->getComponent()->component(), $column->getKey(), $short, $errors, $notices);
            $this->checkBreakGlassColumn($column, $config, $short, $warnings);
        }

        $rowComponent = $table->rowComponent();

        if ($rowComponent !== null) {
            $this->checkComponentKey($rowComponent->component(), '_row', $short, $errors, $notices);

            if ($rowComponent instanceof ExpandableRow && $rowComponent->getDetailComponent() !== null) {
                $this->checkComponentKey($rowComponent->getDetailComponent(), '_row.detail_component', $short, $errors, $notices);
            }
        }

        foreach ($builder->viewModes() as $viewMode) {
            $this->checkComponentKey((string) $viewMode->component(), 'view_mode:'.$viewMode->key(), $short, $errors, $notices);
        }

        // 4. Unauthenticated mutation safety check
        $this->checkUnauthenticatedMutations($table, $config, $builder, $short, $warnings);

        // 4b. Contextual comments configuration check
        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig !== null) {
            $resolver = $commentsConfig->getMentionResolver();

            if (is_string($resolver) && $resolver !== '' && (! class_exists($resolver) || ! is_a($resolver, MentionCandidateResolver::class, true))) {
                $errors[] = "{$short}: comments mentionResolver [{$resolver}] must implement ".MentionCandidateResolver::class.'.';
            }
        }

        // 5. Routing / AmbiguousTableRouteException check
        try {
            $definition = $this->registry->resolveForTable($className, $config->getRouteNamePrefix());

            if ($definition === null) {
                $warnings[] = "{$short}: no Route::table() route is registered for this table.";
            }
        } catch (AmbiguousTableRouteException $e) {
            $errors[] = "{$short}: ".$e->getMessage();
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @param  list<string>  $notices
     */
    private function inspectEloquentTable(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        string $short,
        array &$errors,
        array &$warnings,
        array &$notices,
    ): void {
        try {
            $query = $table->query();
            $connection = $query->getConnection();
            $model = $query->getModel();
            $tableName = $model->getTable();
            $driver = (string) $connection->getDriverName();
            $schema = $connection->getSchemaBuilder();
            $dbColumns = $schema->getColumns($tableName);
            $dbIndexes = $schema->getIndexes($tableName);
            $queryEagerLoads = array_keys($query->getEagerLoads());
        } catch (Throwable) {
            return;
        }

        if ($config->getGuardrails()?->getMaxExecutionMs() !== null && $driver === 'sqlite') {
            $notices[] = "{$short}: guardrails()->maxExecutionMs() is a no-op on SQLite (no native SQL statement timeout).";
        }

        $columnNullable = [];

        foreach ($dbColumns as $colInfo) {
            if (is_array($colInfo) && isset($colInfo['name'])) {
                $columnNullable[(string) $colInfo['name']] = (bool) ($colInfo['nullable'] ?? false);
            }
        }

        if ($dbColumns !== [] && ! array_key_exists($config->getRowKey(), $columnNullable)) {
            $errors[] = "{$short}: configured rowKey [{$config->getRowKey()}] does not exist on table [{$tableName}].";
        }

        $leadingIndexedCols = [];

        foreach ($dbIndexes as $indexInfo) {
            if (is_array($indexInfo) && isset($indexInfo['columns'][0])) {
                $leadingIndexedCols[(string) $indexInfo['columns'][0]] = true;
            }
        }

        $mode = $config->getPaginationMode();
        $isCursorMode = in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true);

        foreach ($builder->columns() as $column) {
            $colKey = $column->getKey();
            $attr = $column->getAttribute();

            // Dot-relation eager load check
            if ($column->usesDotRelation()) {
                $rootRel = explode('.', $attr)[0];
                $declaredLoads = array_merge($column->getEagerLoads(), $queryEagerLoads);
                $isLoaded = false;

                foreach ($declaredLoads as $loaded) {
                    if ($loaded === $rootRel || str_starts_with((string) $loaded, $rootRel.'.')) {
                        $isLoaded = true;

                        break;
                    }
                }

                if (! $isLoaded) {
                    $warnings[] = "{$short}: dot-relation column [{$colKey}] ({$attr}) is missing ->with(['{$rootRel}']) eager load.";
                }
            }

            if (! $column->isSortable()) {
                continue;
            }

            if ($isCursorMode) {
                if ($column->isSubqueryAlias() || $column->getSortCallback() !== null || $column->usesDotRelation()) {
                    $errors[] = "{$short}: sortable column [{$colKey}] uses a relation/subquery/callback incompatible with PaginationMode::{$mode->name}.";
                } elseif (($column->hasJsonPath() || ($columnNullable[$attr] ?? false) === true) && ! $column->hasCoalesce()) {
                    $errors[] = "{$short}: nullable/JSON sortable column [{$colKey}] under PaginationMode::{$mode->name} requires ->coalesce(...).";
                }
            }

            if (! $column->isUnindexedOk()
                && ! $column->isSubqueryAlias()
                && $column->getSortCallback() === null
                && ! $column->usesDotRelation()
                && ! $column->hasJsonPath()
                && array_key_exists($attr, $columnNullable)
                && ! isset($leadingIndexedCols[$attr])) {
                $warnings[] = "{$short}: sortable column [{$colKey}] ({$attr}) has no database index (add index or ->unindexedOk()).";
            }
        }
    }

    /**
     * @param  Column<mixed>  $column
     * @param  list<string>  $errors
     */
    private function checkEditableColumn(Column $column, ?Model $model, string $short, array &$errors): void
    {
        $component = $column->getComponent();

        if (! $component->usesDefaultSave()) {
            return;
        }

        if ($column->usesDotRelation() && ! $component->allowsRelationSave()) {
            $errors[] = "{$short}: editable column [{$column->getKey()}] targets a dot-relation without explicit ->saveUsing().";

            return;
        }

        if ($column instanceof ComputedColumn || $column->isRelationAggregate() || ($column->getValueResolver() !== null && ! ($component->allowsRelationSave() && $component->hasExplicitSaveRelation()))) {
            $errors[] = "{$short}: editable column [{$column->getKey()}] is computed/uses value() without explicit ->saveUsing().";

            return;
        }

        if ($component->allowsRelationSave() && $component->resolveSaveRelationTarget($column) !== null) {
            return;
        }

        $attr = $column->getAttribute();

        if ($model !== null && ! $column->hasJsonPath() && method_exists($model, 'hasAttributeGetMutator') && $model->hasAttributeGetMutator($attr)) {
            $errors[] = "{$short}: editable column [{$column->getKey()}] reads model accessor [{$attr}] without explicit ->saveUsing().";
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $warnings
     */
    private function checkUnauthenticatedMutations(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        string $short,
        array &$warnings,
    ): void {
        if ($config->allowsGuestMutations()) {
            return;
        }

        $hasMutations = $table->quickCreate() !== null || $table->import() !== null || $config->isReorderable();
        $tableAttachmentConfig = $config->getAttachmentConfig();

        if (! $hasMutations) {
            foreach ($builder->columns() as $column) {
                $comp = $column->getComponent();

                if (
                    $comp->usesDefaultSave()
                    || $comp->interactions() !== []
                    || ($comp instanceof AttachmentCell && ($comp->isUploadConfigured($tableAttachmentConfig) || $comp->isDeleteConfigured($tableAttachmentConfig)))
                ) {
                    $hasMutations = true;

                    break;
                }
            }
        }

        if (! $hasMutations && $table->rowComponent() !== null && $table->rowComponent()->interactions() !== []) {
            $hasMutations = true;
        }

        if (! $hasMutations) {
            $actions = ActionGroup::flatten(array_merge(
                $builder->headerActions(),
                $builder->rowActions(),
                $builder->bulkActions(),
            ));

            foreach ($actions as $action) {
                if ($action instanceof Action && $action->getType() === ActionType::Function) {
                    $hasMutations = true;

                    break;
                }
            }
        }

        if (! $hasMutations) {
            return;
        }

        $guestRequest = Request::create('/');
        $hasPolicyOrOverride = PolicyResolver::hasOverriddenTableAuthorize($table) || $config->usesPolicy();

        if (! $hasPolicyOrOverride || PolicyResolver::authorizeTable($table, $config, $guestRequest)) {
            $warnings[] = "{$short}: mutating table allows guest/unauthenticated access (add authorize()/usePolicy() or explicit ->allowGuestMutations()).";
        }
    }

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $notices
     */
    private function checkComponentKey(
        string $key,
        string $location,
        string $short,
        array &$errors,
        array &$notices,
    ): void {
        if (str_starts_with($key, 'tabula:')) {
            if (! in_array($key, self::KNOWN_BUILTIN_COMPONENTS, true)) {
                $errors[] = "{$short}: column/component [{$location}] references unknown built-in component [{$key}].";
            }

            return;
        }

        $notices[] = "{$short}: custom component [{$key}] on [{$location}] requires registration in TabulaPlugin.";
    }

    /**
     * @param  Column<mixed>  $column
     * @param  list<string>  $warnings
     */
    private function checkBreakGlassColumn(Column $column, TableConfig $config, string $short, array &$warnings): void
    {
        $component = $column->getComponent();

        if (! $component instanceof MaskedTextCell || ! $component->isBreakGlassEnabled()) {
            return;
        }

        $breakGlass = $component->getBreakGlassConfig();

        if ($breakGlass !== null && ! $breakGlass->hasExplicitAuthorize() && ! $config->usesPolicy()) {
            $warnings[] = "{$short}: column [{$column->getKey()}] enables breakGlassReveal() without authorize()/authorizeMany() or TableConfig::usePolicy() (fails closed at runtime).";
        }
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @param  list<string>  $warnings
     */
    private function checkBreakGlassAuditStore(array $classes, array &$warnings): void
    {
        $usesDatabaseStore = strtolower(trim(ContainerConfig::string('tabula.security.break_glass.audit_store', 'log'))) === 'database';

        if (! $usesDatabaseStore) {
            $request = Request::create('/');

            foreach ($classes as $className) {
                try {
                    /** @var AbstractTable<mixed> $table */
                    $table = $this->laravel->make($className);
                    $builder = TableBuilder::resolveForDiagnostics($table, $table->resolveConfig(), $request);

                    foreach ($builder->columns() as $column) {
                        $comp = $column->getComponent();

                        if ($comp instanceof MaskedTextCell
                            && $comp->isBreakGlassEnabled()
                            && $comp->getBreakGlassConfig()?->getAuditStoreDriver() === 'database'
                        ) {
                            $usesDatabaseStore = true;

                            break 2;
                        }
                    }
                } catch (Throwable) {
                    // Ignore diagnostics construction failures covered elsewhere.
                }
            }
        }

        if (! $usesDatabaseStore) {
            return;
        }

        $auditTable = ContainerConfig::string('tabula.security.break_glass.audit_table', 'tabula_pii_reveal_audits');
        $store = new DatabasePiiRevealAuditStore(
            connection: ContainerConfig::nullableString('tabula.security.break_glass.database_connection'),
            table: $auditTable,
        );

        if (! $store->tableExists()) {
            $warnings[] = "Break-glass PII reveal audit store is set to [database], but table [{$auditTable}] does not exist (publish tabula-break-glass-migrations and run migrations).";
        }
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @param  list<string>  $warnings
     */
    private function checkGlobalCacheStores(array $classes, array &$warnings): void
    {
        if (! $this->laravel->environment('production')) {
            return;
        }

        $defaultStore = (string) config('cache.default', 'file');
        $stores = [
            'cache.default' => $defaultStore,
            'tabula.idempotency.cache_store' => (string) (config('tabula.idempotency.cache_store') ?? $defaultStore),
            'tabula.undo.cache_store' => (string) (config('tabula.undo.cache_store') ?? $defaultStore),
            'tabula.locking.cache_store' => (string) (config('tabula.locking.cache_store') ?? $defaultStore),
            'tabula.exports.queue.cache_store' => (string) (config('tabula.exports.queue.cache_store') ?? $defaultStore),
        ];

        $needsSharedStore = false;

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);

            if ($table->export() !== null || $table->import() !== null || $table->bulkActions() !== []) {
                $needsSharedStore = true;

                break;
            }
        }

        if (! $needsSharedStore) {
            return;
        }

        foreach ($stores as $configPath => $storeName) {
            $driver = (string) config("cache.stores.{$storeName}.driver", $storeName);

            if (in_array($driver, ['array', 'file'], true)) {
                $warnings[] = "Non-shared cache driver [{$driver}] configured for [{$configPath}] in production.";
            }
        }
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @param  list<string>  $warnings
     */
    private function checkAiModelTiering(array $classes, array &$warnings): void
    {
        $hasGlobalTiering = false;
        $defaultModel = config('tabula.ai.model_tiers.default');

        if (is_string($defaultModel) && trim($defaultModel) !== '') {
            $hasGlobalTiering = true;
            $trimmed = trim($defaultModel);

            if (AiModelTier::tryFromLoose($trimmed) === null
                && preg_match(AiModelTierResolver::MODEL_PATTERN, $trimmed) !== 1) {
                $warnings[] = "Invalid model id or tier [{$trimmed}] configured at [tabula.ai.model_tiers.default].";
            }
        }

        $tiers = config('tabula.ai.model_tiers.tiers', []);

        if (is_array($tiers)) {
            foreach ($tiers as $tierKey => $modelId) {
                if (AiModelTier::tryFromLoose((string) $tierKey) === null) {
                    $warnings[] = "Unknown tier name [{$tierKey}] configured under [tabula.ai.model_tiers.tiers].";

                    continue;
                }

                if (is_string($modelId) && trim($modelId) !== '') {
                    $hasGlobalTiering = true;
                    $trimmed = trim($modelId);

                    if (preg_match(AiModelTierResolver::MODEL_PATTERN, $trimmed) !== 1) {
                        $warnings[] = "Invalid model id [{$trimmed}] configured at [tabula.ai.model_tiers.tiers.{$tierKey}].";
                    }
                }
            }
        }

        $capabilities = config('tabula.ai.model_tiers.capabilities', []);

        if (is_array($capabilities)) {
            foreach ($capabilities as $cap => $value) {
                if (! is_string($value) || trim($value) === '') {
                    continue;
                }

                $hasGlobalTiering = true;
                $trimmed = trim($value);

                if (AiModelTier::tryFromLoose($trimmed) === null
                    && preg_match(AiModelTierResolver::MODEL_PATTERN, $trimmed) !== 1) {
                    $warnings[] = "Invalid model id or tier [{$trimmed}] configured at [tabula.ai.model_tiers.capabilities.{$cap}].";
                }
            }
        }

        if (config('tabula.ai.telemetry.redact_prompts', true) !== true) {
            $warnings[] = 'tabula.ai.telemetry.redact_prompts must remain true in v1.';
        }

        if (! $this->laravel->bound(AiManager::class)) {
            return;
        }

        /** @var AiManager $aiManager */
        $aiManager = $this->laravel->make(AiManager::class);
        $globalDriverName = strtolower(trim((string) config('tabula.ai.driver', 'null')));
        $globalNonOverridableWarned = false;

        if ($hasGlobalTiering && $globalDriverName !== '' && $globalDriverName !== 'null') {
            try {
                $driver = $aiManager->driver($globalDriverName);

                if (! $driver instanceof NullAiDriver && ! $driver instanceof AiModelOverridable) {
                    $warnings[] = "AI model_tiers configured, but global AI driver [{$globalDriverName}] does not implement AiModelOverridable.";
                    $globalNonOverridableWarned = true;
                }
            } catch (Throwable) {
                // Driver unavailability is reported elsewhere.
            }
        }

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);
            $config = $table->resolveConfig();
            $aiConfig = $config->getAiConfig();

            if (! $aiConfig instanceof AiConfig) {
                continue;
            }

            if ($aiConfig->getModelTiers() === [] && ! $hasGlobalTiering) {
                continue;
            }

            $tableDriver = $aiConfig->getDriver();
            $inheritsGlobalDriver = ! is_string($tableDriver) || trim($tableDriver) === '';

            if ($inheritsGlobalDriver && $globalNonOverridableWarned) {
                continue;
            }

            $driverName = $aiManager->resolveDriverName($config);

            if ($driverName === 'null') {
                continue;
            }

            try {
                $driver = $aiManager->driver($driverName);

                if (! $driver instanceof NullAiDriver && ! $driver instanceof AiModelOverridable) {
                    $short = class_basename($className);
                    $warnings[] = "{$short}: model_tiers configured, but AI driver [{$driverName}] does not implement AiModelOverridable.";
                }
            } catch (Throwable) {
                // Ignore unconfigured drivers here.
            }
        }
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private function checkCommentsStorage(array $classes, array &$errors, array &$warnings): void
    {
        $manager = $this->laravel->bound(CommentManager::class)
            ? $this->laravel->make(CommentManager::class)
            : new CommentManager;

        $globalDriver = (string) config('tabula.comments.driver', 'null');
        $checkedDatabaseKeys = [];

        $checkStore = static function (DatabaseCommentStore $store, bool $tracksUnread, string $contextLabel) use (&$errors, &$warnings, &$checkedDatabaseKeys): void {
            $key = ($store->commentsTableExists() ? '1' : '0').':'.spl_object_id($store);
            unset($key);

            if (! $store->commentsTableExists()) {
                $errors[] = "{$contextLabel}: comments database driver is enabled but [tabula_comments] table is missing (run php artisan vendor:publish --tag=tabula-comments-migrations).";
            }

            if (! $store->mentionsTableExists()) {
                $errors[] = "{$contextLabel}: comments database driver is enabled but [tabula_comment_mentions] table is missing (run php artisan vendor:publish --tag=tabula-comments-migrations).";
            }

            if ($tracksUnread && $store->commentsTableExists() && ! $store->readsTableExists()) {
                $warnings[] = "{$contextLabel}: comments trackUnread() is enabled on database driver but [tabula_comment_reads] table is missing.";
            }
        };

        if ($globalDriver === 'database') {
            $store = $manager->driver('database');

            if ($store instanceof DatabaseCommentStore) {
                $checkedDatabaseKeys['default'] = true;
                $checkStore($store, false, 'tabula.comments');
            }
        }

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);
            $commentsConfig = $table->resolveConfig()->getCommentsConfig();

            if ($commentsConfig === null) {
                continue;
            }

            $store = $manager->resolveForConfig($commentsConfig);

            if (! $store instanceof DatabaseCommentStore) {
                continue;
            }

            $options = $commentsConfig->getDriverOptions();
            $dedupeKey = (string) ($options['connection'] ?? '').'|'.(string) ($options['comments_table'] ?? '').'|'.($commentsConfig->tracksUnread() ? '1' : '0');

            if (isset($checkedDatabaseKeys[$dedupeKey])) {
                continue;
            }

            $checkedDatabaseKeys[$dedupeKey] = true;
            $checkStore($store, $commentsConfig->tracksUnread(), class_basename($className));
        }
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    private function checkPackageJsonPeerDeps(array $classes, array &$errors, array &$warnings): void
    {
        $packageJsonPath = $this->laravel->basePath('package.json');

        if (! $this->files->exists($packageJsonPath)) {
            return;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($this->files->get($packageJsonPath), true);

        if (! is_array($decoded)) {
            $warnings[] = 'Invalid JSON in package.json; cannot verify frontend peer dependencies.';

            return;
        }

        $deps = array_merge(
            is_array($decoded['dependencies'] ?? null) ? $decoded['dependencies'] : [],
            is_array($decoded['devDependencies'] ?? null) ? $decoded['devDependencies'] : [],
        );

        $expected = [
            'vue' => [3],
            '@tanstack/vue-table' => [9],
            '@inertiajs/vue3' => [2, 3],
            'tailwindcss' => [4],
            'typescript' => [5, 6],
        ];

        $usesTanstackQuery = config('tabula.transport', 'tanstack-query') === 'tanstack-query';

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);

            if ($table->resolveConfig()->getTransport()->value === 'tanstack-query') {
                $usesTanstackQuery = true;

                break;
            }
        }

        if ($usesTanstackQuery) {
            $expected['@tanstack/vue-query'] = [5];
        }

        foreach ($expected as $pkg => $allowedMajors) {
            $constraint = $deps[$pkg] ?? null;

            if (! is_string($constraint) || trim($constraint) === '') {
                $warnings[] = "Missing frontend peer dependency [{$pkg}] in package.json.";

                continue;
            }

            if (preg_match('/(\d+)\./', $constraint, $match) === 1) {
                $major = (int) $match[1];

                if (! in_array($major, $allowedMajors, true)) {
                    $errors[] = sprintf(
                        'Incompatible frontend peer dependency [%s] version [%s]; expected major %s.',
                        $pkg,
                        $constraint,
                        implode('|', array_map('strval', $allowedMajors)),
                    );
                }
            }
        }
    }
}
