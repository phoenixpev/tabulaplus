<?php

declare(strict_types=1);

namespace Tabula\Portals;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ArtisanAction;
use Tabula\Actions\BulkAction;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TablePortalCreated;
use Tabula\Events\TablePortalOtpRequested;
use Tabula\Events\TablePortalOtpVerified;
use Tabula\Events\TablePortalRevoked;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\HmacSivCipher;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Orchestrates revocable partner portal grants, HMAC-SHA256 OTP challenges, sessions, and CSRF verification.
 */
final class PartnerPortalService
{
    public const string GRANT_TOKEN_PREFIX = 'tb_pt_';

    public const string SESSION_TOKEN_PREFIX = 'tb_ps_';

    public const string CSRF_HEADER = 'X-Tabula-Portal-Csrf';

    public const string GRANT_TOKEN_PATTERN = '/^tb_pt_[a-f0-9]{48}$/D';

    public const string SESSION_TOKEN_PATTERN = '/^tb_ps_[a-f0-9]{48}$/D';

    private const string OTP_CODE_PATTERN = '/^\d{6}$/D';

    private const int TOKEN_RANDOM_BYTES = 24;

    private const int TOKEN_PREFIX_LENGTH = 14;

    private const int MAX_LABEL_LENGTH = 160;

    private const int MAX_EMAIL_LENGTH = 255;

    private const int MAX_RATE_LIMIT_PER_MINUTE = 65535;

    public function __construct(
        private readonly PartnerPortalManager $manager,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly ActorResolver $actorResolver,
        private readonly PartnerPortalScopeEnforcer $scopeEnforcer = new PartnerPortalScopeEnforcer,
    ) {}

    /**
     * Create a scoped partner portal grant, persisting only the SHA-256 token hash and returning its one-time URL.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $scopeValues
     * @param  array{
     *     recipient_email?: string|null,
     *     allowed_columns?: list<string>|null,
     *     allowed_editable_columns?: list<string>|null,
     *     allowed_actions?: list<string>|null,
     *     allow_attachments_view?: bool,
     *     allow_attachments_upload?: bool,
     *     allow_attachments_delete?: bool,
     *     allow_comments_view?: bool,
     *     allow_comments_create?: bool,
     *     allow_exports?: bool,
     *     allowed_export_formats?: list<string>|null,
     *     require_otp?: bool|null,
     *     ttl_days?: int|null,
     *     max_uses?: int|null,
     *     rate_limit_per_minute?: int|null,
     *     route_params?: array<string, mixed>,
     *     tenant_scope?: string|null,
     *     created_by_actor_id?: string|null,
     *     metadata?: array<string, mixed>,
     * }  $options
     * @return array{grant: PartnerPortalGrantRecord, url: string}
     */
    public function createGrant(
        AbstractTable $table,
        TableConfig $config,
        array $scopeValues,
        string $label,
        array $options = [],
        ?Request $request = null,
    ): array {
        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            throw new AuthorizationException(sprintf('Partner portals are not enabled on table [%s].', $table::class));
        }

        $store = $this->manager->resolveForConfig($portalConfig);

        if (! $store->isServerBacked()) {
            throw new RuntimeException('Partner portals require a server-backed PartnerPortalStore driver.');
        }

        $normalizedLabel = trim($label);

