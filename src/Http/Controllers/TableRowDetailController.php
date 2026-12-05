<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;

/**
 * Handles GET {uri}/row/{rowKey}/details for lazy ExpandableRow / SlideOver detail panels and scoped sub-tables.
 */
final class TableRowDetailController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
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
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $rowComponent = $table->rowComponent();

        if (! $rowComponent instanceof ExpandableRow) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedId = $this->rowKeyEncoders
                ->encoder($config->getRowKeyEncoder())
                ->decode(
                    $encodedRowKey,
                    $this->rowKeyEncoders->tableScope($table),
                    $this->rowKeyEncoders->routeScope($table),
                    $this->rowKeyEncoders->actorScope($request),
                );
        } catch (InvalidRowKeyException) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
        $model = $query->where($qualifiedKey, $decodedId)->first();

        if (! $model instanceof Model) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $model)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        try {
            $payload = $this->serializer->serializeRowDetail(
                table: $table,
                config: $config,
                expandable: $rowComponent,
                row: $model,
                encodedRowKey: $encodedRowKey,
                request: $request,
            );
        } catch (InvalidScopeTokenException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'invalid_scope_token',
            ], 403);
        }

        if ($payload['sub_tables'] === []) {
            $payload['sub_tables'] = new stdClass;
        }

        return response()->json($payload);
    }
}
