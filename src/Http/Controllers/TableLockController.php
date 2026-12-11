<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;

/**
 * Signed, CSRF-safe beacon endpoint releasing soft row locks on page unload (navigator.sendBeacon).
 */
final class TableLockController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly RowLockManager $locks,
    ) {}

    public function release(Request $request): Response|Responsable
    {
        if (! URL::hasValidSignature($request, false) && ! URL::hasValidSignature($request, true)) {
            return $this->unauthorizedResponse($request, 'lock or unlock rows');
        }

        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleReleaseForTable($table, $request),
            checkContract: false,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleReleaseForTable(AbstractTable $table, Request $request): JsonResponse
    {
        if (! URL::hasValidSignature($request, false) && ! URL::hasValidSignature($request, true)) {
            return $this->unauthorizedResponse($request, 'lock or unlock rows');
        }

        if ($request->user() === null) {
            return $this->unauthorizedResponse($request, 'lock or unlock rows');
        }

        $config = $table->resolveConfig();

        if (! $config->usesLockOnEdit()) {
            return response()->json(['ok' => true, 'released' => false]);
        }

        $rowKey = $request->input('row_key') ?? $request->query('row_key');

        if (! is_string($rowKey) || $rowKey === '') {
            return response()->json(['ok' => false, 'released' => false], 422);
        }

        try {
            $rawId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $released = $this->locks->release($table->name(), $rawId, $request);

        return response()->json([
            'ok' => true,
            'released' => $released,
        ]);
    }
}
