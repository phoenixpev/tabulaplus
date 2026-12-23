<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteGroup;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Http\Controllers\TableActionController;
use Tabula\Http\Controllers\TableAiCompoundController;
use Tabula\Http\Controllers\TableAiController;
use Tabula\Http\Controllers\TableAttachmentController;
use Tabula\Http\Controllers\TableChangeHistoryController;
use Tabula\Http\Controllers\TableCommentsController;
use Tabula\Http\Controllers\TableEmbedController;
use Tabula\Http\Controllers\TableExportController;
use Tabula\Http\Controllers\TableFeedController;
use Tabula\Http\Controllers\TableFilterOptionsController;
use Tabula\Http\Controllers\TableFrozenSnapshotController;
use Tabula\Http\Controllers\TableGetController;
use Tabula\Http\Controllers\TableHygieneController;
use Tabula\Http\Controllers\TableImportController;
use Tabula\Http\Controllers\TableImportProfileController;
use Tabula\Http\Controllers\TableLockController;
use Tabula\Http\Controllers\TablePageController;
use Tabula\Http\Controllers\TablePortalAdminController;
use Tabula\Http\Controllers\TablePortalController;
use Tabula\Http\Controllers\TableRevealController;
use Tabula\Http\Controllers\TableRowDetailController;
use Tabula\Http\Controllers\TableSetController;
use Tabula\Http\Controllers\TableSubTableController;
use Tabula\Http\Controllers\TableTreeChildrenController;
use Tabula\Query\TablePrefill;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Fluent route builder returned by Route::table() supporting Mode A (API-only) and Mode B (Inertia page + data).
 */
final class PendingTableRoute
{
    private ?string $namePrefix = null;

    /** @var list<string> */
    private array $middleware = [];

    /** @var array<string, list<string>> */
    private array $endpointMiddleware = [];

    /** @var list<string>|null */
    private ?array $only = null;

    /** @var list<string> */
    private array $except = [];

    /** @var array<string, string> */
    private array $wheres = [];

    private ?string $domain = null;

    private bool $scopeBindings = false;

    private bool $hasPage = false;

    private ?string $inertiaComponent = null;

    private ?Closure $pageProps = null;

    private ?string $inertiaPropKey = null;

    private TablePrefill|Closure|null $prefill = null;

    private bool $withAttachmentsCalled = false;

    private bool $withAttachmentUpload = true;

    private bool $withAttachmentDelete = true;

    private bool $withoutAttachmentsCalled = false;

    private bool $hasPortalPage = false;

    private ?string $portalInertiaComponent = null;

    private ?Closure $portalPageProps = null;

    private ?string $portalInertiaPropKey = null;

    private bool $withoutFeedsCalled = false;

    private bool $withoutPortalsCalled = false;

    private bool $withoutHygieneCalled = false;

    private bool $registered = false;

    /** @var array<int, array<string, mixed>> */
    private array $capturedGroupStack;

