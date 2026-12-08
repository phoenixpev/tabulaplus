<?php

declare(strict_types=1);

namespace Tabula\Http\Concerns;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\DataSources\EloquentDataSource;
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

    protected function unauthorizedResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.unauthorized'),
        ], 403);
    }

    protected function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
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
