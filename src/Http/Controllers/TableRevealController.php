<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableSensitiveValueCopied;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\PiiRevealAuditException;
use Tabula\Exceptions\PiiRevealRateLimitException;
use Tabula\Filters\Filter;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\BreakGlass\BreakGlassReasonCode;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Security\BreakGlass\PiiRevealAuditRecord;
use Tabula\Security\BreakGlass\PiiRevealQuotaContext;
use Tabula\Security\BreakGlass\PiiRevealRateLimiterManager;
use Tabula\Security\BreakGlass\StepUpAuthEvaluator;
use Tabula\Security\HmacSivCipher;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;

/**
 * Handles break-glass single-cell PII reveal and audited clipboard-copy endpoints with anti-oracle,
 * fail-closed audit, rate-limiting, step-up authentication, and no-store cache hardening.
 */
final class TableRevealController
{
    use InteractsWithTableRequests;

    private const string AUDIT_TOKEN_PREFIX = 'tabula:bg:audit:';

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActorResolver $actorResolver,
        private readonly PiiRevealAuditManager $auditManager,
        private readonly PiiRevealRateLimiterManager $rateLimiterManager,
        private readonly StepUpAuthEvaluator $stepUpEvaluator,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?TabulaManager $tabula = null,
    ) {}

    public static function applyNoStoreHeaders(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        $response->headers->set('Vary', 'Cookie, Authorization, X-Requested-With');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }

    public function reveal(Request $request): Response
    {
        try {
            $response = $this->registry->dispatchAuthorized(
                $request,
                fn (AbstractTable $table): Response => $this->handleRevealForTable($table, $request),
            );
        } catch (AuthorizationException $e) {
            return self::applyNoStoreHeaders($this->unauthorizedCodeResponse($request, 'reveal sensitive values', $e));
        }

        if (! $response instanceof Response) {
            $response = $response->toResponse($request);
        }

        return self::applyNoStoreHeaders($response);
    }

    public function copy(Request $request): Response
    {
        try {
            $response = $this->registry->dispatchAuthorized(
                $request,
                fn (AbstractTable $table): Response => $this->handleCopyForTable($table, $request),
            );
        } catch (AuthorizationException $e) {
            return self::applyNoStoreHeaders($this->unauthorizedCodeResponse($request, 'copy sensitive values', $e));
        }

        if (! $response instanceof Response) {
            $response = $response->toResponse($request);
        }

        return self::applyNoStoreHeaders($response);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleRevealForTable(AbstractTable $table, Request $request): Response
    {
        $structural = $this->validateRowAndColumnInputs($request);

        if ($structural instanceof Response) {
            return self::applyNoStoreHeaders($structural);
        }

        [$rowKey, $columnKey] = $structural;
        $config = $table->resolveConfig();

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            $this->recordDeniedBestEffort(
                eventType: 'reveal_denied',
                outcome: 'denied',
                table: $table,
                columnKey: $columnKey,
                columnLabel: null,
                rowKeyHash: $this->computeRowKeyHash($table->name(), 'invalid:'.$rowKey),
                request: $request,
            );

            return self::applyNoStoreHeaders($this->unauthorizedCodeResponse($request, 'access this row'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        [$visibleColumns, $visibleFilters, $column, $component, $breakGlass] = $this->resolveBreakGlassColumn(
            $builder,
            $request,
            $columnKey,
        );
        $rowKeyHash = $this->computeRowKeyHash($table->name(), $decodedId);

        if ($column === null || $component === null || $breakGlass === null) {
            $this->recordDeniedBestEffort(
                eventType: 'reveal_denied',
                outcome: 'denied',
                table: $table,
                columnKey: $columnKey,
                columnLabel: $column?->getLabel(),
                rowKeyHash: $rowKeyHash,
                request: $request,
            );

            return self::applyNoStoreHeaders($this->notFoundCodeResponse());
        }

        $row = $this->loadScopedRow($table, $config, $decodedId, $column, $visibleColumns, $visibleFilters, $request);

        if ($row === null) {
            $this->recordDeniedBestEffort(
                eventType: 'reveal_denied',
                outcome: 'denied',
                table: $table,
                columnKey: $columnKey,
                columnLabel: $column->getLabel(),
                rowKeyHash: $rowKeyHash,
                request: $request,
                breakGlass: $breakGlass,
            );

            return self::applyNoStoreHeaders($this->notFoundCodeResponse());
        }

        $denialException = null;

        if (! $this->authorizeRowAndColumn($table, $config, $breakGlass, $request, $row, $column, $denialException)) {
            $this->recordDeniedBestEffort(
                eventType: 'reveal_denied',
                outcome: 'denied',
                table: $table,
                columnKey: $columnKey,
                columnLabel: $column->getLabel(),
                rowKeyHash: $rowKeyHash,
                request: $request,
                breakGlass: $breakGlass,
            );

            return self::applyNoStoreHeaders(
                $breakGlass->shouldMaskDeniedAsNotFound()
                    ? $this->notFoundCodeResponse()
                    : $this->unauthorizedCodeResponse($request, 'reveal sensitive values', $denialException),
            );
        }

        $stepUp = $this->stepUpEvaluator->evaluate($breakGlass, $request, $row, $column);

        if (! $stepUp['passed']) {
            $this->recordDeniedBestEffort(
                eventType: 'reveal_step_up_required',
                outcome: 'step_up_required',
                table: $table,
                columnKey: $columnKey,
                columnLabel: $column->getLabel(),
                rowKeyHash: $rowKeyHash,
                request: $request,
                breakGlass: $breakGlass,
            );

            return self::applyNoStoreHeaders(response()->json([
                'message' => trans('tabula::tabula.errors.step_up_auth_required'),
                'code' => 'step_up_auth_required',
                'reauth_url' => $stepUp['reauth_url'],
            ], 403));
        }

        [$reasonCode, $reasonNote, $validationErrors] = $this->validateJustification($request, $breakGlass);
        $validateOnly = $this->precognitionValidateOnly($request);

        if ($validateOnly !== null) {
            $filteredErrors = array_intersect_key($validationErrors, array_flip($validateOnly));

            if ($filteredErrors !== []) {
                return self::applyNoStoreHeaders($this->validationErrorResponse($filteredErrors));
            }

            return self::applyNoStoreHeaders($this->precognitionSuccessResponse());
        }

        if ($validationErrors !== []) {
            return self::applyNoStoreHeaders($this->validationErrorResponse($validationErrors));
        }

        if ($this->isPrecognition($request)) {
            return self::applyNoStoreHeaders($this->precognitionSuccessResponse());
        }

        $actorId = $this->actorResolver->resolve($request);
        $tenantId = $this->resolveTenantId($request);
        $rateLimit = $breakGlass->resolveRateLimit();
        $quotaPayload = null;

        if ($rateLimit !== null && $rateLimit['max'] !== null && ! $breakGlass->isExemptFromRateLimit($request, $row)) {
            $quotaContext = new PiiRevealQuotaContext(
                actorId: $actorId,
                tenantId: $tenantId,
                tableName: $table->name(),
                columnKey: $columnKey,
                maxReveals: $rateLimit['max'],
                decaySeconds: $rateLimit['decay_seconds'],
                scope: $rateLimit['scope'],
            );

            try {
                $quotaStatus = $this->rateLimiterManager->attempt($quotaContext);
            } catch (PiiRevealRateLimitException) {
                return self::applyNoStoreHeaders(response()->json([
                    'message' => trans('tabula::tabula.errors.pii_reveal_quota_unavailable'),
                    'code' => 'pii_reveal_quota_unavailable',
                ], 503));
            }

            if (! $quotaStatus->allowed) {
                $retryAfter = $quotaStatus->retryAfter ?? 1;
                $resetAt = $quotaStatus->resetAt ?? CarbonImmutable::now('UTC')
                    ->addSeconds($rateLimit['decay_seconds'])
                    ->toIso8601ZuluString();

                $this->recordDeniedBestEffort(
                    eventType: 'reveal_rate_limited',
                    outcome: 'rate_limited',
                    table: $table,
                    columnKey: $columnKey,
                    columnLabel: $column->getLabel(),
                    rowKeyHash: $rowKeyHash,
                    request: $request,
                    breakGlass: $breakGlass,
                    reasonCode: $reasonCode,
                    reasonNote: $reasonNote,
                );

                return self::applyNoStoreHeaders(response()->json([
                    'message' => trans('tabula::tabula.errors.pii_reveal_rate_limited'),
                    'code' => 'pii_reveal_rate_limited',
                    'limit' => $quotaStatus->limit ?? $rateLimit['max'],
                    'remaining' => 0,
                    'retry_after' => $retryAfter,
                    'reset_at' => $resetAt,
                    'scope' => $quotaStatus->scope,
                ], 429, [
                    'Retry-After' => (string) $retryAfter,
                ]));
            }

            if ($quotaStatus->limit !== null) {
                $quotaPayload = $quotaStatus->toArray();
            }
        }

        $ttlSeconds = $breakGlass->getTtlSeconds();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds($ttlSeconds);
        $auditId = (string) Str::ulid();
        [$actorType, $actorIdentifier] = $this->resolveActorDetails($request);
        $ipAddress = $this->resolveAuditIp($request);
        $userAgentHash = $this->resolveUserAgentHash($request);
        $requestId = $this->resolveRequestId($request);

        $auditRecord = new PiiRevealAuditRecord(
            id: $auditId,
            eventType: 'reveal',
            outcome: 'granted',
            tableClass: $table::class,
            tableName: $table->name(),
            columnKey: $columnKey,
            columnLabel: $column->getLabel(),
            rowKeyHash: $rowKeyHash,
            tenantId: $tenantId,
            actorId: $actorId,
            actorType: $actorType,
            actorIdentifier: $actorIdentifier,
            reasonCode: $reasonCode,
            reasonNote: $reasonNote,
            ttlSeconds: $ttlSeconds,
            ipAddress: $ipAddress,
            userAgentHash: $userAgentHash,
            requestId: $requestId,
            parentAuditId: null,
            grantedAt: $now->toIso8601ZuluString(),
            expiresAt: $expiresAt->toIso8601ZuluString(),
            createdAt: $now->toIso8601ZuluString(),
        );

        try {
            $this->auditManager->record(
                record: $auditRecord,
                driver: $breakGlass->getAuditStoreDriver(),
                failClosed: $breakGlass->shouldFailClosedOnAuditFailure(),
            );
        } catch (PiiRevealAuditException|Throwable) {
            return self::applyNoStoreHeaders(response()->json([
                'message' => trans('tabula::tabula.errors.audit_store_unavailable'),
                'code' => 'audit_store_unavailable',
            ], 503));
        }

        // Plaintext extraction happens strictly AFTER fail-closed audit persistence succeeds.
        $plaintext = $component->resolveUnmaskedValue($column->extractValue($row), $row);

        if ($breakGlass->allowsCopy() && $breakGlass->auditsCopy()) {
            $this->storeCopyAuditToken(
                auditId: $auditId,
                actorId: $actorId,
                tenantId: $tenantId,
                tableName: $table->name(),
                columnKey: $columnKey,
                rowKeyHash: $rowKeyHash,
                ttlSeconds: $ttlSeconds,
            );
        }

        $this->dispatchEvent(new TableSensitiveValueRevealed(
            tableClass: $table::class,
            rowKey: $rowKey,
            columnKey: $columnKey,
            user: $request->user(),
            ip: $ipAddress,
            breakGlass: true,
            auditId: $auditId,
            reasonCode: $reasonCode,
            reasonNote: $reasonNote,
            ttlSeconds: $ttlSeconds,
            tenantId: $tenantId,
        ));

        return self::applyNoStoreHeaders(response()->json([
            'ok' => true,
            'audit_id' => $auditId,
            'column' => $columnKey,
            'row_key' => $rowKey,
            'value' => $plaintext,
            'ttl_seconds' => $ttlSeconds,
            'expires_at' => $expiresAt->toIso8601ZuluString(),
            'allow_copy' => $breakGlass->allowsCopy(),
            'quota' => $quotaPayload,
        ], 200));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleCopyForTable(AbstractTable $table, Request $request): Response
    {
        $structural = $this->validateRowAndColumnInputs($request);

        if ($structural instanceof Response) {
            return self::applyNoStoreHeaders($structural);
        }

        [$rowKey, $columnKey] = $structural;
        $config = $table->resolveConfig();

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return self::applyNoStoreHeaders($this->unauthorizedCodeResponse($request, 'access this row'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        [$visibleColumns, $visibleFilters, $column, $component, $breakGlass] = $this->resolveBreakGlassColumn(
            $builder,
            $request,
            $columnKey,
        );

        if ($column === null
            || $component === null
            || $breakGlass === null
            || ! $breakGlass->allowsCopy()
            || ! $breakGlass->auditsCopy()
        ) {
            return self::applyNoStoreHeaders($this->notFoundCodeResponse());
        }

        $row = $this->loadScopedRow($table, $config, $decodedId, $column, $visibleColumns, $visibleFilters, $request);

        if ($row === null) {
            return self::applyNoStoreHeaders($this->notFoundCodeResponse());
        }

        $denialException = null;

        if (! $this->authorizeRowAndColumn($table, $config, $breakGlass, $request, $row, $column, $denialException)) {
            return self::applyNoStoreHeaders(
                $breakGlass->shouldMaskDeniedAsNotFound()
                    ? $this->notFoundCodeResponse()
                    : $this->unauthorizedCodeResponse($request, 'copy sensitive values', $denialException),
            );
        }

        $rawAuditId = $request->input('audit_id');
        $auditId = is_string($rawAuditId) ? trim($rawAuditId) : '';
        $auditErrors = [];

        if (! is_string($rawAuditId) || $auditId === '') {
            $auditErrors['audit_id'] = [trans('tabula::tabula.validation.required', ['attribute' => 'audit_id'])];
        } elseif (strlen($auditId) > 64 || ! Str::isUlid($auditId)) {
            $auditErrors['audit_id'] = [trans('tabula::tabula.validation.ulid')];
        }

        if ($auditErrors !== []) {
            return self::applyNoStoreHeaders($this->validationErrorResponse($auditErrors));
        }

        if ($this->isPrecognition($request)) {
            return self::applyNoStoreHeaders($this->precognitionSuccessResponse());
        }

        $actorId = $this->actorResolver->resolve($request);
        $tenantId = $this->resolveTenantId($request);
        $rowKeyHash = $this->computeRowKeyHash($table->name(), $decodedId);

        if (! $this->verifyCopyAuditTokenMatches($auditId, $actorId, $tenantId, $table->name(), $columnKey, $rowKeyHash)) {
            return self::applyNoStoreHeaders($this->unauthorizedCodeResponse($request, 'copy sensitive values'));
        }

        [$actorType, $actorIdentifier] = $this->resolveActorDetails($request);
        $ipAddress = $this->resolveAuditIp($request);
        $userAgentHash = $this->resolveUserAgentHash($request);
        $requestId = $this->resolveRequestId($request);
        $now = CarbonImmutable::now('UTC');

        $copyRecord = new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: 'reveal_copy',
            outcome: 'copied',
            tableClass: $table::class,
            tableName: $table->name(),
            columnKey: $columnKey,
            columnLabel: $column->getLabel(),
            rowKeyHash: $rowKeyHash,
            tenantId: $tenantId,
            actorId: $actorId,
            actorType: $actorType,
            actorIdentifier: $actorIdentifier,
            reasonCode: null,
            reasonNote: null,
            ttlSeconds: 0,
            ipAddress: $ipAddress,
            userAgentHash: $userAgentHash,
            requestId: $requestId,
            parentAuditId: $auditId,
            grantedAt: null,
            expiresAt: null,
            createdAt: $now->toIso8601ZuluString(),
        );

        try {
            $this->auditManager->record(
                record: $copyRecord,
                driver: $breakGlass->getAuditStoreDriver(),
                failClosed: $breakGlass->shouldFailClosedOnAuditFailure(),
            );
        } catch (PiiRevealAuditException|Throwable) {
            return self::applyNoStoreHeaders(response()->json([
                'message' => trans('tabula::tabula.errors.audit_store_unavailable'),
                'code' => 'audit_store_unavailable',
            ], 503));
        }

        $this->dispatchEvent(new TableSensitiveValueCopied(
            tableClass: $table::class,
            tableName: $table->name(),
            auditId: $auditId,
            columnKey: $columnKey,
            rowKeyHash: $rowKeyHash,
            user: $request->user(),
            ip: $ipAddress,
            tenantId: $tenantId,
        ));

        return self::applyNoStoreHeaders(response()->noContent(204));
    }

    /**
     * @return array{0: string, 1: string}|JsonResponse
     */
    private function validateRowAndColumnInputs(Request $request): array|JsonResponse
    {
        $rowKey = $request->input('row_key');
        $columnKey = $request->input('column');
        $errors = [];

        if (! is_string($rowKey) || trim($rowKey) === '' || strlen($rowKey) > 256) {
            $errors['row_key'] = [trans('tabula::tabula.validation.required', ['attribute' => 'row_key'])];
        }

        if (! is_string($columnKey) || trim($columnKey) === '' || strlen($columnKey) > 128) {
            $errors['column'] = [trans('tabula::tabula.validation.required', ['attribute' => 'column'])];
        }

        if ($errors !== []) {
            return $this->validationErrorResponse($errors);
        }

        return [trim((string) $rowKey), trim((string) $columnKey)];
    }

    /**
     * @return array{
     *     0: list<Column<mixed>>,
     *     1: list<Filter<Model>>,
     *     2: Column<mixed>|null,
     *     3: MaskedTextCell<mixed>|null,
     *     4: BreakGlassRevealConfig|null,
     * }
     */
    private function resolveBreakGlassColumn(TableBuilder $builder, Request $request, string $columnKey): array
    {
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $column = null;

        foreach ($visibleColumns as $candidate) {
            if ($candidate->getKey() === $columnKey) {
                $column = $candidate;

                break;
            }
        }

        if ($column === null) {
            return [$visibleColumns, $visibleFilters, null, null, null];
        }

        $component = $column->getComponent();

        if (! $component instanceof MaskedTextCell || ! $component->isBreakGlassEnabled()) {
            return [$visibleColumns, $visibleFilters, $column, null, null];
        }

        return [$visibleColumns, $visibleFilters, $column, $component, $component->getBreakGlassConfig()];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     */
    private function loadScopedRow(
        AbstractTable $table,
        TableConfig $config,
        string|int $decodedId,
        Column $column,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
    ): mixed {
        $queryContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            ),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'reveal',
        );

        $customDs = $table->dataSource();

        if ($customDs !== null && ! $customDs instanceof EloquentDataSource) {
            return $customDs->findRow((string) $decodedId, $queryContext);
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $eagerLoads = [];

        foreach ($visibleColumns as $visCol) {
            foreach ($visCol->getEagerLoads() as $rel) {
                $eagerLoads[] = $rel;
            }

            if ($visCol instanceof FormulaColumn) {
                $visCol->applyFormulaSelect($query, $request);
            } elseif ($visCol instanceof ComputedColumn) {
                $visCol->applySelectRaw($query);
            } elseif ($visCol->isRelationAggregate()) {
                $visCol->applyAggregate($query);
            }
        }

        if ($column->usesDotRelation()) {
            $eagerLoads[] = explode('.', $column->getAttribute())[0];
        }

        if ($eagerLoads !== []) {
            $query->with(array_values(array_unique($eagerLoads)));
        }

        $table->beforeQuery($query, $queryContext);
        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        return $query->where($qualifiedKey, $decodedId)->first();
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     */
    private function authorizeRowAndColumn(
        AbstractTable $table,
        TableConfig $config,
        BreakGlassRevealConfig $breakGlass,
        Request $request,
        mixed $row,
        Column $column,
        ?Throwable &$denialException = null,
    ): bool {
        try {
            $table->authorizeMany(new Collection([$row]), $request);
        } catch (AuthorizationException $e) {
            $denialException = $e;

            return false;
        }

        return PolicyResolver::authorizeBreakGlassReveal($breakGlass, $table, $config, $request, $row, $column);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: array<string, list<string>>}
     */
    private function validateJustification(Request $request, BreakGlassRevealConfig $breakGlass): array
    {
        $rules = $breakGlass->resolveReasonRules();
        $errors = [];

        $rawCode = $request->input('reason_code');
        $rawNote = $request->input('reason_note');

        $reasonCode = null;

        if ($rawCode !== null) {
            if (! is_string($rawCode)) {
                $errors['reason_code'] = [trans('tabula::tabula.validation.string')];
            } else {
                $cleanedCode = $this->normalizeTextInput($rawCode);
                $reasonCode = $cleanedCode !== '' ? $cleanedCode : null;
            }
        }

        $reasonNote = null;

        if ($rawNote !== null) {
            if (! is_string($rawNote)) {
                $errors['reason_note'] = [trans('tabula::tabula.validation.string')];
            } else {
                $cleanedNote = $this->normalizeTextInput($rawNote);
                $reasonNote = $cleanedNote !== '' ? $cleanedNote : null;
            }
        }

        /** @var array<string, BreakGlassReasonCode> $codesMap */
        $codesMap = [];

        foreach ($rules['reason_codes'] as $codeItem) {
            $codesMap[$codeItem->code] = $codeItem;
        }

        if (! isset($errors['reason_code'])) {
            if ($codesMap !== []) {
                if ($reasonCode === null) {
                    $errors['reason_code'] = [trans('tabula::tabula.validation.required', ['attribute' => trans('tabula::tabula.break_glass.reason_code_label')])];
                } elseif (! isset($codesMap[$reasonCode])) {
                    $errors['reason_code'] = [trans('tabula::tabula.validation.in')];
                }
            } elseif ($reasonCode !== null) {
                $errors['reason_code'] = [trans('tabula::tabula.validation.in')];
            }
        }

        if (! isset($errors['reason_note'])) {
            $selectedPreset = ($reasonCode !== null && isset($codesMap[$reasonCode])) ? $codesMap[$reasonCode] : null;
            $noteRequired = $rules['allow_custom_note']
                && (($codesMap === [] && $rules['reason_required'])
                    || ($selectedPreset !== null && $selectedPreset->requiresNote));

            if (! $rules['allow_custom_note'] && $reasonNote !== null) {
                $errors['reason_note'] = [trans('tabula::tabula.validation.prohibited', ['attribute' => trans('tabula::tabula.break_glass.reason_note_label')])];
            } elseif ($noteRequired) {
                if ($reasonNote === null) {
                    $errors['reason_note'] = [trans('tabula::tabula.validation.required', ['attribute' => trans('tabula::tabula.break_glass.reason_note_label')])];
                } else {
                    $length = mb_strlen($reasonNote, 'UTF-8');

                    if ($length < $rules['reason_min_length']) {
                        $errors['reason_note'] = [trans('tabula::tabula.validation.min.string', ['min' => $rules['reason_min_length']])];
                    } elseif ($length > $rules['reason_max_length']) {
                        $errors['reason_note'] = [trans('tabula::tabula.validation.max.string', ['max' => $rules['reason_max_length']])];
                    }
                }
            } elseif ($reasonNote !== null && mb_strlen($reasonNote, 'UTF-8') > $rules['reason_max_length']) {
                $errors['reason_note'] = [trans('tabula::tabula.validation.max.string', ['max' => $rules['reason_max_length']])];
            }
        }

        return [$reasonCode, $reasonNote, $errors];
    }

    private function normalizeTextInput(string $value): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return trim($stripped ?? $value);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function recordDeniedBestEffort(
        string $eventType,
        string $outcome,
        AbstractTable $table,
        string $columnKey,
        ?string $columnLabel,
        string $rowKeyHash,
        Request $request,
        ?BreakGlassRevealConfig $breakGlass = null,
        ?string $reasonCode = null,
        ?string $reasonNote = null,
    ): void {
        if ($this->isPrecognition($request) || ! ContainerConfig::bool('tabula.security.break_glass.record_denied', true)) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        [$actorType, $actorIdentifier] = $this->resolveActorDetails($request);

        $record = new PiiRevealAuditRecord(
            id: (string) Str::ulid(),
            eventType: $eventType,
            outcome: $outcome,
            tableClass: $table::class,
            tableName: $table->name(),
            columnKey: $columnKey,
            columnLabel: $columnLabel,
            rowKeyHash: $rowKeyHash,
            tenantId: $this->resolveTenantId($request),
            actorId: $this->actorResolver->resolve($request),
            actorType: $actorType,
            actorIdentifier: $actorIdentifier,
            reasonCode: $reasonCode,
            reasonNote: $reasonNote,
            ttlSeconds: 0,
            ipAddress: $this->resolveAuditIp($request),
            userAgentHash: $this->resolveUserAgentHash($request),
            requestId: $this->resolveRequestId($request),
            parentAuditId: null,
            grantedAt: null,
            expiresAt: null,
            createdAt: $now->toIso8601ZuluString(),
        );

        try {
            $this->auditManager->record(
                record: $record,
                driver: $breakGlass?->getAuditStoreDriver(),
                failClosed: false,
            );
        } catch (Throwable) {
            // Denial logging must never mask 403/404/429 responses.
        }
    }

    private function computeRowKeyHash(string $tableName, string|int $decodedId): string
    {
        $rawKey = ContainerConfig::string('app.key', '');
        $masterKey = ($rawKey !== '' ? HmacSivCipher::decodeKeyMaterial($rawKey) : null)
            ?? 'tabula-pii-row-hash-fallback';

        return hash_hmac('sha256', 'tabula-pii-row-hash-v1|'.$tableName.'|'.(string) $decodedId, $masterKey);
    }

    private function storeCopyAuditToken(
        string $auditId,
        string $actorId,
        ?string $tenantId,
        string $tableName,
        string $columnKey,
        string $rowKeyHash,
        int $ttlSeconds,
    ): void {
        try {
            $this->tokenCache()->put(self::AUDIT_TOKEN_PREFIX.$auditId, [
                'actor_id' => $actorId,
                'tenant_id' => $tenantId,
                'table_name' => $tableName,
                'column_key' => $columnKey,
                'row_key_hash' => $rowKeyHash,
            ], max(10, $ttlSeconds + 30));
        } catch (Throwable) {
            // Do not fail reveal if secondary copy token cache write fails; copy will fail closed.
        }
    }

    private function verifyCopyAuditTokenMatches(
        string $auditId,
        string $actorId,
        ?string $tenantId,
        string $tableName,
        string $columnKey,
        string $rowKeyHash,
    ): bool {
        try {
            $cached = $this->tokenCache()->get(self::AUDIT_TOKEN_PREFIX.$auditId);
        } catch (Throwable) {
            return false;
        }

        if (! is_array($cached) || ! array_key_exists('tenant_id', $cached)) {
            return false;
        }

        $cachedActor = $cached['actor_id'] ?? null;
        $cachedTenant = $cached['tenant_id'];
        $cachedTable = $cached['table_name'] ?? null;
        $cachedColumn = $cached['column_key'] ?? null;
        $cachedRowHash = $cached['row_key_hash'] ?? null;

        if (! is_string($cachedActor)
            || ! is_string($cachedTable)
            || ! is_string($cachedColumn)
            || ! is_string($cachedRowHash)
        ) {
            return false;
        }

        $tenantMatches = $tenantId === null
            ? $cachedTenant === null
            : (is_string($cachedTenant) && hash_equals($cachedTenant, $tenantId));

        return $tenantMatches
            && hash_equals($cachedActor, $actorId)
            && hash_equals($cachedTable, $tableName)
            && hash_equals($cachedColumn, $columnKey)
            && hash_equals($cachedRowHash, $rowKeyHash);
    }

    private function tokenCache(): CacheRepository
    {
        $store = ContainerConfig::nullableString('tabula.security.break_glass.rate_limit.cache_store');

        return $store !== null ? Cache::store($store) : Cache::store();
    }

    private function resolveTenantId(Request $request): ?string
    {
        $managerResolver = $this->resolveTabulaManager()->tenantResolver();

        if ($managerResolver !== null) {
            return $this->normalizeTenantId($this->invokeTenantResolver($managerResolver, $request));
        }

        $configResolver = ContainerConfig::get('tabula.security.break_glass.tenant_resolver');

        if ($configResolver !== null && (! is_string($configResolver) || trim($configResolver) !== '')) {
            return $this->normalizeTenantId($this->invokeTenantResolver($configResolver, $request));
        }

        return $this->normalizeTenantId($this->resolvePreferenceManager()->resolveTenantScope($request));
    }

    private function invokeTenantResolver(mixed $resolver, Request $request): mixed
    {
        if ($resolver instanceof Closure) {
            return $resolver($request);
        }

        if (is_string($resolver) && trim($resolver) !== '') {
            $instance = Container::getInstance()->make(trim($resolver));

            if (is_callable($instance)) {
                return $instance($request);
            }
        }

        if (is_callable($resolver)) {
            return $resolver($request);
        }

        return null;
    }

    private function normalizeTenantId(mixed $value): ?string
    {
        $str = ScalarNormalizer::toNullableString($value);

        if ($str === null) {
            return null;
        }

        $trimmed = trim($str);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 128);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveActorDetails(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            return [null, null];
        }

        $actorType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $identifier = $user->getAuthIdentifier();
        $actorIdentifier = is_scalar($identifier) ? mb_substr((string) $identifier, 0, 128) : null;

        return [mb_substr($actorType, 0, 128), $actorIdentifier];
    }

    private function resolveAuditIp(Request $request): ?string
    {
        if (! ContainerConfig::bool('tabula.security.break_glass.store_ip', true)) {
            return null;
        }

        $ip = $request->ip();

        return is_string($ip) && $ip !== '' ? mb_substr($ip, 0, 45) : null;
    }

    private function resolveUserAgentHash(Request $request): ?string
    {
        if (! ContainerConfig::bool('tabula.security.break_glass.store_user_agent_hash', true)) {
            return null;
        }

        $ua = $request->userAgent();

        return is_string($ua) && $ua !== '' ? hash('sha256', $ua) : null;
    }

    private function resolveRequestId(Request $request): ?string
    {
        $raw = $request->header('X-Request-Id') ?? $request->header('X-Correlation-Id');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 128) : null;
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }

    private function resolveTabulaManager(): TabulaManager
    {
        if ($this->tabula !== null) {
            return $this->tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : new TabulaManager($container);
    }

    private function unauthorizedCodeResponse(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): JsonResponse {
        return response()->json([
            'message' => UnauthorizedMessageResolver::resolve($request, $action, $exception),
            'code' => 'unauthorized',
        ], 403);
    }

    private function notFoundCodeResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
            'code' => 'not_found',
        ], 404);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validationErrorResponse(array $errors): JsonResponse
    {
        $firstMessage = null;

        foreach ($errors as $messages) {
            if ($messages !== []) {
                $firstMessage = $messages[0];

                break;
            }
        }

        return response()->json([
            'message' => $firstMessage ?? trans('tabula::tabula.errors.validation_failed'),
            'code' => 'validation_failed',
            'errors' => $errors,
        ], 422);
    }
}
