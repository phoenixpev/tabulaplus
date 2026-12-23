<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\DryRun\ActionDryRunExecutor;
use Tabula\Actions\DryRun\DryRunTokenCodec;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Actions\Merge\MergeTokenCodec;
use Tabula\Actions\UndoTokenStore;
use Tabula\Ai\ActionEligibilityDiagnosticEngine;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiActionProposalValidator;
use Tabula\Ai\AiActionResolver;
use Tabula\Ai\AiActionTokenCodec;
use Tabula\Ai\AiBatchEditStager;
use Tabula\Ai\AiChartComposerService;
use Tabula\Ai\AiChartProposalValidator;
use Tabula\Ai\AiClarificationResolver;
use Tabula\Ai\AiCompareRowsProposalValidator;
use Tabula\Ai\AiCompareRowsResolver;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiCompoundProposalComposer;
use Tabula\Ai\AiDiagnosticValueRedactor;
use Tabula\Ai\AiFormattingProposalValidator;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiImpactPreviewResolver;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiModelTierResolver;
use Tabula\Ai\AiOutlierInvestigationValidator;
use Tabula\Ai\AiOutlierProfiler;
use Tabula\Ai\AiPrefillProposalValidator;
use Tabula\Ai\AiPrefillSchemaBuilder;
use Tabula\Ai\AiProposalFeedbackService;
use Tabula\Ai\AiProposalFieldSanitizer;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiQuickCreateProposalValidator;
use Tabula\Ai\AiRowDrillDownProposalValidator;
use Tabula\Ai\AiRowDrillDownResolver;
use Tabula\Ai\AiRowPinProposalValidator;
use Tabula\Ai\AiRowPinResolver;
use Tabula\Ai\AiSavedViewProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiUnitGroundingResolver;
use Tabula\Ai\AiValueHintResolver;
use Tabula\Ai\AiWhatIfHandoffResolver;
use Tabula\Ai\AiWhatIfSimulationEngine;
use Tabula\Ai\AiWhatIfSimulationValidator;
use Tabula\Ai\AiWhatIfSqlCompiler;
use Tabula\Ai\ApprovalDiagnosticBridge;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Evals\AiEvalRunner;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\AiFormulaPreviewEvaluator;
use Tabula\Ai\Formulas\AiFormulaProposalValidator;
use Tabula\Ai\Formulas\SafeFormulaEngine;
use Tabula\Ai\MissingRecordDiagnosticEngine;
use Tabula\Ai\Prompts\AiPromptInterpolator;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptLibraryService;
use Tabula\Ai\TableAiIntentRouter;
use Tabula\Ai\TableAiService;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Ai\TokenBudgets\AiTokenEstimator;
use Tabula\Ai\Triage\AiApprovalPromptThresholdParser;
use Tabula\Ai\Triage\AiApprovalTriageAggregator;
use Tabula\Ai\Triage\AiApprovalTriageValidator;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Alerts\AlertEvaluator;
use Tabula\Alerts\AlertManager;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalSubmissionManager;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Attachments\AttachmentProviderManager;
use Tabula\Attachments\AttachmentScannerManager;
use Tabula\Attachments\AttachmentService;
use Tabula\Attachments\AttachmentStreamResponder;
use Tabula\Attachments\AttachmentThumbnailGenerator;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\Automations\RowTriggers\RowTriggerManager;
use Tabula\Automations\RowTriggers\RowTriggerRecursionGuard;
use Tabula\Charts\ChartDataResolver;
use Tabula\Comments\CommentManager;
use Tabula\Comments\CommentService;
use Tabula\Console\AiEvalCommand;
use Tabula\Console\CheckApprovalSlaCommand;
use Tabula\Console\DiffComponentsCommand;
use Tabula\Console\DoctorCommand;
use Tabula\Console\ExportSchemaCommand;
use Tabula\Console\GenerateFixturesCommand;
use Tabula\Console\GenerateTableCommand;
use Tabula\Console\GenerateTypesCommand;
use Tabula\Console\InspectTableCommand;
use Tabula\Console\InstallCommand;
use Tabula\Console\MakeTableCommand;
use Tabula\Console\MakeTableComponentCommand;
use Tabula\Console\MakeTableViewCommand;
use Tabula\Console\PruneCommand;
use Tabula\Console\RunAlertsCommand;
use Tabula\Console\RunImportIngestionCommand;
use Tabula\Console\RunScheduledExportsCommand;
use Tabula\Console\RunTriggersCommand;
use Tabula\Console\ScanHygieneCommand;
use Tabula\Console\TableDiscoverer;
use Tabula\Contracts\DnsResolver;
use Tabula\DataSources\DataSourceManager;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\StateManager;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\Events\ApprovalStageApproved;
use Tabula\Events\ApprovalStageRejected;
use Tabula\Events\ApprovalStageReturned;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\Pdf\PdfRendererManager;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Feeds\FeedService;
use Tabula\Feeds\FeedTokenManager;
use Tabula\Formulas\FormulaEvaluator;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaSqlCompiler;
use Tabula\FrozenSnapshots\FrozenSnapshotCaptureService;
use Tabula\FrozenSnapshots\FrozenSnapshotDiffService;
use Tabula\FrozenSnapshots\FrozenSnapshotExporter;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\FrozenSnapshots\FrozenSnapshotReader;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\Fx\FxManager;
use Tabula\History\ApplyApprovedRevertListener;
use Tabula\History\ApprovalLifecycleHistoryListener;
use Tabula\History\ChangeHistoryContext;
use Tabula\History\ChangeHistoryManager;
use Tabula\History\ChangeHistoryRecorder;
use Tabula\History\ChangeHistoryRevertService;
use Tabula\History\ChangeHistorySerializer;
use Tabula\History\PointInTimeSnapshotReconstructor;
use Tabula\Hygiene\DuplicateDetector;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Imports\DryRun\ImportDryRunAnalyzer;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\ImportProfileMatcher;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Transforms\ImportTransformPipeline;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Observability\Pulse\TablePerformanceRecorder;
use Tabula\Observability\SlowTableLogger;
use Tabula\Pivot\PivotQueryResolver;
use Tabula\Portals\PartnerPortalGuard;
use Tabula\Portals\PartnerPortalManager;
use Tabula\Portals\PartnerPortalService;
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
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Security\BreakGlass\PiiRevealRateLimiterManager;
use Tabula\Security\BreakGlass\StepUpAuthEvaluator;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\Outbound\NativeDnsResolver;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\PlainRowKeyEncoder;
use Tabula\Security\PolicyResolver;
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

        $this->app->singleton(AiActionCatalogBuilder::class);
        $this->app->singleton(AiActionTokenCodec::class);

        $this->app->singleton(
            CommentManager::class,
            static fn (Container $app): CommentManager => new CommentManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            CommentService::class,
            static fn (Container $app): CommentService => new CommentService(
                $app->make(CommentManager::class),
                $app->make(PolicyResolver::class),
            ),
        );

        $this->app->singleton(
            TableRouteRegistry::class,
            static fn (Container $app): TableRouteRegistry => new TableRouteRegistry(
                router: $app->make('router'),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
                commentService: $app->make(CommentService::class),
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

        $this->app->singleton(AttachmentMimeSniffer::class);
        $this->app->singleton(AttachmentThumbnailGenerator::class);
        $this->app->singleton(
            AttachmentStreamResponder::class,
            static fn (Container $app): AttachmentStreamResponder => new AttachmentStreamResponder(
                $app->make(AttachmentMimeSniffer::class),
            ),
        );
        $this->app->singleton(
            AttachmentProviderManager::class,
            static fn (Container $app): AttachmentProviderManager => new AttachmentProviderManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(
            AttachmentScannerManager::class,
            static fn (Container $app): AttachmentScannerManager => new AttachmentScannerManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(
            AttachmentService::class,
            static fn (Container $app): AttachmentService => new AttachmentService(
                providers: $app->make(AttachmentProviderManager::class),
                scanners: $app->make(AttachmentScannerManager::class),
                sniffer: $app->make(AttachmentMimeSniffer::class),
                thumbnails: $app->make(AttachmentThumbnailGenerator::class),
                responder: $app->make(AttachmentStreamResponder::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
                actorResolver: $app->make(ActorResolver::class),
                rowLocks: $app->make(RowLockManager::class),
            ),
        );

        $this->app->singleton(
            FrozenSnapshotManager::class,
            static fn (Container $app): FrozenSnapshotManager => new FrozenSnapshotManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(FrozenSnapshotSigner::class);
        $this->app->singleton(
            FrozenSnapshotReader::class,
            static fn (Container $app): FrozenSnapshotReader => new FrozenSnapshotReader(
                $app->make(FrozenSnapshotManager::class),
                $app->make(FrozenSnapshotSigner::class),
            ),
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
            ExportGovernanceEvaluator::class,
            static fn (Container $app): ExportGovernanceEvaluator => new ExportGovernanceEvaluator($app->make(PreferenceManager::class)),
        );

        $this->app->singleton(
            ExportQuotaManager::class,
            static fn (Container $app): ExportQuotaManager => new ExportQuotaManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            ExportAuditLogger::class,
            static fn (Container $app): ExportAuditLogger => new ExportAuditLogger($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            ExportApprovalManager::class,
            static fn (Container $app): ExportApprovalManager => new ExportApprovalManager(
                $app->make(ExportStatusManager::class),
                $app->make(ExportQuotaManager::class),
                $app->make(ExportAuditLogger::class),
                $app->make(ExportGovernanceEvaluator::class),
                $app->make(ActorResolver::class),
                $app->make(TableRouteRegistry::class),
                $app->make(TabulaManager::class),
            ),
        );

        $this->app->singleton(
            DeliveryChannelManager::class,
            static fn (Container $app): DeliveryChannelManager => new DeliveryChannelManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            ScheduledExportManager::class,
            static fn (Container $app): ScheduledExportManager => new ScheduledExportManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            AlertManager::class,
            static fn (Container $app): AlertManager => new AlertManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            AlertEvaluator::class,
            static fn (Container $app): AlertEvaluator => new AlertEvaluator(
                $app->make(AlertManager::class),
                $app->make(DeliveryChannelManager::class),
                $app->make(TableQueryEngine::class),
                $app->make(TableRequestValidator::class),
            ),
        );

        $this->app->singleton(ImportTransformValidator::class);
        $this->app->singleton(ImportTransformPipeline::class);

        $this->app->singleton(
            ImportProfileSanitizer::class,
            static fn (Container $app): ImportProfileSanitizer => new ImportProfileSanitizer(
                $app->make(ImportTransformValidator::class),
            ),
        );

        $this->app->singleton(
            ImportProfileMatcher::class,
            static fn (Container $app): ImportProfileMatcher => new ImportProfileMatcher(
                $app->make(ImportProfileSanitizer::class),
            ),
        );

        $this->app->singleton(ImportDryRunAnalyzer::class);

        $this->app->singleton(
            ImportMappingProfileManager::class,
            static fn (Container $app): ImportMappingProfileManager => new ImportMappingProfileManager(
                $app->make(TabulaManager::class),
                $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            ImportMappingProfileResolver::class,
            static fn (Container $app): ImportMappingProfileResolver => new ImportMappingProfileResolver(
                $app->make(ImportMappingProfileManager::class),
                $app->make(ImportProfileMatcher::class),
                $app->make(ImportProfileSanitizer::class),
            ),
        );

        $this->app->singleton(
            ImportIngestionManager::class,
            static fn (Container $app): ImportIngestionManager => new ImportIngestionManager(
                $app->make(TabulaManager::class),
            ),
        );

        $this->app->singleton(
            ImportPreviewService::class,
            static fn (Container $app): ImportPreviewService => new ImportPreviewService(
                actorResolver: $app->make(ActorResolver::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
                profileResolver: $app->make(ImportMappingProfileResolver::class),
                transformPipeline: $app->make(ImportTransformPipeline::class),
                dryRunAnalyzer: $app->make(ImportDryRunAnalyzer::class),
                transformValidator: $app->make(ImportTransformValidator::class),
                profileManager: $app->make(ImportMappingProfileManager::class),
                profileSanitizer: $app->make(ImportProfileSanitizer::class),
            ),
        );

        $this->app->singleton(
            ImportExecutor::class,
            static fn (Container $app): ImportExecutor => new ImportExecutor(
                previewService: $app->make(ImportPreviewService::class),
                actorResolver: $app->make(ActorResolver::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
                transformValidator: $app->make(ImportTransformValidator::class),
                profileSanitizer: $app->make(ImportProfileSanitizer::class),
                profileManager: $app->make(ImportMappingProfileManager::class),
                profileResolver: $app->make(ImportMappingProfileResolver::class),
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
            ChangeHistoryManager::class,
            static fn (Container $app): ChangeHistoryManager => new ChangeHistoryManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(
            ChangeHistoryRecorder::class,
            static fn (Container $app): ChangeHistoryRecorder => new ChangeHistoryRecorder($app->make(ChangeHistoryManager::class)),
        );

        $this->app->singleton(ChangeHistorySerializer::class);

        $this->app->singleton(
            PointInTimeSnapshotReconstructor::class,
            static fn (Container $app): PointInTimeSnapshotReconstructor => new PointInTimeSnapshotReconstructor(
                $app->make(ChangeHistoryManager::class),
                $app->make(ChangeHistoryRecorder::class),
                $app->make(ChangeHistorySerializer::class),
            ),
        );

        $this->app->singleton(
            ChangeHistoryRevertService::class,
            static fn (Container $app): ChangeHistoryRevertService => new ChangeHistoryRevertService(
                $app->make(ChangeHistoryManager::class),
                $app->make(ChangeHistoryRecorder::class),
                $app->make(ChangeHistorySerializer::class),
                $app->make(PointInTimeSnapshotReconstructor::class),
                $app->make(RowKeyEncoderManager::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(RowLockManager::class),
            ),
        );

        $this->app->singleton(
            ApprovalLifecycleHistoryListener::class,
            static fn (Container $app): ApprovalLifecycleHistoryListener => new ApprovalLifecycleHistoryListener(
                $app->make(ChangeHistoryRecorder::class),
            ),
        );

        $this->app->singleton(
            ApplyApprovedRevertListener::class,
            static fn (Container $app): ApplyApprovedRevertListener => new ApplyApprovedRevertListener(
                $app->make(ChangeHistoryRevertService::class),
            ),
        );

        $this->app->singleton(
            AiCompareRowsSettingsResolver::class);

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
                governanceEvaluator: $app->make(ExportGovernanceEvaluator::class),
                quotaManager: $app->make(ExportQuotaManager::class),
                actorResolver: $app->make(ActorResolver::class),
                scheduledExportManager: $app->make(ScheduledExportManager::class),
                alertManager: $app->make(AlertManager::class),
                deliveryChannelManager: $app->make(DeliveryChannelManager::class),
                compareSettingsResolver: $app->make(AiCompareRowsSettingsResolver::class),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
                snapshotManager: $app->make(SnapshotManager::class),
                changeHistorySerializer: $app->make(ChangeHistorySerializer::class),
                commentService: $app->make(CommentService::class),
                attachmentService: $app->make(AttachmentService::class),
                importProfileManager: $app->make(ImportMappingProfileManager::class),
                importProfileSanitizer: $app->make(ImportProfileSanitizer::class),
            ),
        );

        $this->app->singleton(
            FrozenSnapshotCaptureService::class,
            static fn (Container $app): FrozenSnapshotCaptureService => new FrozenSnapshotCaptureService(
                $app->make(FrozenSnapshotManager::class),
                $app->make(FrozenSnapshotSigner::class),
                $app->make(TableQueryEngine::class),
                $app->make(TableRequestValidator::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(ActorResolver::class),
            ),
        );

        $this->app->singleton(
            FrozenSnapshotExporter::class,
            static fn (Container $app): FrozenSnapshotExporter => new FrozenSnapshotExporter(
                $app->make(FrozenSnapshotManager::class),
                $app->make(FrozenSnapshotSigner::class),
                $app->make(FrozenSnapshotReader::class),
                $app->make(ExportManager::class),
                $app->make(ActorResolver::class),
                $app->make(TabulaManager::class),
            ),
        );

        $this->app->singleton(
            FrozenSnapshotDiffService::class,
            static fn (Container $app): FrozenSnapshotDiffService => new FrozenSnapshotDiffService(
                $app->make(FrozenSnapshotManager::class),
                $app->make(FrozenSnapshotSigner::class),
                $app->make(FrozenSnapshotReader::class),
                $app->make(TableQueryEngine::class),
                $app->make(TableRequestValidator::class),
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
            PiiRevealAuditManager::class,
            static fn (Container $app): PiiRevealAuditManager => new PiiRevealAuditManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(
            PiiRevealRateLimiterManager::class,
            static fn (Container $app): PiiRevealRateLimiterManager => new PiiRevealRateLimiterManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(StepUpAuthEvaluator::class);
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

        $this->app->singleton(MergeTokenCodec::class);

        $this->app->singleton(
            MergeRecordsExecutor::class,
            static fn (Container $app): MergeRecordsExecutor => new MergeRecordsExecutor(
                rowKeyEncoders: $app->make(RowKeyEncoderManager::class),
                serializer: $app->make(TablePayloadSerializer::class),
                tokenCodec: $app->make(MergeTokenCodec::class),
                rowLocks: $app->make(RowLockManager::class),
                actorResolver: $app->make(ActorResolver::class),
                preferenceManager: $app->make(PreferenceManager::class),
                approvalEngine: $app->bound(ApprovalEngine::class) ? $app->make(ApprovalEngine::class) : null,
                undoStore: $app->make(UndoTokenStore::class),
                tabula: $app->make(TabulaManager::class),
            ),
        );

        $this->app->singleton(
            AiManager::class,
            static fn (Container $app): AiManager => new AiManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(AiPrefillSchemaBuilder::class);
        $this->app->singleton(AiPrefillProposalValidator::class);
        $this->app->singleton(AiUnitGroundingResolver::class);
        $this->app->singleton(
            AiValueHintResolver::class,
            static fn (Container $app): AiValueHintResolver => new AiValueHintResolver(
                engine: $app->make(TableQueryEngine::class),
                preferenceManager: $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(AiClarificationResolver::class);

        $this->app->singleton(
            AiSchemaSanitizer::class,
            static fn (Container $app): AiSchemaSanitizer => new AiSchemaSanitizer(
                compareSettingsResolver: $app->make(AiCompareRowsSettingsResolver::class),
                prefillSchemaBuilder: $app->make(AiPrefillSchemaBuilder::class),
                unitGroundingResolver: $app->make(AiUnitGroundingResolver::class),
                valueHintResolver: $app->make(AiValueHintResolver::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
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
                $app->make(AiRowDrillDownProposalValidator::class),
                $app->make(AiProposalFieldSanitizer::class),
                $app->make(AiChartProposalValidator::class),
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
                $app->make(ActionDryRunExecutor::class),
                $app->make(AiActionTokenCodec::class),
                $app->make(AiActionResolver::class),
                $app->make(RowLockManager::class),
                $app->make(PreferenceManager::class),
                $app->make(ChangeHistoryRecorder::class),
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
                unitGroundingResolver: $app->make(AiUnitGroundingResolver::class),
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
                $app->make(ConditionalFormattingBridge::class),
                $app->make(AiFormattingProposalValidator::class),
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
            AiHistorySanitizer::class,
            static fn (Container $app): AiHistorySanitizer => new AiHistorySanitizer(
                $app->make(AiQueryProposalValidator::class),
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

        $this->app->singleton(AiModelTierResolver::class);

        $this->app->singleton(
            AiProposalFeedbackService::class,
            static fn (Container $app): AiProposalFeedbackService => new AiProposalFeedbackService(
                preferenceManager: $app->make(PreferenceManager::class),
                actorResolver: $app->make(ActorResolver::class),
            ),
        );

        $this->app->singleton(
            AiImpactPreviewResolver::class,
            static fn (Container $app): AiImpactPreviewResolver => new AiImpactPreviewResolver(
                queryEngine: $app->make(TableQueryEngine::class),
                actorResolver: $app->make(ActorResolver::class),
                preferenceManager: $app->make(PreferenceManager::class),
            ),
        );

        $this->app->singleton(
            TableAiIntentRouter::class,
            static fn (Container $app): TableAiIntentRouter => new TableAiIntentRouter(
                aiManager: $app->make(AiManager::class),
                actionCatalogBuilder: $app->make(AiActionCatalogBuilder::class),
                budgetEnforcer: $app->make(AiTokenBudgetEnforcer::class),
                actorResolver: $app->make(ActorResolver::class),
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
                rowDrillDownResolver: $app->make(AiRowDrillDownResolver::class),
                approvalBridge: $app->make(AiApprovalBridge::class),
                promptThresholdParser: $app->make(AiApprovalPromptThresholdParser::class),
                triageAggregator: $app->make(AiApprovalTriageAggregator::class),
                triageValidator: $app->make(AiApprovalTriageValidator::class),
                triageTokenCodec: $app->make(AiTriageHandoffTokenCodec::class),
                missingRecordEngine: $app->make(MissingRecordDiagnosticEngine::class),
                actionEligibilityEngine: $app->make(ActionEligibilityDiagnosticEngine::class),
                chartProposalValidator: $app->make(AiChartProposalValidator::class),
                chartComposer: $app->make(AiChartComposerService::class),
                budgetEnforcer: $app->make(AiTokenBudgetEnforcer::class),
                clarificationResolver: $app->make(AiClarificationResolver::class),
                impactPreviewResolver: $app->make(AiImpactPreviewResolver::class),
                modelTierResolver: $app->make(AiModelTierResolver::class),
                proposalFeedback: $app->make(AiProposalFeedbackService::class),
                intentRouter: $app->make(TableAiIntentRouter::class),
            ),
        );

        $this->app->singleton(
            AiEvalRunner::class,
            static fn (Container $app): AiEvalRunner => new AiEvalRunner(
                aiService: $app->make(TableAiService::class),
                discoverer: $app->make(TableDiscoverer::class),
                modelTierResolver: $app->make(AiModelTierResolver::class),
            ),
        );

        $this->app->singleton(
            AiCompoundProposalComposer::class,
            static fn (Container $app): AiCompoundProposalComposer => new AiCompoundProposalComposer(
                ai: $app->make(TableAiService::class),
                formattingBridge: $app->make(ConditionalFormattingBridge::class),
                formattingSchemaBuilder: $app->make(AiFormattingSchemaBuilder::class),
                aiManager: $app->make(AiManager::class),
            ),
        );

        $this->app->singleton(DnsResolver::class, NativeDnsResolver::class);
        $this->app->singleton(
            OutboundUrlGuard::class,
            static fn (Container $app): OutboundUrlGuard => new OutboundUrlGuard(
                dnsResolver: $app->make(DnsResolver::class),
            ),
        );

        $this->app->singleton(
            FxManager::class,
            static fn (Container $app): FxManager => new FxManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(PivotQueryResolver::class);
        $this->app->singleton(
            DataSourceManager::class,
            static fn (Container $app): DataSourceManager => new DataSourceManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(
            PdfRendererManager::class,
            static fn (Container $app): PdfRendererManager => new PdfRendererManager(
                tabula: $app->make(TabulaManager::class),
                urlGuard: $app->make(OutboundUrlGuard::class),
            ),
        );
        $this->app->singleton(
            FeedTokenManager::class,
            static fn (Container $app): FeedTokenManager => new FeedTokenManager(
                tabula: $app->make(TabulaManager::class),
                preferenceManager: $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(
            FeedService::class,
            static fn (Container $app): FeedService => new FeedService(
                tokenManager: $app->make(FeedTokenManager::class),
                actorResolver: $app->make(ActorResolver::class),
                requestValidator: $app->make(TableRequestValidator::class),
                queryEngine: $app->make(TableQueryEngine::class),
            ),
        );
        $this->app->singleton(
            PartnerPortalManager::class,
            static fn (Container $app): PartnerPortalManager => new PartnerPortalManager(
                tabula: $app->make(TabulaManager::class),
                preferenceManager: $app->make(PreferenceManager::class),
            ),
        );
        $this->app->singleton(
            PartnerPortalService::class,
            static fn (Container $app): PartnerPortalService => new PartnerPortalService(
                manager: $app->make(PartnerPortalManager::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
                actorResolver: $app->make(ActorResolver::class),
            ),
        );
        $this->app->singleton(
            PartnerPortalGuard::class,
            static fn (Container $app): PartnerPortalGuard => new PartnerPortalGuard(
                manager: $app->make(PartnerPortalManager::class),
                service: $app->make(PartnerPortalService::class),
                routeRegistry: $app->make(TableRouteRegistry::class),
            ),
        );
        $this->app->singleton(
            RowTriggerManager::class,
            static fn (Container $app): RowTriggerManager => new RowTriggerManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(
            RowTriggerEngine::class,
            static fn (Container $app): RowTriggerEngine => new RowTriggerEngine(
                triggerManager: $app->make(RowTriggerManager::class),
                channelManager: $app->make(DeliveryChannelManager::class),
                rowKeyEncoders: $app->make(RowKeyEncoderManager::class),
                approvalEngine: $app->make(ApprovalEngine::class),
            ),
        );
        $this->app->singleton(
            HygieneManager::class,
            static fn (Container $app): HygieneManager => new HygieneManager($app->make(TabulaManager::class)),
        );
        $this->app->singleton(DuplicateDetector::class);
        $this->app->singleton(HygieneScanner::class);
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

            $events->listen(ApprovalChainCompleted::class, static function (ApprovalChainCompleted $event) use ($app): void {
                $app->make(ApplyApprovedRevertListener::class)->handle($event);
                $app->make(ApprovalLifecycleHistoryListener::class)->onChainCompleted($event);
            });
            $events->listen(ApprovalStageApproved::class, static function (ApprovalStageApproved $event) use ($app): void {
                $app->make(ApprovalLifecycleHistoryListener::class)->onStageApproved($event);
            });
            $events->listen(ApprovalStageRejected::class, static function (ApprovalStageRejected $event) use ($app): void {
                $app->make(ApprovalLifecycleHistoryListener::class)->onStageRejected($event);
            });
            $events->listen(ApprovalStageReturned::class, static function (ApprovalStageReturned $event) use ($app): void {
                $app->make(ApprovalLifecycleHistoryListener::class)->onStageReturned($event);
            });
            $events->listen(ApprovalBreakGlassUsed::class, static function (ApprovalBreakGlassUsed $event) use ($app): void {
                $app->make(ApprovalLifecycleHistoryListener::class)->onBreakGlassUsed($event);
            });

            if (class_exists('Laravel\\Octane\\Events\\RequestTerminated')) {
                $events->listen('Laravel\\Octane\\Events\\RequestTerminated', static function (object $event): void {
                    $request = property_exists($event, 'request') && $event->request instanceof Request
                        ? $event->request
                        : null;
                    AiFormattingSchemaBuilder::flushRequestCache($request);
                    AiSchemaSanitizer::flushRequestCache($request);
                    TableAiIntentRouter::flushRequestCache($request);
                    ChangeHistoryContext::flush($request);
                    FrozenSnapshotSigner::flushRequestCache($request);
                    CommentService::flushRequestCache($request);
                    ImportMappingProfileResolver::flushRequestCache($request);
                    DatabaseImportMappingProfileStore::flushRequestCache($request);
                    RowTriggerRecursionGuard::flush($request);
                    TableBuilder::flushRequestCache($request);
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
                GenerateTableCommand::class,
                PruneCommand::class,
                RunScheduledExportsCommand::class,
                RunAlertsCommand::class,
                CheckApprovalSlaCommand::class,
                AiEvalCommand::class,
                RunImportIngestionCommand::class,
                RunTriggersCommand::class,
                ScanHygieneCommand::class,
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

        $offset = count($migrationStubs);

        $governanceStubs = [
            'create_tabula_export_audits_table.php.stub',
            'create_tabula_export_approvals_table.php.stub',
            'create_tabula_export_quota_events_table.php.stub',
        ];
        $governancePublishes = [];

        foreach ($governanceStubs as $index => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $offset + $index);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $governancePublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-governance-migrations'] = $governancePublishes;

        foreach ($governancePublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $offset += count($governanceStubs);

        $automationMigrationStubs = [
            'create_tabula_scheduled_exports_table.php.stub',
            'create_tabula_table_alerts_table.php.stub',
            'create_tabula_alert_runs_table.php.stub',
        ];
        $automationPublishes = [];

        foreach ($automationMigrationStubs as $index => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $offset + $index);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $automationPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-automations-migrations'] = $automationPublishes;

        foreach ($automationPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $offset += count($automationMigrationStubs);

        $customFieldStubs = [
            'create_tabula_custom_fields_table.php.stub',
            'create_tabula_formula_columns_table.php.stub',
        ];
        $customFieldPublishes = [];

        foreach ($customFieldStubs as $idx => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $offset + $idx);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $customFieldPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-custom-fields-migrations'] = $customFieldPublishes;

        foreach ($customFieldPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $offset += count($customFieldStubs);

        $approvalMigrationStubs = [
            'create_tabula_approval_requests_table.php.stub',
            'create_tabula_approval_steps_table.php.stub',
        ];
        $approvalMigrationPublishes = [];

        foreach ($approvalMigrationStubs as $index => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $offset + $index);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $approvalMigrationPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-approvals-migrations'] = $approvalMigrationPublishes;

        foreach ($approvalMigrationPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $offset += count($approvalMigrationStubs);

        $aiPromptStub = 'create_tabula_ai_prompt_templates_table.php.stub';
        $aiPromptFrom = __DIR__."/../database/migrations/{$aiPromptStub}";
        $aiPromptTo = $this->app->databasePath(
            'migrations/'.date('Y_m_d_His', $baseTimestamp + $offset).'_create_tabula_ai_prompt_templates_table.php',
        );
        self::$publishGroups['tabula-ai-prompt-library-migrations'] = [
            $aiPromptFrom => $aiPromptTo,
        ];
        self::$publishes[self::class][$aiPromptFrom] = $aiPromptTo;

        $aiBudgetStub = 'create_tabula_ai_token_usage_table.php.stub';
        $aiBudgetTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 1);
        $aiBudgetTarget = str_replace('.php.stub', '.php', $aiBudgetStub);
        $aiBudgetPublishes = [
            __DIR__."/../database/migrations/{$aiBudgetStub}" => $this->app->databasePath("migrations/{$aiBudgetTimestamp}_{$aiBudgetTarget}"),
        ];
        self::$publishGroups['tabula-ai-token-budgets-migration'] = $aiBudgetPublishes;

        foreach ($aiBudgetPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $changeHistoryStub = 'create_tabula_change_history_table.php.stub';
        $changeHistoryTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 2);
        $changeHistoryTarget = str_replace('.php.stub', '.php', $changeHistoryStub);
        $changeHistoryPublishes = [
            __DIR__."/../database/migrations/{$changeHistoryStub}" => $this->app->databasePath("migrations/{$changeHistoryTimestamp}_{$changeHistoryTarget}"),
        ];
        self::$publishGroups['tabula-change-history-migrations'] = $changeHistoryPublishes;

        foreach ($changeHistoryPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $frozenSnapshotStub = 'create_tabula_frozen_snapshots_table.php.stub';
        $frozenSnapshotTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 3);
        $frozenSnapshotTarget = str_replace('.php.stub', '.php', $frozenSnapshotStub);
        $frozenSnapshotPublishes = [
            __DIR__."/../database/migrations/{$frozenSnapshotStub}" => $this->app->databasePath("migrations/{$frozenSnapshotTimestamp}_{$frozenSnapshotTarget}"),
        ];
        self::$publishGroups['tabula-frozen-snapshots-migrations'] = $frozenSnapshotPublishes;

        foreach ($frozenSnapshotPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $breakGlassStub = 'create_tabula_pii_reveal_audits_table.php.stub';
        $breakGlassTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 4);
        $breakGlassTarget = str_replace('.php.stub', '.php', $breakGlassStub);
        $breakGlassPublishes = [
            __DIR__."/../database/migrations/{$breakGlassStub}" => $this->app->databasePath("migrations/{$breakGlassTimestamp}_{$breakGlassTarget}"),
        ];
        self::$publishGroups['tabula-break-glass-migrations'] = $breakGlassPublishes;

        foreach ($breakGlassPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $commentOffset = $offset + 5;
        $commentMigrationStubs = [
            'create_tabula_comments_table.php.stub',
            'create_tabula_comment_mentions_table.php.stub',
            'create_tabula_comment_reads_table.php.stub',
        ];
        $commentMigrationPublishes = [];

        foreach ($commentMigrationStubs as $index => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $commentOffset + $index);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $commentMigrationPublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-comments-migrations'] = $commentMigrationPublishes;

        foreach ($commentMigrationPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $importProfilesStub = 'create_tabula_import_mapping_profiles_table.php.stub';
        $importProfilesTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 8);
        $importProfilesTarget = str_replace('.php.stub', '.php', $importProfilesStub);
        $importProfilesPublishes = [
            __DIR__."/../database/migrations/{$importProfilesStub}" => $this->app->databasePath("migrations/{$importProfilesTimestamp}_{$importProfilesTarget}"),
        ];
        self::$publishGroups['tabula-import-profiles-migrations'] = $importProfilesPublishes;

        foreach ($importProfilesPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $feedsStub = 'create_tabula_data_feeds_table.php.stub';
        $feedsTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 9);
        $feedsTarget = str_replace('.php.stub', '.php', $feedsStub);
        $feedsPublishes = [
            __DIR__."/../database/migrations/{$feedsStub}" => $this->app->databasePath("migrations/{$feedsTimestamp}_{$feedsTarget}"),
        ];
        self::$publishGroups['tabula-feeds-migrations'] = $feedsPublishes;

        foreach ($feedsPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $portalsStub = 'create_tabula_partner_portals_table.php.stub';
        $portalsTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 10);
        $portalsTarget = str_replace('.php.stub', '.php', $portalsStub);
        $portalsPublishes = [
            __DIR__."/../database/migrations/{$portalsStub}" => $this->app->databasePath("migrations/{$portalsTimestamp}_{$portalsTarget}"),
        ];
        self::$publishGroups['tabula-partner-portals-migrations'] = $portalsPublishes;

        foreach ($portalsPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $triggersStub = 'create_tabula_trigger_runs_table.php.stub';
        $triggersTimestamp = date('Y_m_d_His', $baseTimestamp + $offset + 11);
        $triggersTarget = str_replace('.php.stub', '.php', $triggersStub);
        $triggersPublishes = [
            __DIR__."/../database/migrations/{$triggersStub}" => $this->app->databasePath("migrations/{$triggersTimestamp}_{$triggersTarget}"),
        ];
        self::$publishGroups['tabula-triggers-migrations'] = $triggersPublishes;

        foreach ($triggersPublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $hygieneOffset = $offset + 12;
        $hygieneStubs = [
            'create_tabula_hygiene_issues_table.php.stub',
            'create_tabula_duplicate_clusters_table.php.stub',
        ];
        $hygienePublishes = [];

        foreach ($hygieneStubs as $index => $stub) {
            $timestamp = date('Y_m_d_His', $baseTimestamp + $hygieneOffset + $index);
            $targetFilename = str_replace('.php.stub', '.php', $stub);
            $hygienePublishes[__DIR__."/../database/migrations/{$stub}"] = $this->app->databasePath("migrations/{$timestamp}_{$targetFilename}");
        }

        self::$publishGroups['tabula-hygiene-migrations'] = $hygienePublishes;

        foreach ($hygienePublishes as $from => $to) {
            self::$publishes[self::class][$from] = $to;
        }

        $stubsDest = $this->app->basePath('stubs/tabula');
        self::$publishGroups['tabula-stubs'] = [
            __DIR__.'/../stubs' => $stubsDest,
        ];
        self::$publishes[self::class][__DIR__.'/../stubs'] = $stubsDest;
    }
}
