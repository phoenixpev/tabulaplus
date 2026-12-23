<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalService;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;

/**
 * Handles authorized host-admin CRUD for scoped partner portal grants (/portals).
 */
final class TablePortalAdminController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly PartnerPortalService $portalService,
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
            fn (AbstractTable $table): JsonResponse => $this->handleStoreForTable($table, $request),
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
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizePartnerPortalManage($portalConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'manage partner portals');
        }

        $now = CarbonImmutable::now('UTC');
        $grants = $this->portalService->listGrants($table, $config, $request);

        return response()->json([
            'portals' => array_values(array_map(
                static fn (PartnerPortalGrantRecord $grant): array => $grant->toSummaryArray($now),
                $grants,
            )),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizePartnerPortalManage($portalConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'create partner portals');
        }

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:160'],
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'scope_values' => ['required', 'array'],
            'allowed_columns' => ['nullable', 'array'],
            'allowed_columns.*' => ['string', 'max:128'],
            'allowed_editable_columns' => ['nullable', 'array'],
            'allowed_editable_columns.*' => ['string', 'max:128'],
            'allowed_actions' => ['nullable', 'array'],
            'allowed_actions.*' => ['string', 'max:128'],
            'allow_attachments_view' => ['nullable', 'boolean'],
            'allow_attachments_upload' => ['nullable', 'boolean'],
            'allow_attachments_delete' => ['nullable', 'boolean'],
            'allow_comments_view' => ['nullable', 'boolean'],
            'allow_comments_create' => ['nullable', 'boolean'],
            'allow_exports' => ['nullable', 'boolean'],
            'allowed_export_formats' => ['nullable', 'array'],
            'allowed_export_formats.*' => ['string', 'max:16'],
            'require_otp' => ['nullable', 'boolean'],
            'ttl_days' => ['nullable', 'integer', 'min:1'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'metadata' => ['nullable', 'array'],
        ]);

        $options = [];

        if (array_key_exists('recipient_email', $validated)) {
            $options['recipient_email'] = $validated['recipient_email'];
        }

        foreach (['allowed_columns', 'allowed_editable_columns', 'allowed_actions', 'allowed_export_formats'] as $listKey) {
            if (array_key_exists($listKey, $validated) && is_array($validated[$listKey])) {
                $options[$listKey] = array_values(array_map('strval', $validated[$listKey]));
            }
        }

        foreach ([
            'allow_attachments_view',
            'allow_attachments_upload',
            'allow_attachments_delete',
            'allow_comments_view',
            'allow_comments_create',
            'allow_exports',
        ] as $flagKey) {
            if (array_key_exists($flagKey, $validated) && $validated[$flagKey] !== null) {
                $options[$flagKey] = (bool) $validated[$flagKey];
            }
        }

        if (array_key_exists('require_otp', $validated) && $validated['require_otp'] !== null) {
            $options['require_otp'] = (bool) $validated['require_otp'];
        }

        foreach (['ttl_days', 'max_uses', 'rate_limit_per_minute'] as $intKey) {
            if (array_key_exists($intKey, $validated) && $validated[$intKey] !== null) {
                $options[$intKey] = (int) $validated[$intKey];
            }
        }

        if (array_key_exists('metadata', $validated) && is_array($validated['metadata'])) {
            $options['metadata'] = $validated['metadata'];
        }

        try {
            $created = $this->portalService->createGrant(
                table: $table,
                config: $config,
                scopeValues: $validated['scope_values'],
                label: (string) $validated['label'],
                options: $options,
                request: $request,
            );
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'create partner portals', $e);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'portal' => [$e->getMessage()],
            ]);
        }

        return response()->json([
            'portal' => $created['grant']->toSummaryArray(),
            'portal_url' => $created['url'],
        ], 201, [
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDestroyForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $portalConfig = $config->getPartnerPortalConfig();

        if ($portalConfig === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizePartnerPortalManage($portalConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'revoke partner portals');
        }

        $portalId = (string) $request->route('portalId', '');

        if ($portalId === '') {
            return $this->notFoundResponse();
        }

        $revoked = $this->portalService->revokeGrant($table, $config, $portalId, $request);

        if ($revoked === null) {
            return $this->notFoundResponse();
        }

        return response()->json([
            'ok' => true,
            'id' => $revoked['id'],
            'revoked_at' => $revoked['revoked_at'],
            'revoked_sessions_count' => $revoked['revoked_sessions_count'],
        ]);
    }
}
