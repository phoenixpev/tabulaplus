<?php

declare(strict_types=1);

namespace Tabula\Feeds;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableFeedAccessed;
use Tabula\Events\TableFeedCreated;
use Tabula\Events\TableFeedRevoked;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Feeds\DTO\FeedTokenRecord;
use Tabula\Feeds\Formatters\CsvFeedFormatter;
use Tabula\Feeds\Formatters\IcsFeedFormatter;
use Tabula\Feeds\Formatters\JsonFeedFormatter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;

/**
 * Manages live read-only data feed subscriptions (.ics, .csv, .json), token hashing, redaction, ETag negotiation, and audit events.
 */
final class FeedService
{
    public const string TOKEN_PREFIX = 'tb_fd_';

    public const int TOKEN_RANDOM_BYTES = 24;

    private const int TOKEN_DISPLAY_PREFIX_LENGTH = 14;

    /** @var array<string, string> */
    private const SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private readonly ?FeedTokenManager $tokenManager = null,
        private readonly ?ActorResolver $actorResolver = null,
        private readonly ?TableRequestValidator $requestValidator = null,
        private readonly ?TableQueryEngine $queryEngine = null,
        private readonly ?IcsFeedFormatter $icsFormatter = null,
        private readonly ?CsvFeedFormatter $csvFormatter = null,
        private readonly ?JsonFeedFormatter $jsonFormatter = null,
    ) {}

    public static function isValidTokenFormat(#[SensitiveParameter] string $rawToken): bool
    {
        return preg_match('/^tb_fd_[a-f0-9]{48}$/', $rawToken) === 1;
    }

    public static function hashToken(#[SensitiveParameter] string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public static function generateEtag(string $content): string
    {
        return 'W/"'.hash('sha256', $content).'"';
    }

    /**
     * Evaluate an HTTP If-None-Match header against an ETag using RFC 9110 weak comparison.
     */
    public static function matchesIfNoneMatch(?string $ifNoneMatchHeader, string $etag): bool
    {
        if ($ifNoneMatchHeader === null || trim($ifNoneMatchHeader) === '') {
            return false;
        }

        $targetOpaque = self::stripEtagWeakPrefix(trim($etag));

        foreach (explode(',', $ifNoneMatchHeader) as $candidate) {
            $trimmed = trim($candidate);

            if ($trimmed === '*') {
                return true;
            }

            if ($trimmed === '') {
                continue;
            }

            if (hash_equals($targetOpaque, self::stripEtagWeakPrefix($trimmed))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mint a revocable, expiring live data feed subscription returning the raw token and URL once.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array{
     *     name?: mixed,
     *     format?: mixed,
     *     ttl_days?: mixed,
     *     max_rows?: mixed,
     *     columns?: mixed,
     *     query?: mixed,
     * }  $input
     * @return array{record: FeedTokenRecord, token: string, feed_url: string, webcal_url: string|null}
     */
    public function create(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $input,
        ?string $routeNamePrefix = null,
    ): array {
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            throw new AuthorizationException('Live data feeds are not enabled for this table.');
        }

        if (! $feedConfig->isAuthorizedToCreate($request)) {
            throw new AuthorizationException('You are not authorized to create live data feeds for this table.');
        }

        $hasClosureAuthorizeCreate = (bool) Closure::bind(
            fn (): bool => $this->authorizeCreate instanceof Closure,
            $feedConfig,
            FeedConfig::class,
        )();

        if (! $hasClosureAuthorizeCreate && $config->usesPolicy()) {
            $exportConfig = $table->export() ?? ExportConfig::make()->formats($feedConfig->getFormats());

            if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
                throw new AuthorizationException('You are not authorized to create live data feeds for this table.');
            }
        }

        $store = $this->resolveTokenManager()->resolveForConfig($feedConfig);

        if (! $store->isServerBacked()) {
            throw new RuntimeException('Live data feeds require a server-backed FeedTokenStore driver.');
        }

        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '' || mb_strlen($name, 'UTF-8') > 160) {
            throw ValidationException::withMessages([
                'name' => ['Feed name is required and must not exceed 160 characters.'],
            ]);
        }

        $format = is_string($input['format'] ?? null) ? strtolower(trim($input['format'])) : '';
        if (! in_array($format, FeedConfig::FORMATS, true) || ! $feedConfig->supportsFormat($format)) {
            throw ValidationException::withMessages([
                'format' => ["Feed format [{$format}] is not enabled for this table."],
            ]);
        }

        $maxTtlDays = $feedConfig->getMaxTtlDays();
        $rawTtlDays = $input['ttl_days'] ?? $feedConfig->getDefaultTtlDays();
        if (! is_int($rawTtlDays) && ! (is_string($rawTtlDays) && ctype_digit($rawTtlDays))) {
            throw ValidationException::withMessages([
                'ttl_days' => ["Feed TTL must be an integer between 1 and {$maxTtlDays} days."],
            ]);
        }
        $ttlDays = (int) $rawTtlDays;
        if ($ttlDays < 1 || $ttlDays > $maxTtlDays) {
            throw ValidationException::withMessages([
                'ttl_days' => ["Feed TTL must be between 1 and {$maxTtlDays} days."],
            ]);
        }

        $hardMaxRows = ContainerConfig::int('tabula.feeds.hard_max_rows', 5000, min: 1);
        $ceilingRows = min($feedConfig->getMaxRows(), $hardMaxRows);
        $rawMaxRows = $input['max_rows'] ?? $ceilingRows;
        if (! is_int($rawMaxRows) && ! (is_string($rawMaxRows) && ctype_digit($rawMaxRows))) {
            throw ValidationException::withMessages([
                'max_rows' => ["Feed max_rows must be an integer between 1 and {$ceilingRows}."],
            ]);
        }
        $maxRows = (int) $rawMaxRows;
        if ($maxRows < 1 || $maxRows > $ceilingRows) {
            throw ValidationException::withMessages([
                'max_rows' => ["Feed max_rows must be between 1 and {$ceilingRows}."],
            ]);
        }

        $ownerId = $this->resolveActorResolver()->resolve($request);
        $tenantScope = $this->resolveTokenManager()->resolveTenantScope($request);

        $activeCount = $store->countActiveForOwner($table->name(), $ownerId, $tenantScope);
        if ($activeCount >= $feedConfig->getMaxFeedsPerUser()) {
            throw ValidationException::withMessages([
                'feed' => [sprintf('Maximum active feeds (%d) reached for this table.', $feedConfig->getMaxFeedsPerUser())],
            ]);
        }

        $requestedColumns = null;
        if (array_key_exists('columns', $input) && $input['columns'] !== null) {
            if (! is_array($input['columns'])) {
                throw ValidationException::withMessages([
                    'columns' => ['Columns must be a list of column keys.'],
                ]);
            }

            $requestedColumns = [];
            foreach ($input['columns'] as $colKey) {
                if (! is_string($colKey) || trim($colKey) === '') {
                    throw ValidationException::withMessages([
                        'columns' => ['Each column key must be a non-empty string.'],
                    ]);
                }
                $requestedColumns[] = trim($colKey);
            }
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $redaction = $this->resolveRedaction($table, $builder, $request, $requestedColumns ?? []);

        if ($format === 'ics') {
            $mapping = $this->resolveCalendarMapping($feedConfig, $builder, $request);
            if ($mapping === null) {
                throw ValidationException::withMessages([
                    'format' => [(string) trans('tabula::tabula.feeds.errors.ics_unconfigured')],
                ]);
            }

            $icsPolicy = $this->buildIcsColumnPolicy($builder, $feedConfig, $request, $redaction['plan'], $redaction['profile']);
            if ($this->isAttributeBlockedForIcs($mapping['start'], $icsPolicy)) {
                throw ValidationException::withMessages([
                    'format' => [(string) trans('tabula::tabula.feeds.errors.ics_unconfigured')],
                ]);
            }
        }

        $selectedColumns = $this->resolveFeedColumns(
            table: $table,
            config: $config,
            builder: $builder,
            feedConfig: $feedConfig,
            request: $request,
            requestedKeys: $requestedColumns,
            plan: $redaction['plan'],
            profile: $redaction['profile'],
            strict: $requestedColumns !== null && $requestedColumns !== [],
        );

        if ($format !== 'ics' && $selectedColumns === []) {
            throw ValidationException::withMessages([
                'columns' => ['No exportable columns are available for this feed.'],
            ]);
        }

        $queryInput = is_array($input['query'] ?? null) ? $input['query'] : [];
        $sanitizedQueryInput = $this->stripVolatileQueryKeys($queryInput);
        $frozenState = $this->resolveRequestValidator()->validateQueryStateArray($table, $config, $sanitizedQueryInput, $request);
        $frozenQueryArray = $frozenState->toArray();
        unset($frozenQueryArray['now'], $frozenQueryArray['page'], $frozenQueryArray['cursor'], $frozenQueryArray['per_page']);

        $rawToken = self::TOKEN_PREFIX.bin2hex(random_bytes(self::TOKEN_RANDOM_BYTES));
        $now = CarbonImmutable::now('UTC');
        $effectivePrefix = $routeNamePrefix ?? $config->getRouteNamePrefix() ?? '';
        $normalizedRouteParams = $this->normalizeRouteParams($table->context()->routeParameters());

        $record = new FeedTokenRecord(
            id: (string) Str::ulid(),
            tableName: $table->name(),
            tableClass: $table::class,
            routeNamePrefix: $effectivePrefix,
            routeParams: $normalizedRouteParams,
            tenantScope: $tenantScope,
            ownerId: $ownerId,
            name: $name,
            format: $format,
            tokenHash: self::hashToken($rawToken),
            tokenPrefix: substr($rawToken, 0, self::TOKEN_DISPLAY_PREFIX_LENGTH),
            queryState: $frozenQueryArray,
            columns: array_values(array_map(static fn (Column $col): string => $col->getKey(), $selectedColumns)),
            maxRows: $maxRows,
            expiresAt: $now->addDays($ttlDays),
            createdAt: $now,
            updatedAt: $now,
        );

        $persisted = $store->create($record);
        $feedUrl = $this->buildFeedUrl($persisted, $rawToken);
        $webcalUrl = $format === 'ics'
            ? preg_replace('/^https?:\/\//i', 'webcal://', $feedUrl)
            : null;

        if ($this->shouldEmitEvents()) {
            TableFeedCreated::dispatch(
                $persisted->tableClass,
                $persisted->tableName,
                $persisted->id,
                $persisted->format,
                $persisted->ownerId,
                $persisted->tenantScope,
                $persisted->expiresAt->utc()->toIso8601ZuluString(),
            );
        }

        return [
            'record' => $persisted,
            'token' => $rawToken,
            'feed_url' => $feedUrl,
            'webcal_url' => $webcalUrl,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<FeedTokenRecord>
     */
    public function listForOwner(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            return [];
        }

        $store = $this->resolveTokenManager()->resolveForConfig($feedConfig);
        $ownerId = $this->resolveActorResolver()->resolve($request);
        $tenantScope = $this->resolveTokenManager()->resolveTenantScope($request);

        return $store->listForOwner($table->name(), $ownerId, $tenantScope);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function revoke(AbstractTable $table, TableConfig $config, Request $request, string $feedId): ?FeedTokenRecord
    {
        $feedConfig = $config->getFeedConfig();

        if ($feedConfig === null) {
            return null;
        }

        $store = $this->resolveTokenManager()->resolveForConfig($feedConfig);
        $ownerId = $this->resolveActorResolver()->resolve($request);
        $tenantScope = $this->resolveTokenManager()->resolveTenantScope($request);
        $existing = $store->findById($feedId);
        $wasAlreadyRevoked = $existing !== null && $existing->isRevoked();

        $revoked = $store->revoke($feedId, $table->name(), $ownerId, $tenantScope, CarbonImmutable::now('UTC'));

        if ($revoked === null) {
            return null;
        }

        if (! $wasAlreadyRevoked && $this->shouldEmitEvents()) {
            TableFeedRevoked::dispatch(
                $revoked->tableClass,
                $revoked->tableName,
                $revoked->id,
                $ownerId,
                $tenantScope,
            );
        }

        return $revoked;
    }

    /**
     * Resolve, validate, render, ETag-negotiate, and audit a stateless live feed read request.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function serve(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        #[SensitiveParameter]
        string $rawToken,
        string $format,
    ): Response {
        $feedConfig = $config->getFeedConfig();
        $normalizedFormat = strtolower(trim($format));

        if ($feedConfig === null
            || ! in_array($normalizedFormat, FeedConfig::FORMATS, true)
            || ! $feedConfig->supportsFormat($normalizedFormat)
            || ! self::isValidTokenFormat($rawToken)) {
            return $this->errorResponse(404, 'feed_not_found', (string) trans('tabula::tabula.feeds.errors.not_found'));
        }

        $store = $this->resolveTokenManager()->resolveForConfig($feedConfig);
        $record = $store->findByTokenHash(self::hashToken($rawToken));

        if ($record === null
            || $record->tableName !== $table->name()
            || $record->tableClass !== $table::class
            || $record->format !== $normalizedFormat
            || ! $this->matchesRouteParams($record->routeParams, $table->context()->routeParameters())) {
            return $this->errorResponse(404, 'feed_not_found', (string) trans('tabula::tabula.feeds.errors.not_found'));
        }

        $now = CarbonImmutable::now('UTC');

        if ($record->isRevoked()) {
            return $this->errorResponse(410, 'feed_revoked', (string) trans('tabula::tabula.feeds.errors.revoked'));
        }

        if ($record->isExpired($now)) {
            return $this->errorResponse(410, 'feed_expired', (string) trans('tabula::tabula.feeds.errors.expired'));
        }

        if (! $this->isOwnerActive($record->ownerId)) {
            return $this->errorResponse(403, 'feed_owner_inactive', (string) trans('tabula::tabula.feeds.errors.owner_inactive'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $redaction = $this->resolveRedaction($table, $builder, $request, $record->columns ?? []);
        $hardMaxRows = ContainerConfig::int('tabula.feeds.hard_max_rows', 5000, min: 1);
        $effectiveMaxRows = max(1, min($record->maxRows, $feedConfig->getMaxRows(), $hardMaxRows));

        $icsMapping = null;
        $icsPolicy = null;

        if ($normalizedFormat === 'ics') {
            $icsMapping = $this->resolveCalendarMapping($feedConfig, $builder, $request);
            $icsPolicy = $this->buildIcsColumnPolicy($builder, $feedConfig, $request, $redaction['plan'], $redaction['profile']);

            if ($icsMapping === null || $this->isAttributeBlockedForIcs($icsMapping['start'], $icsPolicy)) {
                return $this->errorResponse(422, 'feed_ics_unconfigured', (string) trans('tabula::tabula.feeds.errors.ics_unconfigured'));
            }
        }

        $feedColumns = $this->resolveFeedColumns(
            table: $table,
            config: $config,
            builder: $builder,
            feedConfig: $feedConfig,
            request: $request,
            requestedKeys: $record->columns,
            plan: $redaction['plan'],
            profile: $redaction['profile'],
            strict: false,
        );

        try {
            $rehydratedInput = $this->stripVolatileQueryKeys($record->queryState);
            $validatedState = $this->resolveRequestValidator()->validateQueryStateArray($table, $config, $rehydratedInput, $request);
        } catch (ValidationException $e) {
            return $this->errorResponse(422, 'feed_query_invalid', $e->getMessage());
        }

        $queryState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $effectiveMaxRows + 1,
            sort: $validatedState->sort,
            search: $validatedState->search,
            filters: $validatedState->filters,
            tab: $validatedState->tab,
            filterPresets: $validatedState->filterPresets,
            groupBy: null,
            view: $validatedState->view,
            mode: $validatedState->mode,
            now: $now->toIso8601ZuluString(),
            timezone: $validatedState->timezone,
            dateStart: $validatedState->dateStart,
            dateEnd: $validatedState->dateEnd,
            datePeriod: $validatedState->datePeriod,
            viewOptions: $validatedState->viewOptions,
        );

        $rows = $this->fetchBoundedRows($table, $config, $builder, $queryState, $request, $feedColumns, $effectiveMaxRows);

        [$contentType, $body] = match ($normalizedFormat) {
            'ics' => [
                IcsFeedFormatter::MIME_TYPE,
                $this->formatIcs($table, $config, $record, $feedConfig, $rows, $icsMapping, $icsPolicy, $request, $redaction['plan'], $redaction['profile'], $now, $effectiveMaxRows),
            ],
            'csv' => [
                CsvFeedFormatter::MIME_TYPE,
                $this->formatCsv($table, $config, $feedColumns, $rows, $request, $redaction['plan'], $redaction['profile'], $effectiveMaxRows),
            ],
            default => [
                JsonFeedFormatter::MIME_TYPE,
                $this->formatJson($table, $config, $record, $feedColumns, $rows, $request, $redaction['plan'], $redaction['profile'], $now, $effectiveMaxRows, strtolower((string) $request->query('shape', '')) === 'flat'),
            ],
        };

        $emittedRowCount = $normalizedFormat === 'ics'
            ? substr_count($body, "BEGIN:VEVENT\r\n")
            : min(count($rows), $effectiveMaxRows);

        $etagContent = match ($normalizedFormat) {
            'ics' => (string) preg_replace('/^DTSTAMP:[^\r\n]*(?:\r\n|\n)?/m', '', $body),
            'json' => self::stripJsonGeneratedAt($body),
            default => $body,
        };
        $etag = self::generateEtag($etagContent);
        $cacheTtl = $feedConfig->getCacheTtlSeconds();
        $cacheControl = $cacheTtl > 0 ? "private, max-age={$cacheTtl}" : 'no-store, private';
        $notModified = self::matchesIfNoneMatch($request->headers->get('If-None-Match'), $etag);

        $store->recordAccess($record->id, $now);

        if ($this->shouldEmitEvents()) {
            TableFeedAccessed::dispatch(
                $record->tableClass,
                $record->tableName,
                $record->id,
                $normalizedFormat,
                $emittedRowCount,
                $notModified,
                $request->ip(),
            );
        }

        $headers = array_merge(self::SECURITY_HEADERS, [
            'ETag' => $etag,
            'Cache-Control' => $cacheControl,
        ]);

        if ($notModified) {
            return new Response('', 304, $headers);
        }

        $slug = Str::slug($record->name !== '' ? $record->name : $table->name());
        $filename = ExportRunner::normalizeFilename($slug !== '' ? $slug : 'feed', $normalizedFormat);

        return new Response($body, 200, array_merge($headers, [
            'Content-Type' => $contentType,
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]));
    }

    /**
     * Check whether the feed creator account remains active under tabula.automations.owner_active_resolver.
     */
    public function isOwnerActive(string $ownerId): bool
    {
        $resolver = ContainerConfig::get('tabula.automations.owner_active_resolver');

        if ($resolver === null) {
            return true;
        }

        $ownerModel = $this->loadOwnerModel($ownerId);

        if ($ownerModel !== null) {
            return OwnerAuthorizationGuard::isOwnerActive($ownerModel);
        }

        if ($this->resolverExplicitlyAcceptsString($resolver)) {
            if ($resolver instanceof Closure) {
                return (bool) $resolver($ownerId);
            }

            if (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);

                return is_callable($instance) ? (bool) $instance($ownerId) : false;
            }

            return is_callable($resolver) && (bool) $resolver($ownerId);
        }

        // Fail closed when owner_active_resolver is configured and the owner record cannot be loaded.
        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $requestedKeys
     * @return array{plan: ExportRedactionPlan|null, profile: ExportRedactionProfile|null}
     */
    private function resolveRedaction(
        AbstractTable $table,
        TableBuilder $builder,
        Request $request,
        array $requestedKeys,
    ): array {
        $governance = $table->export()?->getGovernance();

        if ($governance === null) {
            return ['plan' => null, 'profile' => null];
        }

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $evaluator = new ExportGovernanceEvaluator;
        $profile = $evaluator->resolveActiveProfile($governance, $request);
        $plan = $evaluator->resolveRedactionPlan($visibleColumns, $requestedKeys, $governance, $request, $builder->columns());

        return [
            'plan' => $plan,
            'profile' => $profile,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>|null  $requestedKeys
     * @return list<Column<mixed>>
     */
    private function resolveFeedColumns(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        FeedConfig $feedConfig,
        Request $request,
        ?array $requestedKeys,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
        bool $strict,
    ): array {
        $allowedList = $feedConfig->getAllowedColumns();
        $allowedSet = $allowedList !== null ? array_flip($allowedList) : null;
        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        /** @var array<string, Column<mixed>> $permittedByKey */
        $permittedByKey = [];
        /** @var array<string, string> $rejectionReasons */
        $rejectionReasons = [];

        foreach ($builder->columns() as $col) {
            $key = $col->getKey();

            if (! $col->isVisible($request)) {
                $rejectionReasons[$key] = "Column [{$key}] is hidden or does not exist.";

                continue;
            }

            if (! $col->isExportable()) {
                $rejectionReasons[$key] = "Column [{$key}] is not exportable.";

                continue;
            }

            if ($allowedSet !== null && ! isset($allowedSet[$key])) {
                $rejectionReasons[$key] = "Column [{$key}] is not allowed in live data feeds.";

                continue;
            }

            if ($plan !== null && $plan->isOmitted($key)) {
                $rejectionReasons[$key] = "Column [{$key}] is restricted by export redaction policy.";

                continue;
            }

            $component = $col->getComponent();
            $isSensitiveOrMasked = $col->isSensitive()
                || $component instanceof MaskedTextCell
                || isset($sensitiveTargets['keys'][$key])
                || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($col->getJsonPath(), $sensitiveTargets['attributes']);

            if ($isSensitiveOrMasked) {
                $hasRedactingProfile = $profile !== null
                    && $plan !== null
                    && ! in_array($plan->strategyFor($key), ['allow', 'omit'], true);

                if (! $hasRedactingProfile) {
                    $rejectionReasons[$key] = "Sensitive column [{$key}] cannot be exposed in a live data feed.";

                    continue;
                }
            }

            if ($component instanceof AttachmentCell && ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request)) {
                $rejectionReasons[$key] = "Attachment column [{$key}] cannot be exported without view authorization.";

                continue;
            }

            $permittedByKey[$key] = $col;
        }

        if ($requestedKeys === null || $requestedKeys === []) {
            return array_values($permittedByKey);
        }

        $selected = [];
        $seen = [];

        foreach ($requestedKeys as $key) {
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (! isset($permittedByKey[$key])) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        'columns' => [$rejectionReasons[$key] ?? "Column [{$key}] is hidden or does not exist."],
                    ]);
                }

                continue;
            }

            $selected[] = $permittedByKey[$key];
        }

        return $selected;
    }

    /**
     * @return array{start: string, end: string|null, title: string|null, description: string|null, location: string|null, tone: string|null, progress: string|null, all_day: bool, uid: string|null, updated_at: string|null}|null
     */
    private function resolveCalendarMapping(FeedConfig $feedConfig, TableBuilder $builder, Request $request): ?array
    {
        $calendarView = null;
        $ganttView = null;

        foreach ($builder->viewModes() as $viewMode) {
            if (! $viewMode->isAuthorized($request)) {
                continue;
            }

            if ($viewMode instanceof CalendarView && $calendarView === null) {
                $calendarView = $viewMode;
            } elseif ($viewMode instanceof GanttView && $ganttView === null) {
                $ganttView = $viewMode;
            }
        }

        return $feedConfig->resolveCalendarMapping($calendarView, $ganttView);
    }

    /**
     * @return array{blocked: array<string, true>, redacted_columns: array<string, Column<mixed>>}
     */
    private function buildIcsColumnPolicy(
        TableBuilder $builder,
        FeedConfig $feedConfig,
        Request $request,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
    ): array {
        $blocked = [];
        $redactedColumns = [];
        $allowedList = $feedConfig->getAllowedColumns();
        $allowedSet = $allowedList !== null ? array_flip($allowedList) : null;
        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        foreach ($builder->columns() as $col) {
            $key = $col->getKey();
            $attr = $col->getAttribute();
            $jsonPath = $col->getJsonPath();
            $component = $col->getComponent();
            $isSensitiveOrMasked = $col->isSensitive()
                || $component instanceof MaskedTextCell
                || isset($sensitiveTargets['keys'][$key])
                || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($attr, $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveTargets['attributes']);
            $isOmitted = $plan !== null && $plan->isOmitted($key);
            $disallowedByFeed = $allowedSet !== null && ! isset($allowedSet[$key]);

            if (! $col->isExportable() || $isOmitted || $disallowedByFeed) {
                $blocked[$key] = true;
                $blocked[$attr] = true;

                if ($jsonPath !== null) {
                    $blocked[$jsonPath] = true;
                }

                continue;
            }

            if ($isSensitiveOrMasked) {
                $hasRedactingProfile = $profile !== null
                    && $plan !== null
                    && ! in_array($plan->strategyFor($key), ['allow', 'omit'], true);

                if ($hasRedactingProfile) {
                    $redactedColumns[$key] = $col;
                    $redactedColumns[$attr] = $col;

                    if ($jsonPath !== null) {
                        $redactedColumns[$jsonPath] = $col;
                    }
                } else {
                    $blocked[$key] = true;
                    $blocked[$attr] = true;

                    if ($jsonPath !== null) {
                        $blocked[$jsonPath] = true;
                    }
                }
            }
        }

        foreach ($sensitiveTargets['attributes'] as $target => $_) {
            if (! isset($redactedColumns[$target])) {
                $blocked[$target] = true;
            }
        }

        return [
            'blocked' => $blocked,
            'redacted_columns' => $redactedColumns,
        ];
    }

    /**
     * @param  array{blocked: array<string, true>, redacted_columns: array<string, Column<mixed>>}  $icsPolicy
     */
    private function isAttributeBlockedForIcs(string $attribute, array $icsPolicy): bool
    {
        return isset($icsPolicy['blocked'][$attribute])
            || TableQueryEngine::matchesSensitiveTarget($attribute, $icsPolicy['blocked']);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $feedColumns
     * @return list<mixed>
     */
    private function fetchBoundedRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        Request $request,
        array $feedColumns,
        int $effectiveMaxRows,
    ): array {
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn ($filter): bool => $filter->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'feed',
        );

        $limit = $effectiveMaxRows + 1;
        $customDataSource = $table->dataSource();

        if ($customDataSource !== null) {
            $fetched = [];

            foreach ($customDataSource->cursor($context) as $row) {
                $fetched[] = $row;

                if (count($fetched) >= $limit) {
                    break;
                }
            }

            $collection = new Collection($fetched);

            if ($collection->isNotEmpty()) {
                $pageData = $table->afterPaginate($collection, $context);
                $context->withPageData($pageData);
                $table->authorizeMany($collection, $request);
            }

            return $collection->all();
        }

        $engine = $this->resolveQueryEngine();
        $query = $engine->buildScopedQuery($context, forListing: true);

        if ($feedColumns !== []) {
            ExportValueExtractor::applyColumnEagerLoads($query, $feedColumns, autoLoadDotRelations: true);

            foreach ($feedColumns as $column) {
                if ($column->isRelationAggregate()) {
                    $column->applyAggregate($query);
                }
            }
        }

        $models = $query->limit($limit)->get();

        if ($models->isNotEmpty()) {
            $pageData = $table->afterPaginate($models, $context);
            $context->withPageData($pageData);
            $table->authorizeMany($models, $request);
        }

        return $models->all();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<mixed>  $rows
     * @param  array{start: string, end: string|null, title: string|null, description: string|null, location: string|null, tone: string|null, progress: string|null, all_day: bool, uid: string|null, updated_at: string|null}|null  $mapping
     * @param  array{blocked: array<string, true>, redacted_columns: array<string, Column<mixed>>}|null  $icsPolicy
     */
    private function formatIcs(
        AbstractTable $table,
        TableConfig $config,
        FeedTokenRecord $record,
        FeedConfig $feedConfig,
        array $rows,
        ?array $mapping,
        ?array $icsPolicy,
        Request $request,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
        CarbonImmutable $now,
        int $maxRows,
    ): string {
        if ($mapping === null || $icsPolicy === null) {
            return '';
        }

        $rowKeyAttr = $config->getRowKey();
        $events = [];

        foreach ($rows as $row) {
            $start = $this->extractIcsAttribute($row, $mapping['start'], $icsPolicy, $request, $plan, $profile, $table, $config);
            if ($start === null || $start === '') {
                continue;
            }

            $uidRaw = $mapping['uid'] !== null
                ? $this->extractIcsAttribute($row, $mapping['uid'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : data_get($row, $rowKeyAttr);

            $end = $mapping['end'] !== null
                ? $this->extractIcsAttribute($row, $mapping['end'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : null;

            $summary = $mapping['title'] !== null
                ? $this->extractIcsAttribute($row, $mapping['title'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : null;

            if ($summary === null || $summary === '') {
                $summary = is_scalar($uidRaw) ? (string) $uidRaw : $record->name;
            }

            $description = $mapping['description'] !== null
                ? $this->extractIcsAttribute($row, $mapping['description'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : null;

            $location = $mapping['location'] !== null
                ? $this->extractIcsAttribute($row, $mapping['location'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : null;

            $updatedAt = $mapping['updated_at'] !== null
                ? $this->extractIcsAttribute($row, $mapping['updated_at'], $icsPolicy, $request, $plan, $profile, $table, $config)
                : null;

            $events[] = [
                'uid' => is_scalar($uidRaw) ? (string) $uidRaw : null,
                'start' => $start instanceof DateTimeInterface || is_string($start) || is_int($start) ? $start : null,
                'end' => $end instanceof DateTimeInterface || is_string($end) || is_int($end) ? $end : null,
                'summary' => is_scalar($summary) ? (string) $summary : '',
                'description' => is_scalar($description) ? (string) $description : null,
                'location' => is_scalar($location) ? (string) $location : null,
                'all_day' => (bool) $mapping['all_day'],
                'updated_at' => $updatedAt instanceof DateTimeInterface || is_string($updatedAt) || is_int($updatedAt) ? $updatedAt : null,
            ];
        }

        $calendarName = $feedConfig->getCalendarName() ?? $record->name;
        $namespace = $record->tableName !== '' ? $record->tableName : 'tabulaplus';

        return ($this->icsFormatter ?? new IcsFeedFormatter)->format(
            events: $events,
            calendarName: $calendarName,
            uidNamespace: $namespace,
            dtStamp: $now,
            maxRows: $maxRows,
        );
    }

    /**
     * @param  array{blocked: array<string, true>, redacted_columns: array<string, Column<mixed>>}  $icsPolicy
     * @param  AbstractTable<mixed>  $table
     */
    private function extractIcsAttribute(
        mixed $row,
        string $attribute,
        array $icsPolicy,
        Request $request,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
        AbstractTable $table,
        TableConfig $config,
    ): mixed {
        if (isset($icsPolicy['blocked'][$attribute])) {
            return null;
        }

        if (isset($icsPolicy['redacted_columns'][$attribute])) {
            $values = ExportRunner::extractRow($row, [$icsPolicy['redacted_columns'][$attribute]], $request, $plan, $profile, $table, $config);

            return $values[0] ?? null;
        }

        return data_get($row, $attribute);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $feedColumns
     * @param  list<mixed>  $rows
     */
    private function formatCsv(
        AbstractTable $table,
        TableConfig $config,
        array $feedColumns,
        array $rows,
        Request $request,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
        int $maxRows,
    ): string {
        $csvConfig = ContainerConfig::array('tabula.exports.drivers.csv');
        $headers = array_values(array_map(static fn (Column $col): string => $col->getLabel(), $feedColumns));
        $extracted = [];

        foreach ($rows as $row) {
            $extracted[] = ExportRunner::extractRow($row, $feedColumns, $request, $plan, $profile, $table, $config);
        }

        return ($this->csvFormatter ?? new CsvFeedFormatter)->format(
            headers: $headers,
            rows: $extracted,
            maxRows: $maxRows,
            includeBom: array_key_exists('include_bom', $csvConfig) ? (bool) $csvConfig['include_bom'] : true,
            sanitizeFormulas: true,
            delimiter: is_string($csvConfig['delimiter'] ?? null) && $csvConfig['delimiter'] !== '' ? $csvConfig['delimiter'] : ',',
            enclosure: is_string($csvConfig['enclosure'] ?? null) && $csvConfig['enclosure'] !== '' ? $csvConfig['enclosure'] : '"',
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $feedColumns
     * @param  list<mixed>  $rows
     */
    private function formatJson(
        AbstractTable $table,
        TableConfig $config,
        FeedTokenRecord $record,
        array $feedColumns,
        array $rows,
        Request $request,
        ?ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile,
        CarbonImmutable $now,
        int $maxRows,
        bool $flat,
    ): string {
        $columnMeta = array_values(array_map(
            static fn (Column $col): array => [
                'key' => $col->getKey(),
                'label' => $col->getLabel(),
            ],
            $feedColumns,
        ));

        $associativeRows = [];

        foreach ($rows as $row) {
            $values = ExportRunner::extractRow($row, $feedColumns, $request, $plan, $profile, $table, $config);
            $mapped = [];

            foreach ($feedColumns as $index => $col) {
                $mapped[$col->getKey()] = $values[$index] ?? null;
            }

            $associativeRows[] = $mapped;
        }

        return ($this->jsonFormatter ?? new JsonFeedFormatter)->format(
            columns: $columnMeta,
            rows: $associativeRows,
            meta: [
                'id' => $record->id,
                'table' => $record->tableName,
                'name' => $record->name,
                'generated_at' => $now->utc()->toIso8601ZuluString(),
            ],
            maxRows: $maxRows,
            flat: $flat,
        );
    }

    private function errorResponse(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(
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

    private function buildFeedUrl(FeedTokenRecord $record, #[SensitiveParameter] string $rawToken): string
    {
        $showRouteName = $record->routeNamePrefix !== '' ? "{$record->routeNamePrefix}.feeds.show" : '';

        if ($showRouteName !== '' && Route::has($showRouteName)) {
            return route(
                $showRouteName,
                array_merge($record->routeParams, [
                    'feedToken' => $rawToken,
                    'format' => $record->format,
                ]),
                true,
            );
        }

        return url("/feeds/{$rawToken}.{$record->format}");
    }

    /**
     * @param  array<string, mixed>  $queryInput
     * @return array<string, mixed>
     */
    private function stripVolatileQueryKeys(array $queryInput): array
    {
        unset(
            $queryInput['page'],
            $queryInput['cursor'],
            $queryInput['per_page'],
            $queryInput['range_offset'],
            $queryInput['range_limit'],
            $queryInput['now'],
        );

        return $queryInput;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function normalizeRouteParams(array $params): array
    {
        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[(string) $key] = $value instanceof Model
                ? $value->getRouteKey()
                : ScalarNormalizer::enumValue($value);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $expectedParams
     * @param  array<string, mixed>  $actualParams
     */
    private function matchesRouteParams(array $expectedParams, array $actualParams): bool
    {
        if ($expectedParams === []) {
            return true;
        }

        $normalizedActual = $this->normalizeRouteParams($actualParams);

        foreach ($expectedParams as $key => $expected) {
            if (! array_key_exists($key, $normalizedActual)) {
                return false;
            }

            if ((string) $expected !== (string) $normalizedActual[$key]) {
                return false;
            }
        }

        return true;
    }

    private function loadOwnerModel(string $ownerId): ?Authenticatable
    {
        if (! str_starts_with($ownerId, 'user:')) {
            return null;
        }

        $rawId = substr($ownerId, 5);
        if ($rawId === '') {
            return null;
        }

        $defaultGuard = ContainerConfig::string('auth.defaults.guard', 'web');
        $provider = ContainerConfig::string("auth.guards.{$defaultGuard}.provider", 'users');
        $modelClass = ContainerConfig::nullableString("auth.providers.{$provider}.model")
            ?? ContainerConfig::nullableString('auth.providers.users.model');

        if ($modelClass === null
            || ! class_exists($modelClass)
            || ! is_subclass_of($modelClass, Model::class)
            || ! is_subclass_of($modelClass, Authenticatable::class)) {
            return null;
        }

        $instance = new $modelClass;

        if (! Schema::connection($instance->getConnectionName())->hasTable($instance->getTable())) {
            return null;
        }

        $model = $modelClass::find($rawId);

        return $model instanceof Authenticatable ? $model : null;
    }

    private function resolverExplicitlyAcceptsString(mixed $resolver): bool
    {
        $reflection = null;

        if ($resolver instanceof Closure) {
            $reflection = new ReflectionFunction($resolver);
        } elseif (is_string($resolver) && $resolver !== '' && class_exists($resolver) && method_exists($resolver, '__invoke')) {
            $reflection = new ReflectionMethod($resolver, '__invoke');
        } elseif (is_object($resolver) && method_exists($resolver, '__invoke')) {
            $reflection = new ReflectionMethod($resolver, '__invoke');
        }

        if ($reflection === null) {
            return false;
        }

        $params = $reflection->getParameters();
        if ($params === []) {
            return false;
        }

        $type = $params[0]->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }

    private function shouldEmitEvents(): bool
    {
        return ContainerConfig::bool('tabula.observability.events', true);
    }

    private static function stripEtagWeakPrefix(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }

    private static function stripJsonGeneratedAt(string $body): string
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $body;
        }

        if (is_array($decoded) && is_array($decoded['feed'] ?? null)) {
            unset($decoded['feed']['generated_at']);
        }

        try {
            return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            return $body;
        }
    }

    private function resolveTokenManager(): FeedTokenManager
    {
        if ($this->tokenManager !== null) {
            return $this->tokenManager;
        }

        $container = Container::getInstance();

        return $container->bound(FeedTokenManager::class)
            ? $container->make(FeedTokenManager::class)
            : new FeedTokenManager;
    }

    private function resolveActorResolver(): ActorResolver
    {
        if ($this->actorResolver !== null) {
            return $this->actorResolver;
        }

        $container = Container::getInstance();

        return $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;
    }

    private function resolveRequestValidator(): TableRequestValidator
    {
        if ($this->requestValidator !== null) {
            return $this->requestValidator;
        }

        $container = Container::getInstance();

        return $container->bound(TableRequestValidator::class)
            ? $container->make(TableRequestValidator::class)
            : new TableRequestValidator;
    }

    private function resolveQueryEngine(): TableQueryEngine
    {
        if ($this->queryEngine !== null) {
            return $this->queryEngine;
        }

        $container = Container::getInstance();

        return $container->bound(TableQueryEngine::class)
            ? $container->make(TableQueryEngine::class)
            : new TableQueryEngine;
    }
}