        if ($normalizedLabel === '' || mb_strlen($normalizedLabel) > self::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Partner portal label must be between 1 and %d characters.',
                self::MAX_LABEL_LENGTH,
            ));
        }

        $normalizedScope = $this->normalizeScopeValues($scopeValues, $portalConfig);
        $recipientEmail = $this->normalizeRecipientEmail($options['recipient_email'] ?? null);
        $requireOtp = $this->resolveRequireOtp($options['require_otp'] ?? null, $portalConfig, $recipientEmail);

        $effectiveRequest = $request ?? Request::create('/');
        $builder = TableBuilder::resolve($table, $config, $effectiveRequest);
        $columnsByKey = $this->indexColumns($builder->columns());

        $allowedColumns = $this->resolveAllowedColumns($options['allowed_columns'] ?? null, $portalConfig, $columnsByKey, $builder);
        $allowedEditableColumns = $this->resolveAllowedEditableColumns(
            $options['allowed_editable_columns'] ?? null,
            $portalConfig,
            $allowedColumns,
        );
        $actionsByKey = $this->indexActions($builder);
        $allowedActions = $this->resolveAllowedActions($options['allowed_actions'] ?? null, $portalConfig, $actionsByKey);

        $allowAttachmentsView = $this->resolveCapabilityFlag(
            (bool) ($options['allow_attachments_view'] ?? false),
            $portalConfig->allowsAttachmentsView(),
            'allow_attachments_view',
        );
        $allowAttachmentsUpload = $this->resolveCapabilityFlag(
            (bool) ($options['allow_attachments_upload'] ?? false),
            $portalConfig->allowsAttachmentsUpload(),
            'allow_attachments_upload',
        );
        $allowAttachmentsDelete = $this->resolveCapabilityFlag(
            (bool) ($options['allow_attachments_delete'] ?? false),
            $portalConfig->allowsAttachmentsDelete(),
            'allow_attachments_delete',
        );
        $allowCommentsView = $this->resolveCapabilityFlag(
            (bool) ($options['allow_comments_view'] ?? false),
            $portalConfig->allowsCommentsView(),
            'allow_comments_view',
        );
        $allowCommentsCreate = $this->resolveCapabilityFlag(
            (bool) ($options['allow_comments_create'] ?? false),
            $portalConfig->allowsCommentsCreate(),
            'allow_comments_create',
        );
        $allowExports = $this->resolveCapabilityFlag(
            (bool) ($options['allow_exports'] ?? false),
            $portalConfig->allowsExports(),
            'allow_exports',
        );
        $allowedExportFormats = $this->resolveAllowedExportFormats(
            $allowExports,
            $options['allowed_export_formats'] ?? null,
            $portalConfig,
        );

        $ttlDays = $this->resolveTtlDays($options['ttl_days'] ?? null, $portalConfig);
        $maxUses = $this->resolveMaxUses($options['max_uses'] ?? null);
        $rateLimitPerMinute = $this->resolveRateLimitPerMinute($options['rate_limit_per_minute'] ?? null);

        $rawRouteParams = $options['route_params'] ?? [];
        $normalizedRouteParams = $this->normalizeJsonMap(
            $rawRouteParams !== [] ? $rawRouteParams : $table->context()->routeParameters(),
            'route_params',
        );
        $metadata = $this->normalizeJsonMap($options['metadata'] ?? [], 'metadata');

        $definition = $this->routeRegistry->resolveForTable($table::class, $config->getRouteNamePrefix());
        $routeNamePrefix = $definition?->routeNamePrefix ?? ($config->getRouteNamePrefix() ?? '');

        $rawToken = $this->generateGrantToken();
        $portalUrl = $this->buildPortalUrl($table, $routeNamePrefix, $normalizedRouteParams, $rawToken);

        $tenantScope = $this->resolveOptionTenantScope($options, $request);
        $createdByActorId = $this->resolveCreatedByActorId($options, $request);

        $now = CarbonImmutable::now('UTC');
        $grant = new PartnerPortalGrantRecord(
            id: (string) Str::ulid(),
            tableName: $table->name(),
            tableClass: $table::class,
            routeNamePrefix: $routeNamePrefix,
            routeParams: $normalizedRouteParams,
            tenantScope: $tenantScope,
            label: $normalizedLabel,
            recipientEmail: $recipientEmail,
            tokenHash: hash('sha256', $rawToken),
            tokenPrefix: substr($rawToken, 0, self::TOKEN_PREFIX_LENGTH),
            scopeValues: $normalizedScope,
            allowedColumns: $allowedColumns,
            allowedEditableColumns: $allowedEditableColumns,
            allowedActions: $allowedActions,
            allowAttachmentsView: $allowAttachmentsView,
            allowAttachmentsUpload: $allowAttachmentsUpload,
            allowAttachmentsDelete: $allowAttachmentsDelete,
            allowCommentsView: $allowCommentsView,
            allowCommentsCreate: $allowCommentsCreate,
            allowExports: $allowExports,
            allowedExportFormats: $allowedExportFormats,
            requireOtp: $requireOtp,
            maxUses: $maxUses,
            useCount: 0,
            rateLimitPerMinute: $rateLimitPerMinute,
            createdByActorId: $createdByActorId,
            expiresAt: $now->addDays($ttlDays),
            revokedAt: null,
            lastAccessedAt: null,
            metadata: $metadata,
            createdAt: $now,
            updatedAt: $now,
        );

        $this->scopeEnforcer->assertNonEmptyScope($grant, $portalConfig);
        $persisted = $store->createGrant($grant);

        $this->dispatchEvent(new TablePortalCreated(
            tableClass: $persisted->tableClass,
            tableName: $persisted->tableName,
            grantId: $persisted->id,
            label: $persisted->label,
            actorId: $persisted->createdByActorId,
            tenantScope: $persisted->tenantScope,
            requireOtp: $persisted->requireOtp,
            expiresAt: $persisted->expiresAt->utc()->toIso8601String(),
        ));

        return [
            'grant' => $persisted,
            'url' => $portalUrl,
        ];
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     */
    public function findGrantByToken(
        #[SensitiveParameter]
        string $rawToken,
        ?AbstractTable $table = null,
        ?string $routeNamePrefix = null,
        ?PartnerPortalConfig $portalConfig = null,
    ): ?PartnerPortalGrantRecord {
        if (preg_match(self::GRANT_TOKEN_PATTERN, $rawToken) !== 1) {
            return null;
        }

        $store = $this->manager->resolveForConfig($portalConfig);
        $grant = $store->findGrantByTokenHash(hash('sha256', $rawToken));

        if ($grant === null) {
            return null;
        }

        if ($table !== null && ($grant->tableClass !== $table::class || $grant->tableName !== $table->name())) {
            return null;
        }

        if ($routeNamePrefix !== null && $routeNamePrefix !== '' && $grant->routeNamePrefix !== '' && $grant->routeNamePrefix !== $routeNamePrefix) {
            return null;
        }

        return $grant;
    }

    public function findSessionFromRequest(
        Request $request,
        PartnerPortalGrantRecord $grant,
        ?PartnerPortalConfig $portalConfig = null,
    ): ?PartnerPortalSessionRecord {
        $rawSessionToken = $request->cookies->get($this->manager->cookieName());

        if (! is_string($rawSessionToken) || preg_match(self::SESSION_TOKEN_PATTERN, $rawSessionToken) !== 1) {
            return null;
        }

        $store = $this->manager->resolveForConfig($portalConfig);
        $session = $store->findSessionByTokenHash(hash('sha256', $rawSessionToken));

        if ($session === null || $session->grantId !== $grant->id) {
            return null;
        }

        return $session;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<PartnerPortalGrantRecord>
     */
    public function listGrants(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $store = $this->manager->resolveForConfig($config->getPartnerPortalConfig());
        $tenantScope = $this->manager->resolveTenantScope($request);

        return $store->listGrantsForTable($table->name(), $tenantScope);
    }

    /**
     * Revoke a grant and immediately invalidate all active sessions and pending OTP challenges.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{id: string, revoked_at: string, revoked_sessions_count: int}|null
     */
    public function revokeGrant(
        AbstractTable $table,
        TableConfig $config,
        string $grantId,
        ?Request $request = null,
    ): ?array {
        $portalConfig = $config->getPartnerPortalConfig();
        $store = $this->manager->resolveForConfig($portalConfig);
        $grant = $store->findGrantById($grantId);

        if ($grant === null || $grant->tableClass !== $table::class || $grant->tableName !== $table->name()) {
            return null;
        }

        if ($request !== null) {
            $requestTenant = $this->normalizeNullableString($this->manager->resolveTenantScope($request));
            $grantTenant = $this->normalizeNullableString($grant->tenantScope);

            if ($grantTenant !== $requestTenant) {
                return null;
            }
        }

        $now = CarbonImmutable::now('UTC');
        $revokedSessionsCount = $store->revokeGrant($grant->id, $now);
        $this->forgetOtpChallenge($grant->id);

        $this->dispatchEvent(new TablePortalRevoked(
            tableClass: $grant->tableClass,
            tableName: $grant->tableName,
            grantId: $grant->id,
            actorId: $request !== null ? $this->actorResolver->resolve($request) : null,
            tenantScope: $grant->tenantScope,
            revokedSessionsCount: $revokedSessionsCount,
        ));

        return [
            'id' => $grant->id,
            'revoked_at' => $now->toIso8601String(),
            'revoked_sessions_count' => $revokedSessionsCount,
        ];
    }

    public function revokeSession(
        PartnerPortalSessionRecord $session,
        ?PartnerPortalConfig $portalConfig = null,
    ): void {
        $this->manager->resolveForConfig($portalConfig)->revokeSession($session->id, CarbonImmutable::now('UTC'));
    }

    /**
     * Evaluate whether a grant is inactive and return its HTTP status, wire error code, and translated message.
     *
     * @return array{status: int, code: string, message: string}|null
     */
    public function grantFailure(
        PartnerPortalGrantRecord $grant,
        ?CarbonImmutable $now = null,
        bool $checkMaxUses = true,
    ): ?array {
        if ($grant->isRevoked()) {
            return [
                'status' => 410,
                'code' => 'portal_revoked',
                'message' => (string) trans('tabula::tabula.portal.errors.revoked'),
            ];
        }

        if ($grant->isExpired($now)) {
            return [
                'status' => 410,
                'code' => 'portal_expired',
                'message' => (string) trans('tabula::tabula.portal.errors.expired'),
            ];
        }

        if ($checkMaxUses && $grant->isMaxUsesExceeded()) {
            return [
                'status' => 410,
                'code' => 'portal_max_uses_exceeded',
                'message' => (string) trans('tabula::tabula.portal.errors.max_uses_exceeded'),
            ];
        }

        if (! $checkMaxUses && $grant->maxUses !== null && $grant->useCount > $grant->maxUses) {
            return [
                'status' => 410,
                'code' => 'portal_max_uses_exceeded',
                'message' => (string) trans('tabula::tabula.portal.errors.max_uses_exceeded'),
            ];
        }

        return null;
    }

    /**
     * Issue a keyed HMAC-SHA256 6-digit OTP challenge (600s TTL, 60s resend cooldown) and send it.
     *
     * Throws HttpException(410) for inactive grants, HttpException(422) if OTP is not enabled or email is missing,
     * and HttpException(429) with Retry-After during resend cooldown.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{ok: true, masked_email: string, otp_ttl_seconds: int, resend_cooldown_seconds: int}
     */
    public function requestOtp(
        AbstractTable $table,
        TableConfig $config,
        PartnerPortalGrantRecord $grant,
        Request $request,
    ): array {
        $portalConfig = $this->requirePortalConfig($table, $config);
        $this->assertGrantActive($grant, checkMaxUses: true);

        if (! $grant->requireOtp) {
            throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
        }

        if ($grant->recipientEmail === null || filter_var($grant->recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.otp_invalid'));
        }

        $otpTtlSeconds = $portalConfig->getOtpTtlSeconds();
        $cooldownSeconds = $portalConfig->getOtpResendCooldownSeconds();
        $maxAttempts = $portalConfig->getOtpMaxAttempts();
        $cache = $this->manager->otpCacheStore();
        $otpKey = $this->otpKey($grant->id);
        $cooldownKey = $this->otpCooldownKey($grant->id);
        $code = $this->generateOtpCode();
        $mac = $this->computeOtpMac($grant->id, $code);

        $this->withOtpLock($grant->id, function () use (
            $cache,
            $otpKey,
            $cooldownKey,
            $mac,
            $maxAttempts,
            $otpTtlSeconds,
            $cooldownSeconds,
        ): void {
            $now = CarbonImmutable::now('UTC');
            $cooldownUntil = $cache->get($cooldownKey);

            if (is_numeric($cooldownUntil)) {
                $remaining = (int) $cooldownUntil - $now->getTimestamp();

                if ($remaining > 0) {
                    throw new HttpException(
                        429,
                        (string) trans('tabula::tabula.portal.errors.otp_cooldown', ['seconds' => $remaining]),
                        headers: ['Retry-After' => (string) $remaining],
                    );
                }
            }

            $cache->put($otpKey, [
                'mac' => $mac,
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'expires_at' => $now->getTimestamp() + $otpTtlSeconds,
            ], $otpTtlSeconds);

            $cache->put($cooldownKey, $now->getTimestamp() + $cooldownSeconds, $cooldownSeconds);
        });

        try {
            $this->manager->resolveOtpSender()->send($grant, $code, $otpTtlSeconds);
        } catch (Throwable $e) {
            $cache->forget($otpKey);
            $cache->forget($cooldownKey);

            throw $e;
        }

        $maskedEmail = $grant->maskedEmail() ?? '***';

        $this->dispatchEvent(new TablePortalOtpRequested(
            tableClass: $grant->tableClass,
            tableName: $grant->tableName,
            grantId: $grant->id,
            maskedEmail: $maskedEmail,
            ip: $request->ip(),
        ));

        return [
            'ok' => true,
            'masked_email' => $maskedEmail,
            'otp_ttl_seconds' => $otpTtlSeconds,
            'resend_cooldown_seconds' => $cooldownSeconds,
        ];
    }

    /**
     * Verify a 6-digit OTP code in constant time (5-attempt lockout, single-use) and exchange it for a session.
     *
     * Throws HttpException(410) for inactive grants, HttpException(422) for invalid/expired OTP codes,
     * and HttpException(429) when the challenge is locked after too many failed attempts.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{ok: true, session: PartnerPortalSessionRecord, csrf_token: string, session_expires_at: string, cookie: Cookie}
     */
    public function verifyOtp(
        AbstractTable $table,
        TableConfig $config,
        PartnerPortalGrantRecord $grant,
        #[SensitiveParameter]
        string $code,
        Request $request,
    ): array {
        $portalConfig = $this->requirePortalConfig($table, $config);
        $this->assertGrantActive($grant, checkMaxUses: true);

        if (! $grant->requireOtp) {
            throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
        }

        $normalizedCode = trim($code);

        if (preg_match(self::OTP_CODE_PATTERN, $normalizedCode) !== 1) {
            throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.otp_invalid'));
        }

        $cache = $this->manager->otpCacheStore();
        $otpKey = $this->otpKey($grant->id);
        $providedMac = $this->computeOtpMac($grant->id, $normalizedCode);

        $this->withOtpLock($grant->id, function () use ($cache, $otpKey, $providedMac, $portalConfig): void {
            $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
            $challenge = $cache->get($otpKey);

            if (! is_array($challenge)
                || ! isset($challenge['mac'], $challenge['expires_at'])
                || ! is_string($challenge['mac'])
                || (int) $challenge['expires_at'] <= $nowTs
            ) {
                $cache->forget($otpKey);

                throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.otp_invalid'));
            }

            $maxAttempts = max(1, (int) ($challenge['max_attempts'] ?? $portalConfig->getOtpMaxAttempts()));
            $attempts = max(0, (int) ($challenge['attempts'] ?? 0));

            if ($attempts >= $maxAttempts) {
                $cache->forget($otpKey);

                throw new HttpException(429, (string) trans('tabula::tabula.portal.errors.otp_locked'));
            }

            if (! hash_equals($challenge['mac'], $providedMac)) {
                $attempts++;

                if ($attempts >= $maxAttempts) {
                    $cache->forget($otpKey);

                    throw new HttpException(429, (string) trans('tabula::tabula.portal.errors.otp_locked'));
                }

                $remainingTtl = max(1, (int) $challenge['expires_at'] - $nowTs);
                $challenge['attempts'] = $attempts;
                $cache->put($otpKey, $challenge, $remainingTtl);

                throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.otp_invalid'));
            }

            // Single-use deletion upon successful verification.
            $cache->forget($otpKey);
        });

        // Re-read grant state before minting session in case the grant was revoked concurrently.
        $freshGrant = $this->manager->resolveForConfig($portalConfig)->findGrantById($grant->id);

        if ($freshGrant === null) {
            throw new HttpException(404, (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $issued = $this->issueSession($freshGrant, $portalConfig, $request, consumeUse: true);

        $this->dispatchEvent(new TablePortalOtpVerified(
            tableClass: $freshGrant->tableClass,
            tableName: $freshGrant->tableName,
            grantId: $freshGrant->id,
            sessionId: $issued['session']->id,
            ip: $request->ip(),
            userAgentHash: $issued['session']->userAgentHash,
        ));

        return [
            'ok' => true,
            'session' => $issued['session'],
            'csrf_token' => $issued['csrf_token'],
            'session_expires_at' => $issued['session']->expiresAt->utc()->toIso8601String(),
            'cookie' => $issued['cookie'],
        ];
    }

    /**
     * Mint a revocable tb_ps_* portal session (persisting only its SHA-256 hash) and its HttpOnly cookie.
     *
     * @return array{session: PartnerPortalSessionRecord, csrf_token: string, cookie: Cookie}
     */
    public function issueSession(
        PartnerPortalGrantRecord $grant,
        PartnerPortalConfig $portalConfig,
        Request $request,
        bool $consumeUse = true,
    ): array {
        $store = $this->manager->resolveForConfig($portalConfig);
        $now = CarbonImmutable::now('UTC');

        $this->assertGrantActive($grant, checkMaxUses: $consumeUse);

        if ($consumeUse) {
            if (! $store->tryConsumeGrantUse($grant->id, $now)) {
                $reloaded = $store->findGrantById($grant->id);

                if ($reloaded === null) {
                    throw new HttpException(404, (string) trans('tabula::tabula.portal.errors.not_found'));
                }

                $this->assertGrantActive($reloaded, checkMaxUses: true);

                throw new HttpException(410, (string) trans('tabula::tabula.portal.errors.max_uses_exceeded'));
            }
        } else {
            $store->recordGrantAccess($grant->id, $now);
        }

        $expiresAt = $now->addMinutes($portalConfig->getSessionTtlMinutes());

        if ($expiresAt->gt($grant->expiresAt->utc())) {
            $expiresAt = $grant->expiresAt->utc();
        }

        if ($expiresAt->lte($now)) {
            throw new HttpException(410, (string) trans('tabula::tabula.portal.errors.expired'));
        }

        $rawSessionToken = $this->generateSessionToken();
        $session = new PartnerPortalSessionRecord(
            id: (string) Str::ulid(),
            grantId: $grant->id,
            sessionTokenHash: hash('sha256', $rawSessionToken),
            ipHash: $this->hashRequestMeta($request->ip()),
            userAgentHash: $this->hashRequestMeta($request->userAgent()),
            expiresAt: $expiresAt,
            revokedAt: null,
            lastSeenAt: $now,
            createdAt: $now,
            updatedAt: $now,
        );

        $persisted = $store->createSession($session);
        $csrfToken = $this->computeCsrfToken($persisted->id, $grant->id, $persisted->sessionTokenHash);
        $cookie = $this->makeSessionCookie($rawSessionToken, $persisted->expiresAt, $request);

        return [
            'session' => $persisted,
            'csrf_token' => $csrfToken,
            'cookie' => $cookie,
        ];
    }

    public function computeCsrfToken(
        string $sessionId,
        string $grantId,
        #[SensitiveParameter]
        string $sessionTokenHash = '',
    ): string {
        $payload = $sessionTokenHash !== ''
            ? $sessionId.'|'.$grantId.'|'.$sessionTokenHash
            : $sessionId.'|'.$grantId;

        return hash_hmac('sha256', $payload, $this->deriveSecretKey('csrf'));
    }

    public function verifyCsrfToken(
        Request $request,
        PartnerPortalGrantRecord $grant,
        PartnerPortalSessionRecord $session,
    ): bool {
        $provided = $request->header(self::CSRF_HEADER);

        if (! is_string($provided) || $provided === '') {
            return false;
        }

        $expected = $this->computeCsrfToken($session->id, $grant->id, $session->sessionTokenHash);

        return hash_equals($expected, $provided);
    }

    public function assertValidCsrf(
        Request $request,
        PartnerPortalGrantRecord $grant,
        PartnerPortalSessionRecord $session,
    ): void {
        if (! $this->verifyCsrfToken($request, $grant, $session)) {
            throw new HttpException(403, (string) trans('tabula::tabula.portal.errors.csrf_mismatch'));
        }
    }

    public function makeSessionCookie(
        #[SensitiveParameter]
        string $rawSessionToken,
        CarbonImmutable $expiresAt,
        Request $request,
        ?string $portalPath = null,
    ): Cookie {
        return Cookie::create(
            name: $this->manager->cookieName(),
            value: $rawSessionToken,
            expire: $expiresAt->utc()->getTimestamp(),
            path: $portalPath ?? $this->resolvePortalCookiePath($request),
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: $this->manager->cookieSameSite(),
        );
    }

    public function makeExpiredSessionCookie(Request $request, ?string $portalPath = null): Cookie
    {
        return Cookie::create(
            name: $this->manager->cookieName(),
            value: '',
            expire: 1,
            path: $portalPath ?? $this->resolvePortalCookiePath($request),
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: $this->manager->cookieSameSite(),
        );
    }

    public function resolvePortalCookiePath(Request $request): string
    {
        $pathInfo = $request->getPathInfo();

        if (preg_match('#^(.*?/portal/tb_pt_[a-f0-9]{48})(?:/|$)#', $pathInfo, $matches) === 1 && $matches[1] !== '') {
            return $request->getBaseUrl().$matches[1];
        }

        return '/';
    }

    private function generateGrantToken(): string
    {
        return self::GRANT_TOKEN_PREFIX.bin2hex(random_bytes(self::TOKEN_RANDOM_BYTES));
    }

    private function generateSessionToken(): string
    {
        return self::SESSION_TOKEN_PREFIX.bin2hex(random_bytes(self::TOKEN_RANDOM_BYTES));
    }

    private function generateOtpCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function computeOtpMac(string $grantId, #[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $grantId.'|'.$code, $this->deriveSecretKey('otp'));
    }

    private function hashRequestMeta(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return hash_hmac('sha256', $value, $this->deriveSecretKey('meta'));
    }

    private function deriveSecretKey(string $purpose): string
    {
        $raw = ContainerConfig::string('app.key', '');
        $decoded = HmacSivCipher::decodeKeyMaterial($raw);

        if ($decoded === null || $decoded === '') {
            throw new RuntimeException('Application key (app.key) must be configured for partner portal cryptography.');
        }

        return hash_hmac('sha256', 'tabula:portal:'.$purpose, $decoded, true);
    }

    private function assertGrantActive(PartnerPortalGrantRecord $grant, bool $checkMaxUses): void
    {
        $failure = $this->grantFailure($grant, checkMaxUses: $checkMaxUses);

        if ($failure !== null) {
            throw new HttpException($failure['status'], $failure['message']);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function requirePortalConfig(AbstractTable $table, TableConfig $config): PartnerPortalConfig
    {
        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            throw new HttpException(404, (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        return $portalConfig;
    }

    /**
     * @param  array<string, mixed>  $scopeValues
     * @return array<string, mixed>
     */
    private function normalizeScopeValues(array $scopeValues, PartnerPortalConfig $portalConfig): array
    {
        $normalized = $this->normalizeJsonMap($scopeValues, 'scope_values');

        if ($portalConfig->getApplyScopeUsing() === null) {
            if ($normalized === []) {
                throw new InvalidArgumentException('Partner portal grant must define at least one immutable scope value.');
            }

            foreach (array_keys($normalized) as $scopeKey) {
                if (! $portalConfig->hasScopeKey((string) $scopeKey)) {
                    throw new InvalidArgumentException("Partner portal scope key [{$scopeKey}] is not declared on this table.");
                }
            }
        }

        return $normalized;
    }

    private function normalizeRecipientEmail(mixed $rawEmail): ?string
    {
        if ($rawEmail === null) {
            return null;
        }

        if (! is_string($rawEmail)) {
            throw new InvalidArgumentException('Partner portal recipient_email must be a string or null.');
        }

        $trimmed = trim($rawEmail);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > self::MAX_EMAIL_LENGTH || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Partner portal recipient_email must be a valid email address.');
        }

        return $trimmed;
    }

    private function resolveRequireOtp(
        mixed $requestedOtp,
        PartnerPortalConfig $portalConfig,
        ?string $recipientEmail,
    ): bool {
        if ($portalConfig->forcesOtp()) {
            if ($requestedOtp === false) {
                throw new InvalidArgumentException('OTP verification is mandatory for partner portals on this table.');
            }

            $requireOtp = true;
        } else {
            $requireOtp = is_bool($requestedOtp) ? $requestedOtp : $portalConfig->requiresOtpByDefault();
        }

        if ($requireOtp && $recipientEmail === null) {
            throw new InvalidArgumentException('A valid recipient_email is required when OTP verification is enabled.');
        }

        return $requireOtp;
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return array<string, Column<mixed>>
     */
    private function indexColumns(array $columns): array
    {
        $indexed = [];

        foreach ($columns as $column) {
            $indexed[$column->getKey()] = $column;
        }

        return $indexed;
    }

    /**
     * @return array<string, Action<mixed>>
     */
    private function indexActions(TableBuilder $builder): array
    {
        $indexed = [];
        $all = array_merge(
            ActionGroup::flatten($builder->headerActions()),
            ActionGroup::flatten($builder->rowActions()),
            ActionGroup::flatten($builder->bulkActions()),
        );

        foreach ($all as $action) {
            $indexed[$action->getKey()] = $action;
        }

        return $indexed;
    }

    /**
     * @param  list<string>|null  $requested
     * @param  array<string, Column<mixed>>  $columnsByKey
     * @return list<string>
     */
    private function resolveAllowedColumns(
        ?array $requested,
        PartnerPortalConfig $portalConfig,
        array $columnsByKey,
        TableBuilder $builder,
    ): array {
        $ceiling = $portalConfig->getAllowedColumns();
        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        $isSensitiveColumn = static function (string $colKey) use ($columnsByKey, $sensitiveTargets): bool {
            if (isset($sensitiveTargets['keys'][$colKey]) || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveTargets['attributes'])) {
                return true;
            }

            $column = $columnsByKey[$colKey] ?? null;

            return $column !== null && (
                $column->isSensitive()
                || $column->getComponent() instanceof MaskedTextCell
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveTargets['attributes'])
            );
        };

        if ($requested === null) {
            $filtered = [];

            foreach ($ceiling as $colKey) {
                if ($isSensitiveColumn($colKey)) {
                    continue;
                }

                $filtered[] = $colKey;
            }

            if ($filtered === []) {
                throw new InvalidArgumentException('Partner portal config must declare at least one non-sensitive allowed column.');
            }

            return $filtered;
        }

        $normalized = $this->normalizeStringList($requested);

        foreach ($normalized as $colKey) {
            if ($isSensitiveColumn($colKey)) {
                throw new InvalidArgumentException("Sensitive or masked column [{$colKey}] cannot be exposed in a partner portal.");
            }

            if (! in_array($colKey, $ceiling, true)) {
                throw new InvalidArgumentException("Column [{$colKey}] is not permitted by this table's partner portal configuration.");
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('Partner portal grant must allow at least one non-sensitive column.');
        }

        return $normalized;
    }

    /**
     * @param  list<string>|null  $requested
     * @param  list<string>  $allowedColumns
     * @return list<string>
     */
    private function resolveAllowedEditableColumns(
        ?array $requested,
        PartnerPortalConfig $portalConfig,
        array $allowedColumns,
    ): array {
        if ($requested === null) {
            return [];
        }

        $ceiling = $portalConfig->getAllowedEditableColumns();
        $normalized = $this->normalizeStringList($requested);

        foreach ($normalized as $colKey) {
            if (! in_array($colKey, $allowedColumns, true) || ! in_array($colKey, $ceiling, true)) {
                throw new InvalidArgumentException("Editable column [{$colKey}] is not permitted by this table's partner portal configuration.");
            }
        }

        return $normalized;
    }

    /**
     * @param  list<string>|null  $requested
     * @param  array<string, Action<mixed>>  $actionsByKey
     * @return list<string>
     */
    private function resolveAllowedActions(
        ?array $requested,
        PartnerPortalConfig $portalConfig,
        array $actionsByKey,
    ): array {
        if ($requested === null) {
            return [];
        }

        $ceiling = $portalConfig->getAllowedActions();
        $normalized = $this->normalizeStringList($requested);

        foreach ($normalized as $actionKey) {
            if (! in_array($actionKey, $ceiling, true)) {
                throw new InvalidArgumentException("Action [{$actionKey}] is not permitted by this table's partner portal configuration.");
            }

            $action = $actionsByKey[$actionKey] ?? null;

            if ($action instanceof MergeRecordsAction || $action instanceof ArtisanAction) {
                throw new InvalidArgumentException("Action [{$actionKey}] cannot be exposed in a partner portal.");
            }

            if ($action instanceof BulkAction && ! $portalConfig->allowsBulkActions()) {
                throw new InvalidArgumentException("Bulk action [{$actionKey}] is not permitted by this table's partner portal configuration.");
            }
        }

        return $normalized;
    }

    private function resolveCapabilityFlag(bool $requested, bool $allowedByConfig, string $flagName): bool
    {
        if ($requested && ! $allowedByConfig) {
            throw new InvalidArgumentException("Partner portal capability [{$flagName}] is not enabled on this table.");
        }

        return $requested;
    }

    /**
     * @param  list<string>|null  $requestedFormats
     * @return list<string>
     */
    private function resolveAllowedExportFormats(
        bool $allowExports,
        ?array $requestedFormats,
        PartnerPortalConfig $portalConfig,
    ): array {
        if (! $allowExports) {
            return [];
        }

        $ceiling = $portalConfig->getAllowedExportFormats();

        if ($requestedFormats === null) {
            return $ceiling;
        }

        $normalized = [];

        foreach ($requestedFormats as $format) {
            $item = strtolower(trim($format));

            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        $normalized = array_values(array_unique($normalized));

        foreach ($normalized as $format) {
            if (! in_array($format, $ceiling, true)) {
                throw new InvalidArgumentException("Export format [{$format}] is not permitted by this table's partner portal configuration.");
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('Partner portal grant with exports enabled must allow at least one export format.');
        }

        return $normalized;
    }

    private function resolveTtlDays(mixed $requested, PartnerPortalConfig $portalConfig): int
    {
        $ttlDays = $requested !== null ? (int) $requested : $portalConfig->getDefaultTtlDays();

        if ($ttlDays < 1 || $ttlDays > $portalConfig->getMaxTtlDays()) {
            throw new InvalidArgumentException(sprintf(
                'Partner portal ttl_days must be between 1 and %d.',
                $portalConfig->getMaxTtlDays(),
            ));
        }

        return $ttlDays;
    }

    private function resolveMaxUses(mixed $requested): ?int
    {
        if ($requested === null) {
            return null;
        }

        $maxUses = (int) $requested;

        if ($maxUses < 1) {
            throw new InvalidArgumentException('Partner portal max_uses must be at least 1.');
        }

        return $maxUses;
    }

    private function resolveRateLimitPerMinute(mixed $requested): ?int
    {
        if ($requested === null) {
            return null;
        }

        $limit = (int) $requested;

        if ($limit < 1 || $limit > self::MAX_RATE_LIMIT_PER_MINUTE) {
            throw new InvalidArgumentException(sprintf(
                'Partner portal rate_limit_per_minute must be between 1 and %d.',
                self::MAX_RATE_LIMIT_PER_MINUTE,
            ));
        }

        return $limit;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveOptionTenantScope(array $options, ?Request $request): ?string
    {
        if (array_key_exists('tenant_scope', $options) && $options['tenant_scope'] !== null) {
            return $this->normalizeNullableString($options['tenant_scope']);
        }

        return $request !== null ? $this->manager->resolveTenantScope($request) : null;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveCreatedByActorId(array $options, ?Request $request): ?string
    {
        if (isset($options['created_by_actor_id']) && is_string($options['created_by_actor_id'])) {
            $trimmed = trim($options['created_by_actor_id']);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return $request !== null ? $this->actorResolver->resolve($request) : null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $normalizedRouteParams
     */
    private function buildPortalUrl(
        AbstractTable $table,
        string $routeNamePrefix,
        array $normalizedRouteParams,
        #[SensitiveParameter]
        string $rawToken,
    ): string {
        $definition = $this->routeRegistry->resolveForTable($table::class, $routeNamePrefix !== '' ? $routeNamePrefix : null);
        $routeName = $definition?->endpoints['portal.show']
            ?? ($routeNamePrefix !== '' ? $routeNamePrefix.'.portal.show' : null);

        if ($routeName === null || $routeName === '') {
            throw new RuntimeException(sprintf('No Route::table() partner portal route registered for table [%s].', $table::class));
        }

        $container = Container::getInstance();

        if (! $container->bound('router')) {
            throw new RuntimeException(sprintf('No Route::table() partner portal route registered for table [%s].', $table::class));
        }

        /** @var Router $router */
        $router = $container->make('router');
        $route = $router->getRoutes()->getByName($routeName);

        if ($route === null) {
            throw new RuntimeException(sprintf('No Route::table() partner portal route registered for table [%s].', $table::class));
        }

        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if ($paramName === 'portalToken') {
                $routeParams['portalToken'] = $rawToken;
            } elseif (array_key_exists($paramName, $normalizedRouteParams)) {
                $routeParams[$paramName] = $normalizedRouteParams[$paramName];
            }
        }

        return route($routeName, $routeParams, $route->getDomain() !== null);
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, mixed>
     */
    private function normalizeJsonMap(array $values, string $fieldName): array
    {
        $normalized = [];

        foreach ($values as $key => $value) {
            $normalized[(string) $key] = $this->normalizeJsonValue($value);
        }

        try {
            json_encode($normalized, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("Partner portal {$fieldName} must be JSON-serializable.", 0, $e);
        }

        return $normalized;
    }

    private function normalizeJsonValue(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalizeJsonValue($v);
            }

            return $out;
        }

        return ScalarNormalizer::enumValue($value);
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function normalizeStringList(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            $trimmed = trim($item);

            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return array_values(array_unique($out));
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function forgetOtpChallenge(string $grantId): void
    {
        $cache = $this->manager->optionalOtpCacheStore();

        if ($cache === null) {
            return;
        }

        $cache->forget($this->otpKey($grantId));
        $cache->forget($this->otpCooldownKey($grantId));
    }

    private function withOtpLock(string $grantId, Closure $callback): mixed
    {
        $store = $this->manager->otpCacheStore()->getStore();

        if ($store instanceof LockProvider) {
            return $store->lock($this->manager->cachePrefix().':otp_lock:'.$grantId, 5)->block(3, $callback);
        }

        return $callback();
    }

    private function otpKey(string $grantId): string
    {
        return $this->manager->cachePrefix().':otp:'.$grantId;
    }

    private function otpCooldownKey(string $grantId): string
    {
        return $this->manager->cachePrefix().':otp_cooldown:'.$grantId;
    }

    private function dispatchEvent(object $event): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound('events')) {
            /** @var Dispatcher $dispatcher */
            $dispatcher = $container->make('events');
            $dispatcher->dispatch($event);
        }
    }
}
