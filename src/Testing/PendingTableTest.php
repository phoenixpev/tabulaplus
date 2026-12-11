<?php

declare(strict_types=1);

namespace Tabula\Testing;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tabula\AbstractTable;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Http\Controllers\TableActionController;
use Tabula\Http\Controllers\TableAiController;
use Tabula\Http\Controllers\TableExportController;
use Tabula\Http\Controllers\TableFilterOptionsController;
use Tabula\Http\Controllers\TableGetController;
use Tabula\Http\Controllers\TableRowDetailController;
use Tabula\Http\Controllers\TableSetController;
use Tabula\Query\TablePrefill;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;
use Throwable;

/**
 * Fluent test builder for exercising AbstractTable HTTP endpoints and row/bulk/set pipelines in PHPUnit tests.
 */
final class PendingTableTest
{
    /** @var array<string, mixed> */
    private array $queryFilters = [];

    /** @var list<array{column: string, direction: string}> */
    private array $sorts = [];

    private ?string $search = null;

    private ?string $tab = null;

    private ?int $page = null;

    private ?string $cursor = null;

    private ?int $perPage = null;

    /** @var list<string>|null */
    private ?array $includes = null;

    private ?string $viewMode = null;

    private ?string $groupBy = null;

    /** @var list<string> */
    private array $presets = [];

    private ?string $highlightKey = null;

    private ?string $openKey = null;

    /** @var array<string, mixed> */
    private array $routeParams = [];

    private ?string $routePrefix = null;

    private ?string $urlPrefix = null;

    /** @var array<string, string> */
    private array $headers = [];

    private TablePrefill|Closure|null $prefill = null;

    /** @var iterable<mixed>|LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>|null */
    private iterable|LengthAwarePaginator|Paginator|CursorPaginator|null $prefillRows = null;

    private bool $hasPrefillRows = false;

    private ?int $prefillRowsTotal = null;

    /** @var list<mixed>|null */
    private ?array $prefillSelectedRows = null;

    /** @var array<string, mixed>|null */
    private ?array $prefillQuickCreateValues = null;

    /** @var array<mixed>|null */
    private ?array $prefillDraftEdits = null;

    private ?string $exportReasonCode = null;

