<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Feeds\DTO\FeedTokenRecord;
use Tabula\Feeds\FeedService;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Routing\TableRouteDefinition;
use Tabula\Routing\TableRouteRegistry;

/**
 * Handles authenticated live data feed CRUD (/feeds) and stateless read-only feed delivery (/feeds/{feedToken}.{format}).
 */
final class TableFeedController
{
    use InteractsWithTableRequests;

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly FeedService $feedService,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table, TableRouteDefinition $definition): JsonResponse => $this->handleStoreForTable(
                $table,
                $request,
                $definition->routeNamePrefix,
            ),
        );
    }

    public function destroy(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDestroyForTable($table, $request),
        );
    }

    /**
     * Serve a stateless live .ics, .csv, or .json feed using an opaque tb_fd_* token.
     */
    public function show(Request $request): Response
    {
        $rawToken = (string) $request->route('feedToken', '');
        $format = (string) $request->route('format', '');

        if ($rawToken === '' || $format === '') {
            return $this->feedErrorResponse(404, 'feed_not_found', (string) trans('tabula::tabula.feeds.errors.not_found'));
        }

        try {
            [, $table] = $this->registry->resolveAuthorizedTable($request, authorize: false);
        } catch (HttpException) {
            return $this->feedErrorResponse(404, 'feed_not_found', (string) trans('tabula::tabula.feeds.errors.not_found'));
        }

        return $this->feedService->serve($table, $table->resolveConfig(), $request, $rawToken, $format);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            return $this->notFoundResponse();
        }

        if (! $feedConfig->isAuthorizedToCreate($request)) {
            return $this->unauthorizedResponse($request, 'manage live data feeds');
        }

        $now = CarbonImmutable::now('UTC');
        $records = $this->feedService->listForOwner($table, $config, $request);

        return response()->json([
            'feeds' => array_values(array_map(
                static fn (FeedTokenRecord $record): array => $record->toWireArray($now),
                $records,
            )),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(
        AbstractTable $table,
        Request $request,
        ?string $routeNamePrefix = null,
    ): JsonResponse {
        $config = $table->resolveConfig();
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            return $this->notFoundResponse();
        }

        if (! $feedConfig->isAuthorizedToCreate($request)) {
            return $this->unauthorizedResponse($request, 'create live data feeds');
        }

        $input = [
            'name' => $request->input('name'),
            'format' => $request->input('format'),
            'ttl_days' => $request->input('ttl_days'),
            'max_rows' => $request->input('max_rows'),
            'columns' => $request->input('columns'),
            'query' => $request->input('query'),
        ];

        try {
            $created = $this->feedService->create(
                table: $table,
                config: $config,
                request: $request,
                input: $input,
                routeNamePrefix: $routeNamePrefix,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'create live data feeds', $e);
        }

        $payload = [
            'feed' => $created['record']->toWireArray(),
            'feed_url' => $created['feed_url'],
        ];

        if ($created['webcal_url'] !== null) {
            $payload['webcal_url'] = $created['webcal_url'];
        }

        return response()->json($payload, 201, [
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDestroyForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            return $this->notFoundResponse();
        }

        if (! $feedConfig->isAuthorizedToCreate($request)) {
            return $this->unauthorizedResponse($request, 'revoke live data feeds');
        }

        $feedId = (string) $request->route('feedId', '');

        if ($feedId === '') {
            return $this->notFoundResponse();
        }

        $revoked = $this->feedService->revoke($table, $config, $request, $feedId);

        if ($revoked === null) {
            return $this->notFoundResponse();
        }

        $revokedAt = $revoked->revokedAt?->utc()->toIso8601ZuluString()
            ?? CarbonImmutable::now('UTC')->toIso8601ZuluString();

        return response()->json([
            'ok' => true,
            'id' => $revoked->id,
            'revoked_at' => $revokedAt,
        ]);
    }

    private function feedErrorResponse(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(
            [
                'message' => $message,
                'code' => $code,
            ],
            $status,
            array_merge(self::SECURITY_HEADERS, [
                'Cache-Control' => 'no-store, private',
            ]),
        );
    }
}
