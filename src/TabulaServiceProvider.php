<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\UndoTokenStore;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiActionProposalValidator;
use Tabula\Ai\AiActionResolver;
use Tabula\Ai\AiActionTokenCodec;
use Tabula\Ai\AiBatchEditStager;
use Tabula\Ai\AiCompareRowsProposalValidator;
use Tabula\Ai\AiCompareRowsResolver;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiFormattingProposalValidator;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiOutlierInvestigationValidator;
use Tabula\Ai\AiOutlierProfiler;
use Tabula\Ai\AiPrefillProposalValidator;
use Tabula\Ai\AiPrefillSchemaBuilder;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiQuickCreateProposalValidator;
use Tabula\Ai\AiRowPinProposalValidator;
use Tabula\Ai\AiRowPinResolver;
use Tabula\Ai\AiSavedViewProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiWhatIfHandoffResolver;
use Tabula\Ai\AiWhatIfSimulationEngine;
use Tabula\Ai\AiWhatIfSimulationValidator;
use Tabula\Ai\AiWhatIfSqlCompiler;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\AiFormulaPreviewEvaluator;
use Tabula\Ai\Formulas\AiFormulaProposalValidator;
use Tabula\Ai\Formulas\SafeFormulaEngine;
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

        $this->app->singleton(AiActionCatalogBuilder::class);
        $this->app->singleton(AiActionTokenCodec::class);

        $this->app->singleton(
            TableRouteRegistry::class,
            static fn (Container $app): TableRouteRegistry => new TableRouteRegistry(
                router: $app->make('router'),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
            ),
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

        $this->app->singleton(AiCompareRowsSettingsResolver::class);

        $this->app->singleton(
            AiCompareRowsProposalValidator::class,
            static fn (Container $app): AiCompareRowsProposalValidator => new AiCompareRowsProposalValidator(
                $app->make(TableRequestValidator::class),
            ),
        );

        $this->app->singleton(
            TablePayloadSerializer::class,
            static fn (Container $app): TablePayloadSerializer => new TablePayloadSerializer(
                rowKeyEncoders: $app->make(RowKeyEncoderManager::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
                preferenceManager: $app->make(PreferenceManager::class),
                scopeTokens: $app->make(SubTableScopeToken::class),
                rowLocks: $app->make(RowLockManager::class),
                compareSettingsResolver: $app->make(AiCompareRowsSettingsResolver::class),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
            ),
        );

        $this->app->singleton(
            AiCompareRowsResolver::class,
            static fn (Container $app): AiCompareRowsResolver => new AiCompareRowsResolver(
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(TableRequestValidator::class),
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
            AiManager::class,
            static fn (Container $app): AiManager => new AiManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(AiPrefillSchemaBuilder::class);
        $this->app->singleton(AiPrefillProposalValidator::class);

        $this->app->singleton(
            AiSchemaSanitizer::class,
            static fn (Container $app): AiSchemaSanitizer => new AiSchemaSanitizer(
                compareSettingsResolver: $app->make(AiCompareRowsSettingsResolver::class),
                prefillSchemaBuilder: $app->make(AiPrefillSchemaBuilder::class),
            ),
        );

        $this->app->singleton(
            AiRowPinProposalValidator::class,
            static fn (Container $app): AiRowPinProposalValidator => new AiRowPinProposalValidator(
                $app->make(TableRequestValidator::class),
            ),
        );

        $this->app->singleton(
            AiRowPinResolver::class,
            static fn (Container $app): AiRowPinResolver => new AiRowPinResolver(
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(RowKeyEncoderManager::class),
            ),
        );

        $this->app->singleton(
            AiQueryProposalValidator::class,
            static fn (Container $app): AiQueryProposalValidator => new AiQueryProposalValidator(
                $app->make(TableRequestValidator::class),
                $app->make(AiRowPinProposalValidator::class),
                $app->make(AiCompareRowsProposalValidator::class),
                $app->make(AiPrefillProposalValidator::class),
            ),
        );

        $this->app->singleton(
            AiActionProposalValidator::class,
            static fn (Container $app): AiActionProposalValidator => new AiActionProposalValidator(
                $app->make(AiActionCatalogBuilder::class),
                $app->make(AiQueryProposalValidator::class),
                $app->make(TableRequestValidator::class),
            ),
        );

        $this->app->singleton(
            AiActionResolver::class,
            static fn (Container $app): AiActionResolver => new AiActionResolver(
                $app->make(TableQueryEngine::class),
                $app->make(TableRequestValidator::class),
                $app->make(SearchQueryApplier::class),
                $app->make(RowKeyEncoderManager::class),
                $app->make(ActorResolver::class),
                $app->make(PreferenceManager::class),
                $app->make(AiActionTokenCodec::class),
                $app->make(RowLockManager::class),
                $app->make(AiActionProposalValidator::class),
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
                $app->make(AiActionTokenCodec::class),
                $app->make(AiActionResolver::class),
                $app->make(RowLockManager::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            AiBatchEditStager::class,
            static fn (Container $app): AiBatchEditStager => new AiBatchEditStager(
                $app->make(AiQueryProposalValidator::class),
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(RowKeyEncoderManager::class),
                $app->make(RowLockManager::class),
            ),
        );

        $this->app->singleton(SafeFormulaEngine::class);
        $this->app->singleton(AiFormulaBridge::class);

        $this->app->singleton(
            AiFormulaProposalValidator::class,
            static fn (Container $app): AiFormulaProposalValidator => new AiFormulaProposalValidator(
                $app->make(SafeFormulaEngine::class),
                $app->make(AiFormulaBridge::class),
            ),
        );

        $this->app->singleton(
            AiFormulaPreviewEvaluator::class,
            static fn (Container $app): AiFormulaPreviewEvaluator => new AiFormulaPreviewEvaluator(
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(RowKeyEncoderManager::class),
                $app->make(SafeFormulaEngine::class),
            ),
        );

        $this->app->singleton(ConditionalFormattingBridge::class);

        $this->app->singleton(
            AiFormattingSchemaBuilder::class,
            static fn (Container $app): AiFormattingSchemaBuilder => new AiFormattingSchemaBuilder(
                bridge: $app->make(ConditionalFormattingBridge::class),
            ),
        );

        $this->app->singleton(
            AiFormattingProposalValidator::class,
            static fn (Container $app): AiFormattingProposalValidator => new AiFormattingProposalValidator(
                bridge: $app->make(ConditionalFormattingBridge::class),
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
                aiManager: $app->make(AiManager::class),
                sanitizer: $app->make(AiSchemaSanitizer::class),
                proposalValidator: $app->make(AiQueryProposalValidator::class),
                requestValidator: $app->make(TableRequestValidator::class),
                engine: $app->make(TableQueryEngine::class),
                importPreviewService: $app->make(ImportPreviewService::class),
                actorResolver: $app->make(ActorResolver::class),
                preferenceManager: $app->make(PreferenceManager::class),
                rowPinResolver: $app->make(AiRowPinResolver::class),
                compareSettingsResolver: $app->make(AiCompareRowsSettingsResolver::class),
                compareRowsResolver: $app->make(AiCompareRowsResolver::class),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                actionProposalValidator: $app->make(AiActionProposalValidator::class),
                actionTokenCodec: $app->make(AiActionTokenCodec::class),
                actionResolver: $app->make(AiActionResolver::class),
                batchEditStager: $app->make(AiBatchEditStager::class),
                rowKeyEncoders: $app->make(RowKeyEncoderManager::class),
                formattingSchemaBuilder: $app->make(AiFormattingSchemaBuilder::class),
                formattingProposalValidator: $app->make(AiFormattingProposalValidator::class),
                formattingRuleSanitizer: $app->make(ConditionalFormattingBridge::class)->resolveRuleSanitizer(),
                formulaBridge: $app->make(AiFormulaBridge::class),
                formulaValidator: $app->make(AiFormulaProposalValidator::class),
                formulaPreviewEvaluator: $app->make(AiFormulaPreviewEvaluator::class),
                savedViewProposalValidator: $app->make(AiSavedViewProposalValidator::class),
                quickCreateValidator: $app->make(AiQuickCreateProposalValidator::class),
                historySanitizer: $app->make(AiHistorySanitizer::class),
                outlierProfiler: $app->make(AiOutlierProfiler::class),
                outlierValidator: $app->make(AiOutlierInvestigationValidator::class),
                whatIfValidator: $app->make(AiWhatIfSimulationValidator::class),
                whatIfEngine: $app->make(AiWhatIfSimulationEngine::class),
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

            if (class_exists('Laravel\\Octane\\Events\\RequestTerminated')) {
                $events->listen('Laravel\\Octane\\Events\\RequestTerminated', static function (object $event): void {
                    $request = property_exists($event, 'request') && $event->request instanceof Request
                        ? $event->request
                        : null;
                    AiFormattingSchemaBuilder::flushRequestCache($request);
                    AiSchemaSanitizer::flushRequestCache($request);
                });
            }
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
