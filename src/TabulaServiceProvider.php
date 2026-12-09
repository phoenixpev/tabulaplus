<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\DryRun\ActionDryRunExecutor;
use Tabula\Actions\DryRun\DryRunTokenCodec;
use Tabula\Actions\UndoTokenStore;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Console\CheckApprovalSlaCommand;
use Tabula\Console\DiffComponentsCommand;
use Tabula\Console\DoctorCommand;
use Tabula\Console\ExportSchemaCommand;
use Tabula\Console\GenerateFixturesCommand;
use Tabula\Console\GenerateTypesCommand;
use Tabula\Console\InspectTableCommand;
use Tabula\Console\InstallCommand;
use Tabula\Console\MakeTableCommand;
use Tabula\Console\MakeTableComponentCommand;
use Tabula\Console\MakeTableViewCommand;
use Tabula\Console\PruneCommand;
use Tabula\Console\RunScheduledExportsCommand;
use Tabula\Console\TableDiscoverer;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\StateManager;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Formulas\FormulaEvaluator;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaSqlCompiler;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Observability\Pulse\TablePerformanceRecorder;
use Tabula\Observability\SlowTableLogger;
use Tabula\Query\DebugTelemetryCollector;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\Routing\PendingTableRoute;
use Tabula\Routing\ScopedTableResolver;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchQueryApplier;
use Tabula\Security\ActorResolver;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PlainRowKeyEncoder;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Tree\TreeAssembler;
use Tabula\Tree\TreeCollectionResolver;
use Tabula\Tree\TreeQueryCompiler;
use Tabula\Tree\TreeReparentService;
use Tabula\Tree\TreeRollupResolver;

/**
 * Registers Tabula configuration, translations, singleton services, Route::table() macro, and publishable assets.
 */
