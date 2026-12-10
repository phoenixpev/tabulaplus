<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\Transforms\ImportTransform;

/**
 * Fluent builder for zero-DB code-defined import mapping profile presets.
 */
final class ImportMappingProfilePreset
{
    private ?string $description = null;

    private bool $isDefault = false;

    /** @var array<string, string> */
    private array $mapping = [];

    /** @var array<string, string> */
    private array $headerAliases = [];

    /** @var array<string, list<string>> */
    private array $slotMappings = [];

    /** @var array<string, string> */
    private array $sheetMappings = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $transforms = [];

    /** @var array<string, string|int|float|bool|null> */
    private array $columnDefaults = [];

    private ImportMatchMode $matchMode = ImportMatchMode::Upsert;

    private function __construct(
        private readonly string $id,
        private readonly string $name,
    ) {}

    public static function make(string $id, string $name): self
    {
        $trimmedId = trim($id);
        $normalizedId = str_starts_with($trimmedId, 'preset:')
            ? $trimmedId
            : 'preset:'.$trimmedId;

        return new self($normalizedId, trim($name));
    }

    public function description(?string $description): self
    {
        $this->description = $description !== null && trim($description) !== ''
            ? trim($description)
            : null;

        return $this;
    }

    public function isDefault(bool $isDefault = true): self
    {
        $this->isDefault = $isDefault;

        return $this;
    }

    /**
     * @param  array<string, string>  $mapping
     */
    public function mapping(array $mapping): self
    {
        $normalized = [];

        foreach ($mapping as $colKey => $header) {
            $col = trim((string) $colKey);
            $hdr = trim((string) $header);

            if ($col !== '' && $hdr !== '') {
                $normalized[$col] = $hdr;
            }
        }

        $this->mapping = $normalized;

        return $this;
    }

    /**
     * Accept either aliasHeader => colKey (wire format) or colKey => list<aliasHeader>.
     *
     * @param  array<string, string|list<string>>  $aliases
     */
    public function headerAliases(array $aliases): self
    {
        $normalized = [];

        foreach ($aliases as $key => $value) {
            $keyStr = trim((string) $key);

            if ($keyStr === '') {
                continue;
            }

            if (is_array($value)) {
                foreach ($value as $aliasHeader) {
                    $alias = trim((string) $aliasHeader);

                    if ($alias !== '') {
                        $normalized[$alias] = $keyStr;
                    }
                }

                continue;
            }

            $target = trim((string) $value);

            if ($target !== '') {
                $normalized[$keyStr] = $target;
            }
        }

        $this->headerAliases = $normalized;

        return $this;
    }

    /**
     * @param  array<string, list<string>>  $slotMappings
     */
    public function slotMappings(array $slotMappings): self
    {
        $normalized = [];

        foreach ($slotMappings as $colKey => $headers) {
            $col = trim((string) $colKey);

            if ($col === '' || ! is_array($headers)) {
                continue;
            }

            $clean = array_values(array_filter(
                array_map(static fn (mixed $h): string => trim((string) $h), $headers),
                static fn (string $h): bool => $h !== '',
            ));

            if ($clean !== []) {
                $normalized[$col] = $clean;
            }
        }

        $this->slotMappings = $normalized;

        return $this;
    }

    /**
     * Map workbook sheetName => childOrMatrixKey.
     *
     * @param  array<string, string>  $sheetMappings
     */
    public function sheetMappings(array $sheetMappings): self
    {
        $normalized = [];

        foreach ($sheetMappings as $sheetName => $targetKey) {
            $sheet = trim((string) $sheetName);
            $key = trim((string) $targetKey);

            if ($sheet !== '' && $key !== '') {
                $normalized[$sheet] = $key;
            }
        }

        $this->sheetMappings = $normalized;

        return $this;
    }

    /**
     * @param  array<string, list<ImportTransform|array<string, mixed>>>  $transforms
     */
    public function transforms(array $transforms): self
    {
        $normalized = [];

        foreach ($transforms as $colKey => $rules) {
            $col = trim((string) $colKey);

            if ($col === '' || ! is_array($rules)) {
                continue;
            }

            $list = [];

            foreach ($rules as $rule) {
                $list[] = $rule instanceof ImportTransform
                    ? $rule->toArray()
                    : ImportTransform::fromArray($rule, $col)->toArray();
            }

            if ($list !== []) {
                $normalized[$col] = $list;
            }
        }

        $this->transforms = $normalized;

        return $this;
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $defaults
     */
    public function defaults(array $defaults): self
    {
        return $this->columnDefaults($defaults);
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $defaults
     */
    public function columnDefaults(array $defaults): self
    {
        $normalized = [];

        foreach ($defaults as $colKey => $value) {
            $col = trim((string) $colKey);

            if ($col !== '' && ($value === null || is_scalar($value))) {
                $normalized[$col] = $value;
            }
        }

        $this->columnDefaults = $normalized;

        return $this;
    }

    public function matchMode(ImportMatchMode $matchMode): self
    {
        $this->matchMode = $matchMode;

        return $this;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getRawId(): string
    {
        return str_starts_with($this->id, 'preset:')
            ? substr($this->id, 7)
            : $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function toData(string $tableName): ImportMappingProfileData
    {
        return new ImportMappingProfileData(
            id: $this->id,
            tableName: $tableName,
            name: $this->name,
            description: $this->description,
            visibility: ImportProfileVisibility::Preset,
            isDefault: $this->isDefault,
            headerSignature: ImportMappingProfileData::computeHeaderSignature(
                $this->mapping,
                $this->headerAliases,
                $this->slotMappings,
            ),
            mapping: $this->mapping,
            headerAliases: $this->headerAliases,
            slotMappings: $this->slotMappings,
            sheetMappings: $this->sheetMappings,
            transforms: $this->transforms,
            columnDefaults: $this->columnDefaults,
            matchMode: $this->matchMode,
        );
    }
}
