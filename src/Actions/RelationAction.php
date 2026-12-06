<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\Enums\ExecutionMode;
use Tabula\Support\FriendlyValidationMessages;

/**
 * Row and bulk action attaching, detaching, or syncing BelongsToMany / MorphToMany relation IDs safely in chunks.
 *
 * @template TRow of Model = Model
 *
 * @extends Action<TRow>
 */
class RelationAction extends Action
{
    protected string $relationName = '';

    protected string $relationMode = 'sync';

    /** @var array<int|string, string>|Closure */
    protected array|Closure $options = [];

    protected string $idsFieldName = 'ids';

    protected function setUp(): void
    {
        $this->icon = 'link';

        $this->handle(function (mixed $target, array $input, Request $request): ActionResult {
            if ($this->relationName === '') {
                throw new InvalidArgumentException('RelationAction requires ->relation(...) to be configured.');
            }

            /** @var list<string|int> $ids */
            $ids = array_values((array) ($input[$this->idsFieldName] ?? []));
            $models = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);

            foreach ($models as $model) {
                if (! $model instanceof Model || ! method_exists($model, $this->relationName)) {
                    continue;
                }

                $relation = $model->{$this->relationName}();

                match ($this->relationMode) {
                    'attach' => method_exists($relation, 'syncWithoutDetaching')
                        ? $relation->syncWithoutDetaching($ids)
                        : $relation->attach($ids),
                    'detach' => $relation->detach($ids),
                    default => $relation->sync($ids),
                };
            }

            if ($target instanceof Collection) {
                return ActionResult::success("Updated relation [{$this->relationName}] on {$models->count()} record(s).")
                    ->clearSelection()
                    ->refreshTable();
            }

            return ActionResult::success("Updated relation [{$this->relationName}].")
                ->refreshRow($models->first());
        });
    }

    public function relation(string $relation): static
    {
        $this->relationName = $relation;

        return $this;
    }

    public function mode(ExecutionMode|string $mode): static
    {
        if ($mode instanceof ExecutionMode) {
            return parent::mode($mode);
        }

        $normalized = strtolower($mode);

        if (! in_array($normalized, ['attach', 'detach', 'sync'], true)) {
            throw new InvalidArgumentException("Invalid RelationAction mode [{$mode}]. Expected attach, detach, or sync.");
        }

        $this->relationMode = $normalized;

        return $this;
    }

    public function attach(): static
    {
        return $this->mode('attach');
    }

    public function detach(): static
    {
        return $this->mode('detach');
    }

    public function sync(): static
    {
        return $this->mode('sync');
    }

    /**
     * @param  array<int|string, string>|Closure(Request): array<int|string, string>  $options
     */
    public function options(array|Closure $options): static
    {
        $this->options = $options;
        $this->rebuildFieldSchema();

        return $this;
    }

    public function idsField(string $fieldName = 'ids'): static
    {
        $this->idsFieldName = $fieldName;
        $this->rebuildFieldSchema();

        return $this;
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>|null  $validateOnly
     * @return array<string, mixed>
     */
    public function validateInput(array $rawInput, Request $request, ?array $validateOnly = null): array
    {
        $resolvedOptions = $this->resolveOptionMap($request);
        $itemRules = ['required'];

        if ($resolvedOptions !== []) {
            $itemRules[] = Rule::in(array_keys($resolvedOptions));
        }

        $rules = [
            $this->idsFieldName => [$this->relationMode === 'sync' ? 'nullable' : 'required', 'array'],
            "{$this->idsFieldName}.*" => $itemRules,
        ];

        if ($this->relationMode !== 'sync') {
            $rules[$this->idsFieldName][] = 'min:1';
        }

        $attributes = [
            $this->idsFieldName => Str::headline($this->idsFieldName),
            "{$this->idsFieldName}.*" => 'selected option',
        ];
        $messages = FriendlyValidationMessages::forRules($rules, [], $attributes);
        $validator = Validator::make($rawInput, $rules, $messages, $attributes);

        if ($validator->fails()) {
            $prefixed = [];

            foreach ($validator->errors()->messages() as $key => $messages) {
                $prefixed["input.{$key}"] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }

        return $validator->validated();
    }

    private function rebuildFieldSchema(): void
    {
        $this->fields([
            ActionField::select($this->idsFieldName, ucfirst($this->relationMode).' Related Items', $this->options)
                ->required($this->relationMode !== 'sync'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function resolveOptionMap(Request $request): array
    {
        $raw = $this->options instanceof Closure ? ($this->options)($request) : $this->options;

        if (! is_array($raw)) {
            return [];
        }

        $map = [];

        foreach ($raw as $k => $v) {
            if (is_array($v) && isset($v['value'])) {
                $map[(string) $v['value']] = (string) ($v['label'] ?? $v['value']);

                continue;
            }

            $key = is_int($k) ? (string) $v : (string) $k;
            $map[$key] = (string) $v;
        }

        return $map;
    }
}
