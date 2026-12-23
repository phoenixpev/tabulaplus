<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Automations\RecipientPolicy;
use Tabula\Contracts\RecipientResolver;
use Tabula\Enums\ExecutionMode;
use Tabula\Support\ContainerConfig;

/**
 * Per-table opt-in configuration declaring code-defined row-trigger automations and execution policies.
 */
class RowTriggerConfig
{
    /** @var list<RowTrigger> */
    protected array $triggers = [];

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?int $maxDepth = null;

    protected ExecutionMode $executionMode = ExecutionMode::Queued;

    protected ?string $queue = null;

    protected ?string $queueConnection = null;

    protected int $defaultCooldownMinutes = 0;

    protected bool $allowTeamRecipients = false;

    /** @var list<string> */
    protected array $allowedRecipientDomains = [];

    protected ?Closure $validateRecipient = null;

    protected RecipientResolver|string|null $recipientResolver = null;

    protected int $maxRecipients = 5;

    final protected function __construct() {}

    public static function make(): static
    {
        return new static;
    }

    /**
     * @param  list<RowTrigger>  $triggers
     */
    public function triggers(array $triggers): static
    {
        $this->triggers = array_values(array_filter(
            $triggers,
            static fn (mixed $trigger): bool => $trigger instanceof RowTrigger,
        ));

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorize)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->authorize)($request->user(), $request);
        }

        return (bool) ($this->authorize)($request);
    }

    public function maxDepth(int $depth = 3): static
    {
        $hardMax = ContainerConfig::int('tabula.row_triggers.hard_max_depth', 5, 1);
        $this->maxDepth = max(1, min(min(5, $hardMax), $depth));

        return $this;
    }

    public function executionMode(ExecutionMode|string $mode = ExecutionMode::Queued): static
    {
        $resolved = $mode instanceof ExecutionMode
            ? $mode
            : (ExecutionMode::tryFrom(strtolower(trim($mode))) ?? ExecutionMode::Queued);

        $this->executionMode = $resolved;

        return $this;
    }

    public function queue(?string $queue): static
    {
        $this->queue = $queue !== null && trim($queue) !== '' ? trim($queue) : null;

        return $this;
    }

    public function queueConnection(?string $connection): static
    {
        $this->queueConnection = $connection !== null && trim($connection) !== '' ? trim($connection) : null;

        return $this;
    }

    public function defaultCooldownMinutes(int $minutes = 0): static
    {
        $this->defaultCooldownMinutes = max(0, $minutes);

        return $this;
    }

    public function allowTeamRecipients(bool $allow = false): static
    {
        $this->allowTeamRecipients = $allow;

        return $this;
    }

    /**
     * @param  list<string>  $domains
     */
    public function allowedRecipientDomains(array $domains): static
    {
        $normalized = [];
        foreach ($domains as $domain) {
            $clean = strtolower(ltrim(trim((string) $domain), '@'));
            if ($clean !== '' && ! in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        $this->allowedRecipientDomains = $normalized;

        return $this;
    }

    /**
     * @param  Closure(string, Request): bool  $callback
     */
    public function validateRecipient(Closure $callback): static
    {
        $this->validateRecipient = $callback;

        return $this;
    }

    /**
     * @param  RecipientResolver|class-string<RecipientResolver>  $resolver
     */
    public function recipientResolver(RecipientResolver|string $resolver): static
    {
        $this->recipientResolver = $resolver;

        return $this;
    }

    public function maxRecipients(int $max): static
    {
        $this->maxRecipients = max(1, min(25, $max));

        return $this;
    }

    /**
     * @return list<RowTrigger>
     */
    public function getTriggers(): array
    {
        return $this->triggers;
    }

    public function findTrigger(string $key): ?RowTrigger
    {
        foreach ($this->triggers as $trigger) {
            if ($trigger->getKey() === $key) {
                return $trigger;
            }
        }

        return null;
    }

    public function getMaxDepth(): int
    {
        $hardMax = min(5, ContainerConfig::int('tabula.row_triggers.hard_max_depth', 5, 1));
        $default = ContainerConfig::int('tabula.row_triggers.max_depth', 3, 1);

        return max(1, min($hardMax, $this->maxDepth ?? $default));
    }

    public function getExecutionMode(): ExecutionMode
    {
        return $this->executionMode;
    }

    public function getQueue(): ?string
    {
        return $this->queue ?? ContainerConfig::nullableString('tabula.row_triggers.queue.queue');
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection ?? ContainerConfig::nullableString('tabula.row_triggers.queue.connection');
    }

    public function getDefaultCooldownMinutes(): int
    {
        return $this->defaultCooldownMinutes;
    }

    public function toRecipientPolicy(?string $tenantScope = null): RecipientPolicy
    {
        return new RecipientPolicy(
            allowTeamRecipients: $this->allowTeamRecipients,
            allowedDomains: $this->allowedRecipientDomains,
            maxRecipients: $this->maxRecipients,
            validateRecipient: $this->validateRecipient,
            recipientResolver: $this->recipientResolver,
            tenantScope: $tenantScope,
        );
    }
}
