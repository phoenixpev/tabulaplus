<?php

declare(strict_types=1);

namespace Tabula\Search;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Traits\Macroable;
use Tabula\Enums\SearchMode;

/**
 * Fluent global search configuration for an AbstractTable.
 */
class SearchConfig
{
    use Macroable;

    protected bool $auto = false;

    /** @var list<string> */
    protected array $columns = [];

    protected ?string $placeholder = null;

    protected int $debounceMs;

    protected int $minLength = 1;

    protected int $maxLength;

    protected SearchMode $mode = SearchMode::Contains;

    protected bool $structured = false;

    protected ?Closure $queryCallback = null;

    final protected function __construct(bool $auto = false)
    {
        $this->auto = $auto;

        $config = $this->resolveConfig();
        $debounce = $config?->get('tabula.defaults.search_debounce_ms', 250);
        $maxLen = $config?->get('tabula.defaults.search_max_length', 100);

        $this->debounceMs = is_int($debounce) || is_numeric($debounce) ? (int) $debounce : 250;
        $this->maxLength = is_int($maxLen) || is_numeric($maxLen) ? (int) $maxLen : 100;
    }

    public static function make(): static
    {
        return new static(auto: false);
    }

    public static function auto(): static
    {
        return new static(auto: true);
    }

    /**
     * @param  list<string>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values($columns);
        $this->auto = false;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function debounceMs(int $ms): static
    {
        $this->debounceMs = max(0, $ms);

        return $this;
    }

    public function minLength(int $length): static
    {
        $this->minLength = max(1, $length);

        return $this;
    }

    public function maxLength(int $length): static
    {
        $this->maxLength = max(1, $length);

        return $this;
    }

    public function mode(SearchMode $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function structured(bool $enabled = true): static
    {
        $this->structured = $enabled;

        return $this;
    }

    public function isStructured(): bool
    {
        return $this->structured;
    }

    public function query(Closure $callback): static
    {
        $this->queryCallback = $callback;

        return $this;
    }

    public function isAuto(): bool
    {
        return $this->auto;
    }

    /**
     * @return list<string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    public function getDebounceMs(): int
    {
        return $this->debounceMs;
    }

    public function getMinLength(): int
    {
        return $this->minLength;
    }

    public function getMaxLength(): int
    {
        return $this->maxLength;
    }

    public function getMode(): SearchMode
    {
        return $this->mode;
    }

    public function getQueryCallback(): ?Closure
    {
        return $this->queryCallback;
    }

    /**
     * @return array{
     *     placeholder: string,
     *     debounce_ms: int,
     *     min_length: int,
     *     max_length: int,
     *     mode: string,
     *     structured: bool,
     * }
     */
    public function toSchema(): array
    {
        return [
            'placeholder' => $this->placeholder ?? trans('tabula::tabula.search.placeholder'),
            'debounce_ms' => $this->debounceMs,
            'min_length' => $this->minLength,
            'max_length' => $this->maxLength,
            'mode' => $this->mode->value,
            'structured' => $this->structured,
        ];
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $config = $container->make('config');

        return $config instanceof ConfigRepository ? $config : null;
    }
}
