<?php

declare(strict_types=1);

namespace Tabula\Portals;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Events\TablePortalAccessed;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;

/**
 * Authenticates partner portal grants and sessions while strictly isolating requests from host user identities.
 */
final class PartnerPortalGuard
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private readonly PartnerPortalManager $manager,
        private readonly PartnerPortalService $service,
        private readonly TableRouteRegistry $routeRegistry,
    ) {}

    /**
     * Middleware entrypoint supporting modes: 'bootstrap', 'otp', 'session' (default), and 'write'/'csrf'.
     */
    public function handle(Request $request, Closure $next, string $mode = 'session'): Response
    {
        // Clear host user identity immediately so no auth state can bleed into portal errors or downstream handlers.
        $request->setUserResolver(static fn () => null);

        $rawToken = $request->route('portalToken');

        if (! is_string($rawToken) || $rawToken === '') {
            return $this->errorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        try {
            [$definition, $table] = $this->routeRegistry->resolveAuthorizedTable($request, authorize: false);
        } catch (HttpException $e) {
            return $this->errorResponse($e->getStatusCode(), 'portal_not_found', $e->getMessage());
        }

        $normalizedMode = strtolower(trim($mode));
        $requireSession = ! in_array($normalizedMode, ['bootstrap', 'otp'], true);
        $isSafeMethod = in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        $verifyCsrf = in_array($normalizedMode, ['write', 'csrf'], true)
            || ($requireSession && ! $isSafeMethod);

        $result = $this->check(
            request: $request,
            table: $table,
            config: $table->resolveConfig(),
            rawToken: $rawToken,
            requireSession: $requireSession,
            verifyCsrf: $verifyCsrf,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: $this->resolveEndpointLabel($request),
        );

        if ($result instanceof JsonResponse) {
            return $result;
        }

        /** @var Response $response */
        $response = $next($request);

        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }

    /**
     * Authenticate and bind portal attributes onto the request, returning a PartnerPortalContext or JSON error response.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function check(
        Request $request,
        AbstractTable $table,
        TableConfig $config,
        #[SensitiveParameter]
        string $rawToken,
        bool $requireSession = true,
        bool $verifyCsrf = false,
        ?string $routeNamePrefix = null,
        ?string $endpoint = null,
    ): PartnerPortalContext|JsonResponse {
        $evaluated = $this->evaluate(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: $requireSession,
            verifyCsrf: $verifyCsrf,
            routeNamePrefix: $routeNamePrefix,
            endpoint: $endpoint,
        );

        if ($evaluated instanceof PartnerPortalContext) {
            return $evaluated;
        }

        return $this->errorResponse(
            $evaluated['status'],
            $evaluated['code'],
            $evaluated['message'],
            $evaluated['headers'],
        );
    }

    /**
     * Authenticate and bind portal attributes onto the request, throwing HttpException on failure.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function authenticate(
        Request $request,
        AbstractTable $table,
        TableConfig $config,
        #[SensitiveParameter]
        string $rawToken,
        bool $requireSession = true,
        bool $verifyCsrf = false,
        ?string $routeNamePrefix = null,
        ?string $endpoint = null,
    ): PartnerPortalContext {
        $evaluated = $this->evaluate(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: $requireSession,
            verifyCsrf: $verifyCsrf,
            routeNamePrefix: $routeNamePrefix,
            endpoint: $endpoint,
        );

        if ($evaluated instanceof PartnerPortalContext) {
            return $evaluated;
        }

        throw new HttpException($evaluated['status'], $evaluated['message'], headers: $evaluated['headers']);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return PartnerPortalContext|array{status: int, code: string, message: string, headers: array<string, string>}
     */
    private function evaluate(
        Request $request,
        AbstractTable $table,
        TableConfig $config,
        #[SensitiveParameter]
        string $rawToken,
        bool $requireSession,
        bool $verifyCsrf,
        ?string $routeNamePrefix,
        ?string $endpoint,
    ): PartnerPortalContext|array {
        // Prevent any logged-in host user from bleeding into portal authorization, actor IDs, or row keys.
        $request->setUserResolver(static fn () => null);

        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            return $this->failure(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $store = $this->manager->resolveForConfig($portalConfig);

        if (! $store->isServerBacked()) {
            return $this->failure(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $grant = $this->service->findGrantByToken($rawToken, $table, $routeNamePrefix, $portalConfig);

        if ($grant === null) {
            return $this->failure(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $now = CarbonImmutable::now('UTC');

        // Always enforce revocation and expiry first so revoking a grant invalidates all active sessions with 410.
        $grantFailure = $this->service->grantFailure($grant, $now, checkMaxUses: false);

        if ($grantFailure !== null) {
            return $this->failure($grantFailure['status'], $grantFailure['code'], $grantFailure['message']);
        }

        $session = $this->service->findSessionFromRequest($request, $grant, $portalConfig);

        if ($session !== null && ! $session->isActive($now)) {
            if ($requireSession) {
                return $this->failure(401, 'portal_session_expired', (string) trans('tabula::tabula.portal.errors.session_expired'));
            }

            $session = null;
        }

        if ($session === null && $grant->isMaxUsesExceeded()) {
            return $this->failure(410, 'portal_max_uses_exceeded', (string) trans('tabula::tabula.portal.errors.max_uses_exceeded'));
        }

        if ($requireSession && $session === null) {
            return $this->failure(401, 'portal_session_required', (string) trans('tabula::tabula.portal.errors.session_required'));
        }

        if ($verifyCsrf) {
            if ($session === null) {
                return $this->failure(401, 'portal_session_required', (string) trans('tabula::tabula.portal.errors.session_required'));
            }

            if (! $this->service->verifyCsrfToken($request, $grant, $session)) {
                return $this->failure(403, 'portal_csrf_mismatch', (string) trans('tabula::tabula.portal.errors.csrf_mismatch'));
            }
        }

        if ($grant->rateLimitPerMinute !== null && $grant->rateLimitPerMinute > 0) {
            $cache = $this->manager->optionalOtpCacheStore();

            if ($cache !== null) {
                $limiter = new RateLimiter($cache);
                $rateLimitKey = $this->manager->cachePrefix().':rl:'.$grant->id;

                if ($limiter->tooManyAttempts($rateLimitKey, $grant->rateLimitPerMinute)) {
                    $retryAfter = max(1, $limiter->availableIn($rateLimitKey));

                    return $this->failure(
                        429,
                        'too_many_requests',
                        (string) trans('tabula::tabula.errors.generic'),
                        ['Retry-After' => (string) $retryAfter],
                    );
                }

                $limiter->hit($rateLimitKey, 60);
            }
        }

        $csrfToken = $session !== null
            ? $this->service->computeCsrfToken($session->id, $grant->id, $session->sessionTokenHash)
            : null;

        PartnerPortalContext::attach($request, $grant, $session, $portalConfig, $csrfToken);

        $context = new PartnerPortalContext(
            grant: $grant,
            session: $session,
            config: $portalConfig,
        );
        $request->attributes->set(PartnerPortalContext::class, $context);

        if ($session !== null) {
            $store->touchSession($session->id, $now);

            if ($endpoint !== null && $endpoint !== '') {
                $this->dispatchEvent(new TablePortalAccessed(
                    tableClass: $grant->tableClass,
                    tableName: $grant->tableName,
                    grantId: $grant->id,
                    sessionId: $session->id,
                    endpoint: $endpoint,
                    ip: $request->ip(),
                    userAgentHash: $session->userAgentHash,
                ));
            }
        }

        return $context;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, code: string, message: string, headers: array<string, string>}
     */
    private function failure(int $status, string $code, string $message, array $headers = []): array
    {
        return [
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'headers' => $headers,
        ];
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function errorResponse(int $status, string $code, string $message, array $extraHeaders = []): JsonResponse
    {
        return response()->json(
            [
                'message' => $message,
                'code' => $code,
            ],
            $status,
            array_merge(
                self::SECURITY_HEADERS,
                ['Cache-Control' => 'no-store, private'],
                $extraHeaders,
            ),
        );
    }

    private function resolveEndpointLabel(Request $request): ?string
    {
        $routeName = $request->route()?->getName();

        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        $marker = '.portal.';
        $pos = strpos($routeName, $marker);

        return $pos !== false ? substr($routeName, $pos + strlen($marker)) : $routeName;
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
