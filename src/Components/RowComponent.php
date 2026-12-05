<?php

declare(strict_types=1);

namespace Tabula\Components;

use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;

/**
 * Base class for PHP-driven row wrapper components (e.g. expandable or custom-styled rows).
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 */
abstract class RowComponent
{
    use Macroable;

    public static function make(): static
    {
        return new static;
    }

    abstract public function component(): string;

    /**
     * @return array<string, mixed>
     */
    public function schemaProps(Request $request): array
    {
        return [];
    }

    /**
     * @param  TRow  $row
     * @return array<string, mixed>
     */
    public function rowProps(mixed $row, Request $request): array
    {
        return [];
    }

    /**
     * @return list<mixed>
     */
    public function interactions(): array
    {
        return [];
    }
}
