<?php

declare(strict_types=1);

namespace Tabula\Observability;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Log;
use Tabula\Events\TableQueryExecuted;

/**
 * Listens to TableQueryExecuted and logs structured PII-free warnings when duration exceeds slow_threshold_ms.
 */
final class SlowTableLogger
{
    public function handle(TableQueryExecuted $event): void
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return;
        }

        /** @var ConfigRepository $config */
        $config = $container->make('config');
        $threshold = $config->get('tabula.observability.slow_threshold_ms', 500);

        if ($threshold === null || $threshold === false || ! is_numeric($threshold) || (float) $threshold < 0 || $event->durationMs < (float) $threshold) {
            return;
        }

        $channel = $config->get('tabula.observability.log_channel');
        $context = [
            'table' => $event->tableClass,
            'table_name' => $event->tableName,
            'endpoint' => $event->endpoint,
            'duration_ms' => $event->durationMs,
            'query_count' => $event->queryCount,
            'row_count' => $event->rowCount,
            'aggregate_timings' => $event->aggregateTimings,
            'pagination_mode' => $event->paginationMode->value,
        ];

        $logger = is_string($channel) && $channel !== ''
            ? Log::channel($channel)
            : Log::getFacadeRoot();

        if ($logger !== null) {
            $logger->warning("Slow Tabula query [{$event->tableName}] ({$event->durationMs}ms)", $context);
        }
    }
}
