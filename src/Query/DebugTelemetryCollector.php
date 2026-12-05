<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use WeakMap;

/**
 * Octane-safe SQL query counter and stage timing collector using WeakMap-tracked dispatcher listeners.
 */
final class DebugTelemetryCollector
{
    /** @var WeakMap<object, bool>|null */
    private static ?WeakMap $registeredDispatchers = null;

    /** @var list<self> */
    private static array $activeStack = [];

    private float $startedAt;

    private int $queryCount = 0;

    /** @var array<string, float> */
    private array $aggregateTimings = [];

    /** @var list<string> */
    private array $warnings = [];

    public static function registerListener(): void
    {
        $container = Container::getInstance();
        $dispatcher = null;

        if ($container->bound('db')) {
            $db = $container->make('db');

            if (method_exists($db, 'getEventDispatcher')) {
                $dispatcher = $db->getEventDispatcher();
            }
        }

        if ($dispatcher === null && $container->bound('events')) {
            $dispatcher = $container->make('events');
        }

        if (! is_object($dispatcher) || ! method_exists($dispatcher, 'listen')) {
            return;
        }

        self::$registeredDispatchers ??= new WeakMap;

        if (isset(self::$registeredDispatchers[$dispatcher])) {
            return;
        }

        self::$registeredDispatchers[$dispatcher] = true;

        $dispatcher->listen(QueryExecuted::class, static function (): void {
            foreach (self::$activeStack as $collector) {
                $collector->queryCount++;
            }
        });
    }

    public static function start(): self
    {
        self::registerListener();

        $collector = new self;
        $collector->startedAt = hrtime(true);
        self::$activeStack[] = $collector;

        return $collector;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function measureStage(string $stage, callable $callback): mixed
    {
        $start = hrtime(true);

        try {
            return $callback();
        } finally {
            $elapsedMs = (hrtime(true) - $start) / 1_000_000;
            $this->aggregateTimings[$stage] = round($elapsedMs, 3);
        }
    }

    public function addWarning(string $warning): void
    {
        $this->warnings[] = $warning;
    }

    public function stop(): void
    {
        $index = array_search($this, self::$activeStack, true);

        if ($index !== false) {
            array_splice(self::$activeStack, $index, 1);
        }
    }

    public function durationMs(): float
    {
        return round((hrtime(true) - $this->startedAt) / 1_000_000, 3);
    }

    public function queryCount(): int
    {
        return $this->queryCount;
    }

    /**
     * @return array<string, float>
     */
    public function aggregateTimings(): array
    {
        return $this->aggregateTimings;
    }

    /**
     * @return array{
     *     duration_ms: float,
     *     query_count: int,
     *     aggregate_timings: array<string, float>,
     *     warnings: list<string>,
     * }
     */
    public function toDebugArray(): array
    {
        return [
            'duration_ms' => $this->durationMs(),
            'query_count' => $this->queryCount,
            'aggregate_timings' => $this->aggregateTimings,
            'warnings' => $this->warnings,
        ];
    }
}
