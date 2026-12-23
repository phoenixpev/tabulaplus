<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\CommentMentionData;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Comments\DTO\RowCommentsSummary;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Contracts\CommentStore;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\Events\TableCommentCreated;
use Tabula\Events\TableCommentDeleted;
use Tabula\Events\TableCommentMentioned;
use Tabula\Events\TableCommentResolved;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use WeakMap;

/**
 * Coordinates contextual comment authorization, column privacy guards, mentions, mutations, summaries, and events.
 */
final class CommentService
{
    /** @var WeakMap<Request, array<string, mixed>>|null */
    private static ?WeakMap $memo = null;

    public function __construct(
        private readonly ?CommentManager $manager = null,
        private readonly ?PolicyResolver $policy = null,
    ) {}

    public static function resolveInstance(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class)
            ? $container->make(self::class)
            : new self;
    }

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$memo === null) {
            return;
        }

        if ($request === null) {
            self::$memo = null;

            return;
        }

        unset(self::$memo[$request]);
    }

    public function isStoreEnabledForConfig(TableConfig $config): bool
    {
        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return false;
        }

        return $this->resolveStore($commentsConfig)->isEnabled();
    }

    public function isActiveForTable(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $endpoint = null,
    ): bool {
        if ($endpoint === 'embed') {
            return false;
        }

        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return false;
        }

        if (! $this->resolveStore($commentsConfig)->isEnabled()) {
            return false;
        }

        return $this->resolvePolicy()->authorizeViewComments($commentsConfig, $table, $config, $request);
    }

    /**
     * Build the wire `schema.comments` payload or `null` when disabled/unauthorized.
     *
     * @return array<string, mixed>|null
     */
    public function buildCommentsSchema(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
        ?string $endpoint = null,
    ): ?array {
        if (! $this->isActiveForTable($table, $config, $request, $endpoint)) {
            return null;
        }

        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return null;
        }

        $allowedColumns = array_keys($this->allowedColumnsMap($builder, $commentsConfig, $request));
        $policy = $this->resolvePolicy();
        $canCreate = $policy->authorizeCreateComment($commentsConfig, $table, $config, $request);
        $canModerate = $policy->authorizeModerateComment($commentsConfig, $table, $config, $request);
        $canResolve = $commentsConfig->allowsResolve()
            && $policy->authorizeResolveComment($commentsConfig, $table, $config, $request);
        $mentionsEnabled = $this->isMentionsEnabled($commentsConfig);

        return $commentsConfig->toSchema(
            commentableColumns: $allowedColumns,
            canCreate: $canCreate,
            canResolve: $canResolve,
            canModerate: $canModerate,
            mentionsEnabled: $mentionsEnabled,
        );
    }

    public function canCreateComments(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $endpoint = null,
    ): bool {
        if (! $this->isActiveForTable($table, $config, $request, $endpoint)) {
            return false;
        }

        $commentsConfig = $config->getCommentsConfig();

        return $commentsConfig !== null
            && $this->resolvePolicy()->authorizeCreateComment($commentsConfig, $table, $config, $request);
    }

    public function isMentionsConfiguredForTable(TableConfig $config): bool
    {
        $commentsConfig = $config->getCommentsConfig();

        return $commentsConfig !== null && $this->isMentionsEnabled($commentsConfig);
    }

    /**
     * Batch-load RowCommentsSummary instances keyed by stringified subject ID for a table page.
     *
     * @param  iterable<mixed>  $rows
     * @return array<string, RowCommentsSummary>
     */
    public function summarizeForPage(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        iterable $rows,
        Request $request,
        ?string $endpoint = null,
    ): array {
        if (! $this->isActiveForTable($table, $config, $request, $endpoint)) {
            return [];
        }

        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return [];
        }

        $groupedIds = [];

        foreach ($rows as $row) {
            $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

            if ($subject['id'] !== '') {
                $groupedIds[$subject['type']][] = $subject['id'];
            }
        }

        if ($groupedIds === []) {
            return [];
        }

        $store = $this->resolveStore($commentsConfig);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $viewerActorId = $this->viewerActorId($request);
        $allowedCellColumns = $commentsConfig->allowsCellComments()
            ? array_keys($this->allowedColumnsMap($builder, $commentsConfig, $request))
            : null;

        $summaries = [];

        foreach ($groupedIds as $subjectType => $subjectIds) {
            $batch = $store->summarizeForRows(
                tableName: $table->name(),
                subjectType: $subjectType,
                subjectIds: array_values(array_unique($subjectIds)),
                tenantScope: $tenantScope,
                viewerActorId: $viewerActorId,
                allowedCellColumns: $allowedCellColumns,
                trackUnread: $commentsConfig->tracksUnread(),
            );

            foreach ($batch as $subjectId => $summary) {
                $summaries[$subjectId] = $summary;
            }
        }

        return $summaries;
    }

    public function summarizeSingleRow(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        Request $request,
        ?string $endpoint = null,
    ): ?RowCommentsSummary {
        if (! $this->isActiveForTable($table, $config, $request, $endpoint)) {
            return null;
        }

        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return null;
        }

        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

        if ($subject['id'] === '') {
            return null;
        }

        $store = $this->resolveStore($commentsConfig);
        $allowedCellColumns = $commentsConfig->allowsCellComments()
            ? array_keys($this->allowedColumnsMap($builder, $commentsConfig, $request))
            : null;

        $map = $store->summarizeForRows(
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectIds: [$subject['id']],
            tenantScope: $this->resolveManager()->resolveTenantScope($request, $commentsConfig),
            viewerActorId: $this->viewerActorId($request),
            allowedCellColumns: $allowedCellColumns,
            trackUnread: $commentsConfig->tracksUnread(),
        );

        return $map[$subject['id']] ?? null;
    }

    /**
     * @return array{
     *     row_key: string,
     *     threads: list<array<string, mixed>>,
     *     next_cursor: ?string,
     *     has_more: bool,
     *     row_summary: ?array<string, mixed>,
     * }
     */
    public function listThreads(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        ?string $columnKey = null,
        string $status = 'all',
        ?string $cursor = null,
        int $limit = 25,
        bool $markRead = false,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);
        $allowedMap = $this->allowedColumnsMap($builder, $commentsConfig, $request);
        $allowedKeys = array_keys($allowedMap);

        $normalizedColumnKey = ($columnKey !== null && $columnKey !== '') ? $columnKey : null;

        if ($normalizedColumnKey !== null && $normalizedColumnKey !== '__row__' && ! isset($allowedMap[$normalizedColumnKey])) {
            throw ValidationException::withMessages([
                'column_key' => [trans('tabula::tabula.comments.cell_not_allowed')],
            ]);
        }

        $normalizedCursor = ($cursor !== null && $cursor !== '') ? $cursor : null;

        if ($normalizedCursor !== null && CommentStoreSupport::decodeCursor($normalizedCursor) === null) {
            throw ValidationException::withMessages([
                'cursor' => ['Invalid cursor token.'],
            ]);
        }

        $normalizedStatus = in_array($status, ['all', 'unresolved', 'resolved'], true) ? $status : 'all';
        $clampedLimit = max(1, min(50, $limit));
        $store = $this->resolveStore($commentsConfig);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $viewerActorId = $this->viewerActorId($request);
        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

        if ($markRead && $commentsConfig->tracksUnread() && $viewerActorId !== null) {
            $store->markRowRead(
                tableName: $table->name(),
                subjectType: $subject['type'],
                subjectId: $subject['id'],
                tenantScope: $tenantScope,
                actorId: $viewerActorId,
                readAt: CarbonImmutable::now('UTC'),
            );
        }

        $page = $store->listThreadsForRow(
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
            viewerActorId: $viewerActorId,
            allowedCellColumns: $commentsConfig->allowsCellComments() ? $allowedKeys : null,
            columnKey: $normalizedColumnKey,
            status: $normalizedStatus,
            cursor: $normalizedCursor,
            limit: $clampedLimit,
            trackUnread: $commentsConfig->tracksUnread(),
        );

        $threads = array_map(
            fn (CommentData $comment): array => $this->serializeCommentForWire(
                comment: $comment,
                table: $table,
                config: $config,
                commentsConfig: $commentsConfig,
                allowedMap: $allowedMap,
                request: $request,
                row: $row,
            ),
            $page->threads,
        );

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'row_key' => $encodedRowKey,
            'threads' => $threads,
            'next_cursor' => $page->nextCursor,
            'has_more' => $page->hasMore,
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * @return array{candidates: list<array<string, mixed>>}
     */
    public function searchMentionCandidates(
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
        string $query = '',
        int $limit = 10,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);

        if (! $this->resolvePolicy()->authorizeCreateComment($commentsConfig, $table, $config, $request, $row)) {
            throw UnauthorizedMessageResolver::exception($request, 'post comments');
        }

        if (! $this->isMentionsEnabled($commentsConfig)) {
            return ['candidates' => []];
        }

        $cleanQuery = preg_replace('/[\x00-\x1F\x7F]+/u', '', $query);
        $cleanQuery = is_string($cleanQuery) ? mb_substr(trim($cleanQuery), 0, 80, 'UTF-8') : '';
        $clampedLimit = max(1, min(20, $limit));
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);

        $context = new MentionContext(
            tableName: $table->name(),
            tableClass: $table::class,
            row: $row,
            tenantScope: $tenantScope,
            request: $request,
            actor: $request->user(),
        );

        $candidates = $this->resolveMentionResolver($commentsConfig)->search($cleanQuery, $context, $clampedLimit);
        $sliced = array_slice($candidates, 0, $clampedLimit);

        return [
            'candidates' => array_map(
                static fn (MentionCandidate $candidate): array => $candidate->toArray(),
                $sliced,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{comment: array<string, mixed>, row_summary: ?array<string, mixed>}
     */
    public function createComment(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        array $payload,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);

        if (! $this->resolvePolicy()->authorizeCreateComment($commentsConfig, $table, $config, $request, $row)) {
            throw UnauthorizedMessageResolver::exception($request, 'post comments');
        }

        $actorProfile = $this->extractActorProfile($request, $commentsConfig);

        if ($actorProfile === null) {
            throw UnauthorizedMessageResolver::exception($request, 'post comments');
        }

        $store = $this->resolveStore($commentsConfig);
        $allowedMap = $this->allowedColumnsMap($builder, $commentsConfig, $request);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);
        $now = CarbonImmutable::now('UTC');

        $rawColumnKey = $payload['column_key'] ?? null;
        $columnKey = (is_string($rawColumnKey) && $rawColumnKey !== '') ? $rawColumnKey : null;

        if ($columnKey !== null && ! isset($allowedMap[$columnKey])) {
            throw ValidationException::withMessages([
                'column_key' => [trans('tabula::tabula.comments.cell_not_allowed')],
            ]);
        }

        $rawParentId = $payload['parent_id'] ?? null;
        $parentId = (is_string($rawParentId) && $rawParentId !== '') ? $rawParentId : null;

        if ($parentId !== null) {
            if (! $commentsConfig->allowsReplies()) {
                throw ValidationException::withMessages([
                    'parent_id' => [trans('tabula::tabula.comments.max_depth_exceeded')],
                ]);
            }

            $parent = $store->findComment(
                commentId: $parentId,
                tableName: $table->name(),
                subjectType: $subject['type'],
                subjectId: $subject['id'],
                tenantScope: $tenantScope,
            );

            if ($parent === null || $parent->parentId !== null) {
                throw ValidationException::withMessages([
                    'parent_id' => [trans('tabula::tabula.comments.max_depth_exceeded')],
                ]);
            }

            if ($parent->columnKey !== null && ! isset($allowedMap[$parent->columnKey])) {
                throw ValidationException::withMessages([
                    'parent_id' => [trans('tabula::tabula.comments.cell_not_allowed')],
                ]);
            }

            if ($columnKey !== null && $columnKey !== $parent->columnKey) {
                throw ValidationException::withMessages([
                    'column_key' => [trans('tabula::tabula.comments.cell_not_allowed')],
                ]);
            }

            $columnKey = $parent->columnKey;
        }

        $rowCommentCount = $store->countRowComments($table->name(), $subject['type'], $subject['id'], $tenantScope);

        if ($rowCommentCount >= $commentsConfig->getMaxCommentsPerRow()) {
            throw ValidationException::withMessages([
                'body' => [trans('tabula::tabula.comments.limit_exceeded')],
            ]);
        }

        if ($parentId !== null) {
            $replyCount = $store->countThreadReplies($parentId, $tenantScope);

            if ($replyCount >= $commentsConfig->getMaxRepliesPerThread()) {
                throw ValidationException::withMessages([
                    'parent_id' => [trans('tabula::tabula.comments.limit_exceeded')],
                ]);
            }
        }

        $body = $this->sanitizeAndValidateBody(
            $payload['body'] ?? '',
            $commentsConfig->getMaxBodyLength(),
        );

        $resolvedMentions = $this->validateAndResolveMentions(
            rawMentionIds: $payload['mention_ids'] ?? [],
            commentsConfig: $commentsConfig,
            table: $table,
            row: $row,
            tenantScope: $tenantScope,
            request: $request,
        );

        $input = new CreateCommentInput(
            id: strtolower((string) Str::ulid()),
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: CommentStoreSupport::normalizeTenantScope($tenantScope),
            columnKey: $columnKey,
            parentId: $parentId,
            authorType: $actorProfile['type'],
            authorId: $actorProfile['id'],
            authorLabel: $actorProfile['label'],
            authorHandle: $actorProfile['handle'],
            authorAvatarUrl: $actorProfile['avatar_url'],
            body: $body,
            mentions: $resolvedMentions['data'],
            now: $now,
        );

        $comment = $store->create($input);

        if ($commentsConfig->tracksUnread()) {
            $store->markRowRead(
                tableName: $table->name(),
                subjectType: $subject['type'],
                subjectId: $subject['id'],
                tenantScope: $tenantScope,
                actorId: $actorProfile['id'],
                readAt: $now,
            );
        }

        $this->dispatchEvent(new TableCommentCreated(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $encodedRowKey,
            subjectId: $subject['id'],
            comment: $comment,
            actor: $request->user(),
            tenantScope: $tenantScope,
        ));

        if ($resolvedMentions['candidates'] !== []) {
            $this->dispatchEvent(new TableCommentMentioned(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $encodedRowKey,
                subjectId: $subject['id'],
                comment: $comment,
                mentionedActorIds: array_map(
                    static fn (MentionCandidate $c): string => $c->id,
                    $resolvedMentions['candidates'],
                ),
                mentionedCandidates: $resolvedMentions['candidates'],
                actor: $request->user(),
                tenantScope: $tenantScope,
            ));
        }

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'comment' => $this->serializeCommentForWire(
                comment: $comment,
                table: $table,
                config: $config,
                commentsConfig: $commentsConfig,
                allowedMap: $allowedMap,
                request: $request,
                row: $row,
            ),
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{comment: array<string, mixed>, row_summary: ?array<string, mixed>}
     */
    public function updateComment(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        array $payload,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);

        if ($this->resolvePortalContext($request) !== null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $viewerActorId = $this->viewerActorId($request);

        if ($viewerActorId === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $commentId = is_string($payload['comment_id'] ?? null) ? $payload['comment_id'] : '';

        if ($commentId === '') {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.validation.required', ['attribute' => 'comment_id'])],
            ]);
        }

        $store = $this->resolveStore($commentsConfig);
        $allowedMap = $this->allowedColumnsMap($builder, $commentsConfig, $request);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

        $existing = $store->findComment(
            commentId: $commentId,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
        );

        if ($existing === null || ($existing->columnKey !== null && ! isset($allowedMap[$existing->columnKey]))) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $isOwner = $existing->authorId === $viewerActorId;
        $isModerator = $this->resolvePolicy()->authorizeModerateComment($commentsConfig, $table, $config, $request, $row);
        $canModEdit = $isModerator && $commentsConfig->allowsModeratorEdit();

        if (! $isOwner && ! $canModEdit) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $now = CarbonImmutable::now('UTC');

        if (! $canModEdit && ! $this->isWithinEditWindow($existing, $commentsConfig, $now)) {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.comments.edit_window_expired')],
            ]);
        }

        $body = $this->sanitizeAndValidateBody(
            $payload['body'] ?? '',
            $commentsConfig->getMaxBodyLength(),
        );

        $resolvedMentions = $this->validateAndResolveMentions(
            rawMentionIds: $payload['mention_ids'] ?? [],
            commentsConfig: $commentsConfig,
            table: $table,
            row: $row,
            tenantScope: $tenantScope,
            request: $request,
        );

        $updated = $store->update(new UpdateCommentInput(
            commentId: $existing->id,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: CommentStoreSupport::normalizeTenantScope($tenantScope),
            body: $body,
            mentions: $resolvedMentions['data'],
            editedAt: $now,
        ));

        $previousMentionIds = array_map(
            static fn (CommentMentionData $m): string => $m->actorId,
            $existing->mentions,
        );
        $previousSet = array_flip($previousMentionIds);
        $newlyAddedCandidates = [];
        $newlyAddedIds = [];

        foreach ($resolvedMentions['candidates'] as $candidate) {
            if (! isset($previousSet[$candidate->id])) {
                $newlyAddedCandidates[] = $candidate;
                $newlyAddedIds[] = $candidate->id;
            }
        }

        if ($newlyAddedCandidates !== []) {
            $this->dispatchEvent(new TableCommentMentioned(
                tableClass: $table::class,
                tableName: $table->name(),
                rowKey: $encodedRowKey,
                subjectId: $subject['id'],
                comment: $updated,
                mentionedActorIds: $newlyAddedIds,
                mentionedCandidates: $newlyAddedCandidates,
                actor: $request->user(),
                tenantScope: $tenantScope,
            ));
        }

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'comment' => $this->serializeCommentForWire(
                comment: $updated,
                table: $table,
                config: $config,
                commentsConfig: $commentsConfig,
                allowedMap: $allowedMap,
                request: $request,
                row: $row,
            ),
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{deleted_id: string, deleted_count: int, row_summary: ?array<string, mixed>}
     */
    public function deleteComment(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        array $payload,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);

        if ($this->resolvePortalContext($request) !== null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $viewerActorId = $this->viewerActorId($request);

        if ($viewerActorId === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $commentId = is_string($payload['comment_id'] ?? null) ? $payload['comment_id'] : '';

        if ($commentId === '') {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.validation.required', ['attribute' => 'comment_id'])],
            ]);
        }

        $store = $this->resolveStore($commentsConfig);
        $allowedMap = $this->allowedColumnsMap($builder, $commentsConfig, $request);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

        $existing = $store->findComment(
            commentId: $commentId,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
        );

        if ($existing === null || ($existing->columnKey !== null && ! isset($allowedMap[$existing->columnKey]))) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $isOwner = $existing->authorId === $viewerActorId;
        $isModerator = $this->resolvePolicy()->authorizeModerateComment($commentsConfig, $table, $config, $request, $row);

        if (! $isModerator && (! $isOwner || ! $commentsConfig->allowsAuthorDelete())) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $deletedCount = $store->delete(
            commentId: $existing->id,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
        );

        if ($deletedCount === 0) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $this->dispatchEvent(new TableCommentDeleted(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $encodedRowKey,
            subjectId: $subject['id'],
            commentId: $existing->id,
            parentId: $existing->parentId,
            columnKey: $existing->columnKey,
            deletedByModerator: $isModerator && (! $isOwner || ! $commentsConfig->allowsAuthorDelete()),
            actor: $request->user(),
            tenantScope: $tenantScope,
        ));

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'deleted_id' => $existing->id,
            'deleted_count' => $deletedCount,
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{comment: array<string, mixed>, row_summary: ?array<string, mixed>}
     */
    public function resolveComment(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
        array $payload,
        bool $resolved,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);

        if (! $commentsConfig->allowsResolve()) {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.comments.only_root_resolvable')],
            ]);
        }

        $viewerProfile = $this->extractActorProfile($request, $commentsConfig);

        if ($viewerProfile === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $commentId = is_string($payload['comment_id'] ?? null) ? $payload['comment_id'] : '';

        if ($commentId === '') {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.validation.required', ['attribute' => 'comment_id'])],
            ]);
        }

        $store = $this->resolveStore($commentsConfig);
        $allowedMap = $this->allowedColumnsMap($builder, $commentsConfig, $request);
        $tenantScope = $this->resolveManager()->resolveTenantScope($request, $commentsConfig);
        $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

        $existing = $store->findComment(
            commentId: $commentId,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
        );

        if ($existing === null || ($existing->columnKey !== null && ! isset($allowedMap[$existing->columnKey]))) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if ($existing->parentId !== null) {
            throw ValidationException::withMessages([
                'comment_id' => [trans('tabula::tabula.comments.only_root_resolvable')],
            ]);
        }

        if (! $this->resolvePolicy()->authorizeResolveComment($commentsConfig, $table, $config, $request, $row, $existing)) {
            throw UnauthorizedMessageResolver::exception($request, 'manage comments');
        }

        $updated = $store->setResolved(
            commentId: $existing->id,
            tableName: $table->name(),
            subjectType: $subject['type'],
            subjectId: $subject['id'],
            tenantScope: $tenantScope,
            resolved: $resolved,
            resolvedById: $resolved ? $viewerProfile['id'] : null,
            resolvedByLabel: $resolved ? $viewerProfile['label'] : null,
            now: CarbonImmutable::now('UTC'),
        );

        $this->dispatchEvent(new TableCommentResolved(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $encodedRowKey,
            subjectId: $subject['id'],
            comment: $updated,
            resolved: $resolved,
            actor: $request->user(),
            tenantScope: $tenantScope,
        ));

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'comment' => $this->serializeCommentForWire(
                comment: $updated,
                table: $table,
                config: $config,
                commentsConfig: $commentsConfig,
                allowedMap: $allowedMap,
                request: $request,
                row: $row,
            ),
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * @return array{row_summary: ?array<string, mixed>}
     */
    public function markRead(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $row,
        Request $request,
    ): array {
        $commentsConfig = $this->requireViewAuthorization($table, $config, $request, $row);
        $viewerActorId = $this->viewerActorId($request);

        if ($viewerActorId === null) {
            throw UnauthorizedMessageResolver::exception($request, 'view comments');
        }

        if ($commentsConfig->tracksUnread()) {
            $store = $this->resolveStore($commentsConfig);
            $subject = $this->resolveSubjectTypeAndId($table, $config, $row);

            $store->markRowRead(
                tableName: $table->name(),
                subjectType: $subject['type'],
                subjectId: $subject['id'],
                tenantScope: $this->resolveManager()->resolveTenantScope($request, $commentsConfig),
                actorId: $viewerActorId,
                readAt: CarbonImmutable::now('UTC'),
            );
        }

        $summary = $this->summarizeSingleRow($table, $config, $builder, $row, $request);

        return [
            'row_summary' => $summary?->toArray(),
        ];
    }

    /**
     * Apply CommentsFilter query constraint through the resolved CommentStore.
     *
     * @param  Builder<Model>|QueryBuilder  $query
     */
    public function applyCommentsFilter(
        Builder|QueryBuilder $query,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $mode,
        ?string $endpoint = null,
    ): void {
        if (! $this->isActiveForTable($table, $config, $request, $endpoint)) {
            return;
        }

        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null) {
            return;
        }

        $store = $this->resolveStore($commentsConfig);
        $builder = TableBuilder::resolve($table, $config, $request);
        $allowedCellColumns = $commentsConfig->allowsCellComments()
            ? array_keys($this->allowedColumnsMap($builder, $commentsConfig, $request))
            : null;
        $rowKey = $config->getRowKey();
        $rowKeyColumn = $query instanceof Builder ? $query->getModel()->qualifyColumn($rowKey) : $rowKey;

        $store->applyCommentsFilter(
            query: $query,
            rowKeyColumn: $rowKeyColumn,
            tableName: $table->name(),
            subjectType: $this->resolveTableSubjectType($table, $query),
            tenantScope: $this->resolveManager()->resolveTenantScope($request, $commentsConfig),
            mode: $mode,
            viewerActorId: $this->viewerActorId($request),
            allowedCellColumns: $allowedCellColumns,
            trackUnread: $commentsConfig->tracksUnread(),
        );
    }

    /**
     * @return array<string, Column<mixed>>
     */
    public function allowedColumnsMap(
        TableBuilder $builder,
        CommentsConfig $commentsConfig,
        Request $request,
    ): array {
        self::$memo ??= new WeakMap;
        $cacheKey = 'cols|'.spl_object_id($builder).'|'.spl_object_id($commentsConfig);
        $bucket = self::$memo[$request] ?? [];

        if (isset($bucket[$cacheKey]) && is_array($bucket[$cacheKey])) {
            /** @var array<string, Column<mixed>> */
            return $bucket[$cacheKey];
        }

        $resolved = CommentColumnGuard::allowedColumnsMap($builder, $commentsConfig, $request);
        $bucket[$cacheKey] = $resolved;
        self::$memo[$request] = $bucket;

        return $resolved;
    }

    public function viewerActorId(Request $request): ?string
    {
        $portalContext = $this->resolvePortalContext($request);

        if ($portalContext !== null) {
            return $portalContext->actorId();
        }

        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $id = $user instanceof Authenticatable
            ? ScalarNormalizer::toNullableString($user->getAuthIdentifier(), allowBool: false)
            : ScalarNormalizer::toNullableString($user->id ?? ($user instanceof Model ? $user->getKey() : null), allowBool: false);

        return ($id !== null && $id !== '') ? $id : null;
    }

    private function requireViewAuthorization(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): CommentsConfig {
        $commentsConfig = $config->getCommentsConfig();

        if ($commentsConfig === null || ! $this->resolveStore($commentsConfig)->isEnabled()) {
            throw new NotFoundHttpException('Comments are disabled for this table.');
        }

        if (! $this->resolvePolicy()->authorizeViewComments($commentsConfig, $table, $config, $request, $row)) {
            throw UnauthorizedMessageResolver::exception($request, 'view comments');
        }

        return $commentsConfig;
    }

    /**
     * @return array{type: ?string, id: string, label: string, handle: ?string, avatar_url: ?string}|null
     */
    private function extractActorProfile(Request $request, CommentsConfig $commentsConfig): ?array
    {
        $portalContext = $this->resolvePortalContext($request);

        if ($portalContext !== null) {
            $grantLabel = trim($portalContext->grant->label);
            $label = $portalContext->grant->maskedEmail() ?? ($grantLabel !== '' ? $grantLabel : 'Partner');

            return [
                'type' => 'partner_portal',
                'id' => $portalContext->actorId(),
                'label' => mb_substr($label, 0, 160, 'UTF-8'),
                'handle' => null,
                'avatar_url' => null,
            ];
        }

        $user = $request->user();
        $id = $this->viewerActorId($request);

        if ($user === null || $id === null) {
            return null;
        }

        $authorType = $user instanceof Model
            ? $user->getMorphClass()
            : (is_object($user) ? $user::class : null);

        $defaultLabel = ScalarNormalizer::toNullableString(
            $user->name ?? $user->label ?? $user->email ?? null,
            allowBool: false,
        ) ?? $id;
        $defaultHandle = ScalarNormalizer::toNullableString(
            $user->handle ?? $user->username ?? null,
            allowBool: false,
        );
        $defaultAvatar = MentionCandidate::sanitizeAvatarUrl(
            ScalarNormalizer::toNullableString($user->avatar_url ?? null, allowBool: false),
        );

        $resolver = $commentsConfig->getActorProfileResolver();

        if ($resolver !== null) {
            $callable = null;

            if ($resolver instanceof Closure) {
                $callable = $resolver;
            } elseif (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);

                if (is_callable($instance)) {
                    $callable = $instance;
                }
            }

            if ($callable !== null) {
                $custom = $callable($user, $request);

                if (is_array($custom)) {
                    $label = ScalarNormalizer::toNullableString($custom['label'] ?? $custom['name'] ?? null, allowBool: false) ?? $defaultLabel;
                    $handle = ScalarNormalizer::toNullableString($custom['handle'] ?? $custom['username'] ?? null, allowBool: false) ?? $defaultHandle;
                    $avatar = MentionCandidate::sanitizeAvatarUrl(
                        ScalarNormalizer::toNullableString($custom['avatar_url'] ?? $custom['avatarUrl'] ?? null, allowBool: false),
                    ) ?? $defaultAvatar;

                    return [
                        'type' => $authorType,
                        'id' => $id,
                        'label' => $label,
                        'handle' => $handle,
                        'avatar_url' => $avatar,
                    ];
                }

                if (is_object($custom)) {
                    $label = ScalarNormalizer::toNullableString($custom->label ?? $custom->name ?? null, allowBool: false) ?? $defaultLabel;
                    $handle = ScalarNormalizer::toNullableString($custom->handle ?? $custom->username ?? null, allowBool: false) ?? $defaultHandle;
                    $avatar = MentionCandidate::sanitizeAvatarUrl(
                        ScalarNormalizer::toNullableString($custom->avatar_url ?? $custom->avatarUrl ?? null, allowBool: false),
                    ) ?? $defaultAvatar;

                    return [
                        'type' => $authorType,
                        'id' => $id,
                        'label' => $label,
                        'handle' => $handle,
                        'avatar_url' => $avatar,
                    ];
                }
            }
        }

        return [
            'type' => $authorType,
            'id' => $id,
            'label' => $defaultLabel,
            'handle' => $defaultHandle,
            'avatar_url' => $defaultAvatar,
        ];
    }

    private function sanitizeAndValidateBody(mixed $rawBody, int $maxLength): string
    {
        if (! is_string($rawBody)) {
            throw ValidationException::withMessages([
                'body' => [trans('tabula::tabula.validation.string')],
            ]);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $rawBody);
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $normalized);
        $clean = trim(is_string($stripped) ? $stripped : $normalized);

        if ($clean === '') {
            throw ValidationException::withMessages([
                'body' => [trans('tabula::tabula.validation.required', ['attribute' => 'body'])],
            ]);
        }

        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            throw ValidationException::withMessages([
                'body' => [trans('tabula::tabula.validation.max.string', ['max' => $maxLength])],
            ]);
        }

        return $clean;
    }

    /**
     * @return array{data: list<CommentMentionData>, candidates: list<MentionCandidate>}
     */
    private function validateAndResolveMentions(
        mixed $rawMentionIds,
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        mixed $row,
        ?string $tenantScope,
        Request $request,
    ): array {
        if ($rawMentionIds === null || $rawMentionIds === []) {
            return ['data' => [], 'candidates' => []];
        }

        if (! is_array($rawMentionIds)) {
            throw ValidationException::withMessages([
                'mention_ids' => [trans('tabula::tabula.validation.array')],
            ]);
        }

        $uniqueIds = [];
        $seen = [];

        foreach ($rawMentionIds as $rawId) {
            if (! is_scalar($rawId) || is_bool($rawId)) {
                throw ValidationException::withMessages([
                    'mention_ids' => [trans('tabula::tabula.comments.invalid_mention')],
                ]);
            }

            $str = trim((string) $rawId);

            if ($str === '' || isset($seen[$str])) {
                continue;
            }

            $seen[$str] = true;
            $uniqueIds[] = $str;
        }

        $maxMentions = $commentsConfig->getMaxMentionsPerComment();

        if (count($uniqueIds) > $maxMentions) {
            throw ValidationException::withMessages([
                'mention_ids' => [trans('tabula::tabula.validation.max.array', ['max' => $maxMentions])],
            ]);
        }

        if ($uniqueIds === []) {
            return ['data' => [], 'candidates' => []];
        }

        if (! $this->isMentionsEnabled($commentsConfig)) {
            throw ValidationException::withMessages([
                'mention_ids' => [trans('tabula::tabula.comments.invalid_mention')],
            ]);
        }

        $context = new MentionContext(
            tableName: $table->name(),
            tableClass: $table::class,
            row: $row,
            tenantScope: $tenantScope,
            request: $request,
            actor: $request->user(),
        );

        $resolved = $this->resolveMentionResolver($commentsConfig)->resolveByIds($uniqueIds, $context);
        $data = [];
        $candidates = [];

        foreach ($uniqueIds as $id) {
            $candidate = $resolved[$id] ?? null;

            if (! $candidate instanceof MentionCandidate || $candidate->id !== $id) {
                throw ValidationException::withMessages([
                    'mention_ids' => [trans('tabula::tabula.comments.invalid_mention')],
                ]);
            }

            $candidates[] = $candidate;
            $data[] = new CommentMentionData(
                actorId: $candidate->id,
                handle: $candidate->handle,
                label: $candidate->label,
                avatarUrl: $candidate->avatarUrl,
            );
        }

        return [
            'data' => $data,
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  array<string, Column<mixed>>  $allowedMap
     * @return array<string, mixed>
     */
    private function serializeCommentForWire(
        CommentData $comment,
        AbstractTable $table,
        TableConfig $config,
        CommentsConfig $commentsConfig,
        array $allowedMap,
        Request $request,
        mixed $row,
    ): array {
        $now = CarbonImmutable::now('UTC');
        $isPortal = $this->resolvePortalContext($request) !== null;
        $viewerActorId = $this->viewerActorId($request);
        $isOwner = ! $isPortal && $viewerActorId !== null && $comment->authorId === $viewerActorId;
        $isModerator = ! $isPortal
            && $viewerActorId !== null
            && $this->resolvePolicy()->authorizeModerateComment($commentsConfig, $table, $config, $request, $row);

        $canEdit = $viewerActorId !== null
            && (
                ($isModerator && $commentsConfig->allowsModeratorEdit())
                || ($isOwner && $this->isWithinEditWindow($comment, $commentsConfig, $now))
            );
        $canDelete = $viewerActorId !== null
            && ($isModerator || ($isOwner && $commentsConfig->allowsAuthorDelete()));
        $canResolve = $commentsConfig->allowsResolve()
            && $comment->parentId === null
            && $this->resolvePolicy()->authorizeResolveComment($commentsConfig, $table, $config, $request, $row, $comment);

        $columnLabel = $comment->columnKey !== null && isset($allowedMap[$comment->columnKey])
            ? (string) $allowedMap[$comment->columnKey]->getLabel()
            : null;

        $serializedReplies = [];

        foreach ($comment->replies as $reply) {
            $serializedReplies[] = $this->serializeCommentForWire(
                comment: $reply,
                table: $table,
                config: $config,
                commentsConfig: $commentsConfig,
                allowedMap: $allowedMap,
                request: $request,
                row: $row,
            );
        }

        return $comment->toWireArray(
            columnLabel: $columnLabel,
            canEdit: $canEdit,
            canDelete: $canDelete,
            canResolve: $canResolve,
            serializedReplies: $serializedReplies,
        );
    }

    private function isWithinEditWindow(
        CommentData $comment,
        CommentsConfig $commentsConfig,
        CarbonImmutable $now,
    ): bool {
        $windowMinutes = $commentsConfig->getEditWindowMinutes();

        if ($windowMinutes === null) {
            return true;
        }

        if ($windowMinutes === 0) {
            return false;
        }

        return $now->utc()->lessThanOrEqualTo($comment->createdAt->utc()->addMinutes($windowMinutes));
    }

    /**
     * @return array{type: string, id: string}
     */
    private function resolveSubjectTypeAndId(AbstractTable $table, TableConfig $config, mixed $row): array
    {
        $type = $row instanceof Model ? $row->getMorphClass() : $table::class;
        $rowKeyName = $config->getRowKey();

        if ($row instanceof Model && $rowKeyName === $row->getKeyName()) {
            $rawId = $row->getKey();
        } else {
            $rawId = data_get($row, $rowKeyName);
        }

        $id = ScalarNormalizer::toString($rawId, allowBool: false);

        return [
            'type' => $type,
            'id' => $id,
        ];
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     */
    private function resolveTableSubjectType(AbstractTable $table, Builder|QueryBuilder $query): string
    {
        if ($query instanceof Builder) {
            return $query->getModel()->getMorphClass();
        }

        if ($table->dataSource() === null) {
            return $table->query()->getModel()->getMorphClass();
        }

        return $table::class;
    }

    private function isMentionsEnabled(CommentsConfig $commentsConfig): bool
    {
        if ($commentsConfig->getMaxMentionsPerComment() <= 0) {
            return false;
        }

        return ! ($this->resolveMentionResolver($commentsConfig) instanceof NullMentionCandidateResolver);
    }

    private function resolveMentionResolver(CommentsConfig $commentsConfig): MentionCandidateResolver
    {
        $raw = $commentsConfig->getMentionResolver();

        if ($raw instanceof MentionCandidateResolver) {
            return $raw;
        }

        if ($raw instanceof Closure) {
            return new ClosureMentionCandidateResolver($raw);
        }

        if (is_string($raw) && $raw !== '') {
            $resolved = Container::getInstance()->make($raw);

            if (! $resolved instanceof MentionCandidateResolver) {
                throw new InvalidArgumentException(sprintf(
                    'Mention resolver [%s] must implement %s.',
                    $raw,
                    MentionCandidateResolver::class,
                ));
            }

            return $resolved;
        }

        return new NullMentionCandidateResolver;
    }

    private function resolveStore(CommentsConfig $commentsConfig): CommentStore
    {
        return $this->resolveManager()->resolveForConfig($commentsConfig);
    }

    private function resolvePortalContext(Request $request): ?PartnerPortalContext
    {
        $context = PartnerPortalContext::fromRequest($request);

        if ($context !== null) {
            return $context;
        }

        $attribute = $request->attributes->get(PartnerPortalContext::class);

        return $attribute instanceof PartnerPortalContext ? $attribute : null;
    }

    private function resolveManager(): CommentManager
    {
        if ($this->manager !== null) {
            return $this->manager;
        }

        $container = Container::getInstance();

        return $container->bound(CommentManager::class)
            ? $container->make(CommentManager::class)
            : new CommentManager;
    }

    private function resolvePolicy(): PolicyResolver
    {
        if ($this->policy !== null) {
            return $this->policy;
        }

        $container = Container::getInstance();

        return $container->bound(PolicyResolver::class)
            ? $container->make(PolicyResolver::class)
            : new PolicyResolver;
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
