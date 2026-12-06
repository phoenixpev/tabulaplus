<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use UnitEnum;

/**
 * Conditional and cohort-constrained row selection rules for a table.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 */
final class SelectionConfig
{
    private ?Closure $selectablePredicate = null;

    private string|Closure|null $unselectableReason = null;

    /** @var list<string> */
    private array $matchColumns = [];

    private ?Closure $cohortResolver = null;

    private ?string $matchReason = null;

    private ?bool $allowSelectAllMatching = null;

    private bool $pinSelectedRows;

    public function __construct()
    {
        $this->pinSelectedRows = $this->resolveDefaultPinSelectedRows();
    }

    public static function make(): self
    {
        return new self;
    }

    public function selectableWhen(Closure $predicate, string|Closure|null $reason = null): self
    {
        $this->selectablePredicate = $predicate;
        $this->unselectableReason = $reason;

        return $this;
    }

    /**
     * @param  list<string>|Closure  $columns
     */
    public function matchSelectedBy(array|Closure $columns, ?string $reason = null): self
    {
        if ($columns instanceof Closure) {
            $this->cohortResolver = $columns;
            $this->matchColumns = [];
        } else {
            $this->cohortResolver = null;
            $this->matchColumns = array_values($columns);
        }

        $this->matchReason = $reason;

        return $this;
    }

    public function allowSelectAllMatching(bool $enabled = true): self
    {
        $this->allowSelectAllMatching = $enabled;

        return $this;
    }

    public function getAllowSelectAllMatching(): ?bool
    {
        return $this->allowSelectAllMatching;
    }

    public function pinSelectedRows(bool $enabled = true): self
    {
        $this->pinSelectedRows = $enabled;

        return $this;
    }

    public function shouldPinSelectedRows(): bool
    {
        return $this->pinSelectedRows;
    }

    /**
     * @return list<string>
     */
    public function getMatchColumns(): array
    {
        return $this->matchColumns;
    }

    public function getMatchReason(): ?string
    {
        return $this->matchReason;
    }

    public function hasCohortConstraint(): bool
    {
        return $this->cohortResolver !== null || $this->matchColumns !== [];
    }

    public function hasClosureCohort(): bool
    {
        return $this->cohortResolver !== null;
    }

    public function hasSelectablePredicate(): bool
    {
        return $this->selectablePredicate !== null;
    }

    /**
     * @param  TRow  $row
     */
    public function isRowSelectable(mixed $row, Request $request): bool
    {
        if ($this->selectablePredicate === null) {
            return true;
        }

        $fn = $this->selectablePredicate;
        $reflection = new ReflectionFunction($fn);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $fn();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $fn($request, $row);
        }

        return (bool) $fn($row, $request);
    }

    /**
     * @param  TRow  $row
     */
    public function unselectableReason(mixed $row, Request $request): ?string
    {
        if ($this->isRowSelectable($row, $request)) {
            return null;
        }

        if ($this->unselectableReason === null) {
            return null;
        }

        if ($this->unselectableReason instanceof Closure) {
            $resolved = ($this->unselectableReason)($row, $request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        return $this->unselectableReason !== '' ? $this->unselectableReason : null;
    }

    /**
     * @param  TRow  $row
     * @return array<string, bool|float|int|string|null>
     */
    public function resolveCohort(mixed $row): array
    {
        if ($this->cohortResolver !== null) {
            $raw = ($this->cohortResolver)($row);

            if (! is_array($raw)) {
                return [];
            }

            $normalized = [];

            foreach ($raw as $k => $v) {
                $normalized[(string) $k] = self::normalizeCohortValue($v);
            }

            return $normalized;
        }

        if ($this->matchColumns === []) {
            return [];
        }

        $cohort = [];

        foreach ($this->matchColumns as $col) {
            $cohort[$col] = self::normalizeCohortValue(data_get($row, $col));
        }

        return $cohort;
    }

    public static function normalizeCohortValue(mixed $value): bool|float|int|string|null
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return (string) $value;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     select_all_matching: bool,
     *     pin_selected_rows: bool,
     *     summaries: list<string>,
     *     match_columns: list<string>,
     *     match_reason: string|null,
     * }
     */
    public function toSchema(bool $enabled, bool $selectAllMatching, array $summaryColumns): array
    {
        return [
            'enabled' => $enabled,
            'select_all_matching' => $selectAllMatching,
            'pin_selected_rows' => $this->pinSelectedRows,
            'summaries' => array_values($summaryColumns),
            'match_columns' => $this->matchColumns,
            'match_reason' => $this->matchReason,
        ];
    }

    private function resolveDefaultPinSelectedRows(): bool
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return true;
        }

        $repo = $container->make('config');

        if (! $repo instanceof ConfigRepository) {
            return true;
        }

        $value = $repo->get('tabula.defaults.pin_selected_rows', true);

        return is_bool($value) ? $value : true;
    }
}
