<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Comments\CommentService;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;

/**
 * Handles conditional REST reads for contextual row/cell comments and tenant-scoped @mention candidates.
 */
final class TableCommentsController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ?CommentService $commentService = null,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    public function mentions(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleMentionsForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $service = $this->resolveCommentService();
        $builder = TableBuilder::resolve($table, $config, $request);

        if (! $service->isStoreEnabledForConfig($config)) {
            return $this->notFoundResponse();
        }

        if (! $service->isActiveForTable($table, $config, $request, 'comments')) {
            return $this->unauthorizedResponse($request, 'view comments');
        }

        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $validated = Validator::make($request->query(), [
            'column_key' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(['all', 'unresolved', 'resolved'])],
            'cursor' => ['nullable', 'string', 'max:256'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'mark_read' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
        ])->validate();

        $row = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'comments');

        if ($row === null) {
            return $this->notFoundResponse();
        }

        $rawMarkRead = $validated['mark_read'] ?? false;
        $markRead = is_bool($rawMarkRead)
            ? $rawMarkRead
            : in_array(strtolower((string) $rawMarkRead), ['1', 'true'], true);

        try {
            $payload = $service->listThreads(
                table: $table,
                config: $config,
                builder: $builder,
                row: $row,
                encodedRowKey: $encodedRowKey,
                request: $request,
                columnKey: is_string($validated['column_key'] ?? null) ? $validated['column_key'] : null,
                status: is_string($validated['status'] ?? null) ? $validated['status'] : 'all',
                cursor: is_string($validated['cursor'] ?? null) ? $validated['cursor'] : null,
                limit: isset($validated['limit']) ? (int) $validated['limit'] : 25,
                markRead: $markRead,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'view comments', $e);
        }

        return response()->json($payload);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleMentionsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $service = $this->resolveCommentService();
        TableBuilder::resolve($table, $config, $request);

        if (! $service->isStoreEnabledForConfig($config)) {
            return $this->notFoundResponse();
        }

        if (! $service->canCreateComments($table, $config, $request, 'comment_mentions')) {
            return $this->unauthorizedResponse($request, 'post comments');
        }

        $rawLimit = $request->query('limit');
        $validator = Validator::make($request->query(), [
            'row_key' => ['required', 'string', 'max:512'],
            'q' => ['nullable', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();
        $encodedRowKey = (string) $validated['row_key'];

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $row = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'comment_mentions');

        if ($row === null) {
            return $this->notFoundResponse();
        }

        $limit = $rawLimit !== null && $rawLimit !== '' ? (int) ($validated['limit'] ?? 10) : 10;

        try {
            $payload = $service->searchMentionCandidates(
                table: $table,
                config: $config,
                row: $row,
                request: $request,
                query: is_string($validated['q'] ?? null) ? $validated['q'] : '',
                limit: $limit,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'post comments', $e);
        }

        return response()->json($payload);
    }

    private function resolveCommentService(): CommentService
    {
        return $this->commentService ?? CommentService::resolveInstance();
    }
}
