<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Dynamic-label row action preset flipping a boolean or nullable timestamp attribute.
 *
 * @template TRow of Model = Model
 *
 * @extends RowAction<TRow>
 */
class ToggleAction extends RowAction
{
    protected string $attribute;

    protected ?string $trueLabel = null;

    protected ?string $falseLabel = null;

    protected bool $asTimestamp = false;

    public static function make(string $key = 'toggle', ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->attribute = $this->key;

        $this->handle(function (mixed $target): ActionResult {
            if (! $target instanceof Model) {
                return ActionResult::error('ToggleAction requires a model instance.');
            }

            $current = data_get($target, $this->attribute);
            $next = $this->asTimestamp
                ? ($current !== null ? null : CarbonImmutable::now('UTC'))
                : ! (bool) $current;

            $target->forceFill([$this->attribute => $next])->save();
            $fresh = $target->fresh() ?? $target;

            return ActionResult::success('Updated.')->refreshRow($fresh);
        });
    }

    public function attribute(string $column): static
    {
        $this->attribute = $column;

        return $this;
    }

    public function trueLabel(string $label): static
    {
        $this->trueLabel = $label;

        return $this;
    }

    public function falseLabel(string $label): static
    {
        $this->falseLabel = $label;

        return $this;
    }

    public function asTimestamp(bool $enabled = true): static
    {
        $this->asTimestamp = $enabled;

        return $this;
    }

    public function resolveRowMeta(mixed $row, Request $request): array
    {
        $meta = parent::resolveRowMeta($row, $request);

        if ($this->trueLabel !== null || $this->falseLabel !== null) {
            $current = data_get($row, $this->attribute);
            $isTruthy = $this->asTimestamp ? $current !== null : (bool) $current;
            $resolvedLabel = $isTruthy ? $this->trueLabel : $this->falseLabel;

            if ($resolvedLabel !== null) {
                $meta['label'] = $resolvedLabel;
            }
        }

        return $meta;
    }
}
