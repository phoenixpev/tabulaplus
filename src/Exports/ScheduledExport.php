<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonInterface;
use Closure;
use Cron\CronExpression;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;

/**
 * Fluent schedule definition tying a table class, canonical state/execution context, cron expression, and delivery target.
 */
final class ScheduledExport
{
    private string $cronExpression = '0 0 * * *';

    private string $timezone = 'UTC';

    private string $format = 'csv';

    private string $scope = 'filtered';

    /** @var array<string, mixed>|TableQueryState */
    private array|TableQueryState $state = [];

    /** @var list<string> */
    private array $columns = [];

    private ?TableExecutionContext $executionContext = null;

    private ?string $disk = null;

    private ?string $path = null;

    private ?string $filename = null;

    private bool|Closure $enabled = true;

    private string $deliveryTarget = 'storage';

    /** @var list<string> */
    private array $recipients = [];

    private ?string $mailableClass = null;

    private ?string $notificationClass = null;

    private ?Closure $deliveryCallback = null;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function __construct(
        private readonly string $key,
        private readonly string $tableClass,
    ) {
        if (! is_subclass_of($this->tableClass, AbstractTable::class)) {
            throw new InvalidArgumentException("ScheduledExport [{$this->key}] target [{$this->tableClass}] must extend ".AbstractTable::class.'.');
        }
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

        if (is_string($definition['cron'] ?? null)) {
            $instance->cron($definition['cron']);
        }

        if (is_string($definition['timezone'] ?? null)) {
            $instance->timezone($definition['timezone']);
        }

        if (is_string($definition['format'] ?? null)) {
            $instance->format($definition['format']);
        }

        if (is_string($definition['scope'] ?? null)) {
            $instance->scope($definition['scope']);
        }

        if (isset($definition['state']) && (is_array($definition['state']) || $definition['state'] instanceof TableQueryState)) {
            $instance->state($definition['state']);
        }

        if (is_array($definition['columns'] ?? null)) {
            $instance->columns(array_values(array_map('strval', $definition['columns'])));
        }

        if (($definition['execution_context'] ?? null) instanceof TableExecutionContext) {
            $instance->executionContext($definition['execution_context']);
        }

        if (is_string($definition['disk'] ?? null)) {
            $instance->disk($definition['disk']);
        }

        if (is_string($definition['path'] ?? null)) {
            $instance->path($definition['path']);
        }

        if (is_string($definition['filename'] ?? null)) {
            $instance->filename($definition['filename']);
        }

        if (array_key_exists('enabled', $definition)) {
            $instance->when((bool) $definition['enabled']);
        }

        if (is_string($definition['delivery'] ?? null) && $definition['delivery'] !== 'storage') {
            $recipients = is_array($definition['recipients'] ?? null)
                ? array_values(array_map('strval', $definition['recipients']))
                : [];

            if ($definition['delivery'] === 'mail') {
                $instance->mail($recipients, is_string($definition['mailable'] ?? null) ? $definition['mailable'] : null);
            } elseif ($definition['delivery'] === 'notification') {
                $instance->notify($recipients, is_string($definition['notification'] ?? null) ? $definition['notification'] : null);
            }
        }

        return $instance;
    }

    public function cron(string $expression): self
    {
        if (! CronExpression::isValidExpression($expression)) {
            throw new InvalidArgumentException("Invalid cron expression [{$expression}] on ScheduledExport [{$this->key}].");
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

    public function format(string $format): self
    {
        $this->format = strtolower(trim($format));

        return $this;
    }

    public function scope(string $scope): self
    {
        $this->scope = $scope;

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

    /**
     * @param  list<string>  $columns
     */
    public function columns(array $columns): self
    {
        $this->columns = array_values(array_map('strval', $columns));

        return $this;
    }

    public function executionContext(?TableExecutionContext $context): self
    {
        $this->executionContext = $context;

        return $this;
    }

    public function disk(?string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    public function path(?string $path): self
    {
        $this->path = $path;

        return $this;
    }

    public function filename(?string $filename): self
    {
        $this->filename = $filename;

        return $this;
    }

    public function when(bool|Closure $condition): self
    {
        $this->enabled = $condition;

        return $this;
    }

    public function store(?string $disk = null, ?string $path = null): self
    {
        $this->deliveryTarget = 'storage';

        if ($disk !== null) {
            $this->disk = $disk;
        }

        if ($path !== null) {
            $this->path = $path;
        }

        return $this;
    }

    /**
     * @param  list<string>|string  $recipients
     */
    public function mail(array|string $recipients, ?string $mailableClass = null): self
    {
        $this->deliveryTarget = 'mail';
        $this->recipients = is_array($recipients) ? array_values(array_map('strval', $recipients)) : [(string) $recipients];
        $this->mailableClass = $mailableClass;

        return $this;
    }

    /**
     * @param  list<string>|string  $recipients
     */
    public function notify(array|string $recipients, ?string $notificationClass = null): self
    {
        $this->deliveryTarget = 'notification';
        $this->recipients = is_array($recipients) ? array_values(array_map('strval', $recipients)) : [(string) $recipients];
        $this->notificationClass = $notificationClass;

        return $this;
    }

    public function onCompleted(Closure $callback): self
    {
        $this->deliveryCallback = $callback;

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

    public function getFormat(): string
    {
        return $this->format;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    /**
     * @return array<string, mixed>|TableQueryState
     */
    public function getState(): array|TableQueryState
    {
        return $this->state;
    }

    /**
     * @return list<string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getExecutionContext(): ?TableExecutionContext
    {
        return $this->executionContext;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    public function getDeliveryTarget(): string
    {
        return $this->deliveryTarget;
    }

    /**
     * @return list<string>
     */
    public function getRecipients(): array
    {
        return $this->recipients;
    }

    public function getMailableClass(): ?string
    {
        return $this->mailableClass;
    }

    public function getNotificationClass(): ?string
    {
        return $this->notificationClass;
    }

    public function getDeliveryCallback(): ?Closure
    {
        return $this->deliveryCallback;
    }
}
