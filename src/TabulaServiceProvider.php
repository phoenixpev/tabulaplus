<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\UndoTokenStore;
use Tabula\Ai\ActionEligibilityDiagnosticEngine;
use Tabula\Ai\AiChartComposerService;
use Tabula\Ai\AiChartProposalValidator;
use Tabula\Ai\AiDiagnosticValueRedactor;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiProposalFieldSanitizer;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiRowDrillDownProposalValidator;
use Tabula\Ai\AiRowDrillDownResolver;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\ApprovalDiagnosticBridge;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\MissingRecordDiagnosticEngine;
use Tabula\Ai\Prompts\AiPromptInterpolator;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptLibraryService;
use Tabula\Ai\TableAiService;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Ai\TokenBudgets\AiTokenEstimator;
use Tabula\Ai\Triage\AiApprovalPromptThresholdParser;
use Tabula\Ai\Triage\AiApprovalTriageAggregator;
use Tabula\Ai\Triage\AiApprovalTriageValidator;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Charts\ChartDataResolver;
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

        $this->app->singleton(AiSchemaSanitizer::class);
        $this->app->singleton(AiProposalFieldSanitizer::class);

        $this->app->singleton(
            AiRowDrillDownProposalValidator::class,
            static fn (Container $app): AiRowDrillDownProposalValidator => new AiRowDrillDownProposalValidator(
                $app->make(TableRequestValidator::class),
                $app->make(AiProposalFieldSanitizer::class),
            ),
        );

        $this->app->singleton(AiChartProposalValidator::class);

        $this->app->singleton(
            AiChartComposerService::class,
            static fn (Container $app): AiChartComposerService => new AiChartComposerService(
                new ChartDataResolver,
                $app->make(TableQueryEngine::class),
            ),
        );

        $this->app->singleton(AiPromptInterpolator::class);
        $this->app->singleton(
            AiPromptLibraryManager::class,
            static fn (Container $app): AiPromptLibraryManager => new AiPromptLibraryManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(
            AiPromptLibraryService::class,
            static fn (Container $app): AiPromptLibraryService => new AiPromptLibraryService(
                $app->make(AiPromptLibraryManager::class),
                $app->make(AiPromptInterpolator::class),
                $app->make(ActorResolver::class),
            ),
        );

        $this->app->singleton(
            AiQueryProposalValidator::class,
            static fn (Container $app): AiQueryProposalValidator => new AiQueryProposalValidator(
                $app->make(TableRequestValidator::class),
                $app->make(AiRowDrillDownProposalValidator::class),
                $app->make(AiProposalFieldSanitizer::class),
                $app->make(AiChartProposalValidator::class),
            ),
        );

        $this->app->singleton(AiDiagnosticValueRedactor::class);
        $this->app->singleton(ApprovalDiagnosticBridge::class);

        $this->app->singleton(
            MissingRecordDiagnosticEngine::class,
            static fn (Container $app): MissingRecordDiagnosticEngine => new MissingRecordDiagnosticEngine(
                $app->make(TableQueryEngine::class),
                $app->make(TableRequestValidator::class),
                $app->make(AiDiagnosticValueRedactor::class),
            ),
        );

        $this->app->singleton(
            ActionEligibilityDiagnosticEngine::class,
            static fn (Container $app): ActionEligibilityDiagnosticEngine => new ActionEligibilityDiagnosticEngine(
                $app->make(RowKeyEncoderManager::class),
                $app->make(ActionExecutor::class),
                $app->make(AiDiagnosticValueRedactor::class),
                $app->make(ApprovalDiagnosticBridge::class),
                $app->make(RowLockManager::class),
            ),
        );

        $this->app->singleton(
            AiRowDrillDownResolver::class,
            static fn (Container $app): AiRowDrillDownResolver => new AiRowDrillDownResolver(
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(RowKeyEncoderManager::class),
            ),
        );

        $this->app->singleton(AiApprovalBridge::class);
        $this->app->singleton(AiApprovalPromptThresholdParser::class);
        $this->app->singleton(AiTriageHandoffTokenCodec::class);

        $this->app->singleton(
            AiApprovalTriageAggregator::class,
            static fn (Container $app): AiApprovalTriageAggregator => new AiApprovalTriageAggregator(
                $app->make(TableQueryEngine::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            AiApprovalTriageValidator::class,
            static fn (Container $app): AiApprovalTriageValidator => new AiApprovalTriageValidator(
                $app->make(AiQueryProposalValidator::class),
                $app->make(AiTriageHandoffTokenCodec::class),
            ),
        );

        $this->app->singleton(
            AiTokenBudgetManager::class,
            static fn (Container $app): AiTokenBudgetManager => new AiTokenBudgetManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(AiTokenEstimator::class);

        $this->app->singleton(
            AiTokenBudgetEnforcer::class,
            static fn (Container $app): AiTokenBudgetEnforcer => new AiTokenBudgetEnforcer(
                $app->make(AiTokenBudgetManager::class),
                $app->make(AiTokenEstimator::class),
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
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
                $app->make(AiRowDrillDownResolver::class),
                $app->make(AiApprovalBridge::class),
                $app->make(AiApprovalPromptThresholdParser::class),
                $app->make(AiApprovalTriageAggregator::class),
                $app->make(AiApprovalTriageValidator::class),
                $app->make(AiTriageHandoffTokenCodec::class),
                $app->make(MissingRecordDiagnosticEngine::class),
                $app->make(ActionEligibilityDiagnosticEngine::class),
                $app->make(AiChartProposalValidator::class),
                $app->make(AiChartComposerService::class),
                $app->make(AiTokenBudgetEnforcer::class),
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

        $aiPromptStub = 'create_tabula_ai_prompt_templates_table.php.stub';
        $aiPromptFrom = __DIR__."/../database/migrations/{$aiPromptStub}";
        $aiPromptTo = $this->app->databasePath(
            'migrations/'.date('Y_m_d_His', $baseTimestamp + count($migrationStubs)).'_create_tabula_ai_prompt_templates_table.php',
        );
        self::$publishGroups['tabula-ai-prompt-library-migrations'] = [
            $aiPromptFrom => $aiPromptTo,
        ];
        self::$publishes[self::class][$aiPromptFrom] = $aiPromptTo;

        $aiBudgetStub = 'create_tabula_ai_token_usage_table.php.stub';
        $aiBudgetTimestamp = date('Y_m_d_His', $baseTimestamp + count($migrationStubs) + 1);
        $aiBudgetTarget = str_replace('.php.stub', '.php', $aiBudgetStub);
        $aiBudgetPublishes = [
            __DIR__."/../database/migrations/{$aiBudgetStub}" => $this->app->databasePath("migrations/{$aiBudgetTimestamp}_{$aiBudgetTarget}"),
        ];
        self::$publishGroups['tabula-ai-token-budgets-migration'] = $aiBudgetPublishes;

        foreach ($aiBudgetPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $stubsDest = $this->app->basePath('stubs/tabula');
        self::$publishGroups['tabula-stubs'] = [
            __DIR__.'/../stubs' => $stubsDest,
        ];
        self::$publishes[self::class][__DIR__.'/../stubs'] = $stubsDest;
    }
}