final class TabulaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tabula.php', 'tabula');

        $this->app->singleton(
            TabulaManager::class,
            static fn (Container $app): TabulaManager => new TabulaManager($app),
        );

        $this->app->alias(TabulaManager::class, 'tabula');

        $this->app->singleton(
            TableRouteRegistry::class,
            static fn (Container $app): TableRouteRegistry => new TableRouteRegistry($app->make('router')),
        );

        $this->app->singleton(DeterministicEncryptedRowKeyEncoder::class);
        $this->app->singleton(PlainRowKeyEncoder::class);

        $this->app->singleton(
            RowKeyEncoderManager::class,
            static fn (Container $app): RowKeyEncoderManager => new RowKeyEncoderManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(SearchQueryApplier::class);
        $this->app->singleton(ActorResolver::class);

        $this->app->singleton(
            PreferenceManager::class,
            static fn (Container $app): PreferenceManager => new PreferenceManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            StateManager::class,
            static fn (Container $app): StateManager => new StateManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            SnapshotManager::class,
            static fn (Container $app): SnapshotManager => new SnapshotManager($app->make(PreferenceManager::class)),
        );

        $this->app->singleton(
            ExportManager::class,
            static fn (Container $app): ExportManager => new ExportManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            ApprovalManager::class,
            static fn (Container $app): ApprovalManager => new ApprovalManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            ApprovalEngine::class,
            static fn (Container $app): ApprovalEngine => new ApprovalEngine(
                $app->make(ApprovalManager::class),
                $app->make(ActorResolver::class),
            ),
        );

        $this->app->singleton(
            ApprovalSubmissionManager::class,
            static fn (Container $app): ApprovalSubmissionManager => new ApprovalSubmissionManager(
                $app->make(TabulaManager::class),
                $app->make(ApprovalEngine::class),
            ),
        );

        $this->app->singleton(ExportStatusManager::class);

        $this->app->singleton(
            ImportPreviewService::class,
            static fn (Container $app): ImportPreviewService => new ImportPreviewService(
                $app->make(ActorResolver::class),
                $app->make(TableRouteRegistry::class),
            ),
        );

        $this->app->singleton(
            ImportExecutor::class,
            static fn (Container $app): ImportExecutor => new ImportExecutor(
                $app->make(ImportPreviewService::class),
                $app->make(ActorResolver::class),
                $app->make(TableRouteRegistry::class),
            ),
        );

        $this->app->singleton(
            TableRequestValidator::class,
            static fn (Container $app): TableRequestValidator => new TableRequestValidator(
                $app->make(PreferenceManager::class),
                $app->make(StateManager::class),
                $app->make(SnapshotManager::class),
            ),
        );

        $this->app->singleton(
            TableQueryEngine::class,
            static fn (Container $app): TableQueryEngine => new TableQueryEngine($app->make(SearchQueryApplier::class)),
        );

        $this->app->singleton(SubTableScopeToken::class);

        $this->app->singleton(
            ScopedTableResolver::class,
            static fn (Container $app): ScopedTableResolver => new ScopedTableResolver(
                $app->make(TableRouteRegistry::class),
                $app->make(RowKeyEncoderManager::class),
                $app->make(SubTableScopeToken::class),
            ),
        );

        $this->app->singleton(
            TablePayloadSerializer::class,
            static fn (Container $app): TablePayloadSerializer => new TablePayloadSerializer(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TableRouteRegistry::class),
                $app->make(PreferenceManager::class),
                $app->make(SubTableScopeToken::class),
            ),
        );

        $this->app->singleton(SlowTableLogger::class);
        $this->app->singleton(TablePerformanceRecorder::class);
        $this->app->singleton(TableDiscoverer::class);

        $this->app->singleton(
            IdempotencyStore::class,
            static fn (Container $app): IdempotencyStore => new IdempotencyStore(
                $app->make(ActorResolver::class),
                $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(
            RowLockManager::class,
            static fn (Container $app): RowLockManager => new RowLockManager($app->make(ActorResolver::class)),
        );
        $this->app->singleton(
            TableResponseCache::class,
            static fn (Container $app): TableResponseCache => new TableResponseCache(
                $app->make(ActorResolver::class),
                $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(UndoTokenStore::class);
        $this->app->singleton(FormulaParser::class);
        $this->app->singleton(FormulaEvaluator::class);
        $this->app->singleton(FormulaSqlCompiler::class);

        $this->app->singleton(TreeQueryCompiler::class);
        $this->app->singleton(
            TreeRollupResolver::class,
            static fn (Container $app): TreeRollupResolver => new TreeRollupResolver($app->make(TreeQueryCompiler::class)),
        );
        $this->app->singleton(
            TreeAssembler::class,
            static fn (Container $app): TreeAssembler => new TreeAssembler(
                $app->make(TreeQueryCompiler::class),
                $app->make(TreeRollupResolver::class),
            ),
        );
        $this->app->singleton(
            TreeCollectionResolver::class,
            static fn (Container $app): TreeCollectionResolver => new TreeCollectionResolver(
                $app->make(TreeAssembler::class),
                $app->make(TreeRollupResolver::class),
            ),
        );
        $this->app->singleton(
            TreeReparentService::class,
            static fn (Container $app): TreeReparentService => new TreeReparentService(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(UndoTokenStore::class),
                $app->make(ActorResolver::class),
                $app->make(TreeQueryCompiler::class),
                $app->make(TreeRollupResolver::class),
                $app->make(RowLockManager::class),
            ),
        );

        $this->app->singleton(DryRunTokenCodec::class);

        $this->app->singleton(
            ActionDryRunExecutor::class,
            static fn (Container $app): ActionDryRunExecutor => new ActionDryRunExecutor(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(DryRunTokenCodec::class),
                $app->make(ActorResolver::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            ActionExecutor::class,
            static fn (Container $app): ActionExecutor => new ActionExecutor(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(TableRouteRegistry::class),
                $app->make(UndoTokenStore::class),
                $app->make(ActorResolver::class),
                $app->make(ActionDryRunExecutor::class),
            ),
        );
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'tabula');

        DebugTelemetryCollector::registerListener();

        if ($this->app->bound('events')) {
            /** @var Dispatcher $events */
            $events = $this->app->make('events');
            $app = $this->app;
            $events->listen(TableQueryExecuted::class, static function (TableQueryExecuted $event) use ($app): void {
                $app->make(SlowTableLogger::class)->handle($event);
                $app->make(TablePerformanceRecorder::class)->handle($event);
            });
        }

        if ($this->app->bound('router')) {
            /** @var Router $router */
            $router = $this->app->make('router');
            $registry = $this->app->make(TableRouteRegistry::class);

            $router::macro('table', function (string $uri, string $tableClass) use ($registry): PendingTableRoute {
                /** @var Router $this */
                /** @var class-string<AbstractTable> $tableClass */
                return new PendingTableRoute($this, $registry, $uri, $tableClass);
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                MakeTableCommand::class,
                MakeTableComponentCommand::class,
                MakeTableViewCommand::class,
                GenerateTypesCommand::class,
                DoctorCommand::class,
                InspectTableCommand::class,
                DiffComponentsCommand::class,
                ExportSchemaCommand::class,
                GenerateFixturesCommand::class,
                PruneCommand::class,
                RunScheduledExportsCommand::class,
                CheckApprovalSlaCommand::class,
            ]);
            $this->registerPublishables();
        }
    }

    public function registerPublishables(): void
    {
        $configDest = $this->app->configPath('tabula.php');
        self::$publishes[self::class] = [];
        self::$publishGroups['tabula-config'] = [
            __DIR__.'/../config/tabula.php' => $configDest,
        ];
        self::$publishes[self::class][__DIR__.'/../config/tabula.php'] = $configDest;

        $langDest = $this->app->langPath('vendor/tabula');
        self::$publishGroups['tabula-lang'] = [
            __DIR__.'/../lang' => $langDest,
        ];
        self::$publishes[self::class][__DIR__.'/../lang'] = $langDest;

        $compDest = $this->app->resourcePath('js/vendor/tabula/components');
        self::$publishGroups['tabula-components'] = [
            __DIR__.'/../resources/js/components' => $compDest,
        ];
        self::$publishes[self::class][__DIR__.'/../resources/js/components'] = $compDest;

        $migrationStubs = [
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ];
        $baseTimestamp = time();
        $migrationPublishes = [];

        foreach ($migrationStubs as $offset => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $offset);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $migrationPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-migrations'] = $migrationPublishes;

        foreach ($migrationPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $customFieldStubs = [
            'create_tabula_custom_fields_table.php.stub',
            'create_tabula_formula_columns_table.php.stub',
        ];
        $customFieldPublishes = [];

        foreach ($customFieldStubs as $idx => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + count($migrationStubs) + $idx);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $customFieldPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-custom-fields-migrations'] = $customFieldPublishes;

        foreach ($customFieldPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $approvalMigrationStubs = [
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ];
        $approvalMigrationPublishes = [];

        foreach ($approvalMigrationStubs as $offset => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + count($migrationStubs) + count($customFieldStubs) + $offset);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $approvalMigrationPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-approvals-migrations'] = $approvalMigrationPublishes;

        foreach ($approvalMigrationPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $stubsDest = $this->app->basePath('stubs/tabula');
        self::$publishGroups['tabula-stubs'] = [
            __DIR__.'/../stubs' => $stubsDest,
        ];
        self::$publishes[self::class][__DIR__.'/../stubs'] = $stubsDest;
    }
}
