<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableBuilder;

/**
 * Handles JSON table data and schema requests for Route::table() get endpoints.
 */
final class TableGetController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleForTable($table, $request);
    }

    /**
     * Execute validated query & payload serialization for an already-authorized root or scoped table.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $state = $this->validator->validate($table, $config, $request, isWebPageVisit: false);
        $includeSchema = $this->shouldIncludeSchema($request);

        try {
            $execution = $this->engine->execute($table, $config, $state, $request, ['endpoint' => 'get']);
            $payload = $this->serializer->serialize($table, $config, $state, $execution, $request, $includeSchema);
        } catch (InvalidRowKeyException) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        return response()->json($payload);
    }

    private function shouldIncludeSchema(Request $request): bool
    {
        $include = $request->query('include');

        if (is_array($include)) {
            $items = array_map('strval', $include);

            return in_array('schema', $items, true);
        }

        $legacyFlag = $request->query('include_schema');

        return $legacyFlag !== '0' && $legacyFlag !== 'false';
    }
}
