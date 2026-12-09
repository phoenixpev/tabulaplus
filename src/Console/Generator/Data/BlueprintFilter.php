<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Planned Tabula Filter entry ready for code emission.
 *
 * @internal
 */
final readonly class BlueprintFilter
{
    /**
     * @param  class-string<BackedEnum>|null  $enumClass
     * @param  array<string, string>|null  $staticOptions
     * @param  class-string<Model>|null  $asyncModelClass
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $filterClass,
        public ?string $enumClass = null,
        public ?array $staticOptions = null,
        public ?string $asyncModelClass = null,
        public ?string $asyncValueKey = null,
        public ?string $asyncLabelKey = null,
        public bool $optionsFromQuery = false,
        public bool $searchable = false,
        public int|float|null $multiplier = null,
        public bool $whereDate = false,
    ) {}
}