    /** @var array<string, mixed> */
    private array $capturedLastGroup;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        private readonly Router $router,
        private readonly TableRouteRegistry $registry,
        private readonly string $uri,
        private readonly string $tableClass,
    ) {
        $this->capturedGroupStack = $router->getGroupStack();
        $this->capturedLastGroup = $router->hasGroupStack()
            ? (array) array_last($this->capturedGroupStack)
            : [];
    }

    public function __destruct()
    {
        if (! $this->registered) {
            $this->register();
        }
    }

    public function name(string $prefix): self
    {
        $this->namePrefix = $prefix;

        return $this;
    }

    /**
     * @param  list<string>|string  $middleware
     */
    public function middleware(array|string $middleware): self
    {
        $items = is_array($middleware) ? $middleware : [$middleware];
        $this->middleware = array_values(array_merge($this->middleware, $items));

        return $this;
    }

    /**
     * @param  list<string>|string  $middleware
     */
    public function endpointMiddleware(string $endpoint, array|string $middleware): self
    {
        $items = is_array($middleware) ? $middleware : [$middleware];
        $existing = $this->endpointMiddleware[$endpoint] ?? [];
        $this->endpointMiddleware[$endpoint] = array_values(array_merge($existing, $items));

        return $this;
    }

    /**
     * @param  list<string>  $endpoints
     */
    public function only(array $endpoints): self
    {
        $this->only = array_values($endpoints);

        return $this;
    }

    /**
     * @param  list<string>  $endpoints
     */
    public function except(array $endpoints): self
    {
        $this->except = array_values(array_unique(array_merge($this->except, $endpoints)));

        return $this;
    }

    /**
     * @param  array<string, string>|string  $name
     */
    public function where(array|string $name, ?string $expression = null): self
    {
        if (is_array($name)) {
            $this->wheres = array_merge($this->wheres, $name);

            return $this;
        }

        if ($expression !== null) {
            $this->wheres[$name] = $expression;
        }

        return $this;
    }

    public function domain(?string $domain): self
    {
        $this->domain = $domain;

        return $this;
    }

    public function scopeBindings(bool $enabled = true): self
    {
        $this->scopeBindings = $enabled;

        return $this;
    }

    public function withPage(string $component, ?Closure $props = null, ?string $propKey = null): self
    {
        $this->hasPage = true;
        $this->inertiaComponent = $component;
        $this->pageProps = $props;
        $this->inertiaPropKey = $propKey;

        return $this;
    }

    public function withPortalPage(string $component, ?Closure $props = null, ?string $propKey = null): self
    {
        $this->hasPortalPage = true;
        $this->portalInertiaComponent = $component;
        $this->portalPageProps = $props;
        $this->portalInertiaPropKey = $propKey;

        return $this;
    }

    public function prefill(TablePrefill|Closure $prefill): self
    {
        $this->prefill = $prefill;

        return $this;
    }

    public function withoutSet(): self
    {
        return $this->except(['set']);
    }

    public function withoutActions(): self
    {
        return $this->except(['action']);
    }

    public function withoutExports(): self
    {
        return $this->except(['export']);
    }

    public function withoutImports(): self
    {
        return $this->except(['import']);
    }

    public function withoutAi(): self
    {
        return $this->except(['ai']);
    }

    public function withoutChangeHistory(): self
    {
        return $this->except(['history']);
    }

    public function withoutFrozenSnapshots(): self
    {
        return $this->except(['frozen_snapshots']);
    }

    public function withoutReveal(): self
    {
        return $this->except(['reveal']);
    }

    public function withoutComments(): self
    {
        return $this->except(['comments']);
    }

    public function withAttachments(bool $upload = true, bool $delete = true): self
    {
        $this->withAttachmentsCalled = true;
        $this->withAttachmentUpload = $upload;
        $this->withAttachmentDelete = $delete;
        $this->withoutAttachmentsCalled = false;

        return $this;
    }

    public function withoutAttachments(): self
    {
        $this->withoutAttachmentsCalled = true;

        return $this->except(['attachments']);
    }

    public function withoutFeeds(): self
    {
        $this->withoutFeedsCalled = true;

        return $this->except(['feeds']);
    }

    public function withoutPortals(): self
    {
        $this->withoutPortalsCalled = true;

        return $this->except(['portals', 'portal']);
    }

    public function withoutHygiene(): self
    {
        $this->withoutHygieneCalled = true;

        return $this->except(['hygiene']);
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($this->tableClass);
        $tableConfig = $table->resolveConfig();
        $getThrottle = $tableConfig->resolveGuardrails()->getThrottle();
        $aiThrottle = $tableConfig->getAiConfig()?->getThrottle();
        $intentRoutingEnabled = $tableConfig->getAiConfig()?->allowsIntentRouting() ?? false;
        $localName = $this->namePrefix !== null && $this->namePrefix !== ''
            ? rtrim($this->namePrefix, '.')
            : 'tables.'.$table->name();

        $baseUri = trim($this->uri, '/');
        $dataUri = $baseUri === '' ? 'data' : "{$baseUri}/data";
        $embedUri = $baseUri === '' ? 'embed' : "{$baseUri}/embed";
        $setUri = $baseUri === '' ? 'set' : "{$baseUri}/set";
        $lockReleaseUri = $baseUri === '' ? 'lock/release' : "{$baseUri}/lock/release";
        $actionUri = $baseUri === '' ? 'action' : "{$baseUri}/action";
        $actionPreviewUri = "{$actionUri}/preview";
        $actionModalUri = "{$actionUri}/{action}/modal";
        $actionStatusUri = "{$actionUri}/{batchId}";
        $exportUri = $baseUri === '' ? 'export' : "{$baseUri}/export";
        $exportDownloadUri = "{$exportUri}/{exportId}/download";
        $exportStatusUri = "{$exportUri}/{exportId}";
        $exportApproveUri = "{$exportUri}/{exportId}/approve";
        $exportRejectUri = "{$exportUri}/{exportId}/reject";
        $importUri = $baseUri === '' ? 'import' : "{$baseUri}/import";
        $importTemplateUri = "{$importUri}/template";
        $importPreviewUri = "{$importUri}/preview";
        $importProfilesUri = "{$importUri}/profiles";
        $importProfileItemUri = "{$importProfilesUri}/{profileId}";
        $importErrorsUri = "{$importUri}/{importId}/errors";
        $importStatusUri = "{$importUri}/{importId}";
        $filterOptionsUri = $baseUri === '' ? 'filters/{filter}/options' : "{$baseUri}/filters/{filter}/options";
        $rowDetailsUri = $baseUri === '' ? 'row/{rowKey}/details' : "{$baseUri}/row/{rowKey}/details";
        $rowHistoryUri = $baseUri === '' ? 'row/{rowKey}/history' : "{$baseUri}/row/{rowKey}/history";
        $rowHistorySnapshotUri = "{$rowHistoryUri}/snapshot";
        $rowHistoryRevertUri = "{$rowHistoryUri}/revert";
        $commentsIndexUri = $baseUri === '' ? 'row/{rowKey}/comments' : "{$baseUri}/row/{rowKey}/comments";
        $commentsMentionsUri = $baseUri === '' ? 'comments/mentions' : "{$baseUri}/comments/mentions";
        $treeChildrenUri = $baseUri === '' ? 'tree/{rowKey}/children' : "{$baseUri}/tree/{rowKey}/children";
        $revealUri = $baseUri === '' ? 'reveal' : "{$baseUri}/reveal";
        $revealCopyUri = "{$revealUri}/copy";
        $attachmentsRowColUri = $baseUri === '' ? 'attachments/{rowKey}/{column}' : "{$baseUri}/attachments/{rowKey}/{column}";
        $attachmentsItemUri = "{$attachmentsRowColUri}/{attachmentId}";
        $attachmentsPreviewUri = "{$attachmentsItemUri}/preview";
        $attachmentsDownloadUri = "{$attachmentsItemUri}/download";
        $aiRouteUri = $baseUri === '' ? 'ai/route' : "{$baseUri}/ai/route";
        $aiQueryUri = $baseUri === '' ? 'ai/query' : "{$baseUri}/ai/query";
        $aiCompoundUri = $baseUri === '' ? 'ai/compound' : "{$baseUri}/ai/compound";
        $aiChartResolveUri = $baseUri === '' ? 'ai/chart-resolve' : "{$baseUri}/ai/chart-resolve";
        $aiSummarizeUri = $baseUri === '' ? 'ai/summarize' : "{$baseUri}/ai/summarize";
        $aiImportAssistUri = $baseUri === '' ? 'ai/import-assist' : "{$baseUri}/ai/import-assist";
        $aiActionProposeUri = $baseUri === '' ? 'ai/action/propose' : "{$baseUri}/ai/action/propose";
        $aiActionItemsUri = $baseUri === '' ? 'ai/action/items' : "{$baseUri}/ai/action/items";
        $aiBatchEditsUri = $baseUri === '' ? 'ai/batch-edits' : "{$baseUri}/ai/batch-edits";
        $aiConditionalFormattingUri = $baseUri === '' ? 'ai/conditional-formatting' : "{$baseUri}/ai/conditional-formatting";
        $aiFormulaUri = $baseUri === '' ? 'ai/formula' : "{$baseUri}/ai/formula";
        $aiSavedViewsUri = $baseUri === '' ? 'ai/saved-views' : "{$baseUri}/ai/saved-views";
        $aiQuickCreateUri = $baseUri === '' ? 'ai/quick-create' : "{$baseUri}/ai/quick-create";
        $aiInvestigateUri = $baseUri === '' ? 'ai/investigate' : "{$baseUri}/ai/investigate";
        $aiWhatIfUri = $baseUri === '' ? 'ai/what-if' : "{$baseUri}/ai/what-if";
        $aiImpactPreviewUri = $baseUri === '' ? 'ai/impact-preview' : "{$baseUri}/ai/impact-preview";
        $aiApprovalTriageUri = $baseUri === '' ? 'ai/approval-triage' : "{$baseUri}/ai/approval-triage";
        $aiDiagnoseUri = $baseUri === '' ? 'ai/diagnose' : "{$baseUri}/ai/diagnose";
        $aiPromptsUri = $baseUri === '' ? 'ai/prompts' : "{$baseUri}/ai/prompts";
        $aiPromptItemUri = "{$aiPromptsUri}/{promptId}";
        $aiFeedbackUri = $baseUri === '' ? 'ai/feedback' : "{$baseUri}/ai/feedback";
        $frozenSnapshotsUri = $baseUri === '' ? 'frozen-snapshots' : "{$baseUri}/frozen-snapshots";
        $frozenSnapshotItemUri = "{$frozenSnapshotsUri}/{snapshotId}";
        $frozenSnapshotStatusUri = "{$frozenSnapshotItemUri}/status";
        $frozenSnapshotSignOffUri = "{$frozenSnapshotItemUri}/sign-off";
        $frozenSnapshotExportUri = "{$frozenSnapshotItemUri}/export";
        $frozenSnapshotDiffUri = "{$frozenSnapshotItemUri}/diff";
        $feedsUri = $baseUri === '' ? 'feeds' : "{$baseUri}/feeds";
        $feedItemUri = "{$feedsUri}/{feedId}";
        $feedShowUri = "{$feedsUri}/{feedToken}.{format}";
        $portalsUri = $baseUri === '' ? 'portals' : "{$baseUri}/portals";
        $portalAdminItemUri = "{$portalsUri}/{portalId}";
        $portalUri = $baseUri === '' ? 'portal/{portalToken}' : "{$baseUri}/portal/{portalToken}";
        $portalOtpRequestUri = "{$portalUri}/otp/request";
        $portalOtpVerifyUri = "{$portalUri}/otp/verify";
        $portalLogoutUri = "{$portalUri}/logout";
        $portalDataUri = "{$portalUri}/data";
        $portalSetUri = "{$portalUri}/set";
        $portalActionUri = "{$portalUri}/action";
        $portalActionModalUri = "{$portalActionUri}/{action}/modal";
        $portalCommentsUri = "{$portalUri}/row/{rowKey}/comments";
        $portalAttachmentsRowColUri = "{$portalUri}/attachments/{rowKey}/{column}";
        $portalAttachmentsItemUri = "{$portalAttachmentsRowColUri}/{attachmentId}";
        $portalAttachmentsPreviewUri = "{$portalAttachmentsItemUri}/preview";
        $portalAttachmentsDownloadUri = "{$portalAttachmentsItemUri}/download";
        $portalExportUri = "{$portalUri}/export";
        $hygieneUri = $baseUri === '' ? 'hygiene' : "{$baseUri}/hygiene";
        $hygieneScanUri = "{$hygieneUri}/scan";
        $hygieneScanStatusUri = "{$hygieneScanUri}/{scanId}";
        $hygieneDuplicateDismissUri = "{$hygieneUri}/duplicates/{clusterKey}/dismiss";
        $scopedUri = $baseUri === '' ? 'scoped/{scope}' : "{$baseUri}/scoped/{scope}";

        $enabled = $this->resolveEnabledEndpoints($table, $tableConfig);
        $ownAttributes = $this->buildOwnGroupAttributes($localName);

        $groupAttributes = $this->router->getGroupStack() === $this->capturedGroupStack || $this->capturedLastGroup === []
            ? $ownAttributes
            : RouteGroup::merge($ownAttributes, $this->capturedLastGroup);

        $endpoints = [];

        $this->router->group($groupAttributes, function () use (
            $enabled,
            $baseUri,
            $dataUri,
            $embedUri,
            $setUri,
            $lockReleaseUri,
            $actionUri,
            $actionPreviewUri,
            $actionModalUri,
            $actionStatusUri,
            $exportUri,
            $exportDownloadUri,
            $exportStatusUri,
            $exportApproveUri,
            $exportRejectUri,
            $importUri,
            $importTemplateUri,
            $importPreviewUri,
            $importProfilesUri,
            $importProfileItemUri,
            $importErrorsUri,
            $importStatusUri,
            $filterOptionsUri,
            $rowDetailsUri,
            $rowHistoryUri,
            $rowHistorySnapshotUri,
            $rowHistoryRevertUri,
            $commentsIndexUri,
            $commentsMentionsUri,
            $treeChildrenUri,
            $revealUri,
            $revealCopyUri,
            $attachmentsRowColUri,
            $attachmentsPreviewUri,
            $attachmentsDownloadUri,
            $attachmentsItemUri,
            $aiRouteUri,
            $aiQueryUri,
            $aiCompoundUri,
            $aiChartResolveUri,
            $aiSummarizeUri,
            $aiImportAssistUri,
            $aiActionProposeUri,
            $aiActionItemsUri,
            $aiBatchEditsUri,
            $aiConditionalFormattingUri,
            $aiFormulaUri,
            $aiSavedViewsUri,
            $aiQuickCreateUri,
            $aiInvestigateUri,
            $aiWhatIfUri,
            $aiImpactPreviewUri,
            $aiApprovalTriageUri,
            $aiDiagnoseUri,
            $aiPromptsUri,
            $aiPromptItemUri,
            $aiFeedbackUri,
            $frozenSnapshotsUri,
            $frozenSnapshotItemUri,
            $frozenSnapshotStatusUri,
            $frozenSnapshotSignOffUri,
            $frozenSnapshotExportUri,
            $frozenSnapshotDiffUri,
            $feedsUri,
            $feedItemUri,
            $feedShowUri,
            $portalsUri,
            $portalAdminItemUri,
            $portalUri,
            $portalOtpRequestUri,
            $portalOtpVerifyUri,
            $portalLogoutUri,
            $portalDataUri,
            $portalSetUri,
            $portalActionUri,
            $portalActionModalUri,
            $portalCommentsUri,
            $portalAttachmentsRowColUri,
            $portalAttachmentsItemUri,
            $portalAttachmentsPreviewUri,
            $portalAttachmentsDownloadUri,
            $portalExportUri,
            $hygieneUri,
            $hygieneScanUri,
            $hygieneScanStatusUri,
            $hygieneDuplicateDismissUri,
            $scopedUri,
            $getThrottle,
            $aiThrottle,
            $intentRoutingEnabled,
            &$endpoints,
        ): void {
            if ($enabled['page']) {
                $pageRoute = $this->router->get($baseUri, TablePageController::class)->name('page');
                $this->applyRouteOptions($pageRoute, 'page', $getThrottle);
                $endpoints['page'] = (string) $pageRoute->getName();
            }

            if ($enabled['get']) {
                $getUri = $this->hasPage ? $dataUri : $baseUri;
                $getRoute = $this->router->get($getUri, TableGetController::class)->name('get');
                $this->applyRouteOptions($getRoute, 'get', $getThrottle);
                $endpoints['get'] = (string) $getRoute->getName();
            }

            if ($enabled['embed']) {
                $embedRoute = $this->router->get($embedUri, TableEmbedController::class)->name('embed');
                $this->applyRouteOptions($embedRoute, 'embed', $getThrottle);
                $endpoints['embed'] = (string) $embedRoute->getName();
            }

            if ($enabled['set']) {
                $setRoute = $this->router->post($setUri, TableSetController::class)->name('set');
                $this->applyRouteOptions($setRoute, 'set', $getThrottle);
                $endpoints['set'] = (string) $setRoute->getName();
            }

            if ($enabled['lock.release']) {
                $lockReleaseRoute = $this->router->post($lockReleaseUri, [TableLockController::class, 'release'])->name('lock.release');
                $this->withoutCsrfMiddleware($lockReleaseRoute);
                $this->applyRouteOptions($lockReleaseRoute, 'lock.release', $getThrottle);
                $endpoints['lock.release'] = (string) $lockReleaseRoute->getName();
            }

            if ($enabled['action']) {
                $actionRoute = $this->router->post($actionUri, [TableActionController::class, 'store'])->name('action');
                $this->applyRouteOptions($actionRoute, 'action', $getThrottle);
                $endpoints['action'] = (string) $actionRoute->getName();
            }

            if ($enabled['action.preview']) {
                $actionPreviewRoute = $this->router->post($actionPreviewUri, [TableActionController::class, 'preview'])->name('action.preview');
                $this->applyRouteOptions($actionPreviewRoute, 'action.preview', $getThrottle);
                $endpoints['action.preview'] = (string) $actionPreviewRoute->getName();
            }

            if ($enabled['action.modal']) {
                $modalRoute = $this->router->get($actionModalUri, [TableActionController::class, 'modalProps'])->name('action.modal');
                $this->applyRouteOptions($modalRoute, 'action.modal', $getThrottle);
                $endpoints['action.modal'] = (string) $modalRoute->getName();
            }

            if ($enabled['action.status']) {
                $statusRoute = $this->router->get($actionStatusUri, [TableActionController::class, 'status'])->name('action.status');
                $this->applyRouteOptions($statusRoute, 'action.status', $getThrottle);
                $endpoints['action.status'] = (string) $statusRoute->getName();
            }

            if ($enabled['export']) {
                $exportRoute = $this->router->post($exportUri, [TableExportController::class, 'store'])->name('export');
                $this->applyRouteOptions($exportRoute, 'export', $getThrottle);
                $endpoints['export'] = (string) $exportRoute->getName();
            }

            if ($enabled['export.download']) {
                $exportDownloadRoute = $this->router->get($exportDownloadUri, [TableExportController::class, 'download'])->name('export.download');
                $this->applyRouteOptions($exportDownloadRoute, 'export.download', $getThrottle);
                $endpoints['export.download'] = (string) $exportDownloadRoute->getName();
            }

            if ($enabled['export.status']) {
                $exportStatusRoute = $this->router->get($exportStatusUri, [TableExportController::class, 'status'])->name('export.status');
                $this->applyRouteOptions($exportStatusRoute, 'export.status', $getThrottle);
                $endpoints['export.status'] = (string) $exportStatusRoute->getName();
            }

            if ($enabled['export.approve']) {
                $exportApproveRoute = $this->router->post($exportApproveUri, [TableExportController::class, 'approve'])->name('export.approve');
                $this->applyRouteOptions($exportApproveRoute, 'export.approve', $getThrottle);
                $endpoints['export.approve'] = (string) $exportApproveRoute->getName();
            }

            if ($enabled['export.reject']) {
                $exportRejectRoute = $this->router->post($exportRejectUri, [TableExportController::class, 'reject'])->name('export.reject');
                $this->applyRouteOptions($exportRejectRoute, 'export.reject', $getThrottle);
                $endpoints['export.reject'] = (string) $exportRejectRoute->getName();
            }

            if ($enabled['import.template']) {
                $importTemplateRoute = $this->router->get($importTemplateUri, [TableImportController::class, 'template'])->name('import.template');
                $this->applyRouteOptions($importTemplateRoute, 'import.template', $getThrottle);
                $endpoints['import.template'] = (string) $importTemplateRoute->getName();
            }

            if ($enabled['import.preview']) {
                $importPreviewRoute = $this->router->post($importPreviewUri, [TableImportController::class, 'preview'])->name('import.preview');
                $this->applyRouteOptions($importPreviewRoute, 'import.preview', $getThrottle);
                $endpoints['import.preview'] = (string) $importPreviewRoute->getName();
            }

            if ($enabled['import.profiles.index']) {
                $importProfilesIndexRoute = $this->router->get($importProfilesUri, [TableImportProfileController::class, 'index'])->name('import.profiles.index');
                $this->applyRouteOptions($importProfilesIndexRoute, 'import.profiles.index', $getThrottle);
                $endpoints['import.profiles.index'] = (string) $importProfilesIndexRoute->getName();
            }

            if ($enabled['import.profiles.store']) {
                $importProfilesStoreRoute = $this->router->post($importProfilesUri, [TableImportProfileController::class, 'store'])->name('import.profiles.store');
                $this->applyRouteOptions($importProfilesStoreRoute, 'import.profiles.store', $getThrottle);
                $endpoints['import.profiles.store'] = (string) $importProfilesStoreRoute->getName();
            }

            if ($enabled['import.profiles.update']) {
                $importProfilesUpdateRoute = $this->router->patch($importProfileItemUri, [TableImportProfileController::class, 'update'])
                    ->where('profileId', '[A-Za-z0-9_-]{1,64}')
                    ->name('import.profiles.update');
                $this->applyRouteOptions($importProfilesUpdateRoute, 'import.profiles.update', $getThrottle);
                $endpoints['import.profiles.update'] = (string) $importProfilesUpdateRoute->getName();
            }

            if ($enabled['import.profiles.destroy']) {
                $importProfilesDestroyRoute = $this->router->delete($importProfileItemUri, [TableImportProfileController::class, 'destroy'])
                    ->where('profileId', '[A-Za-z0-9_-]{1,64}')
                    ->name('import.profiles.destroy');
                $this->applyRouteOptions($importProfilesDestroyRoute, 'import.profiles.destroy', $getThrottle);
                $endpoints['import.profiles.destroy'] = (string) $importProfilesDestroyRoute->getName();
            }

            if ($enabled['import.errors']) {
                $importErrorsRoute = $this->router->get($importErrorsUri, [TableImportController::class, 'errors'])->name('import.errors');
                $this->applyRouteOptions($importErrorsRoute, 'import.errors', $getThrottle);
                $endpoints['import.errors'] = (string) $importErrorsRoute->getName();
            }

            if ($enabled['import']) {
                $importRoute = $this->router->post($importUri, [TableImportController::class, 'store'])->name('import');
                $this->applyRouteOptions($importRoute, 'import', $getThrottle);
                $endpoints['import'] = (string) $importRoute->getName();
            }

            if ($enabled['import.status']) {
                $importStatusRoute = $this->router->get($importStatusUri, [TableImportController::class, 'status'])->name('import.status');
                $this->applyRouteOptions($importStatusRoute, 'import.status', $getThrottle);
                $endpoints['import.status'] = (string) $importStatusRoute->getName();
            }

            if ($enabled['filter.options']) {
                $filterOptionsRoute = $this->router->get($filterOptionsUri, TableFilterOptionsController::class)->name('filter.options');
                $this->applyRouteOptions($filterOptionsRoute, 'filter.options', $getThrottle);
                $endpoints['filter.options'] = (string) $filterOptionsRoute->getName();
            }

            if ($enabled['row.details']) {
                $rowDetailsRoute = $this->router->get($rowDetailsUri, TableRowDetailController::class)->name('row.details');
                $this->applyRouteOptions($rowDetailsRoute, 'row.details', $getThrottle);
                $endpoints['row.details'] = (string) $rowDetailsRoute->getName();
            }

            if ($enabled['row.history']) {
                $rowHistoryRoute = $this->router->get($rowHistoryUri, [TableChangeHistoryController::class, 'index'])->name('row.history');
                $this->applyRouteOptions($rowHistoryRoute, 'row.history', $getThrottle);
                $endpoints['row.history'] = (string) $rowHistoryRoute->getName();
            }

            if ($enabled['row.history.snapshot']) {
                $rowHistorySnapshotRoute = $this->router->get($rowHistorySnapshotUri, [TableChangeHistoryController::class, 'snapshot'])->name('row.history.snapshot');
                $this->applyRouteOptions($rowHistorySnapshotRoute, 'row.history.snapshot', $getThrottle);
                $endpoints['row.history.snapshot'] = (string) $rowHistorySnapshotRoute->getName();
            }

            if ($enabled['row.history.revert']) {
                $rowHistoryRevertRoute = $this->router->post($rowHistoryRevertUri, [TableChangeHistoryController::class, 'revert'])->name('row.history.revert');
                $this->applyRouteOptions($rowHistoryRevertRoute, 'row.history.revert', $getThrottle);
                $endpoints['row.history.revert'] = (string) $rowHistoryRevertRoute->getName();
            }

            if ($enabled['comments.index']) {
                $commentsIndexRoute = $this->router->get($commentsIndexUri, [TableCommentsController::class, 'index'])->name('comments.index');
                $this->applyRouteOptions($commentsIndexRoute, 'comments.index', $getThrottle);
                $endpoints['comments.index'] = (string) $commentsIndexRoute->getName();
            }

            if ($enabled['comments.mentions']) {
                $commentsMentionsRoute = $this->router->get($commentsMentionsUri, [TableCommentsController::class, 'mentions'])->name('comments.mentions');
                $this->applyRouteOptions($commentsMentionsRoute, 'comments.mentions', $getThrottle);
                $endpoints['comments.mentions'] = (string) $commentsMentionsRoute->getName();
            }

            if ($enabled['tree.children']) {
                $treeChildrenRoute = $this->router->get($treeChildrenUri, TableTreeChildrenController::class)->name('tree.children');
                $this->applyRouteOptions($treeChildrenRoute, 'tree.children', $getThrottle);
                $endpoints['tree.children'] = (string) $treeChildrenRoute->getName();
            }

            if ($enabled['reveal']) {
                $revealRoute = $this->router->post($revealUri, [TableRevealController::class, 'reveal'])->name('reveal');
                $this->applyRouteOptions($revealRoute, 'reveal', $getThrottle);
                $endpoints['reveal'] = (string) $revealRoute->getName();
            }

            if ($enabled['reveal.copy']) {
                $revealCopyRoute = $this->router->post($revealCopyUri, [TableRevealController::class, 'copy'])->name('reveal.copy');
                $this->applyRouteOptions($revealCopyRoute, 'reveal.copy', $getThrottle);
                $endpoints['reveal.copy'] = (string) $revealCopyRoute->getName();
            }

            if ($enabled['attachment.index']) {
                $attachmentIndexRoute = $this->router->get($attachmentsRowColUri, [TableAttachmentController::class, 'index'])->name('attachment.index');
                $this->applyRouteOptions($attachmentIndexRoute, 'attachment.index', $getThrottle);
                $endpoints['attachment.index'] = (string) $attachmentIndexRoute->getName();
            }

            if ($enabled['attachment.preview']) {
                $attachmentPreviewRoute = $this->router->get($attachmentsPreviewUri, [TableAttachmentController::class, 'preview'])->name('attachment.preview');
                $this->applyRouteOptions($attachmentPreviewRoute, 'attachment.preview', $getThrottle);
                $endpoints['attachment.preview'] = (string) $attachmentPreviewRoute->getName();
            }

            if ($enabled['attachment.download']) {
                $attachmentDownloadRoute = $this->router->get($attachmentsDownloadUri, [TableAttachmentController::class, 'download'])->name('attachment.download');
                $this->applyRouteOptions($attachmentDownloadRoute, 'attachment.download', $getThrottle);
                $endpoints['attachment.download'] = (string) $attachmentDownloadRoute->getName();
            }

            if ($enabled['attachment.upload']) {
                $attachmentUploadRoute = $this->router->post($attachmentsRowColUri, [TableAttachmentController::class, 'upload'])->name('attachment.upload');
                $this->applyRouteOptions($attachmentUploadRoute, 'attachment.upload', $getThrottle);
                $endpoints['attachment.upload'] = (string) $attachmentUploadRoute->getName();
            }

            if ($enabled['attachment.delete']) {
                $attachmentDeleteRoute = $this->router->delete($attachmentsItemUri, [TableAttachmentController::class, 'delete'])->name('attachment.delete');
                $this->applyRouteOptions($attachmentDeleteRoute, 'attachment.delete', $getThrottle);
                $endpoints['attachment.delete'] = (string) $attachmentDeleteRoute->getName();
            }

            if ($enabled['ai.route'] && $intentRoutingEnabled) {
                $aiRouteRoute = $this->router->post($aiRouteUri, [TableAiController::class, 'route'])->name('ai.route');
                $this->applyRouteOptions($aiRouteRoute, 'ai.route', $getThrottle, $aiThrottle);
                $endpoints['ai.route'] = (string) $aiRouteRoute->getName();
            }

            if ($enabled['ai.query']) {
                $aiQueryRoute = $this->router->post($aiQueryUri, [TableAiController::class, 'query'])->name('ai.query');
                $this->applyRouteOptions($aiQueryRoute, 'ai.query', $getThrottle, $aiThrottle);
                $endpoints['ai.query'] = (string) $aiQueryRoute->getName();
            }

            if ($enabled['ai.compound']) {
                $aiCompoundRoute = $this->router->post($aiCompoundUri, [TableAiCompoundController::class, 'compose'])->name('ai.compound');
                $this->applyRouteOptions($aiCompoundRoute, 'ai.compound', $getThrottle, $aiThrottle);
                $endpoints['ai.compound'] = (string) $aiCompoundRoute->getName();
            }

            if ($enabled['ai.chart_resolve']) {
                $aiChartResolveRoute = $this->router->post($aiChartResolveUri, [TableAiController::class, 'resolveChart'])->name('ai.chart_resolve');
                $this->applyRouteOptions($aiChartResolveRoute, 'ai.chart_resolve', $getThrottle, $aiThrottle);
                $endpoints['ai.chart_resolve'] = (string) $aiChartResolveRoute->getName();
            }

            if ($enabled['ai.summarize']) {
                $aiSummarizeRoute = $this->router->post($aiSummarizeUri, [TableAiController::class, 'summarize'])->name('ai.summarize');
                $this->applyRouteOptions($aiSummarizeRoute, 'ai.summarize', $getThrottle, $aiThrottle);
                $endpoints['ai.summarize'] = (string) $aiSummarizeRoute->getName();
            }

            if ($enabled['ai.import_assist']) {
                $aiImportAssistRoute = $this->router->post($aiImportAssistUri, [TableAiController::class, 'importAssist'])->name('ai.import_assist');
                $this->applyRouteOptions($aiImportAssistRoute, 'ai.import_assist', $getThrottle, $aiThrottle);
                $endpoints['ai.import_assist'] = (string) $aiImportAssistRoute->getName();
            }

            if ($enabled['ai.action.propose']) {
                $aiActionProposeRoute = $this->router->post($aiActionProposeUri, [TableAiController::class, 'proposeAction'])->name('ai.action.propose');
                $this->applyRouteOptions($aiActionProposeRoute, 'ai.action.propose', $getThrottle, $aiThrottle);
                $endpoints['ai.action.propose'] = (string) $aiActionProposeRoute->getName();
            }

            if ($enabled['ai.action.items']) {
                $aiActionItemsRoute = $this->router->post($aiActionItemsUri, [TableAiController::class, 'actionItems'])->name('ai.action.items');
                $this->applyRouteOptions($aiActionItemsRoute, 'ai.action.items', $getThrottle, $aiThrottle);
                $endpoints['ai.action.items'] = (string) $aiActionItemsRoute->getName();
            }

            if ($enabled['ai.batch_edits']) {
                $aiBatchEditsRoute = $this->router->post($aiBatchEditsUri, [TableAiController::class, 'batchEdits'])->name('ai.batch_edits');
                $this->applyRouteOptions($aiBatchEditsRoute, 'ai.batch_edits', $getThrottle, $aiThrottle);
                $endpoints['ai.batch_edits'] = (string) $aiBatchEditsRoute->getName();
            }

            if ($enabled['ai.conditional_formatting']) {
                $aiFormattingRoute = $this->router->post($aiConditionalFormattingUri, [TableAiController::class, 'conditionalFormatting'])->name('ai.conditional_formatting');
                $this->applyRouteOptions($aiFormattingRoute, 'ai.conditional_formatting', $getThrottle, $aiThrottle);
                $endpoints['ai.conditional_formatting'] = (string) $aiFormattingRoute->getName();
            }

            if ($enabled['ai.formula']) {
                $aiFormulaRoute = $this->router->post($aiFormulaUri, [TableAiController::class, 'formula'])->name('ai.formula');
                $this->applyRouteOptions($aiFormulaRoute, 'ai.formula', $getThrottle, $aiThrottle);
                $endpoints['ai.formula'] = (string) $aiFormulaRoute->getName();
            }

            if ($enabled['ai.saved_views']) {
                $aiSavedViewsRoute = $this->router->post($aiSavedViewsUri, [TableAiController::class, 'savedViews'])->name('ai.saved_views');
                $this->applyRouteOptions($aiSavedViewsRoute, 'ai.saved_views', $getThrottle, $aiThrottle);
                $endpoints['ai.saved_views'] = (string) $aiSavedViewsRoute->getName();
            }

            if ($enabled['ai.quick_create']) {
                $aiQuickCreateRoute = $this->router->post($aiQuickCreateUri, [TableAiController::class, 'quickCreate'])->name('ai.quick_create');
                $this->applyRouteOptions($aiQuickCreateRoute, 'ai.quick_create', $getThrottle, $aiThrottle);
                $endpoints['ai.quick_create'] = (string) $aiQuickCreateRoute->getName();
            }

            if ($enabled['ai.investigate']) {
                $aiInvestigateRoute = $this->router->post($aiInvestigateUri, [TableAiController::class, 'investigate'])->name('ai.investigate');
                $this->applyRouteOptions($aiInvestigateRoute, 'ai.investigate', $getThrottle, $aiThrottle);
                $endpoints['ai.investigate'] = (string) $aiInvestigateRoute->getName();
            }

            if ($enabled['ai.what_if']) {
                $aiWhatIfRoute = $this->router->post($aiWhatIfUri, [TableAiController::class, 'whatIf'])->name('ai.what_if');
                $this->applyRouteOptions($aiWhatIfRoute, 'ai.what_if', $getThrottle, $aiThrottle);
                $endpoints['ai.what_if'] = (string) $aiWhatIfRoute->getName();
            }

            if ($enabled['ai.impact_preview']) {
                $aiImpactPreviewRoute = $this->router->post($aiImpactPreviewUri, [TableAiController::class, 'impactPreview'])->name('ai.impact_preview');
                $this->applyRouteOptions($aiImpactPreviewRoute, 'ai.impact_preview', $getThrottle, $aiThrottle);
                $endpoints['ai.impact_preview'] = (string) $aiImpactPreviewRoute->getName();
            }

            if ($enabled['ai.approval_triage']) {
                $aiApprovalTriageRoute = $this->router->post($aiApprovalTriageUri, [TableAiController::class, 'approvalTriage'])->name('ai.approval_triage');
                $this->applyRouteOptions($aiApprovalTriageRoute, 'ai.approval_triage', $getThrottle, $aiThrottle);
                $endpoints['ai.approval_triage'] = (string) $aiApprovalTriageRoute->getName();
            }

            if ($enabled['ai.diagnose']) {
                $aiDiagnoseRoute = $this->router->post($aiDiagnoseUri, [TableAiController::class, 'diagnose'])->name('ai.diagnose');
                $this->applyRouteOptions($aiDiagnoseRoute, 'ai.diagnose', $getThrottle, $aiThrottle);
                $endpoints['ai.diagnose'] = (string) $aiDiagnoseRoute->getName();
            }

            if ($enabled['ai.prompts.index']) {
                $aiPromptsIndexRoute = $this->router->get($aiPromptsUri, [TableAiController::class, 'listPrompts'])->name('ai.prompts.index');
                $this->applyRouteOptions($aiPromptsIndexRoute, 'ai.prompts.index', $getThrottle, $aiThrottle);
                $endpoints['ai.prompts.index'] = (string) $aiPromptsIndexRoute->getName();
            }

            if ($enabled['ai.prompts.store']) {
                $aiPromptsStoreRoute = $this->router->post($aiPromptsUri, [TableAiController::class, 'storePrompt'])->name('ai.prompts.store');
                $this->applyRouteOptions($aiPromptsStoreRoute, 'ai.prompts.store', $getThrottle, $aiThrottle);
                $endpoints['ai.prompts.store'] = (string) $aiPromptsStoreRoute->getName();
            }

            if ($enabled['ai.prompts.update']) {
                $aiPromptsUpdateRoute = $this->router->patch($aiPromptItemUri, [TableAiController::class, 'updatePrompt'])->name('ai.prompts.update');
                $this->applyRouteOptions($aiPromptsUpdateRoute, 'ai.prompts.update', $getThrottle, $aiThrottle);
                $endpoints['ai.prompts.update'] = (string) $aiPromptsUpdateRoute->getName();
            }

            if ($enabled['ai.prompts.destroy']) {
                $aiPromptsDestroyRoute = $this->router->delete($aiPromptItemUri, [TableAiController::class, 'destroyPrompt'])->name('ai.prompts.destroy');
                $this->applyRouteOptions($aiPromptsDestroyRoute, 'ai.prompts.destroy', $getThrottle, $aiThrottle);
                $endpoints['ai.prompts.destroy'] = (string) $aiPromptsDestroyRoute->getName();
            }

            if ($enabled['ai.feedback']) {
                $aiFeedbackRoute = $this->router->post($aiFeedbackUri, [TableAiController::class, 'feedback'])->name('ai.feedback');
                $this->applyRouteOptions($aiFeedbackRoute, 'ai.feedback', $getThrottle, $aiThrottle);
                $endpoints['ai.feedback'] = (string) $aiFeedbackRoute->getName();
            }

            if ($enabled['frozen_snapshots.index']) {
                $fsIndexRoute = $this->router->get($frozenSnapshotsUri, [TableFrozenSnapshotController::class, 'index'])->name('frozen_snapshots.index');
                $this->applyRouteOptions($fsIndexRoute, 'frozen_snapshots.index', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.index'] = (string) $fsIndexRoute->getName();
            }

            if ($enabled['frozen_snapshots.store']) {
                $fsStoreRoute = $this->router->post($frozenSnapshotsUri, [TableFrozenSnapshotController::class, 'store'])->name('frozen_snapshots.store');
                $this->applyRouteOptions($fsStoreRoute, 'frozen_snapshots.store', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.store'] = (string) $fsStoreRoute->getName();
            }

            if ($enabled['frozen_snapshots.show']) {
                $fsShowRoute = $this->router->get($frozenSnapshotItemUri, [TableFrozenSnapshotController::class, 'show'])->name('frozen_snapshots.show');
                $this->applyRouteOptions($fsShowRoute, 'frozen_snapshots.show', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.show'] = (string) $fsShowRoute->getName();
            }

            if ($enabled['frozen_snapshots.status']) {
                $fsStatusRoute = $this->router->get($frozenSnapshotStatusUri, [TableFrozenSnapshotController::class, 'status'])->name('frozen_snapshots.status');
                $this->applyRouteOptions($fsStatusRoute, 'frozen_snapshots.status', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.status'] = (string) $fsStatusRoute->getName();
            }

            if ($enabled['frozen_snapshots.sign_off']) {
                $fsSignOffRoute = $this->router->post($frozenSnapshotSignOffUri, [TableFrozenSnapshotController::class, 'signOff'])->name('frozen_snapshots.sign_off');
                $this->applyRouteOptions($fsSignOffRoute, 'frozen_snapshots.sign_off', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.sign_off'] = (string) $fsSignOffRoute->getName();
            }

            if ($enabled['frozen_snapshots.export']) {
                $fsExportRoute = $this->router->post($frozenSnapshotExportUri, [TableFrozenSnapshotController::class, 'export'])->name('frozen_snapshots.export');
                $this->applyRouteOptions($fsExportRoute, 'frozen_snapshots.export', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.export'] = (string) $fsExportRoute->getName();
            }

            if ($enabled['frozen_snapshots.diff']) {
                $fsDiffRoute = $this->router->get($frozenSnapshotDiffUri, [TableFrozenSnapshotController::class, 'diff'])->name('frozen_snapshots.diff');
                $this->applyRouteOptions($fsDiffRoute, 'frozen_snapshots.diff', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.diff'] = (string) $fsDiffRoute->getName();
            }

            if ($enabled['frozen_snapshots.destroy']) {
                $fsDestroyRoute = $this->router->delete($frozenSnapshotItemUri, [TableFrozenSnapshotController::class, 'destroy'])->name('frozen_snapshots.destroy');
                $this->applyRouteOptions($fsDestroyRoute, 'frozen_snapshots.destroy', $getThrottle, $aiThrottle);
                $endpoints['frozen_snapshots.destroy'] = (string) $fsDestroyRoute->getName();
            }

            if ($enabled['feeds.index']) {
                $feedsIndexRoute = $this->router->get($feedsUri, [TableFeedController::class, 'index'])->name('feeds.index');
                $this->applyRouteOptions($feedsIndexRoute, 'feeds.index', $getThrottle, $aiThrottle);
                $endpoints['feeds.index'] = (string) $feedsIndexRoute->getName();
            }

            if ($enabled['feeds.store']) {
                $feedsStoreRoute = $this->router->post($feedsUri, [TableFeedController::class, 'store'])->name('feeds.store');
                $this->applyRouteOptions($feedsStoreRoute, 'feeds.store', $getThrottle, $aiThrottle);
                $endpoints['feeds.store'] = (string) $feedsStoreRoute->getName();
            }

            if ($enabled['feeds.destroy']) {
                $feedsDestroyRoute = $this->router->delete($feedItemUri, [TableFeedController::class, 'destroy'])->name('feeds.destroy');
                $this->applyRouteOptions($feedsDestroyRoute, 'feeds.destroy', $getThrottle, $aiThrottle);
                $feedsDestroyRoute->where('feedId', '[A-Za-z0-9_-]{1,64}');
                $endpoints['feeds.destroy'] = (string) $feedsDestroyRoute->getName();
            }

            if ($enabled['feeds.show']) {
                $feedsShowRoute = $this->router->get($feedShowUri, [TableFeedController::class, 'show'])->name('feeds.show');
                $this->applyExternalMiddlewareIsolation($feedsShowRoute, 'tabula.feeds.excluded_middleware', 'tabula.feeds.middleware');
                $this->applyRouteOptions($feedsShowRoute, 'feeds.show', $getThrottle, $aiThrottle);
                $feedsShowRoute->where([
                    'feedToken' => 'tb_fd_[a-f0-9]{48}',
                    'format' => 'ics|csv|json',
                ]);
                $endpoints['feeds.show'] = (string) $feedsShowRoute->getName();
            }

            if ($enabled['portals.index']) {
                $portalsIndexRoute = $this->router->get($portalsUri, [TablePortalAdminController::class, 'index'])->name('portals.index');
                $this->applyRouteOptions($portalsIndexRoute, 'portals.index', $getThrottle, $aiThrottle);
                $endpoints['portals.index'] = (string) $portalsIndexRoute->getName();
            }

            if ($enabled['portals.store']) {
                $portalsStoreRoute = $this->router->post($portalsUri, [TablePortalAdminController::class, 'store'])->name('portals.store');
                $this->applyRouteOptions($portalsStoreRoute, 'portals.store', $getThrottle, $aiThrottle);
                $endpoints['portals.store'] = (string) $portalsStoreRoute->getName();
            }

            if ($enabled['portals.destroy']) {
                $portalsDestroyRoute = $this->router->delete($portalAdminItemUri, [TablePortalAdminController::class, 'destroy'])->name('portals.destroy');
                $this->applyRouteOptions($portalsDestroyRoute, 'portals.destroy', $getThrottle, $aiThrottle);
                $portalsDestroyRoute->where('portalId', '[A-Za-z0-9_-]{1,64}');
                $endpoints['portals.destroy'] = (string) $portalsDestroyRoute->getName();
            }

            $portalRoutes = [
                'portal.show' => ['get', $portalUri, 'show'],
                'portal.otp.request' => ['post', $portalOtpRequestUri, 'requestOtp'],
                'portal.otp.verify' => ['post', $portalOtpVerifyUri, 'verifyOtp'],
                'portal.logout' => ['post', $portalLogoutUri, 'logout'],
                'portal.get' => ['get', $portalDataUri, 'data'],
                'portal.set' => ['post', $portalSetUri, 'set'],
                'portal.action' => ['post', $portalActionUri, 'action'],
                'portal.action.modal' => ['get', $portalActionModalUri, 'actionModal'],
                'portal.comments.index' => ['get', $portalCommentsUri, 'comments'],
                'portal.attachment.index' => ['get', $portalAttachmentsRowColUri, 'attachments'],
                'portal.attachment.upload' => ['post', $portalAttachmentsRowColUri, 'attachmentUpload'],
                'portal.attachment.preview' => ['get', $portalAttachmentsPreviewUri, 'attachmentPreview'],
                'portal.attachment.download' => ['get', $portalAttachmentsDownloadUri, 'attachmentDownload'],
                'portal.attachment.delete' => ['delete', $portalAttachmentsItemUri, 'attachmentDelete'],
                'portal.export' => ['post', $portalExportUri, 'export'],
            ];

            foreach ($portalRoutes as $portalKey => [$method, $uri, $actionMethod]) {
                if (! ($enabled[$portalKey] ?? false)) {
                    continue;
                }

                $portalRoute = $this->router->{$method}($uri, [TablePortalController::class, $actionMethod])->name($portalKey);
                $this->applyExternalMiddlewareIsolation($portalRoute, 'tabula.partner_portals.excluded_middleware', 'tabula.partner_portals.middleware');
                $this->applyRouteOptions($portalRoute, $portalKey, $getThrottle, $aiThrottle);
                $portalRoute->where('portalToken', 'tb_pt_[a-f0-9]{48}');
                $endpoints[$portalKey] = (string) $portalRoute->getName();
            }

            if ($enabled['hygiene.index']) {
                $hygieneIndexRoute = $this->router->get($hygieneUri, [TableHygieneController::class, 'index'])->name('hygiene.index');
                $this->applyRouteOptions($hygieneIndexRoute, 'hygiene.index', $getThrottle, $aiThrottle);
                $endpoints['hygiene.index'] = (string) $hygieneIndexRoute->getName();
            }

            if ($enabled['hygiene.scan']) {
                $hygieneScanRoute = $this->router->post($hygieneScanUri, [TableHygieneController::class, 'scan'])->name('hygiene.scan');
                $this->applyRouteOptions($hygieneScanRoute, 'hygiene.scan', $getThrottle, $aiThrottle);
                $endpoints['hygiene.scan'] = (string) $hygieneScanRoute->getName();
            }

            if ($enabled['hygiene.scan.status']) {
                $hygieneScanStatusRoute = $this->router->get($hygieneScanStatusUri, [TableHygieneController::class, 'scanStatus'])->name('hygiene.scan.status');
                $this->applyRouteOptions($hygieneScanStatusRoute, 'hygiene.scan.status', $getThrottle, $aiThrottle);
                $hygieneScanStatusRoute->where('scanId', '[A-Za-z0-9_-]{1,64}');
                $endpoints['hygiene.scan.status'] = (string) $hygieneScanStatusRoute->getName();
            }

            if ($enabled['hygiene.duplicates.dismiss']) {
                $hygieneDismissRoute = $this->router->post($hygieneDuplicateDismissUri, [TableHygieneController::class, 'dismissDuplicate'])->name('hygiene.duplicates.dismiss');
                $this->applyRouteOptions($hygieneDismissRoute, 'hygiene.duplicates.dismiss', $getThrottle, $aiThrottle);
                $hygieneDismissRoute->where('clusterKey', '[a-f0-9]{64}');
                $endpoints['hygiene.duplicates.dismiss'] = (string) $hygieneDismissRoute->getName();
            }

            if ($enabled['hygiene.duplicates.restore']) {
                $hygieneRestoreRoute = $this->router->delete($hygieneDuplicateDismissUri, [TableHygieneController::class, 'restoreDuplicate'])->name('hygiene.duplicates.restore');
                $this->applyRouteOptions($hygieneRestoreRoute, 'hygiene.duplicates.restore', $getThrottle, $aiThrottle);
                $hygieneRestoreRoute->where('clusterKey', '[a-f0-9]{64}');
                $endpoints['hygiene.duplicates.restore'] = (string) $hygieneRestoreRoute->getName();
            }

            $this->registerScopedRoutes($scopedUri, $enabled, $getThrottle, $aiThrottle, $endpoints);
        });

        $this->router->getRoutes()->refreshNameLookups();

        $firstRouteName = reset($endpoints);
        $groupAs = is_string($this->capturedLastGroup['as'] ?? null) ? $this->capturedLastGroup['as'] : '';
        $fullPrefix = is_string($firstRouteName) && str_contains($firstRouteName, '.')
            ? Str::beforeLast($firstRouteName, '.')
            : $groupAs.$localName;

        $this->registry->register(new TableRouteDefinition(
            uri: $this->uri,
            tableClass: $this->tableClass,
            routeNamePrefix: $fullPrefix,
            hasPage: $this->hasPage,
            inertiaComponent: $this->inertiaComponent,
            pageProps: $this->pageProps,
            inertiaPropKey: $this->inertiaPropKey,
            endpoints: $endpoints,
            prefill: $this->prefill,
            hasPortalPage: $this->hasPortalPage,
            portalInertiaComponent: $this->portalInertiaComponent,
            portalInertiaPropKey: $this->portalInertiaPropKey,
            portalPageProps: $this->portalPageProps,
        ));
    }

    /**
     * @param  array<string, bool>  $enabled
     * @param  array<string, string>  $endpoints
     */
    private function registerScopedRoutes(
        string $scopedUri,
        array $enabled,
        ?string $getThrottle,
        ?string $aiThrottle,
        array &$endpoints,
    ): void {
        $definitions = [
            'scoped.get' => ['get', $scopedUri, 'get'],
            'scoped.set' => ['post', "{$scopedUri}/set", 'set'],
            'scoped.lock.release' => ['post', "{$scopedUri}/lock/release", 'lockRelease'],
            'scoped.action' => ['post', "{$scopedUri}/action", 'action'],
            'scoped.action.preview' => ['post', "{$scopedUri}/action/preview", 'actionPreview'],
            'scoped.action.modal' => ['get', "{$scopedUri}/action/{action}/modal", 'actionModal'],
            'scoped.action.status' => ['get', "{$scopedUri}/action/{batchId}", 'actionStatus'],
            'scoped.export' => ['post', "{$scopedUri}/export", 'export'],
            'scoped.export.download' => ['get', "{$scopedUri}/export/{exportId}/download", 'exportDownload'],
            'scoped.export.status' => ['get', "{$scopedUri}/export/{exportId}", 'exportStatus'],
            'scoped.export.approve' => ['post', "{$scopedUri}/export/{exportId}/approve", 'exportApprove'],
            'scoped.export.reject' => ['post', "{$scopedUri}/export/{exportId}/reject", 'exportReject'],
            'scoped.import.template' => ['get', "{$scopedUri}/import/template", 'importTemplate'],
            'scoped.import.preview' => ['post', "{$scopedUri}/import/preview", 'importPreview'],
            'scoped.import.profiles.index' => ['get', "{$scopedUri}/import/profiles", 'scopedImportProfilesIndex'],
            'scoped.import.profiles.store' => ['post', "{$scopedUri}/import/profiles", 'scopedImportProfilesStore'],
            'scoped.import.profiles.update' => ['patch', "{$scopedUri}/import/profiles/{profileId}", 'scopedImportProfilesUpdate'],
            'scoped.import.profiles.destroy' => ['delete', "{$scopedUri}/import/profiles/{profileId}", 'scopedImportProfilesDestroy'],
            'scoped.import.errors' => ['get', "{$scopedUri}/import/{importId}/errors", 'importErrors'],
            'scoped.import' => ['post', "{$scopedUri}/import", 'import'],
            'scoped.import.status' => ['get', "{$scopedUri}/import/{importId}", 'importStatus'],
            'scoped.filter.options' => ['get', "{$scopedUri}/filters/{filter}/options", 'filterOptions'],
            'scoped.row.details' => ['get', "{$scopedUri}/row/{rowKey}/details", 'rowDetails'],
            'scoped.row.history' => ['get', "{$scopedUri}/row/{rowKey}/history", 'rowHistory'],
            'scoped.row.history.snapshot' => ['get', "{$scopedUri}/row/{rowKey}/history/snapshot", 'rowHistorySnapshot'],
            'scoped.row.history.revert' => ['post', "{$scopedUri}/row/{rowKey}/history/revert", 'rowHistoryRevert'],
            'scoped.comments.index' => ['get', "{$scopedUri}/row/{rowKey}/comments", 'commentsIndex'],
            'scoped.comments.mentions' => ['get', "{$scopedUri}/comments/mentions", 'commentsMentions'],
            'scoped.tree.children' => ['get', "{$scopedUri}/tree/{rowKey}/children", 'treeChildren'],
            'scoped.reveal' => ['post', "{$scopedUri}/reveal", 'reveal'],
            'scoped.reveal.copy' => ['post', "{$scopedUri}/reveal/copy", 'revealCopy'],
            'scoped.attachment.index' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}", 'attachmentsIndex'],
            'scoped.attachment.preview' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}/preview", 'attachmentPreview'],
            'scoped.attachment.download' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}/download", 'attachmentDownload'],
            'scoped.attachment.upload' => ['post', "{$scopedUri}/attachments/{rowKey}/{column}", 'attachmentUpload'],
            'scoped.attachment.delete' => ['delete', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}", 'attachmentDelete'],
            'scoped.ai.route' => ['post', "{$scopedUri}/ai/route", 'aiRoute'],
            'scoped.ai.query' => ['post', "{$scopedUri}/ai/query", 'aiQuery'],
            'scoped.ai.compound' => ['post', "{$scopedUri}/ai/compound", 'aiCompound'],
            'scoped.ai.chart_resolve' => ['post', "{$scopedUri}/ai/chart-resolve", 'aiChartResolve'],
            'scoped.ai.summarize' => ['post', "{$scopedUri}/ai/summarize", 'aiSummarize'],
            'scoped.ai.import_assist' => ['post', "{$scopedUri}/ai/import-assist", 'aiImportAssist'],
            'scoped.ai.action.propose' => ['post', "{$scopedUri}/ai/action/propose", 'aiActionPropose'],
            'scoped.ai.action.items' => ['post', "{$scopedUri}/ai/action/items", 'aiActionItems'],
            'scoped.ai.batch_edits' => ['post', "{$scopedUri}/ai/batch-edits", 'aiBatchEdits'],
            'scoped.ai.conditional_formatting' => ['post', "{$scopedUri}/ai/conditional-formatting", 'aiConditionalFormatting'],
            'scoped.ai.formula' => ['post', "{$scopedUri}/ai/formula", 'aiFormula'],
            'scoped.ai.saved_views' => ['post', "{$scopedUri}/ai/saved-views", 'aiSavedViews'],
            'scoped.ai.quick_create' => ['post', "{$scopedUri}/ai/quick-create", 'aiQuickCreate'],
            'scoped.ai.investigate' => ['post', "{$scopedUri}/ai/investigate", 'aiInvestigate'],
            'scoped.ai.what_if' => ['post', "{$scopedUri}/ai/what-if", 'aiWhatIf'],
            'scoped.ai.impact_preview' => ['post', "{$scopedUri}/ai/impact-preview", 'aiImpactPreview'],
            'scoped.ai.approval_triage' => ['post', "{$scopedUri}/ai/approval-triage", 'aiApprovalTriage'],
            'scoped.ai.diagnose' => ['post', "{$scopedUri}/ai/diagnose", 'aiDiagnose'],
            'scoped.ai.prompts.index' => ['get', "{$scopedUri}/ai/prompts", 'aiPromptsIndex'],
            'scoped.ai.prompts.store' => ['post', "{$scopedUri}/ai/prompts", 'aiPromptsStore'],
            'scoped.ai.prompts.update' => ['patch', "{$scopedUri}/ai/prompts/{promptId}", 'aiPromptsUpdate'],
            'scoped.ai.prompts.destroy' => ['delete', "{$scopedUri}/ai/prompts/{promptId}", 'aiPromptsDestroy'],
            'scoped.ai.feedback' => ['post', "{$scopedUri}/ai/feedback", 'aiFeedback'],
            'scoped.frozen_snapshots.index' => ['get', "{$scopedUri}/frozen-snapshots", 'frozenSnapshotsIndex'],
            'scoped.frozen_snapshots.store' => ['post', "{$scopedUri}/frozen-snapshots", 'frozenSnapshotsStore'],
            'scoped.frozen_snapshots.show' => ['get', "{$scopedUri}/frozen-snapshots/{snapshotId}", 'frozenSnapshotsShow'],
            'scoped.frozen_snapshots.status' => ['get', "{$scopedUri}/frozen-snapshots/{snapshotId}/status", 'frozenSnapshotsStatus'],
            'scoped.frozen_snapshots.sign_off' => ['post', "{$scopedUri}/frozen-snapshots/{snapshotId}/sign-off", 'frozenSnapshotsSignOff'],
            'scoped.frozen_snapshots.export' => ['post', "{$scopedUri}/frozen-snapshots/{snapshotId}/export", 'frozenSnapshotsExport'],
            'scoped.frozen_snapshots.diff' => ['get', "{$scopedUri}/frozen-snapshots/{snapshotId}/diff", 'frozenSnapshotsDiff'],
            'scoped.frozen_snapshots.destroy' => ['delete', "{$scopedUri}/frozen-snapshots/{snapshotId}", 'frozenSnapshotsDestroy'],
            'scoped.hygiene.index' => ['get', "{$scopedUri}/hygiene", 'hygieneIndex'],
            'scoped.hygiene.scan' => ['post', "{$scopedUri}/hygiene/scan", 'hygieneScan'],
            'scoped.hygiene.scan.status' => ['get', "{$scopedUri}/hygiene/scan/{scanId}", 'hygieneScanStatus'],
            'scoped.hygiene.duplicates.dismiss' => ['post', "{$scopedUri}/hygiene/duplicates/{clusterKey}/dismiss", 'hygieneDuplicatesDismiss'],
            'scoped.hygiene.duplicates.restore' => ['delete', "{$scopedUri}/hygiene/duplicates/{clusterKey}/dismiss", 'hygieneDuplicatesRestore'],
        ];

        foreach ($definitions as $key => [$method, $uri, $actionMethod]) {
            if (! ($enabled[$key] ?? false)) {
                continue;
            }

            if (str_starts_with($key, 'scoped.hygiene.') && ! method_exists(TableSubTableController::class, $actionMethod)) {
                continue;
            }

            $route = $this->router->{$method}($uri, [TableSubTableController::class, $actionMethod])->name($key);
            if ($key === 'scoped.lock.release') {
                $this->withoutCsrfMiddleware($route);
            }
            $this->applyRouteOptions($route, $key, $getThrottle, $aiThrottle);
            if ($key === 'scoped.import.profiles.update' || $key === 'scoped.import.profiles.destroy') {
                $route->where('profileId', '[A-Za-z0-9_-]{1,64}');
            } elseif ($key === 'scoped.hygiene.scan.status') {
                $route->where('scanId', '[A-Za-z0-9_-]{1,64}');
            } elseif ($key === 'scoped.hygiene.duplicates.dismiss' || $key === 'scoped.hygiene.duplicates.restore') {
                $route->where('clusterKey', '[a-f0-9]{64}');
            }
            $endpoints[$key] = (string) $route->getName();
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, bool>
     */
    private function resolveEnabledEndpoints(AbstractTable $table, TableConfig $tableConfig): array
    {
        $historyDefault = $tableConfig->hasChangeHistory();
        $commentsConfigured = $tableConfig->hasComments();
        $attachmentCaps = $this->resolveAttachmentRouteCapabilities($table, $tableConfig);
        $feedsConfigured = ! $this->withoutFeedsCalled && $tableConfig->allowsFeeds();
        $portalsConfigured = ! $this->withoutPortalsCalled && $tableConfig->allowsPartnerPortal();
        $hygieneCaps = $this->resolveHygieneRouteCapabilities($table);
        $hygieneConfigured = ! $this->withoutHygieneCalled && ($hygieneCaps['issues'] || $hygieneCaps['duplicates']);
        $duplicatesConfigured = ! $this->withoutHygieneCalled && $hygieneCaps['duplicates'];

        $enabled = [
            'page' => $this->hasPage,
            'get' => true,
            'embed' => true,
            'set' => true,
            'lock.release' => true,
            'action' => true,
            'action.preview' => true,
            'action.modal' => true,
            'action.status' => true,
            'export' => true,
            'export.download' => true,
            'export.status' => true,
            'export.approve' => true,
            'export.reject' => true,
            'import.template' => true,
            'import.preview' => true,
            'import.profiles.index' => true,
            'import.profiles.store' => true,
            'import.profiles.update' => true,
            'import.profiles.destroy' => true,
            'import.errors' => true,
            'import' => true,
            'import.status' => true,
            'filter.options' => true,
            'row.details' => true,
            'row.history' => $historyDefault,
            'row.history.snapshot' => $historyDefault,
            'row.history.revert' => $historyDefault,
            'comments.index' => $commentsConfigured,
            'comments.mentions' => $commentsConfigured,
            'tree.children' => true,
            'reveal' => true,
            'reveal.copy' => true,
            'attachment.index' => $attachmentCaps['read'],
            'attachment.preview' => $attachmentCaps['read'],
            'attachment.download' => $attachmentCaps['read'],
            'attachment.upload' => $attachmentCaps['upload'],
            'attachment.delete' => $attachmentCaps['delete'],
            'ai.route' => true,
            'ai.query' => true,
            'ai.compound' => true,
            'ai.chart_resolve' => true,
            'ai.summarize' => true,
            'ai.import_assist' => true,
            'ai.action.propose' => true,
            'ai.action.items' => true,
            'ai.batch_edits' => true,
            'ai.conditional_formatting' => true,
            'ai.formula' => true,
            'ai.saved_views' => true,
            'ai.quick_create' => true,
            'ai.investigate' => true,
            'ai.what_if' => true,
            'ai.impact_preview' => true,
            'ai.approval_triage' => true,
            'ai.diagnose' => true,
            'ai.prompts.index' => true,
            'ai.prompts.store' => true,
            'ai.prompts.update' => true,
            'ai.prompts.destroy' => true,
            'ai.feedback' => true,
            'frozen_snapshots.index' => true,
            'frozen_snapshots.store' => true,
            'frozen_snapshots.show' => true,
            'frozen_snapshots.status' => true,
            'frozen_snapshots.sign_off' => true,
            'frozen_snapshots.export' => true,
            'frozen_snapshots.diff' => true,
            'frozen_snapshots.destroy' => true,
            'feeds.index' => $feedsConfigured,
            'feeds.store' => $feedsConfigured,
            'feeds.destroy' => $feedsConfigured,
            'feeds.show' => $feedsConfigured,
            'portals.index' => $portalsConfigured,
            'portals.store' => $portalsConfigured,
            'portals.destroy' => $portalsConfigured,
            'portal.show' => $portalsConfigured,
            'portal.otp.request' => $portalsConfigured,
            'portal.otp.verify' => $portalsConfigured,
            'portal.logout' => $portalsConfigured,
            'portal.get' => $portalsConfigured,
            'portal.set' => $portalsConfigured,
            'portal.action' => $portalsConfigured,
            'portal.action.modal' => $portalsConfigured,
            'portal.comments.index' => $portalsConfigured,
            'portal.attachment.index' => $portalsConfigured,
            'portal.attachment.upload' => $portalsConfigured,
            'portal.attachment.preview' => $portalsConfigured,
            'portal.attachment.download' => $portalsConfigured,
            'portal.attachment.delete' => $portalsConfigured,
            'portal.export' => $portalsConfigured,
            'hygiene.index' => $hygieneConfigured,
            'hygiene.scan' => $hygieneConfigured,
            'hygiene.scan.status' => $hygieneConfigured,
            'hygiene.duplicates.dismiss' => $duplicatesConfigured,
            'hygiene.duplicates.restore' => $duplicatesConfigured,
            'scoped.get' => true,
            'scoped.set' => true,
            'scoped.lock.release' => true,
            'scoped.action' => true,
            'scoped.action.preview' => true,
            'scoped.action.modal' => true,
            'scoped.action.status' => true,
            'scoped.export' => true,
            'scoped.export.download' => true,
            'scoped.export.status' => true,
            'scoped.export.approve' => true,
            'scoped.export.reject' => true,
            'scoped.import.template' => true,
            'scoped.import.preview' => true,
            'scoped.import.profiles.index' => true,
            'scoped.import.profiles.store' => true,
            'scoped.import.profiles.update' => true,
            'scoped.import.profiles.destroy' => true,
            'scoped.import.errors' => true,
            'scoped.import' => true,
            'scoped.import.status' => true,
            'scoped.filter.options' => true,
            'scoped.row.details' => true,
            'scoped.row.history' => $historyDefault,
            'scoped.row.history.snapshot' => $historyDefault,
            'scoped.row.history.revert' => $historyDefault,
            'scoped.comments.index' => $commentsConfigured,
            'scoped.comments.mentions' => $commentsConfigured,
            'scoped.tree.children' => true,
            'scoped.reveal' => true,
            'scoped.reveal.copy' => true,
            'scoped.attachment.index' => $attachmentCaps['read'],
            'scoped.attachment.preview' => $attachmentCaps['read'],
            'scoped.attachment.download' => $attachmentCaps['read'],
            'scoped.attachment.upload' => $attachmentCaps['upload'],
            'scoped.attachment.delete' => $attachmentCaps['delete'],
            'scoped.ai.route' => true,
            'scoped.ai.query' => true,
            'scoped.ai.compound' => true,
            'scoped.ai.chart_resolve' => true,
            'scoped.ai.summarize' => true,
            'scoped.ai.import_assist' => true,
            'scoped.ai.action.propose' => true,
            'scoped.ai.action.items' => true,
            'scoped.ai.batch_edits' => true,
            'scoped.ai.conditional_formatting' => true,
            'scoped.ai.formula' => true,
            'scoped.ai.saved_views' => true,
            'scoped.ai.quick_create' => true,
            'scoped.ai.investigate' => true,
            'scoped.ai.what_if' => true,
            'scoped.ai.impact_preview' => true,
            'scoped.ai.approval_triage' => true,
            'scoped.ai.diagnose' => true,
            'scoped.ai.prompts.index' => true,
            'scoped.ai.prompts.store' => true,
            'scoped.ai.prompts.update' => true,
            'scoped.ai.prompts.destroy' => true,
            'scoped.ai.feedback' => true,
            'scoped.frozen_snapshots.index' => true,
            'scoped.frozen_snapshots.store' => true,
            'scoped.frozen_snapshots.show' => true,
            'scoped.frozen_snapshots.status' => true,
            'scoped.frozen_snapshots.sign_off' => true,
            'scoped.frozen_snapshots.export' => true,
            'scoped.frozen_snapshots.diff' => true,
            'scoped.frozen_snapshots.destroy' => true,
            'scoped.hygiene.index' => $hygieneConfigured,
            'scoped.hygiene.scan' => $hygieneConfigured,
            'scoped.hygiene.scan.status' => $hygieneConfigured,
            'scoped.hygiene.duplicates.dismiss' => $duplicatesConfigured,
            'scoped.hygiene.duplicates.restore' => $duplicatesConfigured,
        ];

        if ($this->only !== null) {
            $enabled['page'] = $this->hasPage && in_array('page', $this->only, true);
            $enabled['get'] = in_array('get', $this->only, true);
            $enabled['embed'] = in_array('embed', $this->only, true);
            $enabled['set'] = in_array('set', $this->only, true);
            $enabled['lock.release'] = $enabled['set'] || in_array('lock.release', $this->only, true);
            $enabled['filter.options'] = in_array('filter.options', $this->only, true);
            $enabled['row.details'] = in_array('row.details', $this->only, true);
            $historyGroupEnabled = in_array('history', $this->only, true) || in_array('row.history', $this->only, true);
            $enabled['row.history'] = $historyGroupEnabled;
            $enabled['row.history.snapshot'] = $historyGroupEnabled || in_array('row.history.snapshot', $this->only, true);
            $enabled['row.history.revert'] = $historyGroupEnabled || in_array('row.history.revert', $this->only, true);
            $commentsGroupEnabled = in_array('comments', $this->only, true);
            $enabled['comments.index'] = $commentsConfigured && ($commentsGroupEnabled || in_array('comments.index', $this->only, true));
            $enabled['comments.mentions'] = $commentsConfigured && ($commentsGroupEnabled || in_array('comments.mentions', $this->only, true));
            $enabled['tree.children'] = in_array('tree.children', $this->only, true);

            $revealGroupEnabled = in_array('reveal', $this->only, true);
            $enabled['reveal'] = $revealGroupEnabled;
            $enabled['reveal.copy'] = $revealGroupEnabled || in_array('reveal.copy', $this->only, true);

            $attachmentGroupEnabled = in_array('attachments', $this->only, true) || in_array('attachment', $this->only, true);
            $enabled['attachment.index'] = $attachmentGroupEnabled || in_array('attachment.index', $this->only, true);
            $enabled['attachment.preview'] = $attachmentGroupEnabled || in_array('attachment.preview', $this->only, true);
            $enabled['attachment.download'] = $attachmentGroupEnabled || in_array('attachment.download', $this->only, true);
            $enabled['attachment.upload'] = ($attachmentGroupEnabled && ($attachmentCaps['upload'] || ! $attachmentCaps['read']))
                || in_array('attachment.upload', $this->only, true);
            $enabled['attachment.delete'] = ($attachmentGroupEnabled && ($attachmentCaps['delete'] || ! $attachmentCaps['read']))
                || in_array('attachment.delete', $this->only, true);

            $actionGroupEnabled = in_array('action', $this->only, true);
            $enabled['action'] = $actionGroupEnabled;
            $enabled['action.preview'] = $actionGroupEnabled || in_array('action.preview', $this->only, true);
            $enabled['action.modal'] = $actionGroupEnabled || in_array('action.modal', $this->only, true);
            $enabled['action.status'] = $actionGroupEnabled || in_array('action.status', $this->only, true);

            $exportGroupEnabled = in_array('export', $this->only, true);
            $enabled['export'] = $exportGroupEnabled;
            $enabled['export.download'] = $exportGroupEnabled || in_array('export.download', $this->only, true);
            $enabled['export.status'] = $exportGroupEnabled || in_array('export.status', $this->only, true);
            $enabled['export.approve'] = $exportGroupEnabled || in_array('export.approve', $this->only, true);
            $enabled['export.reject'] = $exportGroupEnabled || in_array('export.reject', $this->only, true);

            $importGroupEnabled = in_array('import', $this->only, true);
            $importProfilesGroupEnabled = $importGroupEnabled || in_array('import.profiles', $this->only, true);
            $enabled['import'] = $importGroupEnabled;
            $enabled['import.template'] = $importGroupEnabled || in_array('import.template', $this->only, true);
            $enabled['import.preview'] = $importGroupEnabled || in_array('import.preview', $this->only, true);
            $enabled['import.profiles.index'] = $importProfilesGroupEnabled || in_array('import.profiles.index', $this->only, true);
            $enabled['import.profiles.store'] = $importProfilesGroupEnabled || in_array('import.profiles.store', $this->only, true);
            $enabled['import.profiles.update'] = $importProfilesGroupEnabled || in_array('import.profiles.update', $this->only, true);
            $enabled['import.profiles.destroy'] = $importProfilesGroupEnabled || in_array('import.profiles.destroy', $this->only, true);
            $enabled['import.errors'] = $importGroupEnabled || in_array('import.errors', $this->only, true);
            $enabled['import.status'] = $importGroupEnabled || in_array('import.status', $this->only, true);

            $aiGroupEnabled = in_array('ai', $this->only, true);
            $aiPromptsGroupEnabled = $aiGroupEnabled || in_array('ai.prompts', $this->only, true);
            $enabled['ai.route'] = $aiGroupEnabled || in_array('ai.route', $this->only, true);
            $enabled['ai.query'] = $aiGroupEnabled || in_array('ai.query', $this->only, true);
            $enabled['ai.compound'] = $aiGroupEnabled || in_array('ai.compound', $this->only, true);
            $enabled['ai.chart_resolve'] = $aiGroupEnabled || in_array('ai.chart_resolve', $this->only, true);
            $enabled['ai.summarize'] = $aiGroupEnabled || in_array('ai.summarize', $this->only, true);
            $enabled['ai.import_assist'] = $aiGroupEnabled || in_array('ai.import_assist', $this->only, true);
            $enabled['ai.action.propose'] = $aiGroupEnabled || in_array('ai.action.propose', $this->only, true);
            $enabled['ai.action.items'] = $aiGroupEnabled || in_array('ai.action.items', $this->only, true);
            $enabled['ai.batch_edits'] = $aiGroupEnabled || in_array('ai.batch_edits', $this->only, true);
            $enabled['ai.conditional_formatting'] = $aiGroupEnabled || in_array('ai.conditional_formatting', $this->only, true);
            $enabled['ai.formula'] = $aiGroupEnabled || in_array('ai.formula', $this->only, true);
            $enabled['ai.saved_views'] = $aiGroupEnabled || in_array('ai.saved_views', $this->only, true);
            $enabled['ai.quick_create'] = $aiGroupEnabled || in_array('ai.quick_create', $this->only, true);
            $enabled['ai.investigate'] = $aiGroupEnabled || in_array('ai.investigate', $this->only, true);
            $enabled['ai.what_if'] = $aiGroupEnabled || in_array('ai.what_if', $this->only, true);
            $enabled['ai.impact_preview'] = $aiGroupEnabled || in_array('ai.impact_preview', $this->only, true);
            $enabled['ai.approval_triage'] = $aiGroupEnabled || in_array('ai.approval_triage', $this->only, true);
            $enabled['ai.diagnose'] = $aiGroupEnabled || in_array('ai.diagnose', $this->only, true);
            $enabled['ai.prompts.index'] = $aiPromptsGroupEnabled || in_array('ai.prompts.index', $this->only, true);
            $enabled['ai.prompts.store'] = $aiPromptsGroupEnabled || in_array('ai.prompts.store', $this->only, true);
            $enabled['ai.prompts.update'] = $aiPromptsGroupEnabled || in_array('ai.prompts.update', $this->only, true);
            $enabled['ai.prompts.destroy'] = $aiPromptsGroupEnabled || in_array('ai.prompts.destroy', $this->only, true);
            $enabled['ai.feedback'] = $aiGroupEnabled || in_array('ai.feedback', $this->only, true);

            $frozenGroupEnabled = in_array('frozen_snapshots', $this->only, true);
            $enabled['frozen_snapshots.index'] = $frozenGroupEnabled || in_array('frozen_snapshots.index', $this->only, true);
            $enabled['frozen_snapshots.store'] = $frozenGroupEnabled || in_array('frozen_snapshots.store', $this->only, true);
            $enabled['frozen_snapshots.show'] = $frozenGroupEnabled || in_array('frozen_snapshots.show', $this->only, true);
            $enabled['frozen_snapshots.status'] = $frozenGroupEnabled || in_array('frozen_snapshots.status', $this->only, true);
            $enabled['frozen_snapshots.sign_off'] = $frozenGroupEnabled || in_array('frozen_snapshots.sign_off', $this->only, true);
            $enabled['frozen_snapshots.export'] = $frozenGroupEnabled || in_array('frozen_snapshots.export', $this->only, true);
            $enabled['frozen_snapshots.diff'] = $frozenGroupEnabled || in_array('frozen_snapshots.diff', $this->only, true);
            $enabled['frozen_snapshots.destroy'] = $frozenGroupEnabled || in_array('frozen_snapshots.destroy', $this->only, true);

            $feedsGroupEnabled = in_array('feeds', $this->only, true);
            $enabled['feeds.index'] = $feedsConfigured && ($feedsGroupEnabled || in_array('feeds.index', $this->only, true));
            $enabled['feeds.store'] = $feedsConfigured && ($feedsGroupEnabled || in_array('feeds.store', $this->only, true));
            $enabled['feeds.destroy'] = $feedsConfigured && ($feedsGroupEnabled || in_array('feeds.destroy', $this->only, true));
            $enabled['feeds.show'] = $feedsConfigured && ($feedsGroupEnabled || in_array('feeds.show', $this->only, true));

            $portalsAdminGroupEnabled = in_array('portals', $this->only, true);
            $enabled['portals.index'] = $portalsConfigured && ($portalsAdminGroupEnabled || in_array('portals.index', $this->only, true));
            $enabled['portals.store'] = $portalsConfigured && ($portalsAdminGroupEnabled || in_array('portals.store', $this->only, true));
            $enabled['portals.destroy'] = $portalsConfigured && ($portalsAdminGroupEnabled || in_array('portals.destroy', $this->only, true));

            $portalRuntimeGroupEnabled = in_array('portal', $this->only, true);

            foreach ([
                'portal.show',
                'portal.otp.request',
                'portal.otp.verify',
                'portal.logout',
                'portal.get',
                'portal.set',
                'portal.action',
                'portal.action.modal',
                'portal.comments.index',
                'portal.attachment.index',
                'portal.attachment.upload',
                'portal.attachment.preview',
                'portal.attachment.download',
                'portal.attachment.delete',
                'portal.export',
            ] as $portalEp) {
                $enabled[$portalEp] = $portalsConfigured && ($portalRuntimeGroupEnabled || in_array($portalEp, $this->only, true));
            }

            $hygieneGroupEnabled = in_array('hygiene', $this->only, true);
            $enabled['hygiene.index'] = $hygieneConfigured && ($hygieneGroupEnabled || in_array('hygiene.index', $this->only, true));
            $enabled['hygiene.scan'] = $hygieneConfigured && ($hygieneGroupEnabled || in_array('hygiene.scan', $this->only, true));
            $enabled['hygiene.scan.status'] = $hygieneConfigured && ($hygieneGroupEnabled || in_array('hygiene.scan.status', $this->only, true));
            $enabled['hygiene.duplicates.dismiss'] = $duplicatesConfigured && ($hygieneGroupEnabled || in_array('hygiene.duplicates.dismiss', $this->only, true));
            $enabled['hygiene.duplicates.restore'] = $duplicatesConfigured && ($hygieneGroupEnabled || in_array('hygiene.duplicates.restore', $this->only, true));

            $scopedEnabled = in_array('scoped', $this->only, true);
            $scopedAiWildcard = in_array('scoped.ai.*', $this->only, true);
            $scopedHygieneWildcard = in_array('scoped.hygiene.*', $this->only, true);
            $scopedAttachmentWildcard = in_array('scoped.attachments', $this->only, true)
                || in_array('scoped.attachment.*', $this->only, true);

            foreach (array_keys($enabled) as $ep) {
                if (str_starts_with($ep, 'scoped.row.history')) {
                    $baseKey = substr($ep, strlen('scoped.'));
                    $enabled[$ep] = ($scopedEnabled && $enabled[$baseKey]) || in_array($ep, $this->only, true);

                    continue;
                }

                if (str_starts_with($ep, 'scoped.hygiene.')) {
                    $baseKey = substr($ep, strlen('scoped.'));
                    $isDupEp = $ep === 'scoped.hygiene.duplicates.dismiss' || $ep === 'scoped.hygiene.duplicates.restore';
                    $configured = $isDupEp ? $duplicatesConfigured : $hygieneConfigured;
                    $enabled[$ep] = $configured && (
                        ($scopedEnabled && $enabled[$baseKey])
                        || $scopedHygieneWildcard
                        || ($hygieneGroupEnabled && $scopedEnabled)
                        || in_array($ep, $this->only, true)
                    );

                    continue;
                }

                if (str_starts_with($ep, 'scoped.attachment.')) {
                    $shortEp = substr($ep, strlen('scoped.'));
                    $enabled[$ep] = ($scopedEnabled && ($enabled[$shortEp] ?? false))
                        || $scopedAttachmentWildcard
                        || in_array($ep, $this->only, true);

                    continue;
                }

                if (str_starts_with($ep, 'scoped.')) {
                    $isCommentEndpoint = $ep === 'scoped.comments.index' || $ep === 'scoped.comments.mentions';
                    $enabled[$ep] = (! $isCommentEndpoint || $commentsConfigured) && (
                        $scopedEnabled
                        || ($scopedAiWildcard && str_starts_with($ep, 'scoped.ai.'))
                        || ($isCommentEndpoint && $commentsGroupEnabled)
                        || in_array($ep, $this->only, true)
                    );
                }
            }
        }

        if (in_array('page', $this->except, true)) {
            $enabled['page'] = false;
        }

        if (in_array('get', $this->except, true)) {
            $enabled['get'] = false;
        }

        if (in_array('embed', $this->except, true)) {
            $enabled['embed'] = false;
        }

        if (in_array('set', $this->except, true)) {
            $enabled['set'] = false;
            $enabled['lock.release'] = false;
            $enabled['scoped.set'] = false;
            $enabled['scoped.lock.release'] = false;
        }

        if (in_array('reveal', $this->except, true)) {
            $enabled['reveal'] = false;
            $enabled['reveal.copy'] = false;
            $enabled['scoped.reveal'] = false;
            $enabled['scoped.reveal.copy'] = false;
        }

        if (in_array('reveal.copy', $this->except, true)) {
            $enabled['reveal.copy'] = false;
            $enabled['scoped.reveal.copy'] = false;
        }

        if (in_array('action', $this->except, true)) {
            $enabled['action'] = false;
            $enabled['action.preview'] = false;
            $enabled['action.modal'] = false;
            $enabled['action.status'] = false;
            $enabled['scoped.action'] = false;
            $enabled['scoped.action.preview'] = false;
            $enabled['scoped.action.modal'] = false;
            $enabled['scoped.action.status'] = false;
            $enabled['ai.action.propose'] = false;
            $enabled['ai.action.items'] = false;
            $enabled['scoped.ai.action.propose'] = false;
            $enabled['scoped.ai.action.items'] = false;
        }

        if (in_array('action.preview', $this->except, true)) {
            $enabled['action.preview'] = false;
        }

        if (in_array('action.modal', $this->except, true)) {
            $enabled['action.modal'] = false;
        }

        if (in_array('action.status', $this->except, true)) {
            $enabled['action.status'] = false;
        }

        if (in_array('export', $this->except, true)) {
            $enabled['export'] = false;
            $enabled['export.download'] = false;
            $enabled['export.status'] = false;
            $enabled['export.approve'] = false;
            $enabled['export.reject'] = false;
            $enabled['scoped.export'] = false;
            $enabled['scoped.export.download'] = false;
            $enabled['scoped.export.status'] = false;
            $enabled['scoped.export.approve'] = false;
            $enabled['scoped.export.reject'] = false;
        }

        if (in_array('export.download', $this->except, true)) {
            $enabled['export.download'] = false;
        }

        if (in_array('export.status', $this->except, true)) {
            $enabled['export.status'] = false;
        }

        if (in_array('export.approve', $this->except, true)) {
            $enabled['export.approve'] = false;
        }

        if (in_array('export.reject', $this->except, true)) {
            $enabled['export.reject'] = false;
        }

        if (in_array('import', $this->except, true)) {
            $enabled['import'] = false;
            $enabled['import.template'] = false;
            $enabled['import.preview'] = false;
            $enabled['import.profiles.index'] = false;
            $enabled['import.profiles.store'] = false;
            $enabled['import.profiles.update'] = false;
            $enabled['import.profiles.destroy'] = false;
            $enabled['import.errors'] = false;
            $enabled['import.status'] = false;
            $enabled['scoped.import'] = false;
            $enabled['scoped.import.template'] = false;
            $enabled['scoped.import.preview'] = false;
            $enabled['scoped.import.profiles.index'] = false;
            $enabled['scoped.import.profiles.store'] = false;
            $enabled['scoped.import.profiles.update'] = false;
            $enabled['scoped.import.profiles.destroy'] = false;
            $enabled['scoped.import.errors'] = false;
            $enabled['scoped.import.status'] = false;
        }

        if (in_array('comments', $this->except, true)) {
            $enabled['comments.index'] = false;
            $enabled['comments.mentions'] = false;
            $enabled['scoped.comments.index'] = false;
            $enabled['scoped.comments.mentions'] = false;
        }

        if (in_array('attachments', $this->except, true) || in_array('attachment', $this->except, true)) {
            foreach ([
                'attachment.index',
                'attachment.preview',
                'attachment.download',
                'attachment.upload',
                'attachment.delete',
                'scoped.attachment.index',
                'scoped.attachment.preview',
                'scoped.attachment.download',
                'scoped.attachment.upload',
                'scoped.attachment.delete',
            ] as $attEp) {
                $enabled[$attEp] = false;
            }
        }

        if (in_array('import.profiles', $this->except, true)) {
            $enabled['import.profiles.index'] = false;
            $enabled['import.profiles.store'] = false;
            $enabled['import.profiles.update'] = false;
            $enabled['import.profiles.destroy'] = false;
            $enabled['scoped.import.profiles.index'] = false;
            $enabled['scoped.import.profiles.store'] = false;
            $enabled['scoped.import.profiles.update'] = false;
            $enabled['scoped.import.profiles.destroy'] = false;
        }

        foreach ([
            'import.template',
            'import.preview',
            'import.profiles.index',
            'import.profiles.store',
            'import.profiles.update',
            'import.profiles.destroy',
            'import.errors',
            'import.status',
            'filter.options',
            'row.details',
            'row.history',
            'row.history.snapshot',
            'row.history.revert',
            'comments.index',
            'comments.mentions',
            'tree.children',
            'attachment.index',
            'attachment.preview',
            'attachment.download',
            'attachment.upload',
            'attachment.delete',
            'ai.route',
            'ai.query',
            'ai.compound',
            'ai.chart_resolve',
            'ai.summarize',
            'ai.import_assist',
            'ai.action.propose',
            'ai.action.items',
            'ai.batch_edits',
            'ai.conditional_formatting',
            'ai.formula',
            'ai.saved_views',
            'ai.quick_create',
            'ai.investigate',
            'ai.what_if',
            'ai.impact_preview',
            'ai.approval_triage',
            'ai.diagnose',
            'ai.prompts.index',
            'ai.prompts.store',
            'ai.prompts.update',
            'ai.prompts.destroy',
            'ai.feedback',
            'frozen_snapshots.index',
            'frozen_snapshots.store',
            'frozen_snapshots.show',
            'frozen_snapshots.status',
            'frozen_snapshots.sign_off',
            'frozen_snapshots.export',
            'frozen_snapshots.diff',
            'frozen_snapshots.destroy',
            'feeds.index',
            'feeds.store',
            'feeds.destroy',
            'feeds.show',
            'portals.index',
            'portals.store',
            'portals.destroy',
            'portal.show',
            'portal.otp.request',
            'portal.otp.verify',
            'portal.logout',
            'portal.get',
            'portal.set',
            'portal.action',
            'portal.action.modal',
            'portal.comments.index',
            'portal.attachment.index',
            'portal.attachment.upload',
            'portal.attachment.preview',
            'portal.attachment.download',
            'portal.attachment.delete',
            'portal.export',
            'hygiene.index',
            'hygiene.scan',
            'hygiene.scan.status',
            'hygiene.duplicates.dismiss',
            'hygiene.duplicates.restore',
        ] as $sub) {
            if (in_array($sub, $this->except, true)) {
                $enabled[$sub] = false;
            }
        }

        if (in_array('ai.prompts', $this->except, true)) {
            $enabled['ai.prompts.index'] = false;
            $enabled['ai.prompts.store'] = false;
            $enabled['ai.prompts.update'] = false;
            $enabled['ai.prompts.destroy'] = false;
            $enabled['scoped.ai.prompts.index'] = false;
            $enabled['scoped.ai.prompts.store'] = false;
            $enabled['scoped.ai.prompts.update'] = false;
            $enabled['scoped.ai.prompts.destroy'] = false;
        }

        if (in_array('ai', $this->except, true)) {
            $enabled['ai.route'] = false;
            $enabled['ai.query'] = false;
            $enabled['ai.compound'] = false;
            $enabled['ai.chart_resolve'] = false;
            $enabled['ai.summarize'] = false;
            $enabled['ai.import_assist'] = false;
            $enabled['ai.action.propose'] = false;
            $enabled['ai.action.items'] = false;
            $enabled['ai.batch_edits'] = false;
            $enabled['ai.conditional_formatting'] = false;
            $enabled['ai.formula'] = false;
            $enabled['ai.saved_views'] = false;
            $enabled['ai.quick_create'] = false;
            $enabled['ai.investigate'] = false;
            $enabled['ai.what_if'] = false;
            $enabled['ai.impact_preview'] = false;
            $enabled['ai.approval_triage'] = false;
            $enabled['ai.diagnose'] = false;
            $enabled['ai.prompts.index'] = false;
            $enabled['ai.prompts.store'] = false;
            $enabled['ai.prompts.update'] = false;
            $enabled['ai.prompts.destroy'] = false;
            $enabled['ai.feedback'] = false;
            $enabled['scoped.ai.route'] = false;
            $enabled['scoped.ai.query'] = false;
            $enabled['scoped.ai.compound'] = false;
            $enabled['scoped.ai.chart_resolve'] = false;
            $enabled['scoped.ai.summarize'] = false;
            $enabled['scoped.ai.import_assist'] = false;
            $enabled['scoped.ai.action.propose'] = false;
            $enabled['scoped.ai.action.items'] = false;
            $enabled['scoped.ai.batch_edits'] = false;
            $enabled['scoped.ai.conditional_formatting'] = false;
            $enabled['scoped.ai.formula'] = false;
            $enabled['scoped.ai.saved_views'] = false;
            $enabled['scoped.ai.quick_create'] = false;
            $enabled['scoped.ai.investigate'] = false;
            $enabled['scoped.ai.what_if'] = false;
            $enabled['scoped.ai.impact_preview'] = false;
            $enabled['scoped.ai.approval_triage'] = false;
            $enabled['scoped.ai.diagnose'] = false;
            $enabled['scoped.ai.prompts.index'] = false;
            $enabled['scoped.ai.prompts.store'] = false;
            $enabled['scoped.ai.prompts.update'] = false;
            $enabled['scoped.ai.prompts.destroy'] = false;
            $enabled['scoped.ai.feedback'] = false;
        }

        if (in_array('scoped.ai.*', $this->except, true)) {
            $enabled['scoped.ai.route'] = false;
            $enabled['scoped.ai.query'] = false;
            $enabled['scoped.ai.compound'] = false;
            $enabled['scoped.ai.chart_resolve'] = false;
            $enabled['scoped.ai.summarize'] = false;
            $enabled['scoped.ai.import_assist'] = false;
            $enabled['scoped.ai.action.propose'] = false;
            $enabled['scoped.ai.action.items'] = false;
            $enabled['scoped.ai.batch_edits'] = false;
            $enabled['scoped.ai.conditional_formatting'] = false;
            $enabled['scoped.ai.formula'] = false;
            $enabled['scoped.ai.saved_views'] = false;
            $enabled['scoped.ai.quick_create'] = false;
            $enabled['scoped.ai.investigate'] = false;
            $enabled['scoped.ai.what_if'] = false;
            $enabled['scoped.ai.impact_preview'] = false;
            $enabled['scoped.ai.approval_triage'] = false;
            $enabled['scoped.ai.diagnose'] = false;
            $enabled['scoped.ai.prompts.index'] = false;
            $enabled['scoped.ai.prompts.store'] = false;
            $enabled['scoped.ai.prompts.update'] = false;
            $enabled['scoped.ai.prompts.destroy'] = false;
            $enabled['scoped.ai.feedback'] = false;
        }

        if (in_array('history', $this->except, true)) {
            $enabled['row.history'] = false;
            $enabled['row.history.snapshot'] = false;
            $enabled['row.history.revert'] = false;
            $enabled['scoped.row.history'] = false;
            $enabled['scoped.row.history.snapshot'] = false;
            $enabled['scoped.row.history.revert'] = false;
        }

        if (in_array('frozen_snapshots', $this->except, true)) {
            $enabled['frozen_snapshots.index'] = false;
            $enabled['frozen_snapshots.store'] = false;
            $enabled['frozen_snapshots.show'] = false;
            $enabled['frozen_snapshots.status'] = false;
            $enabled['frozen_snapshots.sign_off'] = false;
            $enabled['frozen_snapshots.export'] = false;
            $enabled['frozen_snapshots.diff'] = false;
            $enabled['frozen_snapshots.destroy'] = false;
            $enabled['scoped.frozen_snapshots.index'] = false;
            $enabled['scoped.frozen_snapshots.store'] = false;
            $enabled['scoped.frozen_snapshots.show'] = false;
            $enabled['scoped.frozen_snapshots.status'] = false;
            $enabled['scoped.frozen_snapshots.sign_off'] = false;
            $enabled['scoped.frozen_snapshots.export'] = false;
            $enabled['scoped.frozen_snapshots.diff'] = false;
            $enabled['scoped.frozen_snapshots.destroy'] = false;
        }

        if (in_array('feeds', $this->except, true)) {
            $enabled['feeds.index'] = false;
            $enabled['feeds.store'] = false;
            $enabled['feeds.destroy'] = false;
            $enabled['feeds.show'] = false;
        }

        if (in_array('portals', $this->except, true)) {
            $enabled['portals.index'] = false;
            $enabled['portals.store'] = false;
            $enabled['portals.destroy'] = false;
        }

        if (in_array('portal', $this->except, true)) {
            foreach ([
                'portal.show',
                'portal.otp.request',
                'portal.otp.verify',
                'portal.logout',
                'portal.get',
                'portal.set',
                'portal.action',
                'portal.action.modal',
                'portal.comments.index',
                'portal.attachment.index',
                'portal.attachment.upload',
                'portal.attachment.preview',
                'portal.attachment.download',
                'portal.attachment.delete',
                'portal.export',
            ] as $portalEp) {
                $enabled[$portalEp] = false;
            }
        }

        if (in_array('hygiene', $this->except, true) || in_array('scoped.hygiene.*', $this->except, true)) {
            $hygieneDisableAll = in_array('hygiene', $this->except, true);
            foreach ([
                'hygiene.index',
                'hygiene.scan',
                'hygiene.scan.status',
                'hygiene.duplicates.dismiss',
                'hygiene.duplicates.restore',
            ] as $hygieneEp) {
                if ($hygieneDisableAll) {
                    $enabled[$hygieneEp] = false;
                }
                $enabled['scoped.'.$hygieneEp] = false;
            }
        }

        if (in_array('scoped', $this->except, true)) {
            foreach (array_keys($enabled) as $ep) {
                if (str_starts_with($ep, 'scoped.')) {
                    $enabled[$ep] = false;
                }
            }
        }

        foreach (array_keys($enabled) as $ep) {
            if (str_starts_with($ep, 'scoped.') && in_array($ep, $this->except, true)) {
                $enabled[$ep] = false;
            }
        }

        if (! $commentsConfigured) {
            $enabled['comments.index'] = false;
            $enabled['comments.mentions'] = false;
            $enabled['scoped.comments.index'] = false;
            $enabled['scoped.comments.mentions'] = false;
        }

        if (! $feedsConfigured) {
            $enabled['feeds.index'] = false;
            $enabled['feeds.store'] = false;
            $enabled['feeds.destroy'] = false;
            $enabled['feeds.show'] = false;
        }

        if (! $portalsConfigured) {
            foreach ([
                'portals.index',
                'portals.store',
                'portals.destroy',
                'portal.show',
                'portal.otp.request',
                'portal.otp.verify',
                'portal.logout',
                'portal.get',
                'portal.set',
                'portal.action',
                'portal.action.modal',
                'portal.comments.index',
                'portal.attachment.index',
                'portal.attachment.upload',
                'portal.attachment.preview',
                'portal.attachment.download',
                'portal.attachment.delete',
                'portal.export',
            ] as $portalEp) {
                $enabled[$portalEp] = false;
            }
        }

        if (! $hygieneConfigured) {
            foreach ([
                'hygiene.index',
                'hygiene.scan',
                'hygiene.scan.status',
                'hygiene.duplicates.dismiss',
                'hygiene.duplicates.restore',
                'scoped.hygiene.index',
                'scoped.hygiene.scan',
                'scoped.hygiene.scan.status',
                'scoped.hygiene.duplicates.dismiss',
                'scoped.hygiene.duplicates.restore',
            ] as $hygieneEp) {
                $enabled[$hygieneEp] = false;
            }
        }

        if (! $duplicatesConfigured) {
            $enabled['hygiene.duplicates.dismiss'] = false;
            $enabled['hygiene.duplicates.restore'] = false;
            $enabled['scoped.hygiene.duplicates.dismiss'] = false;
            $enabled['scoped.hygiene.duplicates.restore'] = false;
        }

        return $enabled;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOwnGroupAttributes(string $localName): array
    {
        $attributes = [
            'as' => "{$localName}.",
        ];

        $middleware = array_values(array_unique(array_merge(
            $this->resolveDefaultMiddleware(),
            $this->middleware,
        )));

        if ($middleware !== []) {
            $attributes['middleware'] = $middleware;
        }

        if ($this->domain !== null) {
            $attributes['domain'] = $this->domain;
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function resolveDefaultMiddleware(): array
    {
        $configured = ContainerConfig::get('tabula.routing.middleware', ['web']);

        if (! is_array($configured)) {
            return ['web'];
        }

        return array_values(array_filter(array_map('strval', $configured)));
    }

    private function applyRouteOptions(Route $route, string $endpoint, ?string $getThrottle = null, ?string $aiThrottle = null): void
    {
        if ($this->wheres !== []) {
            $route->where($this->wheres);
        }

        if ($this->scopeBindings) {
            $route->scopeBindings();
        }

        if (in_array($endpoint, ['get', 'scoped.get', 'tree.children', 'scoped.tree.children', 'comments.index', 'scoped.comments.index', 'attachment.index', 'scoped.attachment.index', 'feeds.index', 'portals.index'], true) && $getThrottle !== null) {
            $route->middleware("throttle:{$getThrottle}");
        }

        if ($endpoint === 'feeds.show') {
            $this->applyThrottleMiddleware($route, 'tabula.routing.feeds_read_throttle', '30,1', 'tabula-feeds-read');
        }

        if (in_array($endpoint, ['feeds.store', 'feeds.destroy'], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.feeds_manage_throttle', '20,1', 'tabula-feeds-manage');
        }

        if (in_array($endpoint, [
            'portal.show',
            'portal.get',
            'portal.action.modal',
            'portal.comments.index',
            'portal.attachment.index',
            'portal.attachment.preview',
            'portal.attachment.download',
        ], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.portal_read_throttle', '60,1', 'tabula-portal-read');
        }

        if (in_array($endpoint, ['portal.otp.request', 'portal.otp.verify'], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.portal_otp_throttle', '5,15', 'tabula-portal-otp');
        }

        if (in_array($endpoint, [
            'portals.store',
            'portals.destroy',
            'portal.logout',
            'portal.set',
            'portal.action',
            'portal.attachment.upload',
            'portal.attachment.delete',
        ], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.portal_write_throttle', '30,1', 'tabula-portal-write');
        }

        if (in_array($endpoint, [
            'hygiene.index',
            'hygiene.scan.status',
            'hygiene.duplicates.dismiss',
            'hygiene.duplicates.restore',
            'scoped.hygiene.index',
            'scoped.hygiene.scan.status',
            'scoped.hygiene.duplicates.dismiss',
            'scoped.hygiene.duplicates.restore',
        ], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.hygiene_throttle', '60,1', 'tabula-hygiene');
        }

        if (in_array($endpoint, ['hygiene.scan', 'scoped.hygiene.scan'], true)) {
            $this->applyThrottleMiddleware($route, 'tabula.routing.hygiene_scan_throttle', '10,1', 'tabula-hygiene-scan');
        }

        if (in_array($endpoint, ['row.history', 'row.history.snapshot', 'scoped.row.history', 'scoped.row.history.snapshot'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.history_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['row.history.revert', 'scoped.row.history.revert'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.history_revert_throttle', '30,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['comments.mentions', 'scoped.comments.mentions'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.comments_mentions_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['attachment.preview', 'attachment.download', 'scoped.attachment.preview', 'scoped.attachment.download'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.attachments.throttle_download', '120,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['attachment.upload', 'scoped.attachment.upload'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.attachments.throttle_upload', '30,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['attachment.delete', 'scoped.attachment.delete'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.attachments.throttle_delete', '30,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['action.preview', 'scoped.action.preview'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.action_preview_throttle', '30,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['export', 'scoped.export', 'frozen_snapshots.export', 'scoped.frozen_snapshots.export', 'portal.export'], true)) {
            $this->applyThrottleMiddleware(
                $route,
                'tabula.routing.export_throttle',
                '10,1',
                $endpoint === 'portal.export' ? 'tabula-portal-export' : null,
            );
        }

        if (in_array($endpoint, [
            'frozen_snapshots.index',
            'frozen_snapshots.show',
            'frozen_snapshots.status',
            'frozen_snapshots.diff',
            'scoped.frozen_snapshots.index',
            'scoped.frozen_snapshots.show',
            'scoped.frozen_snapshots.status',
            'scoped.frozen_snapshots.diff',
        ], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.frozen_snapshot_read_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, [
            'frozen_snapshots.store',
            'frozen_snapshots.sign_off',
            'frozen_snapshots.destroy',
            'scoped.frozen_snapshots.store',
            'scoped.frozen_snapshots.sign_off',
            'scoped.frozen_snapshots.destroy',
        ], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.frozen_snapshot_capture_throttle', '10,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['filter.options', 'scoped.filter.options'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.filter_options_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['reveal', 'scoped.reveal'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.reveal_throttle', '30,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['reveal.copy', 'scoped.reveal.copy'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.reveal_copy_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['ai.approval_triage', 'scoped.ai.approval_triage'], true)) {
            $throttle = $aiThrottle
                ?? $this->resolveConfiguredThrottle('tabula.routing.ai_approval_triage_throttle', '')
                ?? $this->resolveConfiguredThrottle('tabula.routing.ai_throttle', '20,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        } elseif (in_array($endpoint, ['ai.chart_resolve', 'scoped.ai.chart_resolve'], true)) {
            $throttle = $getThrottle ?? $aiThrottle ?? $this->resolveConfiguredThrottle('tabula.routing.ai_throttle', '20,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        } elseif (in_array($endpoint, [
            'ai.route',
            'ai.query',
            'ai.compound',
            'ai.summarize',
            'ai.import_assist',
            'ai.batch_edits',
            'ai.conditional_formatting',
            'ai.formula',
            'ai.saved_views',
            'ai.quick_create',
            'ai.investigate',
            'ai.what_if',
            'ai.impact_preview',
            'ai.diagnose',
            'ai.prompts.index',
            'ai.prompts.store',
            'ai.prompts.update',
            'ai.prompts.destroy',
            'scoped.ai.route',
            'scoped.ai.query',
            'scoped.ai.compound',
            'scoped.ai.summarize',
            'scoped.ai.import_assist',
            'scoped.ai.batch_edits',
            'scoped.ai.conditional_formatting',
            'scoped.ai.formula',
            'scoped.ai.saved_views',
            'scoped.ai.quick_create',
            'scoped.ai.investigate',
            'scoped.ai.what_if',
            'scoped.ai.impact_preview',
            'scoped.ai.diagnose',
            'scoped.ai.prompts.index',
            'scoped.ai.prompts.store',
            'scoped.ai.prompts.update',
            'scoped.ai.prompts.destroy',
        ], true)) {
            $throttle = $aiThrottle ?? $this->resolveConfiguredThrottle('tabula.routing.ai_throttle', '20,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['ai.action.propose', 'scoped.ai.action.propose'], true)) {
            $throttle = $aiThrottle ?? $this->resolveConfiguredThrottle('tabula.routing.ai_action_propose_throttle', '20,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['ai.action.items', 'scoped.ai.action.items'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.ai_action_items_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (in_array($endpoint, ['ai.feedback', 'scoped.ai.feedback'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.ai_feedback_throttle', '60,1');

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (isset($this->endpointMiddleware[$endpoint]) && $this->endpointMiddleware[$endpoint] !== []) {
            $route->middleware($this->endpointMiddleware[$endpoint]);
        }
    }

    private function applyExternalMiddlewareIsolation(Route $route, string $excludedConfigKey, string $extraConfigKey): void
    {
        $configuredExcluded = ContainerConfig::get($excludedConfigKey, []);
        $excluded = is_array($configuredExcluded)
            ? array_values(array_filter(array_map('strval', $configuredExcluded)))
            : [];

        $excluded = array_values(array_unique(array_merge($excluded, $this->middleware)));

        if ($excluded !== []) {
            $route->withoutMiddleware($excluded);
        }

        $configuredExtra = ContainerConfig::get($extraConfigKey, []);

        if (is_array($configuredExtra)) {
            $extra = array_values(array_filter(array_map('strval', $configuredExtra)));

            if ($extra !== []) {
                $route->middleware($extra);
            }
        }
    }

    private function withoutCsrfMiddleware(Route $route): void
    {
        $candidates = [
            'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
            'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
            'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        ];

        $toRemove = array_values(array_filter(
            $candidates,
            static fn (string $class): bool => class_exists($class),
        ));

        if ($toRemove !== []) {
            $route->withoutMiddleware($toRemove);
        }
    }

    private function applyThrottleMiddleware(Route $route, string $configKey, string $default, ?string $bucketPrefix = null): void
    {
        $throttle = $this->resolveConfiguredThrottle($configKey, $default);

        if ($throttle === null) {
            return;
        }

        // Append a bucket prefix only to two-part inline limits (e.g. "10,1") so named limiters and explicit 3-part configs stay intact.
        if ($bucketPrefix !== null && $bucketPrefix !== '' && substr_count($throttle, ',') === 1) {
            $route->middleware("throttle:{$throttle},{$bucketPrefix}");

            return;
        }

        $route->middleware("throttle:{$throttle}");
    }

    private function resolveConfiguredThrottle(string $configKey, string $default): ?string
    {
        $throttle = ContainerConfig::get($configKey, $default);

        if (is_int($throttle) || is_float($throttle)) {
            return max(1, (int) $throttle).',1';
        }

        if (! is_string($throttle)) {
            return null;
        }

        $trimmed = trim($throttle);

        if ($trimmed === '') {
            return null;
        }

        return ctype_digit($trimmed) ? "{$trimmed},1" : $trimmed;
    }

    /**
     * Determine whether opt-in attachment routes should be registered for this table (0 routes when unused).
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{read: bool, upload: bool, delete: bool}
     */
    private function resolveAttachmentRouteCapabilities(AbstractTable $table, TableConfig $tableConfig): array
    {
        if ($this->withoutAttachmentsCalled) {
            return ['read' => false, 'upload' => false, 'delete' => false];
        }

        $attachmentConfig = $tableConfig->getAttachmentConfig();

        if ($attachmentConfig !== null && ! $attachmentConfig->isEnabled() && ! $this->withAttachmentsCalled) {
            return ['read' => false, 'upload' => false, 'delete' => false];
        }

        $read = false;
        $upload = false;
        $delete = false;

        if ($attachmentConfig !== null && $attachmentConfig->isEnabled()) {
            $read = true;
            $upload = $attachmentConfig->allowsUpload();
            $delete = $attachmentConfig->allowsDelete();
        }

        try {
            $probeRequest = new Request;

            foreach ($table->columns() as $item) {
                $columns = $item instanceof ColumnGroup
                    ? $item->flattenColumns($probeRequest)
                    : ($item instanceof Column ? [$item] : []);

                foreach ($columns as $column) {
                    $component = $column->getComponent();

                    if (! $component instanceof AttachmentCell) {
                        continue;
                    }

                    $read = true;

                    if ($component->isUploadConfigured($attachmentConfig)) {
                        $upload = true;
                    }

                    if ($component->isDeleteConfigured($attachmentConfig)) {
                        $delete = true;
                    }
                }
            }
        } catch (Throwable) {
            // Preserve route:cache safety when dynamic table columns cannot be evaluated during route registration.
        }

        if ($this->withAttachmentsCalled) {
            $read = true;
            $upload = $upload || $this->withAttachmentUpload;
            $delete = $delete || $this->withAttachmentDelete;
        }

        return [
            'read' => $read,
            'upload' => $upload,
            'delete' => $delete,
        ];
    }

    /**
     * Determine whether opt-in hygiene and duplicate-detection routes should be registered for this table.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{issues: bool, duplicates: bool}
     */
    private function resolveHygieneRouteCapabilities(AbstractTable $table): array
    {
        if ($this->withoutHygieneCalled) {
            return ['issues' => false, 'duplicates' => false];
        }

        try {
            return [
                'issues' => $table->dataHygiene() !== null,
                'duplicates' => $table->duplicateDetection() !== null,
            ];
        } catch (Throwable) {
            // Preserve route:cache safety when dynamic table config cannot be evaluated during route registration.
            return ['issues' => false, 'duplicates' => false];
        }
    }
}
