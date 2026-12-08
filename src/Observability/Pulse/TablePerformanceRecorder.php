<?php

declare(strict_types=1);

namespace Tabula\Observability\Pulse;

use Illuminate\Container\Container;
use Tabula\Events\TableQueryExecuted;
use Tabula\Support\ContainerConfig;

/**
 * Zero-hard-dependency Laravel Pulse performance recorder for Tabula table executions.
 */
final class TablePerformanceRecorder
{
    public function __construct(
        private readonly mixed $pulse = null,
    ) {}

    public function handle(TableQueryExecuted $event): void
    {
        $config = ContainerConfig::config();

        if ($config !== null && $config->get('tabula.observability.pulse', false) !== true && $this->pulse === null) {
            return;
        }

        $this->record($event);
    }

    public function record(TableQueryExecuted $event): void
    {
        $pulse = $this->resolvePulse();

        if ($pulse === null || ! method_exists($pulse, 'record')) {
            return;
        }

        $entry = $pulse->record(
            type: 'tabula_query',
            key: $event->tableClass,
            value: (int) round($event->durationMs),
            timestamp: time(),
        );

        if (is_object($entry)) {
            if (method_exists($entry, 'max')) {
                $entry = $entry->max();
            }

            if (method_exists($entry, 'avg')) {
                $entry = $entry->avg();
            }

            if (method_exists($entry, 'count')) {
                $entry->count();
            }
        }
    }

    private function resolvePulse(): ?object
    {
        if (is_object($this->pulse)) {
            return $this->pulse;
        }

        $pulseClass = 'Laravel\\Pulse\\Pulse';

        if (! class_exists($pulseClass)) {
            return null;
        }

        $container = Container::getInstance();

        if (! $container->bound($pulseClass)) {
            return null;
        }

        $resolved = $container->make($pulseClass);

        return is_object($resolved) ? $resolved : null;
    }
}
