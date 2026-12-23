<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;
use ReflectionFunction;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Comments\CommentService;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\History\ChangeHistoryConfig;
use Tabula\Imports\ImportConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Query\TablePrefill;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use Tabula\Views\Modes\TreeGridView;

/**
 * Singleton registry mapping Route::table() definitions by route name and table class.
 */
final class TableRouteRegistry
{
    /** @var array<string, TableRouteDefinition> */
    private array $byRouteName = [];

    /** @var array<string, list<TableRouteDefinition>> */
    private array $byTableClass = [];

    /** @var array<string, TableRouteDefinition> */
    private array $byTableAndPrefix = [];

    public function __construct(
        private readonly Router $router,
        private readonly ?AiActionCatalogBuilder $actionCatalogBuilder = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?FrozenSnapshotManager $frozenSnapshotManager = null,
        private readonly ?CommentService $commentService = null,
    ) {}

    public function register(TableRouteDefinition $definition): void
    {
        $compoundKey = "{$definition->tableClass}::{$definition->routeNamePrefix}";
        $this->byTableAndPrefix[$compoundKey] = $definition;

        $existing = $this->byTableClass[$definition->tableClass] ?? [];
        $updated = [];
        $replaced = false;

        foreach ($existing as $item) {
            if ($item->routeNamePrefix === $definition->routeNamePrefix) {
                $updated[] = $definition;
                $replaced = true;
            } else {
                $updated[] = $item;
            }
        }

        if (! $replaced) {
            $updated[] = $definition;
        }

        $this->byTableClass[$definition->tableClass] = $updated;

        foreach ($definition->endpoints as $routeName) {
            $this->byRouteName[$routeName] = $definition;
        }
    }

