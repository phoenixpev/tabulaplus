<?php

declare(strict_types=1);

namespace Tabula\Imports\Transforms;

use Tabula\Enums\ImportTransformType;
use Tabula\Exceptions\InvalidImportTransformException;

/**
 * Immutable declarative cell transform rule for import mapping profiles.
 */
final readonly class ImportTransform
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public ImportTransformType $type,
        public array $params = [],
    ) {}

    public static function trim(?string $chars = null): self
    {
        return new self(
            ImportTransformType::Trim,
            $chars !== null && $chars !== '' ? ['chars' => $chars] : [],
        );
    }

    public static function lowercase(): self
    {
        return new self(ImportTransformType::Lowercase);
    }

    public static function uppercase(): self
    {
        return new self(ImportTransformType::Uppercase);
    }

    public static function titlecase(): self
    {
        return new self(ImportTransformType::Titlecase);
    }

    public static function regexReplace(string $pattern, string $replacement = ''): self
    {
        return new self(ImportTransformType::RegexReplace, [
            'pattern' => $pattern,
            'replacement' => $replacement,
        ]);
    }

    public static function defaultIfEmpty(string|int|float|bool|null $value): self
    {
        return new self(ImportTransformType::DefaultIfEmpty, [
            'value' => $value,
        ]);
    }

    public static function parseNumber(
        string $decimalSeparator = '.',
        string $thousandsSeparator = ',',
        bool $negativeParentheses = true,
    ): self {
        return new self(ImportTransformType::ParseNumber, [
            'decimal_separator' => $decimalSeparator,
            'thousands_separator' => $thousandsSeparator,
            'negative_parentheses' => $negativeParentheses,
        ]);
    }

    /**
     * @param  list<string|int|float|bool>|string  $trueValues
     * @param  list<string|int|float|bool>|string  $falseValues
     */
    public static function parseBoolean(
        array|string $trueValues = ['true', '1', 'yes', 'y', 'on'],
        array|string $falseValues = ['false', '0', 'no', 'n', 'off'],
    ): self {
        return new self(ImportTransformType::ParseBoolean, [
            'true_values' => $trueValues,
            'false_values' => $falseValues,
        ]);
    }

    public static function formatDate(
        ?string $fromFormat = null,
        string $toFormat = 'Y-m-d',
        ?string $timezone = null,
    ): self {
        $params = [
            'to_format' => $toFormat,
        ];

        if ($fromFormat !== null && $fromFormat !== '') {
            $params['from_format'] = $fromFormat;
        }

        if ($timezone !== null && $timezone !== '') {
            $params['timezone'] = $timezone;
        }

        return new self(ImportTransformType::FormatDate, $params);
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $map
     */
    public static function mapValues(
        array $map,
        string $fallback = 'keep',
        string|int|float|bool|null $defaultValue = null,
        bool $caseInsensitive = true,
    ): self {
        $params = [
            'map' => $map,
            'fallback' => $fallback,
            'case_insensitive' => $caseInsensitive,
        ];

        if ($fallback === 'default') {
            $params['default_value'] = $defaultValue;
        }

        return new self(ImportTransformType::MapValues, $params);
    }

    public static function splitDelimiter(
        string $delimiter = ',',
        int $limit = 100,
        bool $trimItems = true,
        bool $dropEmpty = true,
        bool $unique = false,
    ): self {
        return new self(ImportTransformType::SplitDelimiter, [
            'delimiter' => $delimiter,
            'limit' => $limit,
            'trim_items' => $trimItems,
            'drop_empty' => $dropEmpty,
            'unique' => $unique,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?string $columnKey = null): self
    {
        $rawType = $data['type'] ?? null;

        if (! is_string($rawType)) {
            throw InvalidImportTransformException::unknownType((string) $rawType, $columnKey);
        }

        $type = ImportTransformType::tryFrom(strtolower(trim($rawType)));

        if ($type === null) {
            throw InvalidImportTransformException::unknownType($rawType, $columnKey);
        }

        $params = $data['params'] ?? [];

        if (! is_array($params)) {
            throw InvalidImportTransformException::invalidParameter(
                'Transform params must be an associative array.',
                $columnKey,
                $type->value,
            );
        }

        return new self($type, $params);
    }

    /**
     * @return array{type: string, params?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $payload = [
            'type' => $this->type->value,
        ];

        if ($this->params !== []) {
            $payload['params'] = $this->params;
        }

        return $payload;
    }
}
