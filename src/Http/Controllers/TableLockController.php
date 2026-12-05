<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;

/**
 * Signed, CSRF-safe beacon endpoint releasing soft row locks on page unload (navigator.sendBeacon).
 */
final class TableLockController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly RowLockManager $locks,
    ) {}

    public function release(Request $request): JsonResponse
    {
        if (! URL::hasValidSignature($request, false) && ! URL::hasValidSignature($request, true)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleReleaseForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleReleaseForTable(AbstractTable $table, Request $request): JsonResponse
    {
        if (! URL::hasValidSignature($request, false) && ! URL::hasValidSignature($request, true)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        if ($request->user() === null) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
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
            $rawId = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder())->decode(
                $rowKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
        } catch (InvalidRowKeyException) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $released = $this->locks->release($table->name(), $rawId, $request);

        return response()->json([
            'ok' => true,
            'released' => $released,
        ]);
    }
}
