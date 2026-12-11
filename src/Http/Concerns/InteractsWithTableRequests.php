<?php

declare(strict_types=1);

namespace Tabula\Http\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Shared HTTP request, Precognition, response, row-key decoding, event, and connection helpers for table handlers.
 *
 * @internal
 */
trait InteractsWithTableRequests
{
    protected function decodeRowKey(AbstractTable $table, TableConfig $config, Request $request, string $rowKey): string|int
    {
        return $this->rowKeyEncoders
            ->encoder($config->getRowKeyEncoder())
            ->decode(
                $rowKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
    }

    protected function isPrecognition(Request $request): bool
    {
        return strtolower((string) $request->header('Precognition')) === 'true';
    }

    /**
     * @param  list<string>  $stripPrefixes
     * @return list<string>|null
     */
    protected function precognitionValidateOnly(Request $request, array $stripPrefixes = []): ?array
    {
        if (! $this->isPrecognition($request)) {
            return null;
        }

        $header = $request->header('Precognition-Validate-Only');

        if (! is_string($header) || trim($header) === '') {
            return null;
        }

        return array_values(array_filter(
            array_map(static function (string $item) use ($stripPrefixes): string {
                $trimmed = trim($item);

                foreach ($stripPrefixes as $prefix) {
                    if (str_starts_with($trimmed, $prefix)) {
                        return substr($trimmed, strlen($prefix));
                    }
                }

                return $trimmed;
            }, explode(',', $header)),
            static fn (string $value): bool => $value !== '',
        ));
    }

    protected function precognitionSuccessResponse(): Response
    {
        return response()->noContent(204, [
            'Precognition-Success' => 'true',
        ]);
    }

    protected function notFoundResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
        ], 404);
    }

    protected function unauthorizedResponse(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): JsonResponse {
        return response()->json([
            'message' => UnauthorizedMessageResolver::resolve($request, $action, $exception),
        ], 403);
    }

    protected function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }

    protected function findAuthorizedTableRow(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string|int $decodedId,
        string $endpoint = 'get',
    ): mixed {
        $dataSource = $table->dataSource();

        if ($dataSource !== null) {
            $builder = TableBuilder::resolve($table, $config, $request);
            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $col): bool => $col->isVisible($request),
            ));
            $context = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                    timezone: $config->resolveTimezone($request),
                ),
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: [],
                endpoint: $endpoint,
            );

            $row = $dataSource->findRow((string) $decodedId, $context);
        } else {
            $query = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
            $context = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                    timezone: $config->resolveTimezone($request),
                ),
                request: $request,
                visibleColumns: [],
                visibleFilters: [],
                endpoint: $endpoint,
            );
            $table->beforeQuery($query, $context);
            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

            $row = $query->where($qualifiedKey, $decodedId)->first();
        }

        if ($row === null) {
            return null;
        }

        try {
            $table->authorizeMany(new Collection([$row]), $request);
        } catch (AuthorizationException) {
            return null;
        }

        return $row;
    }

    protected function resolveTransactionConnectionName(AbstractTable $table): ?string
    {
        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
            return null;
        }

        try {
            return $table->query()->getConnection()->getName();
        } catch (Throwable) {
            return null;
        }
    }
}