    public function findByRouteName(?string $routeName): ?TableRouteDefinition
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        return $this->byRouteName[$routeName] ?? null;
    }

    /**
     * @return list<class-string<AbstractTable>>
     */
    public function allTableClasses(): array
    {
        return array_keys($this->byTableClass);
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @return list<TableRouteDefinition>
     */
    public function definitionsForTable(string $tableClass): array
    {
        return $this->byTableClass[$tableClass] ?? [];
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function resolveForTable(string $tableClass, ?string $routeNamePrefix = null): ?TableRouteDefinition
    {
        if ($routeNamePrefix !== null && $routeNamePrefix !== '') {
            return $this->byTableAndPrefix["{$tableClass}::{$routeNamePrefix}"] ?? null;
        }

        $definitions = $this->byTableClass[$tableClass] ?? [];

        if ($definitions === []) {
            return null;
        }

        if (count($definitions) > 1) {
            $prefixes = array_values(array_map(
                static fn (TableRouteDefinition $definition): string => $definition->routeNamePrefix,
                $definitions,
            ));

            throw AmbiguousTableRouteException::forTable($tableClass, $prefixes);
        }

        return $definitions[0];
    }

    /**
     * @return array<string, string|null>
     */
    public function endpointsFor(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $scopeToken = $table->context()->scopeToken();

        if ($scopeToken !== null && $scopeToken !== '') {
            $rootClass = $table->context()->rootTableClass() ?? $table::class;
            $rootPrefix = $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix();
            $definition = $this->resolveForTable($rootClass, $rootPrefix);

            if ($definition === null) {
                return [];
            }

            return $this->buildScopedEndpoints($definition, $table, $config, $request, $scopeToken);
        }

        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null) {
            return [];
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $urls = [];

        foreach ($definition->endpoints as $capability => $routeName) {
            if (in_array($capability, [
                'export.status',
                'export.download',
                'export.approve',
                'export.reject',
                'import.status',
                'import.errors',
                'import.profiles.store',
                'import.profiles.update',
                'import.profiles.destroy',
                'lock.release',
                'embed',
                'attachment.preview',
                'attachment.download',
                'ai.prompts.store',
                'ai.prompts.destroy',
                'frozen_snapshots.store',
                'frozen_snapshots.show',
                'frozen_snapshots.status',
                'frozen_snapshots.sign_off',
                'frozen_snapshots.export',
                'frozen_snapshots.diff',
                'frozen_snapshots.destroy',
                'feeds.store',
                'feeds.destroy',
                'feeds.show',
                'portals.store',
                'portals.destroy',
                'hygiene.scan.status',
                'hygiene.duplicates.restore',
            ], true) || str_starts_with($capability, 'portal.')) {
                continue;
            }

            if (str_starts_with($capability, 'scoped.') && $capability !== 'scoped.get') {
                continue;
            }

            $url = $this->generateEndpointUrl($routeName, $normalizedParams);

            if ($url === null) {
                continue;
            }

            $key = match ($capability) {
                'action.preview' => 'action_preview',
                'action.modal' => 'action_modal',
                'action.status' => 'action_status',
                'import.template' => 'import_template',
                'import.preview' => 'import_preview',
                'import.profiles.index' => 'import_profiles',
                'filter.options' => 'filter_options',
                'row.details' => 'row_details',
                'row.history' => 'row_history',
                'row.history.snapshot' => 'row_history_snapshot',
                'row.history.revert' => 'row_history_revert',
                'comments.index' => 'comments',
                'comments.mentions' => 'comment_mentions',
                'tree.children' => 'tree_children',
                'reveal.copy' => 'reveal_copy',
                'attachment.index' => 'attachment_index',
                'attachment.upload' => 'attachment_upload',
                'attachment.delete' => 'attachment_delete',
                'ai.route' => 'ai_route',
                'ai.query' => 'ai_query',
                'ai.compound' => 'ai_compound',
                'ai.chart_resolve' => 'ai_chart_resolve',
                'ai.summarize' => 'ai_summarize',
                'ai.import_assist' => 'ai_import_assist',
                'ai.action.propose' => 'ai_action_propose',
                'ai.action.items' => 'ai_action_items',
                'ai.batch_edits' => 'ai_batch_edits',
                'ai.conditional_formatting' => 'ai_conditional_formatting',
                'ai.formula' => 'ai_formula',
                'ai.saved_views' => 'ai_saved_views',
                'ai.quick_create' => 'ai_quick_create',
                'ai.investigate' => 'ai_investigate',
                'ai.what_if' => 'ai_what_if',
                'ai.impact_preview' => 'ai_impact_preview',
                'ai.approval_triage' => 'ai_approval_triage',
                'ai.diagnose' => 'ai_diagnose',
                'ai.prompts.index' => 'ai_prompts',
                'ai.prompts.update' => 'ai_prompt_item',
                'ai.feedback' => 'ai_feedback',
                'frozen_snapshots.index' => 'frozen_snapshots',
                'feeds.index' => 'feeds',
                'portals.index' => 'portals',
                'hygiene.index' => 'hygiene',
                'hygiene.scan' => 'hygiene_scan',
                'hygiene.duplicates.dismiss' => 'hygiene_duplicate_dismiss',
                'scoped.get' => 'scoped',
                default => $capability,
            };

            $urls[$key] = $url;
        }

        $hasTreeView = $this->hasAuthorizedTreeView($table, $config, $request);
        $breakGlassCaps = $this->resolveBreakGlassEndpointCapabilities($table, $config, $request);
        $commentUrls = $this->resolveCommentEndpointUrls($table, $config, $request, $urls);
        $attachmentUrls = $this->resolveAttachmentEndpointUrls($table, $config, $request, $urls);
        $importProfilesUrl = $this->resolveImportProfilesEndpointUrl($table, $config, $request, $urls['import_profiles'] ?? null);
        $aiUrls = $this->resolveAiEndpointUrls($table, $config, $request, $urls);
        $historyUrls = $this->resolveChangeHistoryEndpointUrls($table, $config, $request, $urls);
        $hygieneUrls = $this->resolveHygieneEndpointUrls($table, $config, $request, $urls);
        $feedsUrl = ($config->allowsFeeds() && ($config->getFeedConfig()?->isAuthorizedToCreate($request) ?? false))
            ? ($urls['feeds'] ?? null)
            : null;
        $portalConfig = $config->getPartnerPortalConfig();
        $portalsUrl = ($config->allowsPartnerPortal()
            && $portalConfig !== null
            && PolicyResolver::authorizePartnerPortalManage($portalConfig, $table, $config, $request))
            ? ($urls['portals'] ?? null)
            : null;
        $portalToken = $request->route('portalToken');
        $portalLogoutUrl = (PartnerPortalContext::isPortalRequest($request) && is_string($portalToken) && $portalToken !== '')
            ? $this->buildPortalEndpointUrl($table, $config, 'portal.logout', $portalToken)
            : null;

        return [
            'page' => $urls['page'] ?? null,
            'get' => $urls['get'] ?? '',
            'set' => $urls['set'] ?? null,
            'action' => $urls['action'] ?? null,
            'action_preview' => $urls['action_preview'] ?? null,
            'action_modal' => $urls['action_modal'] ?? null,
            'action_status' => $urls['action_status'] ?? null,
            'export' => $urls['export'] ?? null,
            'import_template' => $urls['import_template'] ?? null,
            'import_preview' => $urls['import_preview'] ?? null,
            'import' => $urls['import'] ?? null,
            'import_profiles' => $importProfilesUrl,
            'filter_options' => $urls['filter_options'] ?? null,
            'row_details' => $urls['row_details'] ?? null,
            'comments' => $commentUrls['comments'],
            'comment_mentions' => $commentUrls['comment_mentions'],
            'tree_children' => $hasTreeView ? ($urls['tree_children'] ?? null) : null,
            'reveal' => $breakGlassCaps['has_reveal'] ? ($urls['reveal'] ?? null) : null,
            'reveal_copy' => ($breakGlassCaps['has_reveal'] && $breakGlassCaps['has_copy_audit']) ? ($urls['reveal_copy'] ?? null) : null,
            'scoped' => $urls['scoped'] ?? null,
            'ai_route' => $aiUrls['ai_route'],
            'attachments' => $attachmentUrls['attachments'],
            'attachments_upload' => $attachmentUrls['attachments_upload'],
            'attachments_delete' => $attachmentUrls['attachments_delete'],
            'ai_query' => $aiUrls['ai_query'],
            'ai_compound' => $aiUrls['ai_compound'],
            'ai_chart_resolve' => $aiUrls['ai_chart_resolve'],
            'ai_summarize' => $aiUrls['ai_summarize'],
            'ai_import_assist' => $aiUrls['ai_import_assist'],
            'ai_action_propose' => $aiUrls['ai_action_propose'],
            'ai_action_items' => $aiUrls['ai_action_items'],
            'ai_batch_edits' => $aiUrls['ai_batch_edits'],
            'ai_conditional_formatting' => $aiUrls['ai_conditional_formatting'],
            'ai_formula' => $aiUrls['ai_formula'],
            'ai_saved_views' => $aiUrls['ai_saved_views'],
            'ai_quick_create' => $aiUrls['ai_quick_create'],
            'ai_investigate' => $aiUrls['ai_investigate'],
            'ai_what_if' => $aiUrls['ai_what_if'],
            'ai_impact_preview' => $aiUrls['ai_impact_preview'],
            'ai_approval_triage' => $aiUrls['ai_approval_triage'],
            'ai_diagnose' => $aiUrls['ai_diagnose'],
            'ai_prompts' => $aiUrls['ai_prompts'],
            'ai_prompt_item' => $aiUrls['ai_prompt_item'],
            'ai_feedback' => $aiUrls['ai_feedback'],
            'row_history' => $historyUrls['row_history'],
            'row_history_snapshot' => $historyUrls['row_history_snapshot'],
            'row_history_revert' => $historyUrls['row_history_revert'],
            'frozen_snapshots' => $this->resolveFrozenSnapshotsEndpointUrl($table, $config, $request, $urls),
            'feeds' => $feedsUrl,
            'portals' => $portalsUrl,
            'portal_logout' => $portalLogoutUrl,
            'hygiene' => $hygieneUrls['hygiene'],
            'hygiene_scan' => $hygieneUrls['hygiene_scan'],
            'hygiene_duplicate_dismiss' => $hygieneUrls['hygiene_duplicate_dismiss'],
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function buildScopedEndpoints(
        TableRouteDefinition $definition,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $scopeToken,
    ): array {
        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $scopedParams = array_merge($normalizedParams, ['scope' => $scopeToken]);
        $urls = [];

        foreach ($definition->endpoints as $capability => $routeName) {
            if (! str_starts_with($capability, 'scoped.')) {
                continue;
            }

            if (in_array($capability, [
                'scoped.export.status',
                'scoped.export.download',
                'scoped.export.approve',
                'scoped.export.reject',
                'scoped.import.status',
                'scoped.import.errors',
                'scoped.import.profiles.store',
                'scoped.import.profiles.update',
                'scoped.import.profiles.destroy',
                'scoped.lock.release',
                'scoped.attachment.preview',
                'scoped.attachment.download',
                'scoped.ai.prompts.store',
                'scoped.ai.prompts.destroy',
                'scoped.frozen_snapshots.store',
                'scoped.frozen_snapshots.show',
                'scoped.frozen_snapshots.status',
                'scoped.frozen_snapshots.sign_off',
                'scoped.frozen_snapshots.export',
                'scoped.frozen_snapshots.diff',
                'scoped.frozen_snapshots.destroy',
                'scoped.hygiene.scan.status',
                'scoped.hygiene.duplicates.restore',
            ], true)) {
                continue;
            }

            $url = $this->generateEndpointUrl($routeName, $scopedParams);

            if ($url === null) {
                continue;
            }

            $short = substr($capability, strlen('scoped.'));
            $key = match ($short) {
                'action.preview' => 'action_preview',
                'action.modal' => 'action_modal',
                'action.status' => 'action_status',
                'import.template' => 'import_template',
                'import.preview' => 'import_preview',
                'import.profiles.index' => 'import_profiles',
                'filter.options' => 'filter_options',
                'row.details' => 'row_details',
                'row.history' => 'row_history',
                'row.history.snapshot' => 'row_history_snapshot',
                'row.history.revert' => 'row_history_revert',
                'comments.index' => 'comments',
                'comments.mentions' => 'comment_mentions',
                'tree.children' => 'tree_children',
                'reveal.copy' => 'reveal_copy',
                'attachment.index' => 'attachment_index',
                'attachment.upload' => 'attachment_upload',
                'attachment.delete' => 'attachment_delete',
                'ai.route' => 'ai_route',
                'ai.query' => 'ai_query',
                'ai.compound' => 'ai_compound',
                'ai.chart_resolve' => 'ai_chart_resolve',
                'ai.summarize' => 'ai_summarize',
                'ai.import_assist' => 'ai_import_assist',
                'ai.action.propose' => 'ai_action_propose',
                'ai.action.items' => 'ai_action_items',
                'ai.batch_edits' => 'ai_batch_edits',
                'ai.conditional_formatting' => 'ai_conditional_formatting',
                'ai.formula' => 'ai_formula',
                'ai.saved_views' => 'ai_saved_views',
                'ai.quick_create' => 'ai_quick_create',
                'ai.investigate' => 'ai_investigate',
                'ai.what_if' => 'ai_what_if',
                'ai.impact_preview' => 'ai_impact_preview',
                'ai.approval_triage' => 'ai_approval_triage',
                'ai.diagnose' => 'ai_diagnose',
                'ai.prompts.index' => 'ai_prompts',
                'ai.prompts.update' => 'ai_prompt_item',
                'ai.feedback' => 'ai_feedback',
                'frozen_snapshots.index' => 'frozen_snapshots',
                'hygiene.index' => 'hygiene',
                'hygiene.scan' => 'hygiene_scan',
                'hygiene.duplicates.dismiss' => 'hygiene_duplicate_dismiss',
                default => $short,
            };

            $urls[$key] = $url;
        }

        $scopedTemplate = isset($definition->endpoints['scoped.get'])
            ? $this->generateEndpointUrl($definition->endpoints['scoped.get'], $normalizedParams)
            : null;
        $hasTreeView = $this->hasAuthorizedTreeView($table, $config, $request);
        $breakGlassCaps = $this->resolveBreakGlassEndpointCapabilities($table, $config, $request);
        $commentUrls = $this->resolveCommentEndpointUrls($table, $config, $request, $urls);
        $attachmentUrls = $this->resolveAttachmentEndpointUrls($table, $config, $request, $urls);
        $importProfilesUrl = $this->resolveImportProfilesEndpointUrl($table, $config, $request, $urls['import_profiles'] ?? null);
        $aiUrls = $this->resolveAiEndpointUrls($table, $config, $request, $urls);
        $historyUrls = $this->resolveChangeHistoryEndpointUrls($table, $config, $request, $urls);
        $hygieneUrls = $this->resolveHygieneEndpointUrls($table, $config, $request, $urls);

        return [
            'page' => null,
            'get' => $urls['get'] ?? '',
            'set' => $urls['set'] ?? null,
            'action' => $urls['action'] ?? null,
            'action_preview' => $urls['action_preview'] ?? null,
            'action_modal' => $urls['action_modal'] ?? null,
            'action_status' => $urls['action_status'] ?? null,
            'export' => $urls['export'] ?? null,
            'import_template' => $urls['import_template'] ?? null,
            'import_preview' => $urls['import_preview'] ?? null,
            'import' => $urls['import'] ?? null,
            'import_profiles' => $importProfilesUrl,
            'filter_options' => $urls['filter_options'] ?? null,
            'row_details' => $urls['row_details'] ?? null,
            'comments' => $commentUrls['comments'],
            'comment_mentions' => $commentUrls['comment_mentions'],
            'tree_children' => $hasTreeView ? ($urls['tree_children'] ?? null) : null,
            'reveal' => $breakGlassCaps['has_reveal'] ? ($urls['reveal'] ?? null) : null,
            'reveal_copy' => ($breakGlassCaps['has_reveal'] && $breakGlassCaps['has_copy_audit']) ? ($urls['reveal_copy'] ?? null) : null,
            'scoped' => $scopedTemplate,
            'ai_route' => $aiUrls['ai_route'],
            'attachments' => $attachmentUrls['attachments'],
            'attachments_upload' => $attachmentUrls['attachments_upload'],
            'attachments_delete' => $attachmentUrls['attachments_delete'],
            'ai_query' => $aiUrls['ai_query'],
            'ai_compound' => $aiUrls['ai_compound'],
            'ai_chart_resolve' => $aiUrls['ai_chart_resolve'],
            'ai_summarize' => $aiUrls['ai_summarize'],
            'ai_import_assist' => $aiUrls['ai_import_assist'],
            'ai_action_propose' => $aiUrls['ai_action_propose'],
            'ai_action_items' => $aiUrls['ai_action_items'],
            'ai_batch_edits' => $aiUrls['ai_batch_edits'],
            'ai_conditional_formatting' => $aiUrls['ai_conditional_formatting'],
            'ai_formula' => $aiUrls['ai_formula'],
            'ai_saved_views' => $aiUrls['ai_saved_views'],
            'ai_quick_create' => $aiUrls['ai_quick_create'],
            'ai_investigate' => $aiUrls['ai_investigate'],
            'ai_what_if' => $aiUrls['ai_what_if'],
            'ai_impact_preview' => $aiUrls['ai_impact_preview'],
            'ai_approval_triage' => $aiUrls['ai_approval_triage'],
            'ai_diagnose' => $aiUrls['ai_diagnose'],
            'ai_prompts' => $aiUrls['ai_prompts'],
            'ai_prompt_item' => $aiUrls['ai_prompt_item'],
            'ai_feedback' => $aiUrls['ai_feedback'],
            'row_history' => $historyUrls['row_history'],
            'row_history_snapshot' => $historyUrls['row_history_snapshot'],
            'row_history_revert' => $historyUrls['row_history_revert'],
            'frozen_snapshots' => $this->resolveFrozenSnapshotsEndpointUrl($table, $config, $request, $urls),
            'feeds' => null,
            'portals' => null,
            'portal_logout' => null,
            'hygiene' => $hygieneUrls['hygiene'],
            'hygiene_scan' => $hygieneUrls['hygiene_scan'],
            'hygiene_duplicate_dismiss' => $hygieneUrls['hygiene_duplicate_dismiss'],
        ];
    }

    private function hasAuthorizedTreeView(AbstractTable $table, TableConfig $config, Request $request): bool
    {
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode instanceof TreeGridView && $viewMode->isAuthorized($request)) {
                return true;
            }
        }

        return false;
    }

    private function resolveImportProfilesEndpointUrl(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $rawUrl,
    ): ?string {
        if ($rawUrl === null || $rawUrl === '') {
            return null;
        }

        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            return null;
        }

        return PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request)
            ? $rawUrl
            : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{has_reveal: bool, has_copy_audit: bool}
     */
    private function resolveBreakGlassEndpointCapabilities(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $hasReveal = false;
        $hasCopyAudit = false;

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if (! $component instanceof MaskedTextCell || ! $component->isBreakGlassEnabled()) {
                continue;
            }

            $breakGlass = $component->getBreakGlassConfig();

            if ($breakGlass === null || ! PolicyResolver::authorizeBreakGlassRevealForSchema($breakGlass, $table, $config, $request, $column)) {
                continue;
            }

            $hasReveal = true;

            if ($breakGlass->allowsCopy() && $breakGlass->auditsCopy()) {
                $hasCopyAudit = true;
            }
        }

        return [
            'has_reveal' => $hasReveal,
            'has_copy_audit' => $hasCopyAudit,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     * @return array{comments: string|null, comment_mentions: string|null}
     */
    private function resolveCommentEndpointUrls(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): array {
        if (! $config->hasComments()) {
            return ['comments' => null, 'comment_mentions' => null];
        }

        $service = $this->commentService ?? CommentService::resolveInstance();

        if (! $service->isActiveForTable($table, $config, $request)) {
            return ['comments' => null, 'comment_mentions' => null];
        }

        $canMentions = isset($urls['comment_mentions'])
            && $service->canCreateComments($table, $config, $request)
            && $service->isMentionsConfiguredForTable($config);

        return [
            'comments' => $urls['comments'] ?? null,
            'comment_mentions' => $canMentions ? $urls['comment_mentions'] : null,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     * @return array{ai_route: string|null, ai_query: string|null, ai_compound: string|null, ai_chart_resolve: string|null, ai_summarize: string|null, ai_import_assist: string|null, ai_action_propose: string|null, ai_action_items: string|null, ai_batch_edits: string|null, ai_conditional_formatting: string|null, ai_formula: string|null, ai_saved_views: string|null, ai_quick_create: string|null, ai_investigate: string|null, ai_what_if: string|null, ai_impact_preview: string|null, ai_approval_triage: string|null, ai_diagnose: string|null, ai_prompts: string|null, ai_prompt_item: string|null, ai_feedback: string|null}
     */
    private function resolveAiEndpointUrls(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): array {
        $aiConfig = $config->getAiConfig();

        if (! $aiConfig instanceof AiConfig) {
            return [
                'ai_route' => null,
                'ai_query' => null,
                'ai_compound' => null,
                'ai_chart_resolve' => null,
                'ai_summarize' => null,
                'ai_import_assist' => null,
                'ai_action_propose' => null,
                'ai_action_items' => null,
                'ai_batch_edits' => null,
                'ai_conditional_formatting' => null,
                'ai_formula' => null,
                'ai_saved_views' => null,
                'ai_quick_create' => null,
                'ai_investigate' => null,
                'ai_what_if' => null,
                'ai_impact_preview' => null,
                'ai_approval_triage' => null,
                'ai_diagnose' => null,
                'ai_prompts' => null,
                'ai_prompt_item' => null,
                'ai_feedback' => null,
            ];
        }

        $canQueryCap = $aiConfig->allowsQuery()
            && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);

        $canCompareRows = $aiConfig->allowsCompareRows()
            && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request);

        $canExportPrefill = $aiConfig->allowsExportPrefill()
            && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request);

        $canSchedulePrefill = $aiConfig->allowsSchedulePrefill()
            && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request);

        $canAlertPrefill = $aiConfig->allowsAlertPrefill()
            && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request);

        $canPinRows = isset($urls['ai_query'])
            && $config->allowsRowPinning()
            && $aiConfig->allowsPinRows()
            && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);

        $canRowDrillDown = isset($urls['ai_query'])
            && $aiConfig->allowsRowDrillDown()
            && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request)
            && ($table->rowComponent() instanceof ExpandableRow || $aiConfig->getRowDrillDownLinkBusMode() !== 'disabled');

        $canChartResolve = isset($urls['ai_chart_resolve'])
            && AiChartCapabilityGate::isEnabled($table, $config, $aiConfig, $request);

        $canSummarizeCap = $aiConfig->allowsSummarize()
            && PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request);

        $canQuery = isset($urls['ai_query'])
            && ($canQueryCap || $canCompareRows || $canExportPrefill || $canSchedulePrefill || $canAlertPrefill);

        $canSummarize = isset($urls['ai_summarize']) && $canSummarizeCap;

        $canImportAssist = isset($urls['ai_import_assist'])
            && $aiConfig->allowsImportAssist()
            && PolicyResolver::authorizeAi($aiConfig, 'import_assist', $table, $config, $request);

        $canAiActions = false;

        if ($table->dataSource() === null && isset($urls['ai_action_propose'], $urls['ai_action_items'])) {
            $catalogBuilder = $this->resolveActionCatalogBuilder();

            $hasRow = $aiConfig->allowsActions()
                && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'row');
            $hasBulk = $aiConfig->allowsBulkActions()
                && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'bulk');

            $canAiActions = $hasRow || $hasBulk;
        }

        $canBatchEdits = isset($urls['ai_batch_edits'])
            && $config->allowsBatchCellEditing()
            && $aiConfig->allowsBatchEdits()
            && PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request);

        $formattingBridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $canConditionalFormatting = isset($urls['ai_conditional_formatting'])
            && $formattingBridge->isFeaturePresent()
            && $formattingBridge->allowsConditionalFormatting($config)
            && $formattingBridge->canManageConditionalFormatting($config, $request)
            && $aiConfig->allowsConditionalFormatting()
            && PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request);

        $canFormula = isset($urls['ai_formula'])
            && $aiConfig->allowsFormulaColumns()
            && PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request);

        $canSavedViews = isset($urls['ai_saved_views'])
            && $aiConfig->allowsSavedViews()
            && PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request);

        $canQuickCreate = false;

        if (isset($urls['ai_quick_create']) && $aiConfig->allowsQuickCreate()) {
            $quickCreate = $table->quickCreate();

            if ($quickCreate instanceof QuickCreateConfig
                && $quickCreate->getFields() !== []
                && PolicyResolver::authorizeAi($aiConfig, 'quick_create', $table, $config, $request)
            ) {
                $container = Container::getInstance();
                $sanitizer = $container->bound(AiSchemaSanitizer::class)
                    ? $container->make(AiSchemaSanitizer::class)
                    : new AiSchemaSanitizer;
                $canQuickCreate = $sanitizer->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request)->fields !== [];
            }
        }

        $canInvestigate = isset($urls['ai_investigate'])
            && $aiConfig->allowsOutlierInvestigation()
            && PolicyResolver::authorizeAi($aiConfig, 'outlier_investigation', $table, $config, $request);

        $canWhatIf = isset($urls['ai_what_if'])
            && $aiConfig->allowsWhatIfSimulation()
            && PolicyResolver::authorizeAi($aiConfig, 'what_if_simulation', $table, $config, $request);

        $canApprovalTriage = isset($urls['ai_approval_triage'])
            && $aiConfig->allowsApprovalTriage()
            && $request->user() !== null
            && PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request);

        $canDiagnose = isset($urls['ai_diagnose'])
            && $aiConfig->allowsDiagnostics()
            && PolicyResolver::authorizeAi($aiConfig, 'diagnostics', $table, $config, $request);

        $canPromptLibrary = ($canQueryCap || $canSummarizeCap)
            && $aiConfig->allowsPromptLibrary()
            && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request);

        $canImpactPreview = isset($urls['ai_impact_preview'])
            && $aiConfig->allowsDryRunPreview()
            && $canConditionalFormatting;

        $intentRoutingAuthorized = $aiConfig->isCapabilityAuthorized('intent_routing', $request)
            ?? ($aiConfig->hasExplicitAuthorize() ? $aiConfig->isAuthorized($request) : true);

        $canRoute = isset($urls['ai_route'])
            && $aiConfig->allowsIntentRouting()
            && $intentRoutingAuthorized
            && ($canQuery || $canPinRows || $canRowDrillDown || $canSummarize
                || $canAiActions || $canBatchEdits || $canConditionalFormatting || $canFormula
                || $canSavedViews || $canQuickCreate || $canInvestigate || $canWhatIf
                || $canApprovalTriage || $canDiagnose);

        $canCompound = isset($urls['ai_compound'])
            && $aiConfig->allowsCompoundProposals()
            && PolicyResolver::authorizeAi($aiConfig, 'compound_proposals', $table, $config, $request)
            && ($canQueryCap || $canConditionalFormatting || $canSavedViews);

        $resolved = [
            'ai_route' => $canRoute ? $urls['ai_route'] : null,
            'ai_query' => ($canQuery || $canPinRows || $canRowDrillDown) ? $urls['ai_query'] : null,
            'ai_compound' => $canCompound ? $urls['ai_compound'] : null,
            'ai_chart_resolve' => $canChartResolve ? $urls['ai_chart_resolve'] : null,
            'ai_summarize' => $canSummarize ? $urls['ai_summarize'] : null,
            'ai_import_assist' => $canImportAssist ? $urls['ai_import_assist'] : null,
            'ai_action_propose' => $canAiActions ? $urls['ai_action_propose'] : null,
            'ai_action_items' => $canAiActions ? $urls['ai_action_items'] : null,
            'ai_batch_edits' => $canBatchEdits ? $urls['ai_batch_edits'] : null,
            'ai_conditional_formatting' => $canConditionalFormatting ? $urls['ai_conditional_formatting'] : null,
            'ai_formula' => $canFormula ? $urls['ai_formula'] : null,
            'ai_saved_views' => $canSavedViews ? $urls['ai_saved_views'] : null,
            'ai_quick_create' => $canQuickCreate ? $urls['ai_quick_create'] : null,
            'ai_investigate' => $canInvestigate ? $urls['ai_investigate'] : null,
            'ai_what_if' => $canWhatIf ? $urls['ai_what_if'] : null,
            'ai_impact_preview' => $canImpactPreview ? ($urls['ai_impact_preview'] ?? null) : null,
            'ai_approval_triage' => $canApprovalTriage ? $urls['ai_approval_triage'] : null,
            'ai_diagnose' => $canDiagnose ? $urls['ai_diagnose'] : null,
            'ai_prompts' => ($canPromptLibrary && isset($urls['ai_prompts'])) ? $urls['ai_prompts'] : null,
            'ai_prompt_item' => ($canPromptLibrary && isset($urls['ai_prompt_item'])) ? $urls['ai_prompt_item'] : null,
        ];

        $hasAnyAiEndpoint = false;

        foreach ($resolved as $endpointUrl) {
            if ($endpointUrl !== null) {
                $hasAnyAiEndpoint = true;

                break;
            }
        }

        $canFeedback = $hasAnyAiEndpoint
            && ContainerConfig::bool('tabula.ai.telemetry.enabled', false)
            && ContainerConfig::bool('tabula.ai.telemetry.feedback', false);

        $resolved['ai_feedback'] = ($canFeedback && isset($urls['ai_feedback'])) ? $urls['ai_feedback'] : null;

        return $resolved;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     * @return array{row_history: string|null, row_history_snapshot: string|null, row_history_revert: string|null}
     */
    private function resolveChangeHistoryEndpointUrls(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): array {
        $history = $config->getChangeHistoryConfig();

        if (! $history instanceof ChangeHistoryConfig) {
            return [
                'row_history' => null,
                'row_history_snapshot' => null,
                'row_history_revert' => null,
            ];
        }

        if (! PolicyResolver::authorizeChangeHistoryView($history, $table, $config, $request)) {
            return [
                'row_history' => null,
                'row_history_snapshot' => null,
                'row_history_revert' => null,
            ];
        }

        $rowHistory = $urls['row_history'] ?? null;

        if ($rowHistory === null) {
            return [
                'row_history' => null,
                'row_history_snapshot' => null,
                'row_history_revert' => null,
            ];
        }

        $snapshot = $history->allowsPointInTimeDiff() ? ($urls['row_history_snapshot'] ?? null) : null;
        $canRevert = ($history->allowsFieldRevert() || $history->allowsVersionRestore())
            && PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request);
        $revert = $canRevert ? ($urls['row_history_revert'] ?? null) : null;

        return [
            'row_history' => $rowHistory,
            'row_history_snapshot' => $snapshot,
            'row_history_revert' => $revert,
        ];
    }

    private function resolveActionCatalogBuilder(): AiActionCatalogBuilder
    {
        return $this->actionCatalogBuilder ?? new AiActionCatalogBuilder;
    }

    private function resolveFrozenSnapshotManager(): FrozenSnapshotManager
    {
        if ($this->frozenSnapshotManager !== null) {
            return $this->frozenSnapshotManager;
        }

        $container = Container::getInstance();

        return $container->bound(FrozenSnapshotManager::class)
            ? $container->make(FrozenSnapshotManager::class)
            : new FrozenSnapshotManager;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     */
    private function resolveFrozenSnapshotsEndpointUrl(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): ?string {
        if (! isset($urls['frozen_snapshots'])) {
            return null;
        }

        $frozenConfig = $config->getFrozenSnapshotConfig();

        if (! $frozenConfig instanceof FrozenSnapshotConfig || ! $frozenConfig->isEnabled()) {
            return null;
        }

        if (! $this->resolveFrozenSnapshotManager()->isServerBacked($frozenConfig->getStoreDriver())) {
            return null;
        }

        $canView = PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request);
        $canCreate = PolicyResolver::authorizeCreateFrozenSnapshot($frozenConfig, $table, $config, $request);

        return ($canView || $canCreate) ? $urls['frozen_snapshots'] : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     * @return array{hygiene: string|null, hygiene_scan: string|null, hygiene_duplicate_dismiss: string|null}
     */
    private function resolveHygieneEndpointUrls(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): array {
        $hasIssues = $table->dataHygiene() !== null;
        $hasDuplicates = $table->duplicateDetection() !== null;

        if (! $hasIssues && ! $hasDuplicates) {
            return [
                'hygiene' => null,
                'hygiene_scan' => null,
                'hygiene_duplicate_dismiss' => null,
            ];
        }

        $canView = PolicyResolver::authorizeHygiene($table, $config, $request);
        $canScan = PolicyResolver::authorizeHygieneScan($table, $config, $request);
        $canDismiss = $hasDuplicates && PolicyResolver::authorizeDuplicateDismiss($table, $config, $request);

        return [
            'hygiene' => $canView ? ($urls['hygiene'] ?? null) : null,
            'hygiene_scan' => $canScan ? ($urls['hygiene_scan'] ?? null) : null,
            'hygiene_duplicate_dismiss' => $canDismiss ? ($urls['hygiene_duplicate_dismiss'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $normalizedParams
     */
    private function generateEndpointUrl(string $routeName, array $normalizedParams): ?string
    {
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $routeParams = [];
        $placeholders = [];
        $sentinels = [
            'action' => 'tabulaphaction',
            'attachmentId' => 'tabulaphattachmentid',
            'batchId' => 'tabulaphbatchid',
            'clusterKey' => 'tabulaphclusterkey',
            'column' => 'tabulaphcolumn',
            'filter' => 'tabulaphfilter',
            'promptId' => 'tabulaphpromptid',
            'rowKey' => 'tabulaphrowkey',
            'scope' => 'tabulaphscope',
        ];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];

                continue;
            }

            if (isset($sentinels[$paramName])) {
                $sentinel = $sentinels[$paramName];
                $routeParams[$paramName] = $sentinel;
                $placeholders[$sentinel] = "{{$paramName}}";
            }
        }

        $absolute = $route->getDomain() !== null;
        $url = route($routeName, $routeParams, $absolute);

        foreach ($placeholders as $sentinel => $template) {
            $url = str_replace($sentinel, $template, $url);
        }

        return $url;
    }

    public function actionStatusUrl(AbstractTable $table, TableConfig $config, string $batchId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'action.status', ['batchId' => $batchId]);
    }

    public function exportStatusUrl(AbstractTable $table, TableConfig $config, string $exportId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'export.status', ['exportId' => $exportId]);
    }

    public function exportDownloadSignedUrl(AbstractTable $table, TableConfig $config, string $exportId, int $ttlMinutes): ?string
    {
        return $this->buildSignedCapabilityUrl($table, $config, 'export.download', ['exportId' => $exportId], $ttlMinutes);
    }

    public function exportApproveUrl(AbstractTable $table, TableConfig $config, string $exportId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'export.approve', ['exportId' => $exportId]);
    }

    public function exportRejectUrl(AbstractTable $table, TableConfig $config, string $exportId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'export.reject', ['exportId' => $exportId]);
    }

    public function importStatusUrl(AbstractTable $table, TableConfig $config, string $importId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'import.status', ['importId' => $importId]);
    }

    public function importErrorsSignedUrl(AbstractTable $table, TableConfig $config, string $importId, int $ttlMinutes): ?string
    {
        return $this->buildSignedCapabilityUrl($table, $config, 'import.errors', ['importId' => $importId], $ttlMinutes);
    }

    public function lockReleaseSignedUrl(AbstractTable $table, TableConfig $config, int $ttlSeconds = 300): ?string
    {
        return $this->buildSignedCapabilityUrlSeconds($table, $config, 'lock.release', [], $ttlSeconds);
    }

    public function frozenSnapshotStatusUrl(AbstractTable $table, TableConfig $config, string $snapshotId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'frozen_snapshots.status', ['snapshotId' => $snapshotId]);
    }

    public function hygieneScanStatusUrl(AbstractTable $table, TableConfig $config, string $scanId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'hygiene.scan.status', ['scanId' => $scanId]);
    }

    /**
     * Build a partner portal runtime endpoint URL (or placeholder template) bound to the given portalToken.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $capabilityParams
     */
    public function buildPortalEndpointUrl(
        AbstractTable $table,
        TableConfig $config,
        string $capability,
        string $portalToken,
        array $capabilityParams = [],
    ): ?string {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
        $routeName = $definition?->endpoints[$capability] ?? null;

        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $capabilityParams['portalToken'] = $portalToken;
        $sentinels = [
            'action' => 'tabulaphaction',
            'attachmentId' => 'tabulaphattachmentid',
            'column' => 'tabulaphcolumn',
            'rowKey' => 'tabulaphrowkey',
        ];
        $routeParams = [];
        $placeholders = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];

                continue;
            }

            if (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];

                continue;
            }

            if (isset($sentinels[$paramName])) {
                $sentinel = $sentinels[$paramName];
                $routeParams[$paramName] = $sentinel;
                $placeholders[$sentinel] = "{{$paramName}}";
            }
        }

        $url = route($routeName, $routeParams, $route->getDomain() !== null);

        foreach ($placeholders as $sentinel => $template) {
            $url = str_replace($sentinel, $template, $url);
        }

        return $url;
    }

    /**
     * Build a temporary actor-bound signed URL for previewing, thumbnailing, or downloading an attachment.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  'preview'|'thumbnail'|'download'  $mode
     */
    public function buildSignedAttachmentUrl(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $columnKey,
        string $encodedRowKey,
        string $attachmentId,
        string $mode = 'preview',
        int $ttlSeconds = 300,
        bool $isEmbed = false,
    ): ?string {
        $capability = $mode === 'download' ? 'attachment.download' : 'attachment.preview';
        $capabilityParams = [
            'rowKey' => $encodedRowKey,
            'column' => $columnKey,
            'attachmentId' => $attachmentId,
        ];

        $scopeToken = $table->context()->scopeToken();
        $isPortal = PartnerPortalContext::isPortalRequest($request);

        if ($isPortal) {
            if ($isEmbed) {
                return null;
            }

            $portalToken = $request->route('portalToken');

            if (! is_string($portalToken) || $portalToken === '') {
                return null;
            }

            $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
            $resolvedCapability = 'portal.'.$capability;
            $capabilityParams['portalToken'] = $portalToken;
        } elseif ($scopeToken !== null && $scopeToken !== '') {
            $definition = $this->resolveForTable(
                $table->context()->rootTableClass() ?? $table::class,
                $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix(),
            );
            $resolvedCapability = 'scoped.'.$capability;
            $capabilityParams['scope'] = $scopeToken;
        } else {
            $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
            $resolvedCapability = $capability;
        }

        if ($definition === null || ! isset($definition->endpoints[$resolvedCapability])) {
            return null;
        }

        $routeName = $definition->endpoints[$resolvedCapability];
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];
            } elseif (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        if ($mode === 'thumbnail') {
            $routeParams['thumbnail'] = '1';
        }

        if ($isEmbed) {
            $routeParams['embed'] = '1';
        }

        $actorId = $isEmbed ? 'embed' : $this->resolveAttachmentActorId($request);
        $routeParams['actor_sig'] = $this->computeAttachmentActorSignature(
            actorId: $actorId,
            tableName: $table->name(),
            columnKey: $columnKey,
            encodedRowKey: $encodedRowKey,
            attachmentId: $attachmentId,
            mode: $mode,
        );

        return URL::temporarySignedRoute(
            $routeName,
            now()->addSeconds(max(10, $ttlSeconds)),
            $routeParams,
            $route->getDomain() !== null,
        );
    }

    public function verifyAttachmentActorSignature(
        Request $request,
        string $tableName,
        string $columnKey,
        string $encodedRowKey,
        string $attachmentId,
        string $mode,
        bool $isEmbed = false,
    ): bool {
        $provided = $request->query('actor_sig');

        if (! is_string($provided) || $provided === '') {
            return false;
        }

        $actorId = $isEmbed ? 'embed' : $this->resolveAttachmentActorId($request);
        $expected = $this->computeAttachmentActorSignature(
            actorId: $actorId,
            tableName: $tableName,
            columnKey: $columnKey,
            encodedRowKey: $encodedRowKey,
            attachmentId: $attachmentId,
            mode: $mode,
        );

        return hash_equals($expected, $provided);
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @param  array<string, mixed>  $routeParams
     */
    public function embedSignedUrl(
        AbstractTable $table,
        TableConfig $config,
        array $queryParams = [],
        ?int $ttlMinutes = null,
        ?string $snapshotId = null,
        array $routeParams = [],
    ): ?string {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
        $routeName = $definition?->endpoints['embed'] ?? null;

        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters(
            $routeParams !== [] ? $routeParams : $table->context()->routeParameters(),
        );

        $signedParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $normalizedParams)) {
                $signedParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        foreach ($queryParams as $k => $v) {
            if (! array_key_exists((string) $k, $signedParams)) {
                $signedParams[(string) $k] = $v;
            }
        }

        if ($snapshotId !== null && $snapshotId !== '') {
            $signedParams['snapshot'] = $snapshotId;
        }

        $ttl = $ttlMinutes ?? $config->getEmbedDefaultTtlMinutes();

        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes(max(1, $ttl)),
            $signedParams,
            $route->getDomain() !== null,
        );
    }

    /**
     * @param  array<string, string>  $capabilityParams
     */
    private function buildCapabilityUrl(AbstractTable $table, TableConfig $config, string $capability, array $capabilityParams): ?string
    {
        $scopeToken = $table->context()->scopeToken();

        if ($scopeToken !== null && $scopeToken !== '') {
            $definition = $this->resolveForTable(
                $table->context()->rootTableClass() ?? $table::class,
                $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix(),
            );
            $resolvedCapability = 'scoped.'.$capability;
            $capabilityParams['scope'] = $scopeToken;
        } else {
            $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
            $resolvedCapability = $capability;
        }

        if ($definition === null || ! isset($definition->endpoints[$resolvedCapability])) {
            return null;
        }

        $routeName = $definition->endpoints[$resolvedCapability];
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];
            } elseif (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        return route($routeName, $routeParams, $route->getDomain() !== null);
    }

    /**
     * @param  array<string, string>  $capabilityParams
     */
    private function buildSignedCapabilityUrl(
        AbstractTable $table,
        TableConfig $config,
        string $capability,
        array $capabilityParams,
        int $ttlMinutes,
    ): ?string {
        return $this->buildSignedCapabilityUrlSeconds(
            $table,
            $config,
            $capability,
            $capabilityParams,
            max(1, $ttlMinutes) * 60,
        );
    }

    /**
     * @param  array<string, string>  $capabilityParams
     */
    private function buildSignedCapabilityUrlSeconds(
        AbstractTable $table,
        TableConfig $config,
        string $capability,
        array $capabilityParams,
        int $ttlSeconds,
    ): ?string {
        $scopeToken = $table->context()->scopeToken();

        if ($scopeToken !== null && $scopeToken !== '') {
            $definition = $this->resolveForTable(
                $table->context()->rootTableClass() ?? $table::class,
                $table->context()->rootRoutePrefix() ?? $config->getRouteNamePrefix(),
            );
            $resolvedCapability = 'scoped.'.$capability;
            $capabilityParams['scope'] = $scopeToken;
        } else {
            $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());
            $resolvedCapability = $capability;
        }

        if ($definition === null || ! isset($definition->endpoints[$resolvedCapability])) {
            return null;
        }

        $routeName = $definition->endpoints[$resolvedCapability];
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];
            } elseif (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        return URL::temporarySignedRoute(
            $routeName,
            now()->addSeconds(max(10, $ttlSeconds)),
            $routeParams,
            $route->getDomain() !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function normalizeRouteParameters(array $params): array
    {
        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[(string) $key] = $this->normalizeRouteParameter($value);
        }

        return $normalized;
    }

    public function contractMismatchResponse(Request $request): ?JsonResponse
    {
        $header = $request->header('X-Tabula-Contract');

        if ($header === null || $header === (string) TabulaManager::CONTRACT_VERSION) {
            return null;
        }

        return response()->json([
            'message' => trans('tabula::tabula.errors.contract_mismatch'),
            'code' => 'contract_mismatch',
        ], 409);
    }

    /**
     * Enforce optional contract-version checks, resolve and authorize the matched table, and dispatch handler.
     *
     * @param  Closure(AbstractTable<mixed>, TableRouteDefinition): (Response|Responsable)  $handler
     */
    public function dispatchAuthorized(
        Request $request,
        Closure $handler,
        bool $checkContract = true,
    ): Response|Responsable {
        if ($checkContract) {
            $mismatch = $this->contractMismatchResponse($request);

            if ($mismatch !== null) {
                return $mismatch;
            }
        }

        [$definition, $table] = $this->resolveAuthorizedTable($request);

        return $handler($table, $definition);
    }

    /**
     * Resolve and authorize a fresh AbstractTable instance for the matched route.
     *
     * @return array{0: TableRouteDefinition, 1: AbstractTable<mixed>}
     */
    public function resolveAuthorizedTable(Request $request, bool $authorize = true): array
    {
        $routeName = $request->route()?->getName();
        $definition = $this->findByRouteName($routeName);

        if ($definition === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $context = TableContext::fromRequest($request);

        // Strip Tabula's own capability route parameters so host routeScope matches base table endpoints.
        $stripParams = [];

        if (str_starts_with((string) $routeName, $definition->routeNamePrefix.'.scoped.')) {
            $stripParams[] = 'scope';
        }

        if (str_starts_with((string) $routeName, $definition->routeNamePrefix.'.portal.')) {
            $stripParams[] = 'portalToken';
        }

        if (in_array($routeName, [
            $definition->endpoints['action.modal'] ?? null,
            $definition->endpoints['scoped.action.modal'] ?? null,
            $definition->endpoints['portal.action.modal'] ?? null,
        ], true)) {
            $stripParams[] = 'action';
        } elseif (in_array($routeName, [
            $definition->endpoints['action.status'] ?? null,
            $definition->endpoints['scoped.action.status'] ?? null,
        ], true)) {
            $stripParams[] = 'batchId';
        } elseif (in_array($routeName, [
            $definition->endpoints['export.status'] ?? null,
            $definition->endpoints['export.download'] ?? null,
            $definition->endpoints['export.approve'] ?? null,
            $definition->endpoints['export.reject'] ?? null,
            $definition->endpoints['scoped.export.status'] ?? null,
            $definition->endpoints['scoped.export.download'] ?? null,
            $definition->endpoints['scoped.export.approve'] ?? null,
            $definition->endpoints['scoped.export.reject'] ?? null,
        ], true)) {
            $stripParams[] = 'exportId';
        } elseif (in_array($routeName, [
            $definition->endpoints['import.status'] ?? null,
            $definition->endpoints['import.errors'] ?? null,
            $definition->endpoints['scoped.import.status'] ?? null,
            $definition->endpoints['scoped.import.errors'] ?? null,
        ], true)) {
            $stripParams[] = 'importId';
        } elseif (in_array($routeName, [
            $definition->endpoints['import.profiles.update'] ?? null,
            $definition->endpoints['import.profiles.destroy'] ?? null,
            $definition->endpoints['scoped.import.profiles.update'] ?? null,
            $definition->endpoints['scoped.import.profiles.destroy'] ?? null,
        ], true)) {
            $stripParams[] = 'profileId';
        } elseif (in_array($routeName, [
            $definition->endpoints['filter.options'] ?? null,
            $definition->endpoints['scoped.filter.options'] ?? null,
        ], true)) {
            $stripParams[] = 'filter';
        } elseif (in_array($routeName, [
            $definition->endpoints['row.details'] ?? null,
            $definition->endpoints['scoped.row.details'] ?? null,
            $definition->endpoints['row.history'] ?? null,
            $definition->endpoints['row.history.snapshot'] ?? null,
            $definition->endpoints['row.history.revert'] ?? null,
            $definition->endpoints['scoped.row.history'] ?? null,
            $definition->endpoints['scoped.row.history.snapshot'] ?? null,
            $definition->endpoints['scoped.row.history.revert'] ?? null,
            $definition->endpoints['comments.index'] ?? null,
            $definition->endpoints['scoped.comments.index'] ?? null,
            $definition->endpoints['portal.comments.index'] ?? null,
            $definition->endpoints['tree.children'] ?? null,
            $definition->endpoints['scoped.tree.children'] ?? null,
        ], true)) {
            $stripParams[] = 'rowKey';
        } elseif (in_array($routeName, [
            $definition->endpoints['attachment.index'] ?? null,
            $definition->endpoints['attachment.upload'] ?? null,
            $definition->endpoints['scoped.attachment.index'] ?? null,
            $definition->endpoints['scoped.attachment.upload'] ?? null,
            $definition->endpoints['portal.attachment.index'] ?? null,
            $definition->endpoints['portal.attachment.upload'] ?? null,
        ], true)) {
            $stripParams[] = 'rowKey';
            $stripParams[] = 'column';
        } elseif (in_array($routeName, [
            $definition->endpoints['attachment.preview'] ?? null,
            $definition->endpoints['attachment.download'] ?? null,
            $definition->endpoints['attachment.delete'] ?? null,
            $definition->endpoints['scoped.attachment.preview'] ?? null,
            $definition->endpoints['scoped.attachment.download'] ?? null,
            $definition->endpoints['scoped.attachment.delete'] ?? null,
            $definition->endpoints['portal.attachment.preview'] ?? null,
            $definition->endpoints['portal.attachment.download'] ?? null,
            $definition->endpoints['portal.attachment.delete'] ?? null,
        ], true)) {
            $stripParams[] = 'rowKey';
            $stripParams[] = 'column';
            $stripParams[] = 'attachmentId';
        } elseif (in_array($routeName, [
            $definition->endpoints['ai.prompts.update'] ?? null,
            $definition->endpoints['ai.prompts.destroy'] ?? null,
            $definition->endpoints['scoped.ai.prompts.update'] ?? null,
            $definition->endpoints['scoped.ai.prompts.destroy'] ?? null,
        ], true)) {
            $stripParams[] = 'promptId';
        } elseif (in_array($routeName, [
            $definition->endpoints['frozen_snapshots.show'] ?? null,
            $definition->endpoints['frozen_snapshots.status'] ?? null,
            $definition->endpoints['frozen_snapshots.sign_off'] ?? null,
            $definition->endpoints['frozen_snapshots.export'] ?? null,
            $definition->endpoints['frozen_snapshots.diff'] ?? null,
            $definition->endpoints['frozen_snapshots.destroy'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.show'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.status'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.sign_off'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.export'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.diff'] ?? null,
            $definition->endpoints['scoped.frozen_snapshots.destroy'] ?? null,
        ], true)) {
            $stripParams[] = 'snapshotId';
        } elseif ($routeName === ($definition->endpoints['feeds.destroy'] ?? null)) {
            $stripParams[] = 'feedId';
        } elseif ($routeName === ($definition->endpoints['feeds.show'] ?? null)) {
            $stripParams[] = 'feedToken';
            $stripParams[] = 'format';
        } elseif ($routeName === ($definition->endpoints['portals.destroy'] ?? null)) {
            $stripParams[] = 'portalId';
        } elseif (in_array($routeName, [
            $definition->endpoints['hygiene.scan.status'] ?? null,
            $definition->endpoints['scoped.hygiene.scan.status'] ?? null,
        ], true)) {
            $stripParams[] = 'scanId';
        } elseif (in_array($routeName, [
            $definition->endpoints['hygiene.duplicates.dismiss'] ?? null,
            $definition->endpoints['hygiene.duplicates.restore'] ?? null,
            $definition->endpoints['scoped.hygiene.duplicates.dismiss'] ?? null,
            $definition->endpoints['scoped.hygiene.duplicates.restore'] ?? null,
        ], true)) {
            $stripParams[] = 'clusterKey';
        }

        if ($stripParams !== []) {
            $context = $context->withoutRouteParams($stripParams);
        }

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($definition->tableClass);
        $table = $table
            ->withContext($context)
            ->forRoutePrefix($definition->routeNamePrefix);

        if ($authorize) {
            $inspection = PolicyResolver::inspectTable($table, $table->resolveConfig(), $request);

            if (! $inspection['allowed']) {
                throw UnauthorizedMessageResolver::exception(
                    $request,
                    'view this table',
                    $inspection['message'] !== null ? new AuthorizationException($inspection['message']) : null,
                );
            }
        }

        return [$definition, $table];
    }

    /**
     * Evaluate and apply route-level ->prefill() directives onto an already-authorized table clone.
     *
     * @param  AbstractTable<mixed>  $table
     * @return AbstractTable<mixed>
     */
    public function applyRoutePrefill(
        TableRouteDefinition $definition,
        AbstractTable $table,
        Request $request,
    ): AbstractTable {
        if ($definition->prefill === null) {
            return $table;
        }

        if ($definition->prefill instanceof TablePrefill) {
            $evaluated = $definition->prefill;
        } else {
            $callback = $definition->prefill;
            $reflection = new ReflectionFunction($callback);
            $params = $reflection->getParameters();

            if ($params === []) {
                $result = $callback();
            } else {
                $firstType = $params[0]->getType();

                if (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class) {
                    $result = $callback($request, $table);
                } else {
                    $result = Container::getInstance()->call($callback, [
                        'request' => $request,
                        'table' => $table,
                    ]);
                }
            }

            if (! $result instanceof TablePrefill) {
                return $table;
            }

            $evaluated = $result;
        }

        if ($evaluated->isEmpty()) {
            return $table;
        }

        $existing = $table->context()->prefill();
        $merged = $existing !== null ? $existing->merge($evaluated) : $evaluated;

        return $table->withPrefill($merged);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $urls
     * @return array{attachments: string|null, attachments_upload: string|null, attachments_delete: string|null}
     */
    private function resolveAttachmentEndpointUrls(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $urls,
    ): array {
        $indexUrl = $urls['attachment_index'] ?? null;
        $uploadUrl = $urls['attachment_upload'] ?? null;
        $deleteUrl = $urls['attachment_delete'] ?? null;

        if ($indexUrl === null && $uploadUrl === null && $deleteUrl === null) {
            return [
                'attachments' => null,
                'attachments_upload' => null,
                'attachments_delete' => null,
            ];
        }

        if ($config->getAttachmentConfig() !== null && ! $config->getAttachmentConfig()->isEnabled()) {
            return [
                'attachments' => null,
                'attachments_upload' => null,
                'attachments_delete' => null,
            ];
        }

        $hasView = false;
        $hasUpload = false;
        $hasDelete = false;
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if (! $component instanceof AttachmentCell) {
                continue;
            }

            if (PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request)) {
                $hasView = true;
            }

            if (PolicyResolver::authorizeAttachmentAction('upload', $component, $table, $config, $request)) {
                $hasUpload = true;
            }

            if (PolicyResolver::authorizeAttachmentAction('delete', $component, $table, $config, $request)) {
                $hasDelete = true;
            }
        }

        return [
            'attachments' => $hasView ? $indexUrl : null,
            'attachments_upload' => $hasUpload ? $uploadUrl : null,
            'attachments_delete' => $hasDelete ? $deleteUrl : null,
        ];
    }

    private function resolveAttachmentActorId(Request $request): string
    {
        $container = Container::getInstance();
        $resolver = $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;

        return $resolver->resolve($request);
    }

    private function computeAttachmentActorSignature(
        string $actorId,
        string $tableName,
        string $columnKey,
        string $encodedRowKey,
        string $attachmentId,
        string $mode,
    ): string {
        $key = ContainerConfig::string('app.key', 'tabula-fallback-key');

        return hash_hmac(
            'sha256',
            implode('|', [$actorId, $tableName, $columnKey, $encodedRowKey, $attachmentId, $mode]),
            $key,
        );
    }

    private function normalizeRouteParameter(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        return ScalarNormalizer::enumValue($value);
    }
}