    private ?string $exportReasonNote = null;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        private readonly TestCase $testCase,
        private readonly Application $app,
        private readonly string $tableClass,
    ) {}

    public function filter(string $key, mixed $value): self
    {
        $this->queryFilters[$key] = $value;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function filters(array $filters): self
    {
        $this->queryFilters = array_merge($this->queryFilters, $filters);

        return $this;
    }

    public function sort(string $column, string $direction = 'asc'): self
    {
        $this->sorts[] = [
            'column' => $column,
            'direction' => strtolower($direction) === 'desc' ? 'desc' : 'asc',
        ];

        return $this;
    }

    public function search(?string $term): self
    {
        $this->search = $term;

        return $this;
    }

    public function tab(?string $tabKey): self
    {
        $this->tab = $tabKey;

        return $this;
    }

    public function page(int $page): self
    {
        $this->page = max(1, $page);

        return $this;
    }

    public function cursor(?string $cursor): self
    {
        $this->cursor = $cursor;

        return $this;
    }

    public function perPage(int $perPage): self
    {
        $this->perPage = $perPage;

        return $this;
    }

    public function include(string ...$sections): self
    {
        $this->includes = array_values($sections);

        return $this;
    }

    public function mode(?string $mode): self
    {
        $this->viewMode = $mode;

        return $this;
    }

    public function groupBy(?string $groupKey): self
    {
        $this->groupBy = $groupKey;

        return $this;
    }

    /**
     * @param  list<string>  $presets
     */
    public function presets(array $presets): self
    {
        $this->presets = array_values(array_map('strval', $presets));

        return $this;
    }

    public function highlight(?string $rowKey): self
    {
        $this->highlightKey = $rowKey;

        return $this;
    }

    public function open(?string $rowKey): self
    {
        $this->openKey = $rowKey;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function withRouteParams(array $params): self
    {
        $this->routeParams = array_merge($this->routeParams, $params);

        return $this;
    }

    public function forRoutePrefix(string $prefix): self
    {
        $this->routePrefix = $prefix;

        return $this;
    }

    public function withUrlPrefix(string $prefix): self
    {
        $this->urlPrefix = $prefix;

        return $this;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function withHeaders(array $headers): self
    {
        $this->headers = array_merge($this->headers, $headers);

        return $this;
    }

    public function fresh(): self
    {
        $this->headers['X-Tabula-Fresh'] = '1';

        return $this;
    }

    /**
     * @param  TablePrefill|Closure(Request): (?TablePrefill)  $prefill
     */
    public function withPrefill(TablePrefill|Closure $prefill): self
    {
        $this->prefill = $prefill;

        return $this;
    }

    /**
     * @param  iterable<mixed>|LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>  $rows
     */
    public function withRows(
        iterable|LengthAwarePaginator|Paginator|CursorPaginator $rows,
        ?int $total = null,
    ): self {
        $this->prefillRows = $rows;
        $this->hasPrefillRows = true;
        $this->prefillRowsTotal = $total;

        return $this;
    }

    /**
     * @param  iterable<mixed>  $rowsOrIds
     */
    public function withSelectedRows(iterable $rowsOrIds): self
    {
        $items = [];

        foreach ($rowsOrIds as $item) {
            $items[] = $item;
        }

        $this->prefillSelectedRows = $items;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function withQuickCreateValues(array $values): self
    {
        $this->prefillQuickCreateValues = $values;

        return $this;
    }

    /**
     * @param  array<mixed>  $drafts
     */
    public function withDraftEdits(array $drafts): self
    {
        $this->prefillDraftEdits = $drafts;

        return $this;
    }

    public function get(): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $params = $this->buildQueryParameters($config);

        $url = $this->hasRuntimePrefill()
            ? null
            : $this->resolveMountedEndpointUrl($table, $config, 'get');

        if ($url !== null && method_exists($this->testCase, 'getJson')) {
            $query = http_build_query($params);
            $fullUrl = $query !== '' ? $url.'?'.$query : $url;

            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->getJson($fullUrl, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'GET',
            '/tabula/test/'.$table->name(),
            $params,
            [],
            fn (Request $request): Response => $this->app->make(TableGetController::class)->handleForTable($table, $request),
        );
    }

    public function payload(?Request $request = null): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $params = $this->buildQueryParameters($config);
        $targetRequest = $request ?? $this->createSyntheticRequest('GET', '/tabula/test/'.$table->name(), $params);

        return TableTestResponse::fromArray($table->toInertiaProp($targetRequest));
    }

    public function rowDetails(Model|string|int $row): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $rowKey = $this->encodeRowIdentifier($table, $config, $row);
        $template = $this->resolveMountedEndpointUrl($table, $config, 'row_details');

        if ($template !== null && method_exists($this->testCase, 'getJson')) {
            $url = str_replace('{rowKey}', urlencode($rowKey), $template);

            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->getJson($url, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'GET',
            '/tabula/test/'.$table->name().'/row/'.$rowKey.'/details',
            [],
            ['rowKey' => $rowKey],
            fn (Request $request): Response => $this->app->make(TableRowDetailController::class)->handleForTable($table, $request),
        );
    }

    /**
     * @param  array<string, mixed>  $depends
     */
    public function filterOptions(string $filterKey, string $q = '', int $page = 1, array $depends = []): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $params = array_filter([
            'q' => $q !== '' ? $q : null,
            'page' => $page > 1 ? $page : null,
            'depends' => $depends !== [] ? $depends : null,
        ], static fn (mixed $v): bool => $v !== null);

        $template = $this->resolveMountedEndpointUrl($table, $config, 'filter_options');

        if ($template !== null && method_exists($this->testCase, 'getJson')) {
            $url = str_replace('{filter}', urlencode($filterKey), $template);
            $qs = http_build_query($params);

            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->getJson($qs !== '' ? "{$url}?{$qs}" : $url, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'GET',
            '/tabula/test/'.$table->name().'/filters/'.$filterKey.'/options',
            $params,
            ['filter' => $filterKey],
            fn (Request $request): Response => $this->app->make(TableFilterOptionsController::class)->handleForTable($table, $request),
        );
    }

    /**
     * @param  list<Model|string|int>  $rows
     * @param  array<string, mixed>  $input
     * @param  list<Model|string|int>  $excludedRows
     * @param  array<string, mixed>|null  $cohort
     */
    public function previewBulkAction(
        string $actionKey,
        array $rows = [],
        array $input = [],
        bool $selectAllMatching = false,
        array $excludedRows = [],
        ?array $cohort = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();
        $payload = $this->buildBulkActionPayload(
            table: $table,
            config: $config,
            actionKey: $actionKey,
            rows: $rows,
            input: $input,
            selectAllMatching: $selectAllMatching,
            excludedRows: $excludedRows,
            cohort: $cohort,
        );

        return $this->dispatchActionPreview($table, $config, $payload);
    }

    /**
     * @param  list<Model|string|int>  $rows
     * @param  array<string, mixed>  $input
     * @param  list<Model|string|int>  $excludedRows
     * @param  array<string, mixed>|null  $cohort
     */
    public function bulkAction(
        string $actionKey,
        array $rows = [],
        array $input = [],
        bool $selectAllMatching = false,
        array $excludedRows = [],
        ?array $cohort = null,
        ?int $expectedCount = null,
        ?string $impactToken = null,
        ?string $aiActionToken = null,
        ?bool $dangerConfirmed = null,
        ?string $dangerConfirmPhrase = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();
        $payload = $this->buildBulkActionPayload(
            table: $table,
            config: $config,
            actionKey: $actionKey,
            rows: $rows,
            input: $input,
            selectAllMatching: $selectAllMatching,
            excludedRows: $excludedRows,
            cohort: $cohort,
            expectedCount: $expectedCount,
            impactToken: $impactToken,
        );

        if ($aiActionToken !== null) {
            $payload['ai_action_token'] = $aiActionToken;
        }

        if ($dangerConfirmed !== null) {
            $payload['danger_confirmed'] = $dangerConfirmed;
        }

        if ($dangerConfirmPhrase !== null) {
            $payload['danger_confirm_phrase'] = $dangerConfirmPhrase;
        }

        return $this->dispatchAction($table, $config, $payload);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function rowAction(
        string $actionKey,
        Model|string|int $row,
        array $input = [],
        string $scope = 'row',
        ?string $aiActionToken = null,
        ?bool $dangerConfirmed = null,
        ?string $dangerConfirmPhrase = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();

        $payload = [
            'scope' => $scope,
            'action' => $actionKey,
            'row_key' => $this->encodeRowIdentifier($table, $config, $row),
            'input' => $input,
        ];

        if ($aiActionToken !== null) {
            $payload['ai_action_token'] = $aiActionToken;
        }

        if ($dangerConfirmed !== null) {
            $payload['danger_confirmed'] = $dangerConfirmed;
        }

        if ($dangerConfirmPhrase !== null) {
            $payload['danger_confirm_phrase'] = $dangerConfirmPhrase;
        }

        return $this->dispatchAction($table, $config, $payload);
    }

    /**
     * @param  array{keys?: list<Model|string|int>, excluded_keys?: list<Model|string|int>, select_all_matching?: bool, cohort?: array<string, mixed>}|null  $selection
     */
    public function proposeAiAction(
        string $prompt,
        Model|string|int|null $contextRow = null,
        ?array $selection = null,
        int $page = 1,
        ?int $perPage = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();

        $body = [
            'prompt' => $prompt,
            'state' => $this->buildQueryParameters($config),
            'page' => $page,
        ];

        if ($perPage !== null) {
            $body['per_page'] = $perPage;
        }

        if ($contextRow !== null) {
            $body['context_row_key'] = $this->encodeRowIdentifier($table, $config, $contextRow);
        }

        if ($selection !== null) {
            $encodedKeys = array_map(
                fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
                $selection['keys'] ?? [],
            );
            $encodedExcluded = array_map(
                fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
                $selection['excluded_keys'] ?? [],
            );

            $body['selection'] = [
                'keys' => array_values($encodedKeys),
                'excluded_keys' => array_values($encodedExcluded),
                'select_all_matching' => (bool) ($selection['select_all_matching'] ?? false),
                ...(isset($selection['cohort']) ? ['cohort' => $selection['cohort']] : []),
            ];
        }

        $url = $this->resolveMountedEndpointUrl($table, $config, 'ai_action_propose');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/ai/action/propose',
            $body,
            [],
            fn (Request $request): Response => $this->app->make(TableAiController::class)->handleProposeActionForTable($table, $request),
        );
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @param  list<Model|string|int>|null  $excludedRows
     */
    public function aiActionItems(
        string $aiActionToken,
        int $page = 1,
        ?int $perPage = null,
        ?string $search = null,
        bool $refresh = false,
        ?array $input = null,
        ?array $excludedRows = null,
        Model|string|int|null $selectedRow = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();

        $body = [
            'ai_action_token' => $aiActionToken,
            'page' => $page,
            'refresh' => $refresh,
        ];

        if ($perPage !== null) {
            $body['per_page'] = $perPage;
        }

        if ($search !== null) {
            $body['search'] = $search;
        }

        if ($input !== null) {
            $body['input'] = $input;
        }

        if ($excludedRows !== null) {
            $body['excluded_keys'] = array_values(array_map(
                fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
                $excludedRows,
            ));
        }

        if ($selectedRow !== null) {
            $body['selected_row_key'] = $this->encodeRowIdentifier($table, $config, $selectedRow);
        }

        $url = $this->resolveMountedEndpointUrl($table, $config, 'ai_action_items');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/ai/action/items',
            $body,
            [],
            fn (Request $request): Response => $this->app->make(TableAiController::class)->handleActionItemsForTable($table, $request),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function headerAction(string $actionKey, array $input = []): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();

        return $this->dispatchAction($table, $config, [
            'scope' => 'table',
            'action' => $actionKey,
            'input' => $input,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function interact(
        Model|string|int $row,
        ?string $column,
        string $interaction,
        array $payload = [],
        ?string $version = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();

        $body = [
            'operation' => 'component_interaction',
            'row_key' => $this->encodeRowIdentifier($table, $config, $row),
            'column' => $column,
            'interaction' => $interaction,
            'payload' => $payload,
        ];

        if ($version !== null) {
            $body['version'] = $version;
        }

        return $this->set($body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function set(array $body): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $url = $this->resolveMountedEndpointUrl($table, $config, 'set');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/set',
            $body,
            [],
            fn (Request $request): Response => $this->app->make(TableSetController::class)->handleForTable($table, $request),
        );
    }

    /**
     * @param  list<Model|string|int>  $rows
     * @param  list<string>  $columns
     */
    public function withExportReason(?string $code = null, ?string $note = null): self
    {
        $this->exportReasonCode = $code;
        $this->exportReasonNote = $note;

        return $this;
    }

    /**
     * @param  list<Model|string|int>  $rows
     * @param  list<string>  $columns
     */
    public function export(
        string $format = 'csv',
        string $scope = 'filtered',
        array $rows = [],
        array $columns = [],
        ?string $reasonCode = null,
        ?string $reasonNote = null,
    ): TableTestResponse {
        [$table, $config] = $this->resolveTableAndConfig();
        $encodedKeys = array_map(
            fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
            $rows,
        );

        $body = [
            'format' => $format,
            'scope' => $scope,
            'columns' => $columns,
            'keys' => array_values($encodedKeys),
            'excluded_keys' => [],
            'query' => $this->buildQueryParameters($config),
        ];

        $effectiveReasonCode = $reasonCode ?? $this->exportReasonCode;
        $effectiveReasonNote = $reasonNote ?? $this->exportReasonNote;

        if ($effectiveReasonCode !== null) {
            $body['reason_code'] = $effectiveReasonCode;
        }

        if ($effectiveReasonNote !== null) {
            $body['reason_note'] = $effectiveReasonNote;
        }

        $url = $this->resolveMountedEndpointUrl($table, $config, 'export');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/export',
            $body,
            [],
            fn (Request $request): Response => $this->app->make(TableExportController::class)->handleStoreForTable($table, $request),
        );
    }

    public function approveExport(string $exportId, ?string $note = null): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $body = $note !== null ? ['note' => $note] : [];

        $url = $this->resolveMountedExportCapabilityUrl($table, $config, 'exportApproveUrl', $exportId);

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/export/'.$exportId.'/approve',
            $body,
            ['exportId' => $exportId],
            fn (Request $request): Response => $this->app->make(TableExportController::class)->handleApproveForTable($table, $request),
        );
    }

    public function rejectExport(string $exportId, ?string $reason = null): TableTestResponse
    {
        [$table, $config] = $this->resolveTableAndConfig();
        $body = $reason !== null ? ['reason' => $reason] : [];

        $url = $this->resolveMountedExportCapabilityUrl($table, $config, 'exportRejectUrl', $exportId);

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $body, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/export/'.$exportId.'/reject',
            $body,
            ['exportId' => $exportId],
            fn (Request $request): Response => $this->app->make(TableExportController::class)->handleRejectForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveMountedExportCapabilityUrl(
        AbstractTable $table,
        TableConfig $config,
        string $method,
        string $exportId,
    ): ?string {
        /** @var TableRouteRegistry $registry */
        $registry = $this->app->make(TableRouteRegistry::class);

        try {
            $url = $registry->{$method}($table, $config, $exportId);
        } catch (Throwable) {
            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Model|string|int>  $rows
     * @param  array<string, mixed>  $input
     * @param  list<Model|string|int>  $excludedRows
     * @param  array<string, mixed>|null  $cohort
     * @return array<string, mixed>
     */
    private function buildBulkActionPayload(
        AbstractTable $table,
        TableConfig $config,
        string $actionKey,
        array $rows,
        array $input,
        bool $selectAllMatching,
        array $excludedRows,
        ?array $cohort,
        ?int $expectedCount = null,
        ?string $impactToken = null,
    ): array {
        $encodedKeys = array_map(
            fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
            $rows,
        );
        $encodedExcluded = array_map(
            fn (Model|string|int $row): string => $this->encodeRowIdentifier($table, $config, $row),
            $excludedRows,
        );

        $payload = [
            'scope' => 'bulk',
            'action' => $actionKey,
            'select_all_matching' => $selectAllMatching,
            'keys' => array_values($encodedKeys),
            'excluded_keys' => array_values($encodedExcluded),
            'input' => $input,
        ];

        if ($cohort !== null) {
            $payload['cohort'] = $cohort;
        }

        if ($expectedCount !== null) {
            $payload['expected_count'] = $expectedCount;
        }

        if ($impactToken !== null) {
            $payload['impact_token'] = $impactToken;
        }

        if ($selectAllMatching) {
            $payload['query'] = $this->buildQueryParameters($config);
        }

        return $payload;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $payload
     */
    private function dispatchAction(AbstractTable $table, TableConfig $config, array $payload): TableTestResponse
    {
        $url = $this->resolveMountedEndpointUrl($table, $config, 'action');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $payload, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/action',
            $payload,
            [],
            fn (Request $request): Response => $this->app->make(TableActionController::class)->handleStoreForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $payload
     */
    private function dispatchActionPreview(AbstractTable $table, TableConfig $config, array $payload): TableTestResponse
    {
        $url = $this->resolveMountedEndpointUrl($table, $config, 'action_preview');

        if ($url !== null && method_exists($this->testCase, 'postJson')) {
            /** @var TestResponse<Response> $httpResponse */
            $httpResponse = $this->testCase->postJson($url, $payload, $this->headers);

            return $this->wrapTestResponse($httpResponse);
        }

        return $this->dispatchUnmounted(
            'POST',
            '/tabula/test/'.$table->name().'/action/preview',
            $payload,
            [],
            fn (Request $request): Response => $this->app->make(TableActionController::class)->handlePreviewForTable($table, $request),
        );
    }

    /**
     * @return array{0: AbstractTable<mixed>, 1: TableConfig}
     */
    private function resolveTableAndConfig(): array
    {
        /** @var AbstractTable<mixed> $table */
        $table = $this->app->make($this->tableClass);

        if ($this->routeParams !== []) {
            $table = $table->withRouteParams($this->routeParams);
        }

        if ($this->routePrefix !== null) {
            $table = $table->forRoutePrefix($this->routePrefix);
        }

        if ($this->urlPrefix !== null) {
            $table = $table->withUrlPrefix($this->urlPrefix);
        }

        if ($this->prefill !== null) {
            $table = $table->withPrefill($this->prefill);
        }

        if ($this->hasPrefillRows && $this->prefillRows !== null) {
            $table = $table->withRows($this->prefillRows, $this->prefillRowsTotal);
        }

        if ($this->prefillSelectedRows !== null) {
            $table = $table->withSelectedRows($this->prefillSelectedRows);
        }

        if ($this->prefillQuickCreateValues !== null) {
            $table = $table->withQuickCreateValues($this->prefillQuickCreateValues);
        }

        if ($this->prefillDraftEdits !== null) {
            $table = $table->withDraftEdits($this->prefillDraftEdits);
        }

        return [$table, $table->resolveConfig()];
    }

    private function hasRuntimePrefill(): bool
    {
        return $this->prefill !== null
            || $this->hasPrefillRows
            || $this->prefillSelectedRows !== null
            || $this->prefillQuickCreateValues !== null
            || $this->prefillDraftEdits !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQueryParameters(TableConfig $config): array
    {
        $params = [];

        if ($this->page !== null) {
            $params['page'] = $this->page;
        }

        if ($this->cursor !== null) {
            $params['cursor'] = $this->cursor;
        }

        if ($this->perPage !== null) {
            $params['per_page'] = $this->perPage;
        }

        if ($this->search !== null) {
            $params['search'] = $this->search;
        }

        if ($this->tab !== null) {
            $params['tab'] = $this->tab;
        }

        if ($this->sorts !== []) {
            $params['sort'] = $this->sorts;
        }

        if ($this->queryFilters !== []) {
            $params['filters'] = $this->queryFilters;
        }

        if ($this->viewMode !== null) {
            $params['mode'] = $this->viewMode;
        }

        if ($this->groupBy !== null) {
            $params['group_by'] = $this->groupBy;
        }

        if ($this->presets !== []) {
            $params['presets'] = $this->presets;
        }

        $prefix = $config->getUrlParamPrefix();

        if ($prefix !== null && $prefix !== '' && $params !== []) {
            $params = [$prefix => $params];
        }

        if ($this->highlightKey !== null) {
            $params['highlight'] = $this->highlightKey;
        }

        if ($this->openKey !== null) {
            $params['open'] = $this->openKey;
        }

        if ($this->includes !== null) {
            $params['include'] = $this->includes;
        }

        return $params;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveMountedEndpointUrl(AbstractTable $table, TableConfig $config, string $key): ?string
    {
        /** @var TableRouteRegistry $registry */
        $registry = $this->app->make(TableRouteRegistry::class);

        try {
            $endpoints = $registry->endpointsFor($table, $config, $this->createSyntheticRequest('GET', '/'));
        } catch (Throwable) {
            return null;
        }

        $url = $endpoints[$key] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function encodeRowIdentifier(AbstractTable $table, TableConfig $config, Model|string|int $row): string
    {
        if (is_string($row) && str_starts_with($row, 'tb1_')) {
            return $row;
        }

        $rawId = $row instanceof Model
            ? ($row->getAttribute($config->getRowKey()) ?? $row->getKey())
            : $row;

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $actorProbe = $this->createSyntheticRequest('GET', '/');

        return $encoders
            ->encoder($config->getRowKeyEncoder())
            ->encode(
                is_int($rawId) || is_string($rawId) ? $rawId : (string) $rawId,
                $encoders->tableScope($table),
                $encoders->routeScope($table),
                $encoders->actorScope($actorProbe),
            );
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $routeParams
     * @param  callable(Request): Response  $handler
     */
    private function dispatchUnmounted(
        string $method,
        string $uri,
        array $params,
        array $routeParams,
        callable $handler,
    ): TableTestResponse {
        $request = $this->createSyntheticRequest($method, $uri, $params, $routeParams);
        [$table, $config] = $this->resolveTableAndConfig();

        try {
            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                throw UnauthorizedMessageResolver::exception($request, 'view this table');
            }

            $response = $handler($request);
        } catch (MakerCheckerViolationException $e) {
            $response = new JsonResponse([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], 403);
        } catch (ApprovalSubmissionException $e) {
            $response = new JsonResponse([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], 422);
        } catch (ApprovalConflictException $e) {
            $response = new JsonResponse([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'row' => null,
            ], 409);
        } catch (ValidationException|AuthorizationException|HttpExceptionInterface|TableQueryTimeoutException $e) {
            $response = $this->app->make(ExceptionHandler::class)->render($request, $e);
        } catch (AiProposalException $e) {
            $response = $e->render($request);
        } catch (InvalidScopeTokenException $e) {
            $response = new JsonResponse(['message' => $e->getMessage()], 403);
        }

        /** @var TestResponse<Response> $wrapped */
        $wrapped = TestResponse::fromBaseResponse($response);

        return new TableTestResponse($wrapped);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $routeParams
     */
    private function createSyntheticRequest(
        string $method,
        string $uri,
        array $params = [],
        array $routeParams = [],
    ): Request {
        $request = Request::create($uri, $method, $params);
        $request->headers->set('Accept', 'application/json');

        foreach ($this->headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $user = $this->app->bound('auth') ? $this->app->make('auth')->user() : null;

        if ($user !== null) {
            $request->setUserResolver(static fn (): mixed => $user);
        }

        if ($this->app->bound('session')) {
            $request->setLaravelSession($this->app->make('session')->driver());
        }

        if ($routeParams !== [] || $this->routeParams !== []) {
            $allRouteParams = array_merge($this->routeParams, $routeParams);
            $request->setRouteResolver(static function () use ($uri, $method, $allRouteParams, $request): Route {
                $route = new Route([$method], ltrim($uri, '/'), static fn (): null => null);
                $route->bind($request);

                foreach ($allRouteParams as $key => $val) {
                    $route->setParameter((string) $key, $val);
                }

                return $route;
            });
        }

        return $request;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function wrapTestResponse(TestResponse $response): TableTestResponse
    {
        return new TableTestResponse($response);
    }
}
