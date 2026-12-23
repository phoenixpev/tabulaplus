<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Closure;
use InvalidArgumentException;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Support\ContainerConfig;

/**
 * Fluent definition of a single declarative row-trigger automation rule on an AbstractTable.
 */
final class RowTrigger
{
    /** @var list<RowTriggerEvent> */
    private array $events = [];

    /** @var list<string> */
    private array $watchedColumns = [];

    private ?int $slaMinutes = null;

    private string $slaTimestampColumn = 'updated_at';

    /** @var array<string, mixed>|Closure|null */
    private array|Closure|null $condition = null;

    private ?Closure $queryScope = null;

    private ?int $maxScanRows = null;

    /** @var list<RowTriggerAction> */
    private array $actions = [];

    private ?int $cooldownMinutes = null;

    private bool $deduplicateOncePerTransition = false;

    private bool $fireOnImport = false;

    private bool $enabled = true;

    private function __construct(
        private readonly string $key,
        private readonly string $label,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid RowTrigger key [{$key}]. Use 1..128 alphanumeric, '.', '_', or '-' characters.");
        }
    }

    public static function make(string $key, ?string $label = null): self
    {
        $trimmedKey = trim($key);
        $resolvedLabel = $label !== null && trim($label) !== '' ? trim($label) : $trimmedKey;

        return new self($trimmedKey, $resolvedLabel);
    }

    /**
     * @param  RowTriggerEvent|string|list<RowTriggerEvent|string>  $events
     */
    public function on(RowTriggerEvent|string|array $events): self
    {
        $list = is_array($events) ? $events : [$events];
        $resolved = [];

        foreach ($list as $event) {
            $enum = $event instanceof RowTriggerEvent
                ? $event
                : RowTriggerEvent::tryFrom(strtolower(trim($event)));

            if ($enum === null) {
                throw new InvalidArgumentException('Unknown RowTriggerEvent value.');
            }

            if (! in_array($enum, $resolved, true)) {
                $resolved[] = $enum;
            }
        }

        $this->events = $resolved;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function watchColumns(array $columns): self
    {
        $clean = [];
        foreach ($columns as $column) {
            $trimmed = trim((string) $column);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        $this->watchedColumns = $clean;

        return $this;
    }

    public function olderThanMinutes(int $minutes, string $timestampColumn = 'updated_at'): self
    {
        $this->slaMinutes = max(1, $minutes);
        $this->slaTimestampColumn = trim($timestampColumn) !== '' ? trim($timestampColumn) : 'updated_at';

        return $this;
    }

    public function olderThanHours(int $hours, string $timestampColumn = 'updated_at'): self
    {
        return $this->olderThanMinutes(max(1, $hours) * 60, $timestampColumn);
    }

    /**
     * Declarative condition group array evaluated by ConditionalFormattingEvaluator::matchesCondition()
     * or Closure(Model|mixed $row, ?array $before, RowTriggerContext $ctx): bool.
     *
     * @param  array<string, mixed>|Closure  $condition
     */
    public function when(array|Closure $condition): self
    {
        $this->condition = $condition;

        return $this;
    }

    public function queryScope(Closure $scope): self
    {
        $this->queryScope = $scope;

        return $this;
    }

    public function maxScanRows(int $max = 1000): self
    {
        $hardCap = ContainerConfig::int('tabula.row_triggers.sla_hard_max_scan_rows', 5000, 1);
        $this->maxScanRows = max(1, min($hardCap, $max));

        return $this;
    }

    /**
     * @param  list<RowTriggerAction>  $actions
     */
    public function actions(array $actions): self
    {
        $this->actions = array_values(array_filter(
            $actions,
            static fn (mixed $action): bool => $action instanceof RowTriggerAction,
        ));

        return $this;
    }

    public function cooldownMinutes(int $minutes): self
    {
        $this->cooldownMinutes = max(0, $minutes);

        return $this;
    }

    public function deduplicateOncePerTransition(bool $enabled = true): self
    {
        $this->deduplicateOncePerTransition = $enabled;

        return $this;
    }

    public function fireOnImport(bool $enabled = false): self
    {
        $this->fireOnImport = $enabled;

        return $this;
    }

    public function enabled(bool $enabled = true): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @return list<RowTriggerEvent>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function listensTo(RowTriggerEvent $event): bool
    {
        return in_array($event, $this->events, true);
    }

    /**
     * @return list<string>
     */
    public function getWatchedColumns(): array
    {
        return $this->watchedColumns;
    }

    public function getSlaMinutes(): ?int
    {
        return $this->slaMinutes;
    }

    public function getSlaTimestampColumn(): string
    {
        return $this->slaTimestampColumn;
    }

    /**
     * @return array<string, mixed>|Closure|null
     */
    public function getCondition(): array|Closure|null
    {
        return $this->condition;
    }

    public function getQueryScope(): ?Closure
    {
        return $this->queryScope;
    }

    public function getMaxScanRows(): int
    {
        $hardCap = ContainerConfig::int('tabula.row_triggers.sla_hard_max_scan_rows', 5000, 1);
        $default = ContainerConfig::int('tabula.row_triggers.sla_default_max_scan_rows', 1000, 1);

        return max(1, min($hardCap, $this->maxScanRows ?? $default));
    }

    /**
     * @return list<RowTriggerAction>
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    public function getCooldownMinutes(): ?int
    {
        return $this->cooldownMinutes;
    }

    public function shouldDeduplicateOncePerTransition(): bool
    {
        return $this->deduplicateOncePerTransition;
    }

    public function shouldFireOnImport(): bool
    {
        return $this->fireOnImport;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
