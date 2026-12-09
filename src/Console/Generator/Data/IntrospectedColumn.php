<?php

declare(strict_types=1);

namespace Tabula\Console\Generator\Data;

/**
 * Normalized database column metadata extracted by TableSchemaIntrospector.
 *
 * @internal
 */
final readonly class IntrospectedColumn
{
    /**
     * @param  list<string>  $sqlEnumValues
     */
    public function __construct(
        public string $name,
        public string $rawType,
        public string $typeName,
        public bool $nullable,
        public bool $autoIncrement,
        public mixed $default,
        public ?int $decimalScale,
        public array $sqlEnumValues,
        public bool $isLeadingIndexed,
        public bool $isUnique,
    ) {}
}
