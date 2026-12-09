<?php

declare(strict_types=1);

namespace Tabula\CustomFields;

use InvalidArgumentException;
use Tabula\Support\JsonPathSql;

/**
 * Immutable storage descriptor specifying JSON column path or EAV relationship persistence for a custom field.
 */
final readonly class CustomFieldStorage
{
    public const string MODE_JSON = 'json';

    public const string MODE_EAV = 'eav';

    private function __construct(
        public string $mode,
        public ?string $jsonColumn = null,
        public ?string $jsonKey = null,
        public ?string $eavRelation = null,
        public string $eavKeyColumn = 'field_key',
        public string $eavValueColumn = 'value',
        public ?string $eavFieldId = null,
    ) {}

    /**
     * Store at a JSON column path, e.g. column="custom_fields", path="renewal_tier" or "billing->po_number".
     */
    public static function json(string $column, string $path): self
    {
        $trimmedCol = trim($column);
        $trimmedPath = trim($path);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $trimmedCol) !== 1) {
            throw new InvalidArgumentException("Invalid JSON base column [{$column}].");
        }

        if ($trimmedPath === '') {
            throw new InvalidArgumentException('JSON custom field path must not be empty.');
        }

        $normalized = JsonPathSql::toEloquentAttribute("{$trimmedCol}->{$trimmedPath}");
        $relativePath = substr($normalized, strlen($trimmedCol) + 2);

        return new self(
            mode: self::MODE_JSON,
            jsonColumn: $trimmedCol,
            jsonKey: $relativePath,
        );
    }

    /**
     * Store in an EAV HasMany or MorphMany relation on the table's root model.
     */
    public static function eav(
        string $relation = 'customFieldValues',
        string $keyColumn = 'field_key',
        string $valueColumn = 'value',
        ?string $fieldId = null,
    ): self {
        foreach (['relation' => $relation, 'keyColumn' => $keyColumn, 'valueColumn' => $valueColumn] as $arg => $val) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $val) !== 1) {
                throw new InvalidArgumentException("Invalid EAV {$arg} identifier [{$val}].");
            }
        }

        return new self(
            mode: self::MODE_EAV,
            eavRelation: $relation,
            eavKeyColumn: $keyColumn,
            eavValueColumn: $valueColumn,
            eavFieldId: $fieldId !== null && $fieldId !== '' ? $fieldId : null,
        );
    }

    public function toJsonPath(): ?string
    {
        if ($this->mode !== self::MODE_JSON || $this->jsonColumn === null || $this->jsonKey === null) {
            return null;
        }

        return JsonPathSql::toEloquentAttribute("{$this->jsonColumn}->{$this->jsonKey}");
    }

    public function fingerprint(): string
    {
        if ($this->mode === self::MODE_JSON) {
            return 'json:'.($this->toJsonPath() ?? '');
        }

        return implode(':', [
            'eav',
            $this->eavRelation ?? '',
            $this->eavKeyColumn,
            $this->eavValueColumn,
            $this->eavFieldId ?? '',
        ]);
    }
}
