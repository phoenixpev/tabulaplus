<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use ReflectionFunction;
use ReflectionNamedType;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ArtisanAction;
use Tabula\Actions\BulkAction;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TablePortalAccessed;
use Tabula\Events\TablePortalMutated;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Grouping\RowGroup;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalGuard;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Portals\PartnerPortalService;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteDefinition;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Runtime HTTP controller for isolated, token- and session-gated partner portal endpoints (/portal/{portalToken}...).
 */
final class TablePortalController
{
    use InteractsWithTableRequests;

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store, private',
    ];

    /** @var list<string> */
    private const array ALLOWED_SET_OPERATIONS = [
        'component_interaction',
        'batch_component_interaction',
        'create_comment',
        'mark_comments_read',
    ];

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly PartnerPortalGuard $guard,
        private readonly PartnerPortalService $portalService,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly TableSetController $setController,
        private readonly TableActionController $actionController,
        private readonly TableCommentsController $commentsController,
        private readonly TableAttachmentController $attachmentController,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ExportManager $exportManager,
        private readonly PartnerPortalScopeEnforcer $scopeEnforcer = new PartnerPortalScopeEnforcer,
    ) {}

    public function show(Request $request): Response|Responsable
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: false,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'show',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $grant = $auth->grant;
        $session = $auth->session;
        $issuedCookie = null;

        if ($session === null && $grant->requireOtp) {
            $bootstrap = [
                'mode' => 'otp_required',
                'portal' => [
                    'grant_id' => $grant->id,
                    'label' => $grant->label,
                    'masked_email' => $grant->maskedEmail() ?? '***',
                    'expires_at' => $grant->expiresAt->utc()->toIso8601ZuluString(),
                    'otp_ttl_seconds' => $portalConfig->getOtpTtlSeconds(),
                    'resend_cooldown_seconds' => $portalConfig->getOtpResendCooldownSeconds(),
                ],
                'endpoints' => [
                    'otp_request' => $this->registry->buildPortalEndpointUrl($table, $config, 'portal.otp.request', $rawToken) ?? '',
                    'otp_verify' => $this->registry->buildPortalEndpointUrl($table, $config, 'portal.otp.verify', $rawToken) ?? '',
                ],
            ];

            return $this->renderBootstrapResponse($request, $definition, $table, $config, $rawToken, $bootstrap, null);
        }

        $autoIssuedSession = false;
        $preResolvedBuilder = null;
        $preValidatedState = null;

        if ($session === null) {
            $inactiveFailure = $this->portalService->grantFailure($grant, checkMaxUses: true);

            if ($inactiveFailure !== null) {
                return $this->portalErrorResponse(
                    $inactiveFailure['status'],
                    $inactiveFailure['code'],
                    $inactiveFailure['message'],
                );
            }

            $preResolvedBuilder = TableBuilder::resolve($table, $config, $request);
            $rawFilters = $this->extractRawPortalFilters($config, $request);

            try {
                if ($rawFilters !== []) {
                    $this->scopeEnforcer->assertScopeFiltersUnmodified($rawFilters, $grant, $portalConfig);
                }

                $preValidatedState = $this->validator->validate($table, $config, $request, isWebPageVisit: false);
                $this->assertPortalQueryAllowed($table, $config, $preResolvedBuilder, $preValidatedState, $auth, $portalConfig, $request);
            } catch (HttpException $e) {
                return $this->portalHttpExceptionResponse($e, $auth);
            }

            if ($request->isMethod('HEAD')) {
                return $this->attachSecurityHeaders(new Response('', 200));
            }

            try {
                $issued = $this->portalService->issueSession($grant, $portalConfig, $request, consumeUse: true);
            } catch (HttpException $e) {
                $failure = $this->portalService->grantFailure($grant, checkMaxUses: true);
                $code = $failure['code'] ?? match ($e->getStatusCode()) {
                    404 => 'portal_not_found',
                    default => 'portal_max_uses_exceeded',
                };

                return $this->portalErrorResponse($e->getStatusCode(), $code, $e->getMessage());
            }

            $session = $issued['session'];
            $csrfToken = $issued['csrf_token'];
            $issuedCookie = $issued['cookie'];
            $autoIssuedSession = true;

            PartnerPortalContext::attach($request, $grant, $session, $portalConfig, $csrfToken);
            $auth = new PartnerPortalContext(grant: $grant, session: $session, config: $portalConfig);
            $request->attributes->set(PartnerPortalContext::class, $auth);
        } else {
            $csrfToken = $this->portalService->computeCsrfToken($session->id, $grant->id, $session->sessionTokenHash);
        }

        try {
            $tablePayload = $this->buildPortalTablePayload(
                table: $table,
                config: $config,
                definition: $definition,
                context: $auth,
                portalConfig: $portalConfig,
                request: $request,
                rawToken: $rawToken,
                includeSchema: true,
                builder: $preResolvedBuilder,
                state: $preValidatedState,
            );
        } catch (HttpException $e) {
            return $this->portalHttpExceptionResponse($e, $auth);
        } catch (InvalidRowKeyException) {
            return $this->portalErrorResponse(403, 'portal_operation_forbidden', (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
        }

        if ($autoIssuedSession && ContainerConfig::bool('tabula.observability.events', true)) {
            $this->dispatchEvent(new TablePortalAccessed(
                tableClass: $grant->tableClass,
                tableName: $grant->tableName,
                grantId: $grant->id,
                sessionId: $session->id,
                endpoint: 'show',
                ip: $request->ip(),
                userAgentHash: $session->userAgentHash,
            ));
        }

        $bootstrap = [
            'mode' => 'ready',
            'portal' => [
                'grant_id' => $grant->id,
                'label' => $grant->label,
                'scope_summary' => $portalConfig->formatScopeSummary($grant->scopeValues, $grant),
                'expires_at' => $grant->expiresAt->utc()->toIso8601ZuluString(),
                'session_expires_at' => $session->expiresAt->utc()->toIso8601ZuluString(),
                'require_otp' => $grant->requireOtp,
                'csrf_token' => $csrfToken,
                'logout_url' => $this->registry->buildPortalEndpointUrl($table, $config, 'portal.logout', $rawToken) ?? '',
            ],
            'table' => $tablePayload,
        ];

        return $this->renderBootstrapResponse($request, $definition, $table, $config, $rawToken, $bootstrap, $issuedCookie);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: false,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'otp.request',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $failure = $this->portalService->grantFailure($auth->grant, checkMaxUses: true);

        if ($failure !== null) {
            return $this->portalErrorResponse($failure['status'], $failure['code'], $failure['message']);
        }

        try {
            $result = $this->portalService->requestOtp($table, $config, $auth->grant, $request);
        } catch (HttpException $e) {
            $headers = $e->getHeaders();
            $status = $e->getStatusCode();

            if ($status === 429) {
                $retryAfter = isset($headers['Retry-After']) ? max(1, (int) $headers['Retry-After']) : null;
                $body = [
                    'ok' => false,
                    'message' => $e->getMessage(),
                    'code' => 'portal_otp_cooldown',
                ];

                if ($retryAfter !== null) {
                    $body['retry_after'] = $retryAfter;
                }

                return $this->attachSecurityHeaders(response()->json($body, 429, $headers));
            }

            $code = match ($status) {
                410 => $this->portalService->grantFailure($auth->grant, checkMaxUses: true)['code'] ?? 'portal_expired',
                422 => $auth->grant->requireOtp ? 'portal_otp_invalid' : 'portal_operation_forbidden',
                default => 'portal_operation_forbidden',
            };

            return $this->portalErrorResponse($status, $code, $e->getMessage(), $headers);
        }

        return $this->attachSecurityHeaders(response()->json($result));
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: false,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'otp.verify',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $failure = $this->portalService->grantFailure($auth->grant, checkMaxUses: true);

        if ($failure !== null) {
            return $this->portalErrorResponse($failure['status'], $failure['code'], $failure['message']);
        }

        $rawCode = $request->input('code');

        if (! is_string($rawCode) || trim($rawCode) === '') {
            return $this->portalErrorResponse(422, 'portal_otp_invalid', (string) trans('tabula::tabula.portal.errors.otp_invalid'));
        }

        try {
            $verified = $this->portalService->verifyOtp($table, $config, $auth->grant, $rawCode, $request);
        } catch (HttpException $e) {
            $status = $e->getStatusCode();
            $code = match ($status) {
                429 => 'portal_otp_locked',
                422 => $auth->grant->requireOtp ? 'portal_otp_invalid' : 'portal_operation_forbidden',
                410 => $this->portalService->grantFailure($auth->grant, checkMaxUses: true)['code'] ?? 'portal_expired',
                404 => 'portal_not_found',
                default => 'portal_otp_invalid',
            };

            return $this->portalErrorResponse($status, $code, $e->getMessage(), $e->getHeaders());
        }

        $response = response()->json([
            'ok' => true,
            'csrf_token' => $verified['csrf_token'],
            'session_expires_at' => $verified['session_expires_at'],
        ]);
        $response->headers->setCookie($verified['cookie']);

        return $this->attachSecurityHeaders($response);
    }

    public function logout(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: true,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'logout',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        if ($auth->session !== null) {
            $this->portalService->revokeSession($auth->session, $auth->config);
        }

        $response = response()->json(['ok' => true]);
        $response->headers->setCookie($this->portalService->makeExpiredSessionCookie($request));

        return $this->attachSecurityHeaders($response);
    }

    public function data(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'data',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $includeSchema = $this->shouldIncludeSchema($request);

        try {
            $payload = $this->buildPortalTablePayload(
                table: $table,
                config: $config,
                definition: $definition,
                context: $auth,
                portalConfig: $portalConfig,
                request: $request,
                rawToken: $rawToken,
                includeSchema: $includeSchema,
            );
        } catch (HttpException $e) {
            return $this->portalHttpExceptionResponse($e, $auth);
        } catch (InvalidRowKeyException) {
            return $this->portalErrorResponse(403, 'portal_operation_forbidden', (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
        }

        return $this->attachSecurityHeaders(response()->json($payload));
    }

    public function set(Request $request): Response
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: true,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'set',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $operation = $request->input('operation');

        if (! is_string($operation) || ! in_array($operation, self::ALLOWED_SET_OPERATIONS, true)) {
            return $this->portalErrorResponse(
                403,
                'portal_operation_forbidden',
                (string) trans('tabula::tabula.portal.errors.operation_forbidden'),
            );
        }

        $targetKey = null;

        if ($operation === 'component_interaction') {
            $columnKey = $request->input('column');

            if (! is_string($columnKey) || $columnKey === '' || ! $auth->allowsEditableColumn($columnKey)) {
                return $this->portalErrorResponse(
                    403,
                    'portal_column_forbidden',
                    (string) trans('tabula::tabula.portal.errors.column_forbidden'),
                );
            }

            if ($this->isColumnSensitive($table, $config, $request, $columnKey)) {
                return $this->portalErrorResponse(
                    403,
                    'portal_column_forbidden',
                    (string) trans('tabula::tabula.portal.errors.column_forbidden'),
                );
            }

            $rawRowKey = $request->input('row_key');

            if (is_string($rawRowKey) && $rawRowKey !== '') {
                $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rawRowKey, $auth, $portalConfig);

                if ($rowCheck instanceof JsonResponse) {
                    return $rowCheck;
                }

                $targetKey = $rawRowKey;
            }
        } elseif ($operation === 'batch_component_interaction') {
            $changes = $request->input('changes');

            if (! is_array($changes) || $changes === []) {
                return $this->portalErrorResponse(
                    422,
                    'portal_validation_failed',
                    (string) trans('tabula::tabula.errors.validation_failed'),
                );
            }

            foreach ($changes as $change) {
                if (! is_array($change)) {
                    return $this->portalErrorResponse(
                        422,
                        'portal_validation_failed',
                        (string) trans('tabula::tabula.errors.validation_failed'),
                    );
                }

                $columnKey = $change['column'] ?? null;

                if (! is_string($columnKey) || $columnKey === '' || ! $auth->allowsEditableColumn($columnKey) || $this->isColumnSensitive($table, $config, $request, $columnKey)) {
                    return $this->portalErrorResponse(
                        403,
                        'portal_column_forbidden',
                        (string) trans('tabula::tabula.portal.errors.column_forbidden'),
                    );
                }

                $rawRowKey = $change['row_key'] ?? null;

                if (is_string($rawRowKey) && $rawRowKey !== '') {
                    $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rawRowKey, $auth, $portalConfig);

                    if ($rowCheck instanceof JsonResponse) {
                        return $rowCheck;
                    }
                }
            }
        } else {
            $requiresCreate = $operation !== 'mark_comments_read';

            if ($requiresCreate && ! $auth->allowsCommentsCreate()) {
                return $this->portalErrorResponse(
                    403,
                    'portal_comment_forbidden',
                    (string) trans('tabula::tabula.portal.errors.comment_forbidden'),
                );
            }

            if (! $requiresCreate && ! $auth->allowsCommentsView() && ! $auth->allowsCommentsCreate()) {
                return $this->portalErrorResponse(
                    403,
                    'portal_comment_forbidden',
                    (string) trans('tabula::tabula.portal.errors.comment_forbidden'),
                );
            }

            // @mentions are strictly forbidden inside partner portals.
            foreach (['mentions', 'mention_ids'] as $mentionField) {
                if ($request->has($mentionField) && ! in_array($request->input($mentionField), [null, [], ''], true)) {
                    return $this->portalErrorResponse(
                        403,
                        'portal_comment_forbidden',
                        (string) trans('tabula::tabula.portal.errors.comment_forbidden'),
                    );
                }
            }

            $columnKey = $request->input('column_key');

            if (is_string($columnKey) && $columnKey !== '' && (! $auth->allowsColumn($columnKey) || $this->isColumnSensitive($table, $config, $request, $columnKey))) {
                return $this->portalErrorResponse(
                    403,
                    'portal_column_forbidden',
                    (string) trans('tabula::tabula.portal.errors.column_forbidden'),
                );
            }

            $rawRowKey = $request->input('row_key');

            if (is_string($rawRowKey) && $rawRowKey !== '') {
                $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rawRowKey, $auth, $portalConfig);

                if ($rowCheck instanceof JsonResponse) {
                    return $rowCheck;
                }

                $targetKey = $rawRowKey;
            }
        }

        $response = $this->setController->handleForTable($table, $request);
        $response = $this->sanitizePortalJsonResponse($response, $auth, $table, $config, $rawToken, $request);

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $this->dispatchPortalMutation($auth, $operation, $targetKey, null, $request);
        }

        return $this->attachSecurityHeaders($response);
    }

    public function action(Request $request): Response
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: true,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'action',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '' || ! $auth->allowsAction($actionKey)) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        if ($request->exists('select_all_matching') && ! in_array($request->input('select_all_matching'), [null, false, 0, '0', 'false', ''], true)) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        $rawScope = $request->input('scope');

        if ($rawScope !== null && ! is_string($rawScope)) {
            return $this->portalErrorResponse(
                422,
                'portal_validation_failed',
                (string) trans('tabula::tabula.errors.validation_failed'),
            );
        }

        $scope = is_string($rawScope) && trim($rawScope) !== '' ? strtolower(trim($rawScope)) : 'row';

        if ($scope === 'bulk' && ! $auth->allowsBulkActions()) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        $actionObj = ActionExecutor::resolveAction($table, $actionKey, $scope, $request);

        if ($actionObj instanceof MergeRecordsAction || $actionObj instanceof ArtisanAction) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        if ($actionObj instanceof BulkAction && ! $auth->allowsBulkActions()) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        $targetKey = null;
        $rawRowKey = $request->input('row_key');

        if (is_string($rawRowKey) && $rawRowKey !== '') {
            $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rawRowKey, $auth, $portalConfig);

            if ($rowCheck instanceof JsonResponse) {
                return $rowCheck;
            }

            $targetKey = $rawRowKey;
        }

        $rawKeys = $request->input('keys');

        if (is_array($rawKeys)) {
            foreach ($rawKeys as $candidateKey) {
                if (is_string($candidateKey) && $candidateKey !== '') {
                    $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $candidateKey, $auth, $portalConfig);

                    if ($rowCheck instanceof JsonResponse) {
                        return $rowCheck;
                    }
                }
            }
        }

        $response = $this->actionController->handleStoreForTable($table, $request);
        $response = $this->sanitizePortalJsonResponse($response, $auth, $table, $config, $rawToken, $request);

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $this->dispatchPortalMutation($auth, 'action', $targetKey, $actionKey, $request);
        }

        return $this->attachSecurityHeaders($response);
    }

    public function actionModal(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'action.modal',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        $actionKey = (string) $request->route('action', '');

        if ($actionKey === '' || ! $auth->allowsAction($actionKey)) {
            return $this->portalErrorResponse(
                403,
                'portal_action_forbidden',
                (string) trans('tabula::tabula.portal.errors.action_forbidden'),
            );
        }

        $rowKey = $request->query('row_key');

        if (is_string($rowKey) && $rowKey !== '') {
            $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rowKey, $auth, $portalConfig);

            if ($rowCheck instanceof JsonResponse) {
                return $rowCheck;
            }
        }

        return $this->attachSecurityHeaders($this->actionController->handleModalPropsForTable($table, $request));
    }

    public function comments(Request $request): JsonResponse
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: false,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'comments.index',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null || ! $auth->allowsCommentsView()) {
            return $this->portalErrorResponse(
                403,
                'portal_comment_forbidden',
                (string) trans('tabula::tabula.portal.errors.comment_forbidden'),
            );
        }

        $columnKey = $request->query('column_key');

        if (is_string($columnKey) && $columnKey !== '' && (! $auth->allowsColumn($columnKey) || $this->isColumnSensitive($table, $config, $request, $columnKey))) {
            return $this->portalErrorResponse(
                403,
                'portal_column_forbidden',
                (string) trans('tabula::tabula.portal.errors.column_forbidden'),
            );
        }

        $rowKey = (string) $request->route('rowKey', '');

        if ($rowKey !== '') {
            $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rowKey, $auth, $portalConfig);

            if ($rowCheck instanceof JsonResponse) {
                return $rowCheck;
            }
        }

        return $this->attachSecurityHeaders($this->commentsController->handleIndexForTable($table, $request));
    }

    public function attachments(Request $request): Response
    {
        return $this->handleAttachmentEndpoint($request, 'view', 'attachment.index', verifyCsrf: false, callback: fn (AbstractTable $table): Response => $this->attachmentController->handleIndexForTable($table, $request));
    }

    public function attachmentUpload(Request $request): Response
    {
        return $this->handleAttachmentEndpoint($request, 'upload', 'attachment.upload', verifyCsrf: true, callback: fn (AbstractTable $table): Response => $this->attachmentController->handleUploadForTable($table, $request), mutationType: 'attachment_upload');
    }

    public function attachmentPreview(Request $request): Response
    {
        return $this->handleAttachmentEndpoint($request, 'view', 'attachment.preview', verifyCsrf: false, callback: fn (AbstractTable $table): Response => $this->attachmentController->handlePreviewForTable($table, $request));
    }

    public function attachmentDownload(Request $request): Response
    {
        return $this->handleAttachmentEndpoint($request, 'view', 'attachment.download', verifyCsrf: false, callback: fn (AbstractTable $table): Response => $this->attachmentController->handleDownloadForTable($table, $request));
    }

    public function attachmentDelete(Request $request): Response
    {
        return $this->handleAttachmentEndpoint($request, 'delete', 'attachment.delete', verifyCsrf: true, callback: fn (AbstractTable $table): Response => $this->attachmentController->handleDeleteForTable($table, $request), mutationType: 'attachment_delete');
    }

    public function export(Request $request): Response
    {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: true,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: 'export',
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;

        if ($portalConfig === null || ! $auth->allowsExports()) {
            return $this->portalErrorResponse(
                403,
                'portal_export_forbidden',
                (string) trans('tabula::tabula.portal.errors.export_forbidden'),
            );
        }

        $validated = $request->validate([
            'format' => ['required', 'string', 'max:16'],
            'scope' => ['nullable', 'string', 'in:filtered,selected,page'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string', 'max:128'],
            'keys' => ['nullable', 'array'],
            'keys.*' => ['string'],
            'excluded_keys' => ['nullable', 'array'],
            'excluded_keys.*' => ['string'],
            'pdf_paper' => ['nullable', 'string', Rule::in(PdfBrandConfig::PAPERS)],
            'pdf_orientation' => ['nullable', 'string', Rule::in(PdfBrandConfig::ORIENTATIONS)],
            'query' => ['nullable', 'array'],
        ]);

        $format = strtolower(trim((string) $validated['format']));

        if (! $auth->allowsExports($format)) {
            return $this->portalErrorResponse(
                403,
                'portal_export_forbidden',
                (string) trans('tabula::tabula.portal.errors.export_forbidden'),
            );
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $requestedColumns = isset($validated['columns']) && is_array($validated['columns'])
            ? array_values(array_map('strval', $validated['columns']))
            : [];

        foreach ($requestedColumns as $colKey) {
            if (! $auth->allowsColumn($colKey) || $this->isColumnSensitive($table, $config, $request, $colKey)) {
                return $this->portalErrorResponse(
                    403,
                    'portal_column_forbidden',
                    (string) trans('tabula::tabula.portal.errors.column_forbidden'),
                );
            }
        }

        $permittedColumns = [];
        $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        foreach ($builder->columns() as $col) {
            $colKey = $col->getKey();

            if (! $col->isVisible($request) || ! $col->isExportable()) {
                continue;
            }

            if ($col->isSensitive()
                || $col->getComponent() instanceof MaskedTextCell
                || isset($sensitiveTargets['keys'][$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $sensitiveTargets['attributes'])
                || TableQueryEngine::matchesSensitiveTarget($col->getJsonPath(), $sensitiveTargets['attributes'])) {
                continue;
            }

            if (! $auth->allowsColumn($colKey)) {
                continue;
            }

            if ($requestedColumns !== [] && ! in_array($colKey, $requestedColumns, true)) {
                continue;
            }

            $permittedColumns[] = $col;
        }

        if ($permittedColumns === []) {
            return $this->portalErrorResponse(
                403,
                'portal_column_forbidden',
                (string) trans('tabula::tabula.portal.errors.column_forbidden'),
            );
        }

        $rawIds = [];

        foreach ($validated['keys'] ?? [] as $rowKeyToken) {
            try {
                $rawIds[] = $this->decodeRowKey($table, $config, $request, (string) $rowKeyToken);
            } catch (InvalidRowKeyException) {
                return $this->portalErrorResponse(403, 'portal_operation_forbidden', (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
            }
        }
        $rawIds = array_values(array_unique($rawIds));

        $excludedIds = [];

        foreach ($validated['excluded_keys'] ?? [] as $rowKeyToken) {
            try {
                $excludedIds[] = $this->decodeRowKey($table, $config, $request, (string) $rowKeyToken);
            } catch (InvalidRowKeyException) {
                return $this->portalErrorResponse(403, 'portal_operation_forbidden', (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
            }
        }
        $excludedIds = array_values(array_unique($excludedIds));

        $queryInput = is_array($validated['query'] ?? null) ? $validated['query'] : [];
        $rawQueryFilters = is_array($queryInput['filters'] ?? null) ? $queryInput['filters'] : [];

        if ($rawQueryFilters !== []) {
            try {
                $this->scopeEnforcer->assertScopeFiltersUnmodified($rawQueryFilters, $auth->grant, $portalConfig);
            } catch (HttpException $e) {
                return $this->portalHttpExceptionResponse($e, $auth);
            }
        }

        $state = $this->validator->validateQueryStateArray($table, $config, $queryInput, $request);

        try {
            $this->assertPortalQueryAllowed($table, $config, $builder, $state, $auth, $portalConfig, $request);
        } catch (HttpException $e) {
            return $this->portalHttpExceptionResponse($e, $auth);
        }

        $exportConfig = $table->export() ?? ExportConfig::make()->formats($auth->grant->allowedExportFormats);
        $pdfBrand = $format === 'pdf'
            ? ($exportConfig->resolvePdfBrandConfig($request) ?? PdfBrandConfig::fromConfig())
            : null;
        $pdfPaper = null;
        $pdfOrientation = null;

        if ($pdfBrand !== null && $pdfBrand->allowsOrientationSelection()) {
            $pdfPaper = isset($validated['pdf_paper']) && is_string($validated['pdf_paper']) && $validated['pdf_paper'] !== ''
                ? strtolower(trim($validated['pdf_paper']))
                : null;
            $pdfOrientation = isset($validated['pdf_orientation']) && is_string($validated['pdf_orientation']) && $validated['pdf_orientation'] !== ''
                ? strtolower(trim($validated['pdf_orientation']))
                : null;
        }

        $scope = (string) ($validated['scope'] ?? 'filtered');
        $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);
        $redactionPlan = null;
        $redactionProfile = null;

        if ($exportConfig->getGovernance() !== null) {
            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $c): bool => $c->isVisible($request),
            ));
            $evaluator = new ExportGovernanceEvaluator;
            $redactionProfile = $evaluator->resolveActiveProfile($exportConfig->getGovernance(), $request);
            $redactionPlan = $evaluator->resolveRedactionPlan(
                $visibleColumns,
                array_map(static fn (Column $c): string => $c->getKey(), $permittedColumns),
                $exportConfig->getGovernance(),
                $request,
                $builder->columns(),
            );
        }

        $filename = $exportConfig->resolveFilename($request, $table->name().'-portal');
        $maxRows = $exportConfig->getMaxRows();

        if ($format === 'pdf') {
            $hardPdfMax = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
            $pdfMax = min(
                $pdfBrand?->getMaxRows() ?? ContainerConfig::int('tabula.exports.drivers.pdf.max_rows', 5000, min: 1),
                $hardPdfMax,
            );
            $maxRows = min($maxRows, $pdfMax);
        }

        $customDataSource = $table->dataSource();

        if ($customDataSource !== null) {
            if ($portalConfig->getApplyScopeUsing() === null && $portalConfig->getMatchesRowUsing() === null) {
                return $this->portalErrorResponse(422, 'portal_scope_immutable', (string) trans('tabula::tabula.portal.errors.scope_immutable'));
            }

            $headers = array_values(array_map(static fn (Column $c): string => $c->getLabel(), $permittedColumns));
            $rows = [];
            $excludedSet = array_flip(array_map('strval', $excludedIds));
            $selectedSet = $scope === 'selected' ? array_flip(array_map('strval', $rawIds)) : null;

            foreach ($customDataSource->cursor($queryContext) as $row) {
                if (! $this->scopeEnforcer->rowMatchesScope($row, $auth->grant, $portalConfig)) {
                    continue;
                }

                $rowId = (string) (data_get($row, $config->getRowKey()) ?? '');

                if ($selectedSet !== null && ! isset($selectedSet[$rowId])) {
                    continue;
                }

                if ($rowId !== '' && isset($excludedSet[$rowId])) {
                    continue;
                }

                $rows[] = ExportRunner::extractRow($row, $permittedColumns, $request, $redactionPlan, $redactionProfile, $table, $config);

                if (count($rows) > $maxRows) {
                    return $this->portalErrorResponse(
                        422,
                        $format === 'pdf' ? 'pdf_max_rows_exceeded' : 'portal_validation_failed',
                        $format === 'pdf'
                            ? (string) trans('tabula::tabula.errors.pdf_max_rows_exceeded', ['count' => count($rows), 'max' => $maxRows])
                            : "Export rows exceed maximum allowed ({$maxRows}).",
                    );
                }
            }

            $driverOptions = [
                'sanitize_formulas' => $exportConfig->shouldSanitizeFormulas(),
                'watermark' => $exportConfig->resolveWatermark($request),
            ];

            if ($format === 'pdf') {
                $driverOptions['pdf_brand'] = $pdfBrand;
                $driverOptions['max_rows'] = $maxRows;

                if ($pdfPaper !== null) {
                    $driverOptions['pdf_paper'] = $pdfPaper;
                }

                if ($pdfOrientation !== null) {
                    $driverOptions['pdf_orientation'] = $pdfOrientation;
                }
            }

            $driver = $this->exportManager->driver($format, $driverOptions);

            return $this->attachSecurityHeaders($driver->stream($filename, $headers, $rows));
        }

        $query = ExportRunner::buildEloquentExportQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $this->engine,
            exportColumns: $permittedColumns,
            scope: $scope,
            rawIds: $rawIds,
            excludedIds: $excludedIds,
            childSheets: [],
            request: $request,
        );

        $this->scopeEnforcer->applyToQuery($query, $auth->grant, $portalConfig, $request);

        $cachedPageModels = null;
        $actualCount = ExportRunner::countRows(
            query: $query,
            scope: $scope,
            page: $state->page,
            perPage: $state->perPage,
            cachedPageModels: $cachedPageModels,
            paginationMode: $config->getPaginationMode(),
            preloadPage: $scope === 'page',
        );

        if ($actualCount > $maxRows) {
            return $this->portalErrorResponse(
                422,
                $format === 'pdf' ? 'pdf_max_rows_exceeded' : 'portal_validation_failed',
                $format === 'pdf'
                    ? (string) trans('tabula::tabula.errors.pdf_max_rows_exceeded', ['count' => $actualCount, 'max' => $maxRows])
                    : "Export rows ({$actualCount}) exceed maximum allowed ({$maxRows}).",
            );
        }

        $prepared = ExportRunner::prepareWorkbookExport(
            table: $table,
            config: $config,
            exportConfig: $exportConfig,
            queryContext: $queryContext,
            exportColumns: $permittedColumns,
            request: $request,
            format: $format,
            scope: $scope,
            rawIds: $rawIds,
            excludedIds: $excludedIds,
            query: $query,
            preloadedPageModels: $cachedPageModels,
            chunkSize: $exportConfig->getChunkSize(),
            requestedLayout: null,
            metadataHeader: [],
            watermark: $exportConfig->resolveWatermark($request),
            password: null,
            sanitizeFormulas: $exportConfig->shouldSanitizeFormulas(),
            redactionPlan: $redactionPlan,
            redactionProfile: $redactionProfile,
            builder: $builder,
            pdfPaper: $pdfPaper,
            pdfOrientation: $pdfOrientation,
        );

        $spools = $prepared['spools'];

        try {
            $driver = $this->exportManager->driver($format, $prepared['driver_options']);
            $innerResponse = $driver->stream($filename, $prepared['headers'], $prepared['rows']);
        } catch (Throwable $e) {
            foreach ($spools as $spool) {
                $spool->cleanup();
            }

            throw $e;
        }

        if ($spools === []) {
            return $this->attachSecurityHeaders($innerResponse);
        }

        $wrappedHeaders = array_merge($innerResponse->headers->all(), self::SECURITY_HEADERS);

        return new StreamedResponse(static function () use ($innerResponse, $spools): void {
            try {
                $innerResponse->sendContent();
            } finally {
                foreach ($spools as $spool) {
                    $spool->cleanup();
                }
            }
        }, $innerResponse->getStatusCode(), $wrappedHeaders);
    }

    /**
     * @param  'view'|'upload'|'delete'  $capability
     * @param  Closure(AbstractTable<mixed>): Response  $callback
     */
    private function handleAttachmentEndpoint(
        Request $request,
        string $capability,
        string $endpoint,
        bool $verifyCsrf,
        Closure $callback,
        ?string $mutationType = null,
    ): Response {
        $resolved = $this->resolvePortalTable($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        ['definition' => $definition, 'table' => $table, 'config' => $config, 'token' => $rawToken] = $resolved;

        $auth = $this->guard->check(
            request: $request,
            table: $table,
            config: $config,
            rawToken: $rawToken,
            requireSession: true,
            verifyCsrf: $verifyCsrf,
            routeNamePrefix: $definition->routeNamePrefix,
            endpoint: $endpoint,
        );

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $portalConfig = $auth->config;
        $allowed = match ($capability) {
            'upload' => $auth->allowsAttachmentsUpload(),
            'delete' => $auth->allowsAttachmentsDelete(),
            default => $auth->allowsAttachmentsView(),
        };

        if ($portalConfig === null || ! $allowed) {
            return $this->portalErrorResponse(
                403,
                'portal_attachment_forbidden',
                (string) trans('tabula::tabula.portal.errors.attachment_forbidden'),
            );
        }

        $columnKey = (string) $request->route('column', '');

        if ($columnKey === '' || ! $auth->allowsColumn($columnKey) || $this->isColumnSensitive($table, $config, $request, $columnKey)) {
            return $this->portalErrorResponse(
                403,
                'portal_column_forbidden',
                (string) trans('tabula::tabula.portal.errors.column_forbidden'),
            );
        }

        $rowKey = (string) $request->route('rowKey', '');

        if ($rowKey !== '') {
            $rowCheck = $this->assertPortalRowKeyInScope($table, $config, $request, $rowKey, $auth, $portalConfig);

            if ($rowCheck instanceof JsonResponse) {
                return $rowCheck;
            }
        }

        $response = $callback($table);
        $response = $this->sanitizePortalJsonResponse($response, $auth, $table, $config, $rawToken, $request);

        if ($mutationType !== null && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $this->dispatchPortalMutation($auth, $mutationType, $rowKey !== '' ? $rowKey : null, $columnKey, $request);
        }

        return $this->attachSecurityHeaders($response);
    }

    /**
     * @return JsonResponse|array{definition: TableRouteDefinition, table: AbstractTable<mixed>, config: TableConfig, token: string}
     */
    private function resolvePortalTable(Request $request): JsonResponse|array
    {
        // Clear host user identity before any resolution to guarantee zero admin privilege bleed.
        $request->setUserResolver(static fn () => null);

        $rawToken = (string) $request->route('portalToken', '');

        if ($rawToken === '') {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        try {
            [$definition, $table] = $this->registry->resolveAuthorizedTable($request, authorize: false);
        } catch (HttpException) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.portal.errors.not_found'));
        }

        return [
            'definition' => $definition,
            'table' => $table,
            'config' => $table->resolveConfig(),
            'token' => $rawToken,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function buildPortalTablePayload(
        AbstractTable $table,
        TableConfig $config,
        TableRouteDefinition $definition,
        PartnerPortalContext $context,
        PartnerPortalConfig $portalConfig,
        Request $request,
        #[SensitiveParameter]
        string $rawToken,
        bool $includeSchema,
        ?TableBuilder $builder = null,
        ?TableQueryState $state = null,
    ): array {
        $builder ??= TableBuilder::resolve($table, $config, $request);

        if ($state === null) {
            $rawFilters = $this->extractRawPortalFilters($config, $request);

            // Enforce immutable portal scope before validation so tampered/unknown scope filters return 422 portal_scope_immutable.
            if ($rawFilters !== []) {
                $this->scopeEnforcer->assertScopeFiltersUnmodified($rawFilters, $context->grant, $portalConfig);
            }

            $state = $this->validator->validate($table, $config, $request, isWebPageVisit: false);

            $this->assertPortalQueryAllowed($table, $config, $builder, $state, $context, $portalConfig, $request);
        }

        $execution = $this->engine->execute($table, $config, $state, $request, ['endpoint' => 'portal']);
        $portalEndpoints = $this->buildPortalEndpoints($table, $config, $context, $rawToken);
        $payload = $this->serializer->serialize($table, $config, $state, $execution, $request, $includeSchema);

        return $this->serializer->stripPayloadForPartnerPortal(
            $payload,
            $context->grant,
            $portalConfig,
            $request,
            $portalEndpoints,
            $builder,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function extractRawPortalFilters(TableConfig $config, Request $request): array
    {
        $prefix = $config->getUrlParamPrefix();
        $source = null;

        if ($prefix !== null && $prefix !== '') {
            $scoped = $request->query($prefix);

            if (is_array($scoped)) {
                $source = $scoped;
            }
        }

        if ($source === null) {
            $source = $request->query();
        }

        $filters = $source['filters'] ?? null;

        if (! is_array($filters)) {
            return [];
        }

        $normalized = [];

        foreach ($filters as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function assertPortalQueryAllowed(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        PartnerPortalContext $context,
        PartnerPortalConfig $portalConfig,
        Request $request,
    ): void {
        $this->scopeEnforcer->assertScopeFiltersUnmodified($state->filters, $context->grant, $portalConfig);

        if ($state->filterPresets !== []) {
            throw new HttpException(403, (string) trans('tabula::tabula.portal.errors.operation_forbidden'));
        }

        foreach ($state->sort as $sortClause) {
            if (! $context->allowsColumn($sortClause->column) || $this->isColumnSensitive($table, $config, $request, $sortClause->column)) {
                throw new HttpException(403, (string) trans('tabula::tabula.portal.errors.column_forbidden'));
            }
        }

        if ($state->tab !== null && $state->tab !== '') {
            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() !== $state->tab) {
                    continue;
                }

                $matchCol = $tab->getMatchColumn();

                if ($matchCol !== null) {
                    if ($portalConfig->hasScopeKey($matchCol) || in_array($matchCol, $portalConfig->getScopeColumns(), true)) {
                        throw new HttpException(422, (string) trans('tabula::tabula.portal.errors.scope_immutable'));
                    }

                    if (! $context->allowsColumn($matchCol) || $this->isColumnSensitive($table, $config, $request, $matchCol)) {
                        throw new HttpException(403, (string) trans('tabula::tabula.portal.errors.column_forbidden'));
                    }
                }

                break;
            }
        }

        if ($state->groupBy !== null && $state->groupBy !== '') {
            $groupsByKey = [];

            foreach ($builder->groupByOptions() as $group) {
                if ($group instanceof RowGroup) {
                    $groupsByKey[$group->getKey()] = $group;
                }
            }

            foreach (array_filter(array_map('trim', explode(',', $state->groupBy))) as $groupKey) {
                $group = $groupsByKey[$groupKey] ?? null;
                $targetCol = $group?->getColumn() ?? $groupKey;

                if (! $context->allowsColumn($targetCol) || $this->isColumnSensitive($table, $config, $request, $targetCol)) {
                    throw new HttpException(403, (string) trans('tabula::tabula.portal.errors.column_forbidden'));
                }
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function assertPortalRowKeyInScope(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $encodedRowKey,
        PartnerPortalContext $context,
        PartnerPortalConfig $portalConfig,
    ): ?JsonResponse {
        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->portalErrorResponse(
                403,
                'portal_operation_forbidden',
                (string) trans('tabula::tabula.portal.errors.operation_forbidden'),
            );
        }

        $row = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'portal');

        if ($row === null || ! $this->scopeEnforcer->rowMatchesScope($row, $context->grant, $portalConfig)) {
            return $this->portalErrorResponse(404, 'portal_not_found', (string) trans('tabula::tabula.errors.not_found'));
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, string|null>
     */
    private function buildPortalEndpoints(
        AbstractTable $table,
        TableConfig $config,
        PartnerPortalContext $context,
        #[SensitiveParameter]
        string $rawToken,
    ): array {
        $hasEditable = array_values(array_intersect(
            $context->grant->allowedEditableColumns,
            $context->config?->getAllowedEditableColumns() ?? [],
        )) !== [];
        $hasActions = array_values(array_intersect(
            $context->grant->allowedActions,
            $context->config?->getAllowedActions() ?? [],
        )) !== [];
        $hasSet = $hasEditable || $context->allowsCommentsCreate() || $context->allowsCommentsView();

        return [
            'page' => null,
            'get' => $this->registry->buildPortalEndpointUrl($table, $config, 'portal.get', $rawToken) ?? '',
            'set' => $hasSet ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.set', $rawToken) : null,
            'action' => $hasActions ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.action', $rawToken) : null,
            'action_modal' => $hasActions ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.action.modal', $rawToken) : null,
            'action_status' => null,
            'export' => $context->allowsExports() ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.export', $rawToken) : null,
            'import_template' => null,
            'import_preview' => null,
            'import' => null,
            'filter_options' => null,
            'row_details' => null,
            'comments' => $context->allowsCommentsView() ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.comments.index', $rawToken) : null,
            'comment_mentions' => null,
            'scoped' => null,
            'attachments' => $context->allowsAttachmentsView() ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.attachment.index', $rawToken) : null,
            'attachments_upload' => $context->allowsAttachmentsUpload() ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.attachment.upload', $rawToken) : null,
            'attachments_delete' => $context->allowsAttachmentsDelete() ? $this->registry->buildPortalEndpointUrl($table, $config, 'portal.attachment.delete', $rawToken) : null,
            'portal_logout' => $this->registry->buildPortalEndpointUrl($table, $config, 'portal.logout', $rawToken),
        ];
    }

    /**
     * Defense-in-depth sanitizer stripping disallowed columns, internal fields, and undo tokens from portal JSON responses.
     *
     * @param  AbstractTable<mixed>  $table
     */
    private function sanitizePortalJsonResponse(
        Response $response,
        PartnerPortalContext $context,
        AbstractTable $table,
        TableConfig $config,
        #[SensitiveParameter]
        string $rawToken,
        Request $request,
    ): Response {
        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = $response->getData(true);

        if (! is_array($payload)) {
            return $response;
        }

        $hasRowData = array_key_exists('row', $payload)
            || array_key_exists('updated_rows', $payload)
            || array_key_exists('affected_rows', $payload)
            || array_key_exists('conflicts', $payload)
            || array_key_exists('undo', $payload);

        if (! $hasRowData) {
            return $response;
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $portalAttBase = null;

        if ($context->allowsAttachmentsView()) {
            $attUrl = $this->registry->buildPortalEndpointUrl($table, $config, 'portal.attachment.index', $rawToken);

            if (is_string($attUrl) && $attUrl !== '') {
                $portalAttBase = strstr($attUrl, '/{', true) ?: $attUrl;
            }
        }

        if (array_key_exists('undo', $payload)) {
            $payload['undo'] = null;
        }

        if (array_key_exists('affected_rows', $payload)) {
            unset($payload['affected_rows']);
        }

        if (is_array($payload['row'] ?? null)) {
            $payload['row'] = TablePayloadSerializer::sanitizeRowForPartnerPortal(
                row: $payload['row'],
                portal: $context,
                portalAttBase: $portalAttBase,
                builder: $builder,
            );
        }

        if (is_array($payload['updated_rows'] ?? null)) {
            $payload['updated_rows'] = array_values(array_map(
                static fn (mixed $item): mixed => is_array($item)
                    ? TablePayloadSerializer::sanitizeRowForPartnerPortal(
                        row: $item,
                        portal: $context,
                        portalAttBase: $portalAttBase,
                        builder: $builder,
                    )
                    : $item,
                $payload['updated_rows'],
            ));
        }

        if (is_array($payload['conflicts'] ?? null)) {
            foreach ($payload['conflicts'] as $idx => $conflict) {
                if (is_array($conflict) && is_array($conflict['row'] ?? null)) {
                    $payload['conflicts'][$idx]['row'] = TablePayloadSerializer::sanitizeRowForPartnerPortal(
                        row: $conflict['row'],
                        portal: $context,
                        portalAttBase: $portalAttBase,
                        builder: $builder,
                    );
                }
            }
        }

        $response->setData($payload);

        return $response;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $bootstrap
     */
    private function renderBootstrapResponse(
        Request $request,
        TableRouteDefinition $definition,
        AbstractTable $table,
        TableConfig $config,
        #[SensitiveParameter]
        string $rawToken,
        array $bootstrap,
        ?Cookie $cookie,
    ): Response {
        $definitionVars = get_object_vars($definition);
        $hasPortalPage = (bool) ($definitionVars['hasPortalPage'] ?? false);
        $portalComponent = $definitionVars['portalInertiaComponent'] ?? null;

        if (! $request->expectsJson()
            && ! $request->ajax()
            && $hasPortalPage
            && is_string($portalComponent)
            && $portalComponent !== ''
        ) {
            $propKey = is_string($definitionVars['portalInertiaPropKey'] ?? null) && $definitionVars['portalInertiaPropKey'] !== ''
                ? $definitionVars['portalInertiaPropKey']
                : 'portalBootstrap';
            $extraProps = ($definitionVars['portalPageProps'] ?? null) instanceof Closure
                ? $this->evaluatePageProps($definitionVars['portalPageProps'], $request, $table)
                : [];
            $showUrl = $this->registry->buildPortalEndpointUrl($table, $config, 'portal.show', $rawToken) ?? $request->fullUrl();

            $response = Inertia::render($portalComponent, [
                ...$extraProps,
                $propKey => $bootstrap,
                'bootstrapUrl' => $showUrl,
                'initialBootstrap' => $bootstrap,
            ])->toResponse($request);
        } else {
            $response = response()->json($bootstrap);
        }

        if ($cookie !== null) {
            $response->headers->setCookie($cookie);
        }

        return $this->attachSecurityHeaders($response);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function evaluatePageProps(Closure $callback, Request $request, AbstractTable $table): array
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            $result = $callback();
        } else {
            $firstType = $params[0]->getType();

            if (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class) {
                $result = $callback($request);
            } else {
                $result = Container::getInstance()->call($callback, [
                    'request' => $request,
                    'table' => $table,
                ]);
            }
        }

        return is_array($result) ? $result : [];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function isColumnSensitive(AbstractTable $table, TableConfig $config, Request $request, string $columnKey): bool
    {
        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        if (isset($targets['keys'][$columnKey]) || TableQueryEngine::matchesSensitiveTarget($columnKey, $targets['attributes'])) {
            return true;
        }

        foreach ($builder->columns() as $col) {
            if ($col->getKey() === $columnKey) {
                return $col->isSensitive()
                    || $col->getComponent() instanceof MaskedTextCell
                    || TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])
                    || TableQueryEngine::matchesSensitiveTarget($col->getJsonPath(), $targets['attributes']);
            }
        }

        return false;
    }

    private function shouldIncludeSchema(Request $request): bool
    {
        if ($request->query->has('include')) {
            return TableQueryEngine::shouldIncludeSection($request, 'schema', default: true);
        }

        $legacyFlag = $request->query('include_schema');

        return $legacyFlag !== '0' && $legacyFlag !== 'false';
    }

    private function dispatchPortalMutation(
        PartnerPortalContext $context,
        string $mutationType,
        ?string $targetKey,
        ?string $summary,
        Request $request,
    ): void {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $this->dispatchEvent(new TablePortalMutated(
            tableClass: $context->grant->tableClass,
            tableName: $context->grant->tableName,
            grantId: $context->grant->id,
            sessionId: $context->session?->id ?? 'anonymous',
            mutationType: $mutationType,
            targetKey: $targetKey,
            summary: $summary,
            ip: $request->ip(),
        ));
    }

    private function portalHttpExceptionResponse(HttpException $e, PartnerPortalContext $context): JsonResponse
    {
        $status = $e->getStatusCode();
        $code = match ($status) {
            403 => $e->getMessage() === (string) trans('tabula::tabula.portal.errors.operation_forbidden')
                ? 'portal_operation_forbidden'
                : 'portal_column_forbidden',
            404 => 'portal_not_found',
            410 => $this->portalService->grantFailure($context->grant, checkMaxUses: false)['code'] ?? 'portal_expired',
            422 => 'portal_scope_immutable',
            default => 'portal_operation_forbidden',
        };

        return $this->portalErrorResponse($status, $code, $e->getMessage(), $e->getHeaders());
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function portalErrorResponse(int $status, string $code, string $message, array $extraHeaders = []): JsonResponse
    {
        return response()->json(
            [
                'message' => $message,
                'code' => $code,
            ],
            $status,
            array_merge(self::SECURITY_HEADERS, $extraHeaders),
        );
    }

    private function attachSecurityHeaders(Response $response): Response
    {
        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }
}
