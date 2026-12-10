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
use Tabula\Http\Controllers\TableAiController;
use Tabula\Http\Controllers\TableAttachmentController;
use Tabula\Http\Controllers\TableEmbedController;
use Tabula\Http\Controllers\TableExportController;
use Tabula\Http\Controllers\TableFilterOptionsController;
use Tabula\Http\Controllers\TableGetController;
use Tabula\Http\Controllers\TableImportController;
use Tabula\Http\Controllers\TableLockController;
use Tabula\Http\Controllers\TablePageController;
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
        $importErrorsUri = "{$importUri}/{importId}/errors";
        $importStatusUri = "{$importUri}/{importId}";
        $filterOptionsUri = $baseUri === '' ? 'filters/{filter}/options' : "{$baseUri}/filters/{filter}/options";
        $rowDetailsUri = $baseUri === '' ? 'row/{rowKey}/details' : "{$baseUri}/row/{rowKey}/details";
        $treeChildrenUri = $baseUri === '' ? 'tree/{rowKey}/children' : "{$baseUri}/tree/{rowKey}/children";
        $attachmentsRowColUri = $baseUri === '' ? 'attachments/{rowKey}/{column}' : "{$baseUri}/attachments/{rowKey}/{column}";
        $attachmentsItemUri = "{$attachmentsRowColUri}/{attachmentId}";
        $attachmentsPreviewUri = "{$attachmentsItemUri}/preview";
        $attachmentsDownloadUri = "{$attachmentsItemUri}/download";
        $aiQueryUri = $baseUri === '' ? 'ai/query' : "{$baseUri}/ai/query";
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
        $aiApprovalTriageUri = $baseUri === '' ? 'ai/approval-triage' : "{$baseUri}/ai/approval-triage";
        $aiDiagnoseUri = $baseUri === '' ? 'ai/diagnose' : "{$baseUri}/ai/diagnose";
        $aiPromptsUri = $baseUri === '' ? 'ai/prompts' : "{$baseUri}/ai/prompts";
        $aiPromptItemUri = "{$aiPromptsUri}/{promptId}";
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
            $importErrorsUri,
            $importStatusUri,
            $filterOptionsUri,
            $rowDetailsUri,
            $treeChildrenUri,
            $attachmentsRowColUri,
            $attachmentsPreviewUri,
            $attachmentsDownloadUri,
            $attachmentsItemUri,
            $aiQueryUri,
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
            $aiApprovalTriageUri,
            $aiDiagnoseUri,
            $aiPromptsUri,
            $aiPromptItemUri,
            $scopedUri,
            $getThrottle,
            $aiThrottle,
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

            if ($enabled['tree.children']) {
                $treeChildrenRoute = $this->router->get($treeChildrenUri, TableTreeChildrenController::class)->name('tree.children');
                $this->applyRouteOptions($treeChildrenRoute, 'tree.children', $getThrottle);
                $endpoints['tree.children'] = (string) $treeChildrenRoute->getName();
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

            if ($enabled['ai.query']) {
                $aiQueryRoute = $this->router->post($aiQueryUri, [TableAiController::class, 'query'])->name('ai.query');
                $this->applyRouteOptions($aiQueryRoute, 'ai.query', $getThrottle, $aiThrottle);
                $endpoints['ai.query'] = (string) $aiQueryRoute->getName();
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
            'scoped.import.errors' => ['get', "{$scopedUri}/import/{importId}/errors", 'importErrors'],
            'scoped.import' => ['post', "{$scopedUri}/import", 'import'],
            'scoped.import.status' => ['get', "{$scopedUri}/import/{importId}", 'importStatus'],
            'scoped.filter.options' => ['get', "{$scopedUri}/filters/{filter}/options", 'filterOptions'],
            'scoped.row.details' => ['get', "{$scopedUri}/row/{rowKey}/details", 'rowDetails'],
            'scoped.tree.children' => ['get', "{$scopedUri}/tree/{rowKey}/children", 'treeChildren'],
            'scoped.attachment.index' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}", 'attachmentsIndex'],
            'scoped.attachment.preview' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}/preview", 'attachmentPreview'],
            'scoped.attachment.download' => ['get', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}/download", 'attachmentDownload'],
            'scoped.attachment.upload' => ['post', "{$scopedUri}/attachments/{rowKey}/{column}", 'attachmentUpload'],
            'scoped.attachment.delete' => ['delete', "{$scopedUri}/attachments/{rowKey}/{column}/{attachmentId}", 'attachmentDelete'],
            'scoped.ai.query' => ['post', "{$scopedUri}/ai/query", 'aiQuery'],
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
            'scoped.ai.approval_triage' => ['post', "{$scopedUri}/ai/approval-triage", 'aiApprovalTriage'],
            'scoped.ai.diagnose' => ['post', "{$scopedUri}/ai/diagnose", 'aiDiagnose'],
            'scoped.ai.prompts.index' => ['get', "{$scopedUri}/ai/prompts", 'aiPromptsIndex'],
            'scoped.ai.prompts.store' => ['post', "{$scopedUri}/ai/prompts", 'aiPromptsStore'],
            'scoped.ai.prompts.update' => ['patch', "{$scopedUri}/ai/prompts/{promptId}", 'aiPromptsUpdate'],
            'scoped.ai.prompts.destroy' => ['delete', "{$scopedUri}/ai/prompts/{promptId}", 'aiPromptsDestroy'],
        ];

        foreach ($definitions as $key => [$method, $uri, $actionMethod]) {
            if (! ($enabled[$key] ?? false)) {
                continue;
            }

            $route = $this->router->{$method}($uri, [TableSubTableController::class, $actionMethod])->name($key);
            if ($key === 'scoped.lock.release') {
                $this->withoutCsrfMiddleware($route);
            }
            $this->applyRouteOptions($route, $key, $getThrottle, $aiThrottle);
            $endpoints[$key] = (string) $route->getName();
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, bool>
     */
    private function resolveEnabledEndpoints(AbstractTable $table, TableConfig $tableConfig): array
    {
        $attachmentCaps = $this->resolveAttachmentRouteCapabilities($table, $tableConfig);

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
            'import.errors' => true,
            'import' => true,
            'import.status' => true,
            'filter.options' => true,
            'row.details' => true,
            'tree.children' => true,
            'attachment.index' => $attachmentCaps['read'],
            'attachment.preview' => $attachmentCaps['read'],
            'attachment.download' => $attachmentCaps['read'],
            'attachment.upload' => $attachmentCaps['upload'],
            'attachment.delete' => $attachmentCaps['delete'],
            'ai.query' => true,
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
            'ai.approval_triage' => true,
            'ai.diagnose' => true,
            'ai.prompts.index' => true,
            'ai.prompts.store' => true,
            'ai.prompts.update' => true,
            'ai.prompts.destroy' => true,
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
            'scoped.import.errors' => true,
            'scoped.import' => true,
            'scoped.import.status' => true,
            'scoped.filter.options' => true,
            'scoped.row.details' => true,
            'scoped.tree.children' => true,
            'scoped.attachment.index' => $attachmentCaps['read'],
            'scoped.attachment.preview' => $attachmentCaps['read'],
            'scoped.attachment.download' => $attachmentCaps['read'],
            'scoped.attachment.upload' => $attachmentCaps['upload'],
            'scoped.attachment.delete' => $attachmentCaps['delete'],
            'scoped.ai.query' => true,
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
            'scoped.ai.approval_triage' => true,
            'scoped.ai.diagnose' => true,
            'scoped.ai.prompts.index' => true,
            'scoped.ai.prompts.store' => true,
            'scoped.ai.prompts.update' => true,
            'scoped.ai.prompts.destroy' => true,
        ];

        if ($this->only !== null) {
            $enabled['page'] = $this->hasPage && in_array('page', $this->only, true);
            $enabled['get'] = in_array('get', $this->only, true);
            $enabled['embed'] = in_array('embed', $this->only, true);
            $enabled['set'] = in_array('set', $this->only, true);
            $enabled['lock.release'] = $enabled['set'] || in_array('lock.release', $this->only, true);
            $enabled['filter.options'] = in_array('filter.options', $this->only, true);
            $enabled['row.details'] = in_array('row.details', $this->only, true);
            $enabled['tree.children'] = in_array('tree.children', $this->only, true);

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
            $enabled['import'] = $importGroupEnabled;
            $enabled['import.template'] = $importGroupEnabled || in_array('import.template', $this->only, true);
            $enabled['import.preview'] = $importGroupEnabled || in_array('import.preview', $this->only, true);
            $enabled['import.errors'] = $importGroupEnabled || in_array('import.errors', $this->only, true);
            $enabled['import.status'] = $importGroupEnabled || in_array('import.status', $this->only, true);

            $aiGroupEnabled = in_array('ai', $this->only, true);
            $aiPromptsGroupEnabled = $aiGroupEnabled || in_array('ai.prompts', $this->only, true);
            $enabled['ai.query'] = $aiGroupEnabled || in_array('ai.query', $this->only, true);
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
            $enabled['ai.approval_triage'] = $aiGroupEnabled || in_array('ai.approval_triage', $this->only, true);
            $enabled['ai.diagnose'] = $aiGroupEnabled || in_array('ai.diagnose', $this->only, true);
            $enabled['ai.prompts.index'] = $aiPromptsGroupEnabled || in_array('ai.prompts.index', $this->only, true);
            $enabled['ai.prompts.store'] = $aiPromptsGroupEnabled || in_array('ai.prompts.store', $this->only, true);
            $enabled['ai.prompts.update'] = $aiPromptsGroupEnabled || in_array('ai.prompts.update', $this->only, true);
            $enabled['ai.prompts.destroy'] = $aiPromptsGroupEnabled || in_array('ai.prompts.destroy', $this->only, true);

            $scopedEnabled = in_array('scoped', $this->only, true);
            $scopedAiWildcard = in_array('scoped.ai.*', $this->only, true);
            $scopedAttachmentWildcard = in_array('scoped.attachments', $this->only, true)
                || in_array('scoped.attachment.*', $this->only, true);

            foreach (array_keys($enabled) as $ep) {
                if (str_starts_with($ep, 'scoped.attachment.')) {
                    $shortEp = substr($ep, strlen('scoped.'));
                    $enabled[$ep] = ($scopedEnabled && ($enabled[$shortEp] ?? false))
                        || $scopedAttachmentWildcard
                        || in_array($ep, $this->only, true);
                } elseif (str_starts_with($ep, 'scoped.')) {
                    $enabled[$ep] = $scopedEnabled
                        || ($scopedAiWildcard && str_starts_with($ep, 'scoped.ai.'))
                        || in_array($ep, $this->only, true);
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
            $enabled['import.errors'] = false;
            $enabled['import.status'] = false;
            $enabled['scoped.import'] = false;
            $enabled['scoped.import.template'] = false;
            $enabled['scoped.import.preview'] = false;
            $enabled['scoped.import.errors'] = false;
            $enabled['scoped.import.status'] = false;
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

        foreach ([
            'import.template',
            'import.preview',
            'import.errors',
            'import.status',
            'filter.options',
            'row.details',
            'tree.children',
            'attachment.index',
            'attachment.preview',
            'attachment.download',
            'attachment.upload',
            'attachment.delete',
            'ai.query',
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
            'ai.approval_triage',
            'ai.diagnose',
            'ai.prompts.index',
            'ai.prompts.store',
            'ai.prompts.update',
            'ai.prompts.destroy',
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
            $enabled['ai.query'] = false;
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
            $enabled['ai.approval_triage'] = false;
            $enabled['ai.diagnose'] = false;
            $enabled['ai.prompts.index'] = false;
            $enabled['ai.prompts.store'] = false;
            $enabled['ai.prompts.update'] = false;
            $enabled['ai.prompts.destroy'] = false;
            $enabled['scoped.ai.query'] = false;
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
            $enabled['scoped.ai.approval_triage'] = false;
            $enabled['scoped.ai.diagnose'] = false;
            $enabled['scoped.ai.prompts.index'] = false;
            $enabled['scoped.ai.prompts.store'] = false;
            $enabled['scoped.ai.prompts.update'] = false;
            $enabled['scoped.ai.prompts.destroy'] = false;
        }

        if (in_array('scoped.ai.*', $this->except, true)) {
            $enabled['scoped.ai.query'] = false;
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
            $enabled['scoped.ai.approval_triage'] = false;
            $enabled['scoped.ai.diagnose'] = false;
            $enabled['scoped.ai.prompts.index'] = false;
            $enabled['scoped.ai.prompts.store'] = false;
            $enabled['scoped.ai.prompts.update'] = false;
            $enabled['scoped.ai.prompts.destroy'] = false;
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

        if (in_array($endpoint, ['get', 'scoped.get', 'tree.children', 'scoped.tree.children', 'attachment.index', 'scoped.attachment.index'], true) && $getThrottle !== null) {
            $route->middleware("throttle:{$getThrottle}");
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

        if (in_array($endpoint, ['export', 'scoped.export'], true)) {
            $throttle = $this->resolveConfiguredThrottle('tabula.routing.export_throttle', '10,1');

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
            'ai.query',
            'ai.summarize',
            'ai.import_assist',
            'ai.batch_edits',
            'ai.conditional_formatting',
            'ai.formula',
            'ai.saved_views',
            'ai.quick_create',
            'ai.investigate',
            'ai.what_if',
            'ai.diagnose',
            'ai.prompts.index',
            'ai.prompts.store',
            'ai.prompts.update',
            'ai.prompts.destroy',
            'scoped.ai.query',
            'scoped.ai.summarize',
            'scoped.ai.import_assist',
            'scoped.ai.batch_edits',
            'scoped.ai.conditional_formatting',
            'scoped.ai.formula',
            'scoped.ai.saved_views',
            'scoped.ai.quick_create',
            'scoped.ai.investigate',
            'scoped.ai.what_if',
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

        if (isset($this->endpointMiddleware[$endpoint]) && $this->endpointMiddleware[$endpoint] !== []) {
            $route->middleware($this->endpointMiddleware[$endpoint]);
        }
    }

    private function withoutCsrfMiddleware(Route $route): void
    {
        $candidates = [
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
}
