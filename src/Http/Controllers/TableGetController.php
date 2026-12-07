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
use Tabula\Query\TableResponseCache;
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
        private readonly ?TableResponseCache $responseCache = null,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [$definition, $table] = $this->registry->resolveAuthorizedTable($request);

        if (! $definition->hasPage && $definition->prefill !== null) {
            $table = $this->registry->applyRoutePrefill($definition, $table, $request);
        }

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

        $prefill = $table->resolvePrefill($request);
        $table = $table->withContext($table->context()->withMaterializedPrefill($prefill));

        $state = $this->validator->validate($table, $config, $request, isWebPageVisit: false);
        $includeSchema = $this->shouldIncludeSchema($request);

        try {
            if ($config->usesResponseCache() && $this->responseCache !== null && $prefill?->rows === null) {
                $schemaHash = $this->serializer->computeSchemaHash($table, $config, $state, $request);
                $payload = $this->responseCache->rememberPayload(
                    table: $table,
                    config: $config,
                    state: $state,
                    request: $request,
                    schemaHash: $schemaHash,
                    includeSchema: $includeSchema,
                    producer: function () use ($table, $config, $state, $request, $includeSchema): array {
                        $execution = $this->engine->execute($table, $config, $state, $request, ['endpoint' => 'get']);

                        return $this->serializer->serialize($table, $config, $state, $execution, $request, $includeSchema);
                    },
                );
            } else {
                $execution = $this->engine->execute($table, $config, $state, $request, ['endpoint' => 'get']);
                $payload = $this->serializer->serialize($table, $config, $state, $execution, $request, $includeSchema);
            }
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
            $items = array_values(array_map(
                static fn (string|int|float|bool $v): string => (string) $v,
                array_filter($include, static fn (mixed $v): bool => is_scalar($v)),
            ));

            return in_array('schema', $items, true);
        }

        $legacyFlag = $request->query('include_schema');

        return $legacyFlag !== '0' && $legacyFlag !== 'false';
    }
}
