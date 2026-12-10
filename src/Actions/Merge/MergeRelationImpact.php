<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Declarative child-relation impact preview and re-parenting descriptor for MergeRecordsAction.
 */
final class MergeRelationImpact
{
    /** @var list<string> */
    private const array PIVOT_MODES = ['deduplicate', 'keep_master', 'fail'];

    private string $label;

    private ?Closure $countCallback = null;

    private ?Closure $reparentCallback = null;

    private string $pivotConflictMode = 'deduplicate';

    private ?string $descriptionText = null;

    private function __construct(
        private readonly string $relation,
        ?string $label = null,
    ) {
        if ($relation === '') {
            throw new InvalidArgumentException('Relation name cannot be empty.');
        }

        $this->label = $label ?? Str::headline($relation);
    }

    public static function make(string $relation, ?string $label = null): self
    {
        return new self($relation, $label);
    }

    public function countUsing(Closure $callback): self
    {
        $this->countCallback = $callback;

        return $this;
    }

    public function reparentUsing(Closure $callback): self
    {
        $this->reparentCallback = $callback;

        return $this;
    }

    public function onPivotConflict(string $mode = 'deduplicate'): self
    {
        if (! in_array($mode, self::PIVOT_MODES, true)) {
            throw new InvalidArgumentException(
                "Unsupported pivot conflict mode [{$mode}]. Expected one of: ".implode(', ', self::PIVOT_MODES).'.',
            );
        }

        $this->pivotConflictMode = $mode;

        return $this;
    }

    public function description(?string $text): self
    {
        $this->descriptionText = $text;

        return $this;
    }

    public function getRelation(): string
    {
        return $this->relation;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getCountCallback(): ?Closure
    {
        return $this->countCallback;
    }

    public function getReparentCallback(): ?Closure
    {
        return $this->reparentCallback;
    }

    public function getPivotConflictMode(): string
    {
        return $this->pivotConflictMode;
    }

    public function getDescription(): ?string
    {
        return $this->descriptionText;
    }
}
