<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;

/**
 * Factory preset dispatching a Laravel Queue Job per selected row or batch atop Action::job().
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class JobAction extends Action
{
    /** @var class-string|null */
    protected ?string $configuredJobClass = null;

    protected ?Closure $configuredArgumentsResolver = null;

    protected bool $dispatchPerRow = true;

    protected function setUp(): void
    {
        $this->icon = 'cog-6-tooth';
    }

    /**
     * @param  class-string  $jobClass
     * @param  (Closure(mixed, array<string, mixed>, Request, ActionContext): array<int|string, mixed>)|null  $argumentsResolver
     */
    public function job(
        string $jobClass,
        ?Closure $argumentsResolver = null,
        ?string $queue = null,
        ?string $connection = null,
        bool $perRow = true,
    ): static {
        $this->configuredJobClass = $jobClass;

        if ($argumentsResolver !== null) {
            $this->configuredArgumentsResolver = $argumentsResolver;
        }

        $this->dispatchPerRow = $perRow;

        return parent::job(
            jobClass: $jobClass,
            argumentsResolver: $this->configuredArgumentsResolver,
            queue: $queue,
            connection: $connection,
            perRow: $this->dispatchPerRow,
        );
    }

    public function arguments(Closure $resolver): static
    {
        $this->configuredArgumentsResolver = $resolver;

        if ($this->configuredJobClass !== null) {
            return parent::job(
                jobClass: $this->configuredJobClass,
                argumentsResolver: $resolver,
                queue: $this->queue,
                connection: $this->queueConnection,
                perRow: $this->dispatchPerRow,
            );
        }

        return $this;
    }

    public function perRow(bool $perRow = true): static
    {
        $this->dispatchPerRow = $perRow;

        if ($this->configuredJobClass !== null) {
            return parent::job(
                jobClass: $this->configuredJobClass,
                argumentsResolver: $this->configuredArgumentsResolver,
                queue: $this->queue,
                connection: $this->queueConnection,
                perRow: $perRow,
            );
        }

        return $this;
    }

    public function perBatch(): static
    {
        return $this->perRow(false);
    }
}
