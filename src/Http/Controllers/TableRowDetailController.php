<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Components\ExpandableRow;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;

/**
 * Handles GET {uri}/row/{rowKey}/details for lazy ExpandableRow / SlideOver detail panels and scoped sub-tables.
 */
final class TableRowDetailController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $serializer,
    ) {}

    public function __invoke(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        TableBuilder::resolve($table, $config, $request);

        $rowComponent = $table->rowComponent();

        if (! $rowComponent instanceof ExpandableRow) {
            return $this->notFoundResponse();
        }

        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            $model = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'row.details');

            if ($model === null) {
                return $this->notFoundResponse();
            }
        } else {
            $query = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $model = $query->where($qualifiedKey, $decodedId)->first();

            if (! $model instanceof Model) {
                return $this->notFoundResponse();
            }
        }

        if (! PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $model)) {
            throw UnauthorizedMessageResolver::exception($request, 'view row details');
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
