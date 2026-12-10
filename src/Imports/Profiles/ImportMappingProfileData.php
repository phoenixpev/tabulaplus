<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Carbon\CarbonImmutable;
use stdClass;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;

/**
 * Immutable representation of an import mapping profile across presets, cache, array, and database stores.
 */
final readonly class ImportMappingProfileData
{
    /**
     * @param  array<string, string>  $mapping  column_key => primary CSV/XLSX header name
     * @param  array<string, string>  $headerAliases  alias_header => column_key
     * @param  array<string, list<string>>  $slotMappings  column_key => ordered FEAT-11 slot headers
     * @param  array<string, string>  $sheetMappings  workbook_sheet_name => child/matrix key
     * @param  array<string, list<array<string, mixed>>>  $transforms  column_key => ordered transform steps
     * @param  array<string, string|int|float|bool|null>  $columnDefaults  column_key => scalar/null fallback
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $name,
        public ?string $description = null,
        public ImportProfileVisibility $visibility = ImportProfileVisibility::Personal,
        public bool $isDefault = false,
        public ?string $headerSignature = null,
        public array $mapping = [],
        public array $headerAliases = [],
        public array $slotMappings = [],
        public array $sheetMappings = [],
        public array $transforms = [],
        public array $columnDefaults = [],
        public ImportMatchMode $matchMode = ImportMatchMode::Upsert,
        public ?string $ownerId = null,
        public ?string $tenantScope = null,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $updatedAt = null,
    ) {}

    public function isPreset(): bool
    {
        return $this->visibility === ImportProfileVisibility::Preset;
    }

    public function isVisibleTo(string $tableName, ?string $tenantScope, string $actorId): bool
    {
        if ($this->tableName !== $tableName || $this->tenantScope !== $tenantScope) {
            return false;
        }

        if ($this->visibility === ImportProfileVisibility::Team) {
            return true;
        }

        return $this->ownerId !== null && $this->ownerId === $actorId;
    }

    public static function compareStored(self $a, self $b): int
    {
        $defCmp = ($b->isDefault ? 1 : 0) <=> ($a->isDefault ? 1 : 0);

        if ($defCmp !== 0) {
            return $defCmp;
        }

        $aTs = $a->updatedAt?->getTimestamp() ?? 0;
        $bTs = $b->updatedAt?->getTimestamp() ?? 0;
        $tsCmp = $bTs <=> $aTs;

        if ($tsCmp !== 0) {
            return $tsCmp;
        }

        return strcmp($a->name, $b->name);
    }

    /**
     * Normalize a header name for deterministic fingerprint hashing and matching.
     */
    public static function normalizeHeader(string $header): string
    {
        $collapsed = preg_replace('/[\s_-]+/', '_', strtolower(trim($header)));

        return is_string($collapsed) ? trim($collapsed, '_') : '';
    }

    /**
     * Compute a deterministic SHA-256 fingerprint from the profile's header targets.
     *
     * @param  array<string, string>  $mapping
     * @param  array<string, string>  $headerAliases
     * @param  array<string, list<string>>  $slotMappings
     */
    public static function computeHeaderSignature(
        array $mapping,
        array $headerAliases = [],
        array $slotMappings = [],
    ): ?string {
        $normalized = [];

        foreach ($mapping as $header) {
            $token = self::normalizeHeader((string) $header);

            if ($token !== '') {
                $normalized[$token] = true;
            }
        }

        foreach ($headerAliases as $aliasHeader => $colKey) {
            $token = self::normalizeHeader((string) $aliasHeader);

            if ($token !== '') {
                $normalized[$token] = true;
            }
        }

        foreach ($slotMappings as $slotHeaders) {
            if (! is_array($slotHeaders)) {
                continue;
            }

            foreach ($slotHeaders as $slotHeader) {
                $token = self::normalizeHeader((string) $slotHeader);

                if ($token !== '') {
                    $normalized[$token] = true;
                }
            }
        }

        if ($normalized === []) {
            return null;
        }

        $tokens = array_keys($normalized);
        sort($tokens, SORT_STRING);

        return hash('sha256', implode("\0", $tokens));
    }

    public function withSignature(
        ?string $id = null,
        ?bool $isDefault = null,
        ?string $ownerId = null,
        ?string $tenantScope = null,
        ?CarbonImmutable $createdAt = null,
        ?CarbonImmutable $updatedAt = null,
    ): self {
        return new self(
            id: $id ?? $this->id,
            tableName: $this->tableName,
            name: $this->name,
            description: $this->description,
            visibility: $this->visibility,
            isDefault: $isDefault ?? $this->isDefault,
            headerSignature: $this->headerSignature ?? self::computeHeaderSignature(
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
            ownerId: $ownerId ?? $this->ownerId,
            tenantScope: $tenantScope ?? $this->tenantScope,
            createdAt: $createdAt ?? $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    /**
     * Serialize empty PHP associative maps as stdClass so HTTP JSON always emits {}.
     *
     * @param  array<mixed>  $map
     */
    public static function mapOrObject(array $map): array|stdClass
    {
        return $map === [] ? new stdClass : $map;
    }

    /**
     * Serialize to the Frozen Contract ImportMappingProfile wire shape.
     *
     * @return array<string, mixed>
     */
    public function toWireArray(
        bool $canEdit = false,
        bool $canDelete = false,
        bool $asJsonObjects = false,
    ): array {
        $transformsPayload = $this->transforms;

        if ($asJsonObjects && $transformsPayload !== []) {
            foreach ($transformsPayload as $colKey => $rules) {
                if (! is_array($rules)) {
                    continue;
                }

                $formattedRules = [];

                foreach ($rules as $rule) {
                    if (! is_array($rule)) {
                        continue;
                    }

                    $entry = ['type' => (string) ($rule['type'] ?? '')];

                    if (isset($rule['params']) && is_array($rule['params'])) {
                        $params = $rule['params'];

                        if (isset($params['map']) && is_array($params['map'])) {
                            $params['map'] = self::mapOrObject($params['map']);
                        }

                        $entry['params'] = self::mapOrObject($params);
                    }

                    $formattedRules[] = $entry;
                }

                $transformsPayload[$colKey] = $formattedRules;
            }
        }

        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'name' => $this->name,
            'description' => $this->description,
            'visibility' => $this->visibility->value,
            'is_preset' => $this->isPreset(),
            'is_default' => $this->isDefault,
            'header_signature' => $this->headerSignature,
            'mapping' => $asJsonObjects ? self::mapOrObject($this->mapping) : $this->mapping,
            'header_aliases' => $asJsonObjects ? self::mapOrObject($this->headerAliases) : $this->headerAliases,
            'slot_mappings' => $asJsonObjects ? self::mapOrObject($this->slotMappings) : $this->slotMappings,
            'sheet_mappings' => $asJsonObjects ? self::mapOrObject($this->sheetMappings) : $this->sheetMappings,
            'transforms' => $asJsonObjects ? self::mapOrObject($transformsPayload) : $transformsPayload,
            'column_defaults' => $asJsonObjects ? self::mapOrObject($this->columnDefaults) : $this->columnDefaults,
            'match_mode' => $this->matchMode->value,
            'can_edit' => $this->isPreset() ? false : $canEdit,
            'can_delete' => $this->isPreset() ? false : $canDelete,
            'owner_id' => $this->ownerId,
            'tenant_scope' => $this->tenantScope,
            'created_at' => $this->createdAt?->toIso8601String(),
            'updated_at' => $this->updatedAt?->toIso8601String(),
        ];
    }

    /**
     * Internal storage array (no stdClass objects so cache/JSON encoding round-trips cleanly).
     *
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'name' => $this->name,
            'description' => $this->description,
            'visibility' => $this->visibility->value,
            'is_default' => $this->isDefault,
            'header_signature' => $this->headerSignature,
            'mapping' => $this->mapping,
            'header_aliases' => $this->headerAliases,
            'slot_mappings' => $this->slotMappings,
            'sheet_mappings' => $this->sheetMappings,
            'transforms' => $this->transforms,
            'column_defaults' => $this->columnDefaults,
            'match_mode' => $this->matchMode->value,
            'owner_id' => $this->ownerId,
            'tenant_scope' => $this->tenantScope,
            'created_at' => $this->createdAt?->toIso8601String(),
            'updated_at' => $this->updatedAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStorageArray(array $data): self
    {
        $visibility = ImportProfileVisibility::tryFrom((string) ($data['visibility'] ?? 'personal'))
            ?? ImportProfileVisibility::Personal;
        $matchMode = ImportMatchMode::tryFrom((string) ($data['match_mode'] ?? 'upsert'))
            ?? ImportMatchMode::Upsert;

        $createdAt = self::parseTimestamp($data['created_at'] ?? null);
        $updatedAt = self::parseTimestamp($data['updated_at'] ?? null);

        return new self(
            id: (string) ($data['id'] ?? ''),
            tableName: (string) ($data['table_name'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
            visibility: $visibility,
            isDefault: (bool) ($data['is_default'] ?? false),
            headerSignature: is_string($data['header_signature'] ?? null) && $data['header_signature'] !== ''
                ? $data['header_signature']
                : null,
            mapping: self::stringMap($data['mapping'] ?? []),
            headerAliases: self::stringMap($data['header_aliases'] ?? []),
            slotMappings: self::stringListMap($data['slot_mappings'] ?? []),
            sheetMappings: self::stringMap($data['sheet_mappings'] ?? []),
            transforms: is_array($data['transforms'] ?? null) ? $data['transforms'] : [],
            columnDefaults: self::scalarMap($data['column_defaults'] ?? []),
            matchMode: $matchMode,
            ownerId: is_string($data['owner_id'] ?? null) && $data['owner_id'] !== '' ? $data['owner_id'] : null,
            tenantScope: is_string($data['tenant_scope'] ?? null) && $data['tenant_scope'] !== '' ? $data['tenant_scope'] : null,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    private static function parseTimestamp(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $k => $v) {
            if (is_string($k) && $k !== '' && is_scalar($v)) {
                $val = trim((string) $v);

                if ($val !== '') {
                    $result[$k] = $val;
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function stringListMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $k => $list) {
            if (! is_string($k) || $k === '' || ! is_array($list)) {
                continue;
            }

            $clean = [];

            foreach ($list as $item) {
                if (is_scalar($item)) {
                    $trimmed = trim((string) $item);

                    if ($trimmed !== '') {
                        $clean[] = $trimmed;
                    }
                }
            }

            if ($clean !== []) {
                $result[$k] = $clean;
            }
        }

        return $result;
    }

    /**
     * @return array<string, string|int|float|bool|null>
     */
    private static function scalarMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $k => $v) {
            if (is_string($k) && $k !== '' && ($v === null || is_scalar($v))) {
                $result[$k] = $v;
            }
        }

        return $result;
    }
}
