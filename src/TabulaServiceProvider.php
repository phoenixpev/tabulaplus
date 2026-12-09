<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\UndoTokenStore;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiOutlierInvestigationValidator;
use Tabula\Ai\AiOutlierProfiler;
use Tabula\Ai\AiPrefillProposalValidator;
use Tabula\Ai\AiPrefillSchemaBuilder;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiQuickCreateProposalValidator;
use Tabula\Ai\AiSavedViewProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiWhatIfHandoffResolver;
use Tabula\Ai\AiWhatIfSimulationEngine;
use Tabula\Ai\AiWhatIfSimulationValidator;
use Tabula\Ai\AiWhatIfSqlCompiler;
use Tabula\Ai\TableAiService;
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
            ),
        );

        $this->app->singleton(
            AiManager::class,
            static fn (Container $app): AiManager => new AiManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(AiPrefillSchemaBuilder::class);
        $this->app->singleton(AiPrefillProposalValidator::class);

        $this->app->singleton(
            AiSchemaSanitizer::class,
            static fn (Container $app): AiSchemaSanitizer => new AiSchemaSanitizer(
                $app->make(AiPrefillSchemaBuilder::class),
            ),
        );

        $this->app->singleton(
            AiQueryProposalValidator::class,
            static fn (Container $app): AiQueryProposalValidator => new AiQueryProposalValidator(
                $app->make(TableRequestValidator::class),
                $app->make(AiPrefillProposalValidator::class),
            ),
        );

        $this->app->singleton(AiQuickCreateProposalValidator::class);

        $this->app->singleton(
            AiSavedViewProposalValidator::class,
            static fn (Container $app): AiSavedViewProposalValidator => new AiSavedViewProposalValidator(
                $app->make(AiQueryProposalValidator::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            AiHistorySanitizer::class,
            static fn (Container $app): AiHistorySanitizer => new AiHistorySanitizer(
                $app->make(AiQueryProposalValidator::class),
            ),
        );

        $this->app->singleton(
            AiOutlierProfiler::class,
            static fn (Container $app): AiOutlierProfiler => new AiOutlierProfiler(
                $app->make(TableQueryEngine::class),
                $app->make(AiSchemaSanitizer::class),
            ),
        );

        $this->app->singleton(
            AiOutlierInvestigationValidator::class,
            static fn (Container $app): AiOutlierInvestigationValidator => new AiOutlierInvestigationValidator(
                $app->make(AiQueryProposalValidator::class),
                $app->make(TableQueryEngine::class),
            ),
        );

        $this->app->singleton(
            AiWhatIfSimulationValidator::class,
            static fn (Container $app): AiWhatIfSimulationValidator => new AiWhatIfSimulationValidator(
                $app->make(TableRequestValidator::class),
            ),
        );

        $this->app->singleton(AiWhatIfSqlCompiler::class);
        $this->app->singleton(AiWhatIfHandoffResolver::class);

        $this->app->singleton(
            AiWhatIfSimulationEngine::class,
            static fn (Container $app): AiWhatIfSimulationEngine => new AiWhatIfSimulationEngine(
                $app->make(TableQueryEngine::class),
                $app->make(AiWhatIfSqlCompiler::class),
                $app->make(AiWhatIfHandoffResolver::class),
                $app->make(SearchQueryApplier::class),
            ),
        );

        $this->app->singleton(
            TableAiService::class,
            static fn (Container $app): TableAiService => new TableAiService(
                $app->make(AiManager::class),
                $app->make(AiSchemaSanitizer::class),
                $app->make(AiQueryProposalValidator::class),
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(ImportPreviewService::class),
                $app->make(ActorResolver::class),
                $app->make(PreferenceManager::class),
                $app->make(AiSavedViewProposalValidator::class),
                $app->make(AiQuickCreateProposalValidator::class),
                $app->make(AiHistorySanitizer::class),
                $app->make(AiOutlierProfiler::class),
                $app->make(AiOutlierInvestigationValidator::class),
                $app->make(AiWhatIfSimulationValidator::class),
                $app->make(AiWhatIfSimulationEngine::class),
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

        $stubsDest = $this->app->basePath('stubs/tabula');
        self::$publishGroups['tabula-stubs'] = [
            __DIR__.'/../stubs' => $stubsDest,
        ];
        self::$publishes[self::class][__DIR__.'/../stubs'] = $stubsDest;
    }
}
