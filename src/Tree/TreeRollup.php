<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeRollupScope;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\Views\Modes\TreeGridView;

/**
 * Parent-node rollup aggregation descriptor for TreeGridView columns.
 */
final class TreeRollup
{
    private ?string $label = null;

    private TreeRollupScope $scope = TreeRollupScope::SelfAndDescendants;

    private bool $includeInLeaves = false;

    private ?string $sourceColumn = null;

    private ?Closure $formatter = null;

    private function __construct(
        private readonly Aggregate $aggregate,
    ) {}

    public static function make(Aggregate $aggregate): self
    {
        return new self($aggregate);
    }

    public static function fromSummarizer(Summarizer $summarizer): self
    {
        $aggregate = match (true) {
            $summarizer instanceof Sum => Aggregate::Sum,
            $summarizer instanceof Count => Aggregate::Count,
            $summarizer instanceof Min => Aggregate::Min,
            $summarizer instanceof Max => Aggregate::Max,
            $summarizer instanceof Average => Aggregate::Avg,
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported summarizer [%s] for TreeRollup. Use Sum, Count, Min, Max, Average, or TreeGridView::rollupUsing().',
                $summarizer::class,
            )),
        };

        return (new self($aggregate))->label($summarizer->getLabel());
    }

    public function label(?string $label): self
    {
        $this->label = $label !== null && trim($label) !== '' ? trim($label) : null;

        return $this;
    }

    public function scope(TreeRollupScope $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    public function descendantsOnly(bool $enabled = true): self
    {
        $this->scope = $enabled ? TreeRollupScope::DescendantsOnly : TreeRollupScope::SelfAndDescendants;

        return $this;
    }

    public function selfAndDescendants(): self
    {
        $this->scope = TreeRollupScope::SelfAndDescendants;

        return $this;
    }

    public function includeInLeaves(bool $include = true): self
    {
        $this->includeInLeaves = $include;

        return $this;
    }

    public function sourceColumn(?string $column): self
    {
        $this->sourceColumn = $column !== null
            ? TreeGridView::assertValidIdentifier($column, 'TreeRollup sourceColumn')
            : null;

        return $this;
    }

    public function formatUsing(?Closure $formatter): self
    {
        $this->formatter = $formatter;

        return $this;
    }

    public function getAggregate(): Aggregate
    {
        return $this->aggregate;
    }

    public function getLabel(?string $columnKey = null): string
    {
        if ($this->label !== null) {
            return $this->label;
        }

        $headline = Str::headline($this->aggregate->value);

        return $columnKey !== null && $columnKey !== ''
            ? Str::headline($columnKey).' '.$headline
            : $headline;
    }

    public function getScope(): TreeRollupScope
    {
        return $this->scope;
    }

    public function shouldIncludeInLeaves(): bool
    {
        return $this->includeInLeaves;
    }

    public function getSourceColumn(): ?string
    {
        return $this->sourceColumn;
    }

    public function formatValue(mixed $value, mixed $row = null): ?string
    {
        if ($this->formatter === null) {
            return null;
        }

        $formatted = ($this->formatter)($value, $row);

        return is_string($formatted) || is_numeric($formatted) ? (string) $formatted : null;
    }

    /**
     * @return array{key: string, aggregate: string, label: string, scope: string}
     */
    public function toSchema(string $columnKey): array
    {
        return [
            'key' => $columnKey,
            'aggregate' => $this->aggregate->value,
            'label' => $this->getLabel($columnKey),
            'scope' => $this->scope->value,
        ];
    }
}
