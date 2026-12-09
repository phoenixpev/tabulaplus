<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonInterface;
use Closure;
use Cron\CronExpression;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Enums\AlertOperator;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;

/**
 * Fluent code-defined table alert definition evaluated alongside database alerts in tabula:run-alerts.
 */
final class TableAlert
{
    private string $name;

    private string $cronExpression = '0 * * * *';

    private string $timezone = 'UTC';

    /** @var array<string, mixed>|TableQueryState */
    private array|TableQueryState $state = [];

    private ?TableExecutionContext $executionContext = null;

    private ?AlertMetric $metric = null;

    private AlertOperator $operator = AlertOperator::Gt;

    private float $threshold = 0.0;

    private bool|Closure $enabled = true;

    private ?Closure $triggeredCallback = null;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function __construct(
        private readonly string $key,
        private readonly string $tableClass,
    ) {
        if (! is_subclass_of($this->tableClass, AbstractTable::class)) {
            throw new InvalidArgumentException("TableAlert [{$this->key}] target [{$this->tableClass}] must extend ".AbstractTable::class.'.');
        }

        $this->name = Str::headline($this->key);
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public static function make(string $key, string $tableClass): self
    {
        return new self($key, $tableClass);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    public static function fromArray(array $definition): self
    {
        $key = (string) ($definition['key'] ?? Str::ulid());
        $tableClass = (string) ($definition['table'] ?? '');
        $instance = self::make($key, $tableClass);

        if (is_string($definition['name'] ?? null) && $definition['name'] !== '') {
            $instance->name($definition['name']);
        }

        if (is_string($definition['cron'] ?? null)) {
            $instance->cron($definition['cron']);
        }

        if (is_string($definition['timezone'] ?? null)) {
            $instance->timezone($definition['timezone']);
        }

        if (isset($definition['state']) && (is_array($definition['state']) || $definition['state'] instanceof TableQueryState)) {
            $instance->state($definition['state']);
        }

        if (($definition['execution_context'] ?? null) instanceof TableExecutionContext) {
            $instance->executionContext($definition['execution_context']);
        }

        if (($definition['metric'] ?? null) instanceof AlertMetric) {
            $instance->metric($definition['metric']);
        }

        if (isset($definition['operator'], $definition['threshold'])) {
            $op = $definition['operator'] instanceof AlertOperator
                ? $definition['operator']
                : AlertOperator::tryFrom((string) $definition['operator']);

            if ($op !== null && is_numeric($definition['threshold'])) {
                $instance->whenMet($op, (float) $definition['threshold']);
            }
        }

        if (array_key_exists('enabled', $definition)) {
            $instance->when((bool) $definition['enabled']);
        }

        return $instance;
    }

    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function cron(string $expression): self
    {
        if (! CronExpression::isValidExpression($expression)) {
            throw new InvalidArgumentException("Invalid cron expression [{$expression}] on TableAlert [{$this->key}].");
        }

        $this->cronExpression = $expression;

        return $this;
    }

    public function hourly(): self
    {
        return $this->cron('0 * * * *');
    }

    public function daily(): self
    {
        return $this->cron('0 0 * * *');
    }

    public function dailyAt(string $time): self
    {
        $parts = explode(':', trim($time));
        $hour = isset($parts[0]) ? max(0, min(23, (int) $parts[0])) : 0;
        $minute = isset($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;

        return $this->cron("{$minute} {$hour} * * *");
    }

    public function weekly(): self
    {
        return $this->cron('0 0 * * 0');
    }

    public function timezone(string $timezone): self
    {
        $this->timezone = $timezone;

        return $this;
    }

    /**
     * @param  array<string, mixed>|TableQueryState  $state
     */
    public function state(array|TableQueryState $state): self
    {
        $this->state = $state;

        return $this;
    }

    public function executionContext(?TableExecutionContext $context): self
    {
        $this->executionContext = $context;

        return $this;
    }

    public function metric(AlertMetric $metric): self
    {
        $this->metric = $metric;

        return $this;
    }

    public function whenMet(AlertOperator|string $operator, int|float $threshold): self
    {
        $enum = $operator instanceof AlertOperator
            ? $operator
            : (AlertOperator::tryFrom($operator) ?? throw new InvalidArgumentException("Unsupported AlertOperator [{$operator}]."));

        if ($enum->isDelta()) {
            throw new InvalidArgumentException("Code-defined TableAlert [{$this->key}] only supports scalar operators.");
        }

        $this->operator = $enum;
        $this->threshold = (float) $threshold;

        return $this;
    }

    public function when(bool|Closure $condition): self
    {
        $this->enabled = $condition;

        return $this;
    }

    public function onTriggered(Closure $callback): self
    {
        $this->triggeredCallback = $callback;

        return $this;
    }

    public function isDue(CarbonInterface $now): bool
    {
        if (! $this->isEnabled($now)) {
            return false;
        }

        $localNow = $now->copy()->setTimezone($this->timezone);

        return (new CronExpression($this->cronExpression))->isDue($localNow->toDateTimeString());
    }

    public function isEnabled(?CarbonInterface $now = null): bool
    {
        if (is_bool($this->enabled)) {
            return $this->enabled;
        }

        return (bool) ($this->enabled)($now ?? now());
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return class-string<AbstractTable>
     */
    public function getTableClass(): string
    {
        return $this->tableClass;
    }

    public function getCronExpression(): string
    {
        return $this->cronExpression;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    /**
     * @return array<string, mixed>|TableQueryState
     */
    public function getState(): array|TableQueryState
    {
        return $this->state;
    }

    public function getExecutionContext(): ?TableExecutionContext
    {
        return $this->executionContext;
    }

    public function getMetric(): AlertMetric
    {
        return $this->metric ?? AlertMetric::rowCount();
    }

    public function getCondition(): AlertCondition
    {
        return new AlertCondition(
            metric: $this->getMetric()->key,
            operator: $this->operator,
            threshold: $this->threshold,
            onlyOnStateChange: false,
            notifyOnRecovery: false,
            cooldownMinutes: 0,
        );
    }

    public function getTriggeredCallback(): ?Closure
    {
        return $this->triggeredCallback;
    }
}
