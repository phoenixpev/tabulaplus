<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Routing\ScopedTableResolver;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\UnauthorizedMessageResolver;

/**
 * Dispatches signed tb_sc_... scoped sub-table and TableModalAction requests through standard table controllers.
 */
final class TableSubTableController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly ScopedTableResolver $resolver,
        private readonly TableGetController $getController,
        private readonly TableSetController $setController,
        private readonly TableActionController $actionController,
        private readonly TableExportController $exportController,
        private readonly TableImportController $importController,
        private readonly TableFilterOptionsController $filterOptionsController,
        private readonly TableRowDetailController $rowDetailController,
        private readonly ?TableLockController $lockController = null,
        private readonly ?TableTreeChildrenController $treeChildrenController = null,
        private readonly ?TableAiController $aiController = null,
        private readonly ?TableAiCompoundController $aiCompoundController = null,
        private readonly ?TableChangeHistoryController $changeHistoryController = null,
        private readonly ?TableFrozenSnapshotController $frozenSnapshotController = null,
        private readonly ?TableRevealController $revealController = null,
        private readonly ?TableCommentsController $commentsController = null,
        private readonly ?TableAttachmentController $attachmentController = null,
        private readonly ?TableImportProfileController $importProfileController = null,
        private readonly ?TableHygieneController $hygieneController = null,
    ) {}

    public function get(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->getController->handleForTable($table, $request));
    }

    public function set(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->setController->handleForTable($table, $request));
    }

    public function action(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->actionController->handleStoreForTable($table, $request));
    }

    public function actionPreview(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->actionController->handlePreviewForTable($table, $request));
    }

    public function actionModal(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->actionController->handleModalPropsForTable($table, $request));
    }

    public function actionStatus(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->actionController->handleStatusForTable($table, $request));
    }

    public function export(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->exportController->handleStoreForTable($table, $request));
    }

    public function exportDownload(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->exportController->handleDownloadForTable($table, $request),
            checkContract: false,
        );
    }

    public function exportStatus(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->exportController->handleStatusForTable($table, $request));
    }

    public function exportApprove(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->exportController->handleApproveForTable($table, $request));
    }

    public function exportReject(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->exportController->handleRejectForTable($table, $request));
    }

    public function importTemplate(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->importController->handleTemplateForTable($table, $request),
            checkContract: false,
        );
    }

    public function importPreview(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->importController->handlePreviewForTable($table, $request));
    }

    public function importErrors(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->importController->handleErrorsForTable($table, $request),
            checkContract: false,
        );
    }

    public function import(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->importController->handleStoreForTable($table, $request));
    }

    public function importStatus(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->importController->handleStatusForTable($table, $request));
    }

    public function scopedImportProfilesIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveImportProfileController()->handleIndexForTable($table, $request),
        );
    }

    public function scopedImportProfilesStore(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveImportProfileController()->handleStoreForTable($table, $request),
        );
    }

    public function scopedImportProfilesUpdate(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveImportProfileController()->handleUpdateForTable($table, $request),
        );
    }

    public function scopedImportProfilesDestroy(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveImportProfileController()->handleDestroyForTable($table, $request),
        );
    }

    public function filterOptions(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->filterOptionsController->handleForTable($table, $request));
    }

    public function rowDetails(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->rowDetailController->handleForTable($table, $request));
    }

    public function rowHistory(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->resolveChangeHistoryController()->handleIndexForTable($table, $request));
    }

    public function rowHistorySnapshot(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): JsonResponse => $this->resolveChangeHistoryController()->handleSnapshotForTable($table, $request));
    }

    public function rowHistoryRevert(Request $request): Response
    {
        return $this->dispatch($request, fn (AbstractTable $table): Response => $this->resolveChangeHistoryController()->handleRevertForTable($table, $request));
    }

    public function commentsIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveCommentsController()->handleIndexForTable($table, $request),
        );
    }

    public function commentsMentions(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveCommentsController()->handleMentionsForTable($table, $request),
        );
    }

    public function treeChildren(Request $request): Response
    {
        return $this->dispatch(
            $request,
            function (AbstractTable $table) use ($request): JsonResponse {
                $controller = $this->treeChildrenController ?? app(TableTreeChildrenController::class);

                return $controller->handleForTable($table, $request);
            },
        );
    }

    public function reveal(Request $request): Response
    {
        return $this->dispatchReveal(
            $request,
            fn (AbstractTable $table): Response => $this->resolveRevealController()->handleRevealForTable($table, $request),
        );
    }

    public function revealCopy(Request $request): Response
    {
        return $this->dispatchReveal(
            $request,
            fn (AbstractTable $table): Response => $this->resolveRevealController()->handleCopyForTable($table, $request),
        );
    }

    /**
     * @param  callable(AbstractTable<mixed>): Response  $handler
     */
    private function dispatchReveal(Request $request, callable $handler): Response
    {
        try {
            $response = $this->dispatch($request, $handler);
        } catch (AuthorizationException $e) {
            $response = response()->json([
                'message' => UnauthorizedMessageResolver::resolve($request, 'reveal sensitive values', $e),
                'code' => 'unauthorized',
            ], 403);
        } catch (NotFoundHttpException) {
            $response = response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
                'code' => 'not_found',
            ], 404);
        }

        return TableRevealController::applyNoStoreHeaders($response);
    }

    public function lockRelease(Request $request): Response
    {
        return $this->dispatch(
            $request,
            function (AbstractTable $table) use ($request): JsonResponse {
                $controller = $this->lockController ?? app(TableLockController::class);

                return $controller->handleReleaseForTable($table, $request);
            },
            checkContract: false,
        );
    }

    public function attachmentsIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveAttachmentController()->handleIndexForTable($table, $request),
        );
    }

    public function attachmentPreview(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveAttachmentController()->handlePreviewForTable($table, $request),
            checkContract: false,
        );
    }

    public function attachmentDownload(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveAttachmentController()->handleDownloadForTable($table, $request),
            checkContract: false,
        );
    }

    public function attachmentUpload(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveAttachmentController()->handleUploadForTable($table, $request),
        );
    }

    public function attachmentDelete(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveAttachmentController()->handleDeleteForTable($table, $request),
        );
    }

    public function aiRoute(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleRouteForTable($table, $request),
        );
    }

    public function aiQuery(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleQueryForTable($table, $request),
        );
    }

    public function aiCompound(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiCompoundController()->handleComposeForTable($table, $request),
        );
    }

    public function aiChartResolve(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleResolveChartForTable($table, $request),
        );
    }

    public function aiSummarize(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleSummarizeForTable($table, $request),
        );
    }

    public function aiImportAssist(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleImportAssistForTable($table, $request),
        );
    }

    public function aiActionPropose(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleProposeActionForTable($table, $request),
        );
    }

    public function aiActionItems(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleActionItemsForTable($table, $request),
        );
    }

    public function aiBatchEdits(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleBatchEditsForTable($table, $request),
        );
    }

    public function aiConditionalFormatting(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleConditionalFormattingForTable($table, $request),
        );
    }

    public function aiFormula(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleFormulaForTable($table, $request),
        );
    }

    public function aiSavedViews(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleSavedViewsForTable($table, $request),
        );
    }

    public function aiQuickCreate(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleQuickCreateForTable($table, $request),
        );
    }

    public function aiInvestigate(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleInvestigateForTable($table, $request),
        );
    }

    public function aiWhatIf(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleWhatIfForTable($table, $request),
        );
    }

    public function aiImpactPreview(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleImpactPreviewForTable($table, $request),
        );
    }

    public function aiApprovalTriage(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleApprovalTriageForTable($table, $request),
        );
    }

    public function aiDiagnose(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleDiagnoseForTable($table, $request),
        );
    }

    public function aiPromptsIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleListPromptsForTable($table, $request),
        );
    }

    public function aiPromptsStore(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleStorePromptForTable($table, $request),
        );
    }

    public function aiPromptsUpdate(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleUpdatePromptForTable($table, $request),
        );
    }

    public function aiPromptsDestroy(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleDestroyPromptForTable($table, $request),
        );
    }

    public function aiFeedback(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveAiController()->handleFeedbackForTable($table, $request),
        );
    }

    public function frozenSnapshotsIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleIndexForTable($table, $request),
        );
    }

    public function frozenSnapshotsStore(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleStoreForTable($table, $request),
        );
    }

    public function frozenSnapshotsShow(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleShowForTable($table, $request),
        );
    }

    public function frozenSnapshotsStatus(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleStatusForTable($table, $request),
        );
    }

    public function frozenSnapshotsSignOff(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleSignOffForTable($table, $request),
        );
    }

    public function frozenSnapshotsExport(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): Response => $this->resolveFrozenSnapshotController()->handleExportForTable($table, $request),
        );
    }

    public function frozenSnapshotsDiff(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleDiffForTable($table, $request),
        );
    }

    public function frozenSnapshotsDestroy(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveFrozenSnapshotController()->handleDestroyForTable($table, $request),
        );
    }

    public function hygieneIndex(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveHygieneController()->handleIndexForTable($table, $request),
        );
    }

    public function hygieneScan(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveHygieneController()->handleScanForTable($table, $request),
        );
    }

    public function hygieneScanStatus(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveHygieneController()->handleScanStatusForTable($table, $request),
        );
    }

    public function hygieneDuplicatesDismiss(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveHygieneController()->handleDismissDuplicateForTable($table, $request),
        );
    }

    public function hygieneDuplicatesRestore(Request $request): Response
    {
        return $this->dispatch(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->resolveHygieneController()->handleRestoreDuplicateForTable($table, $request),
        );
    }

    private function resolveAiController(): TableAiController
    {
        return $this->aiController ?? Container::getInstance()->make(TableAiController::class);
    }

    private function resolveAiCompoundController(): TableAiCompoundController
    {
        return $this->aiCompoundController ?? Container::getInstance()->make(TableAiCompoundController::class);
    }

    private function resolveChangeHistoryController(): TableChangeHistoryController
    {
        return $this->changeHistoryController ?? Container::getInstance()->make(TableChangeHistoryController::class);
    }

    private function resolveFrozenSnapshotController(): TableFrozenSnapshotController
    {
        return $this->frozenSnapshotController ?? Container::getInstance()->make(TableFrozenSnapshotController::class);
    }

    private function resolveRevealController(): TableRevealController
    {
        return $this->revealController ?? Container::getInstance()->make(TableRevealController::class);
    }

    private function resolveCommentsController(): TableCommentsController
    {
        return $this->commentsController ?? Container::getInstance()->make(TableCommentsController::class);
    }

    private function resolveAttachmentController(): TableAttachmentController
    {
        return $this->attachmentController ?? Container::getInstance()->make(TableAttachmentController::class);
    }

    private function resolveImportProfileController(): TableImportProfileController
    {
        return $this->importProfileController ?? Container::getInstance()->make(TableImportProfileController::class);
    }

    private function resolveHygieneController(): TableHygieneController
    {
        return $this->hygieneController ?? Container::getInstance()->make(TableHygieneController::class);
    }

    /**
     * @param  callable(AbstractTable<mixed>): Response  $handler
     */
    private function dispatch(Request $request, callable $handler, bool $checkContract = true): Response
    {
        if ($checkContract) {
            $mismatch = $this->registry->contractMismatchResponse($request);

            if ($mismatch !== null) {
                return $mismatch;
            }
        }

        try {
            [, $table] = $this->resolver->resolve($request);
        } catch (InvalidScopeTokenException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'invalid_scope_token',
            ], 403);
        }

        return $handler($table);
    }
}
