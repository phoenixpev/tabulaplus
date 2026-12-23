<?php

declare(strict_types=1);

namespace Tabula\Feeds\DTO;

use Carbon\CarbonImmutable;
use Tabula\AbstractTable;

/**
 * Immutable live data feed subscription record storing only SHA-256 token hashes.
 */
final readonly class FeedTokenRecord
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>  $routeParams
     * @param  array<string, mixed>  $queryState
     * @param  list<string>|null  $columns
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $tableClass,
        public string $routeNamePrefix,
        public array $routeParams,
        public ?string $tenantScope,
        public string $ownerId,
        public string $name,
        public string $format,
        public string $tokenHash,
        public string $tokenPrefix,
        public array $queryState,
        public ?array $columns,
        public int $maxRows,
        public CarbonImmutable $expiresAt,
        public ?CarbonImmutable $revokedAt = null,
        public ?CarbonImmutable $lastAccessedAt = null,
        public int $accessCount = 0,
        public ?CarbonImmutable $createdAt = null,
        public ?CarbonImmutable $updatedAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $props = get_object_vars($this);
        $props['tokenHash'] = '[redacted]';

        return $props;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        $clock = $now ?? CarbonImmutable::now('UTC');

        return $this->expiresAt->lte($clock);
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now);
    }

    public function status(?CarbonImmutable $now = null): string
    {
        if ($this->isRevoked()) {
            return 'revoked';
        }

        if ($this->isExpired($now)) {
            return 'expired';
        }

        return 'active';
    }

    public function withRevoked(CarbonImmutable $revokedAt): self
    {
        $utc = $revokedAt->utc();

        return new self(
            id: $this->id,
            tableName: $this->tableName,
            tableClass: $this->tableClass,
            routeNamePrefix: $this->routeNamePrefix,
            routeParams: $this->routeParams,
            tenantScope: $this->tenantScope,
            ownerId: $this->ownerId,
            name: $this->name,
            format: $this->format,
            tokenHash: $this->tokenHash,
            tokenPrefix: $this->tokenPrefix,
            queryState: $this->queryState,
            columns: $this->columns,
            maxRows: $this->maxRows,
            expiresAt: $this->expiresAt,
            revokedAt: $utc,
            lastAccessedAt: $this->lastAccessedAt,
            accessCount: $this->accessCount,
            createdAt: $this->createdAt,
            updatedAt: $utc,
        );
    }

    public function withAccess(CarbonImmutable $accessedAt): self
    {
        $utc = $accessedAt->utc();

        return new self(
            id: $this->id,
            tableName: $this->tableName,
            tableClass: $this->tableClass,
            routeNamePrefix: $this->routeNamePrefix,
            routeParams: $this->routeParams,
            tenantScope: $this->tenantScope,
            ownerId: $this->ownerId,
            name: $this->name,
            format: $this->format,
            tokenHash: $this->tokenHash,
            tokenPrefix: $this->tokenPrefix,
            queryState: $this->queryState,
            columns: $this->columns,
            maxRows: $this->maxRows,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt,
            lastAccessedAt: $utc,
            accessCount: $this->accessCount + 1,
            createdAt: $this->createdAt,
            updatedAt: $utc,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'table_class' => $this->tableClass,
            'route_name_prefix' => $this->routeNamePrefix,
            'route_params' => $this->routeParams,
            'tenant_scope' => $this->tenantScope,
            'owner_id' => $this->ownerId,
            'name' => $this->name,
            'format' => $this->format,
            'token_hash' => $this->tokenHash,
            'token_prefix' => $this->tokenPrefix,
            'query_state' => $this->queryState,
            'columns' => $this->columns,
            'max_rows' => $this->maxRows,
            'expires_at' => $this->expiresAt->utc()->toIso8601ZuluString(),
            'revoked_at' => $this->revokedAt?->utc()->toIso8601ZuluString(),
            'last_accessed_at' => $this->lastAccessedAt?->utc()->toIso8601ZuluString(),
            'access_count' => $this->accessCount,
            'created_at' => $this->createdAt?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updatedAt?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) ($data['table_class'] ?? '');
        /** @var array<string, mixed> $routeParams */
        $routeParams = is_array($data['route_params'] ?? null) ? $data['route_params'] : [];
        /** @var array<string, mixed> $queryState */
        $queryState = is_array($data['query_state'] ?? null) ? $data['query_state'] : [];

        $columns = null;
        if (is_array($data['columns'] ?? null)) {
            $columns = array_values(array_map(static fn (mixed $col): string => (string) $col, $data['columns']));
        }

        $tenantScope = isset($data['tenant_scope']) && is_string($data['tenant_scope']) && $data['tenant_scope'] !== ''
            ? $data['tenant_scope']
            : null;

        return new self(
            id: (string) ($data['id'] ?? ''),
            tableName: (string) ($data['table_name'] ?? ''),
            tableClass: $tableClass,
            routeNamePrefix: (string) ($data['route_name_prefix'] ?? ''),
            routeParams: $routeParams,
            tenantScope: $tenantScope,
            ownerId: (string) ($data['owner_id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            format: (string) ($data['format'] ?? 'csv'),
            tokenHash: (string) ($data['token_hash'] ?? ''),
            tokenPrefix: (string) ($data['token_prefix'] ?? ''),
            queryState: $queryState,
            columns: $columns,
            maxRows: max(1, (int) ($data['max_rows'] ?? 1000)),
            expiresAt: self::parseDate($data['expires_at'] ?? null) ?? CarbonImmutable::now('UTC'),
            revokedAt: self::parseDate($data['revoked_at'] ?? null),
            lastAccessedAt: self::parseDate($data['last_accessed_at'] ?? null),
            accessCount: max(0, (int) ($data['access_count'] ?? 0)),
            createdAt: self::parseDate($data['created_at'] ?? null),
            updatedAt: self::parseDate($data['updated_at'] ?? null),
        );
    }

    /**
     * Wire representation matching resources/js/types/wire.ts FeedSubscriptionItem.
     *
     * @return array{
     *     id: string,
     *     name: string,
     *     format: string,
     *     token_prefix: string,
     *     columns: list<string>,
     *     expires_at: string,
     *     revoked_at: string|null,
     *     last_accessed_at: string|null,
     *     access_count: int,
     *     created_at: string,
     *     status: string,
     * }
     */
    public function toWireArray(?CarbonImmutable $now = null): array
    {
        $createdAt = ($this->createdAt ?? CarbonImmutable::now('UTC'))->utc()->toIso8601ZuluString();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'format' => $this->format,
            'token_prefix' => $this->tokenPrefix,
            'columns' => $this->columns ?? [],
            'expires_at' => $this->expiresAt->utc()->toIso8601ZuluString(),
            'revoked_at' => $this->revokedAt?->utc()->toIso8601ZuluString(),
            'last_accessed_at' => $this->lastAccessedAt?->utc()->toIso8601ZuluString(),
            'access_count' => $this->accessCount,
            'created_at' => $createdAt,
            'status' => $this->status($now),
        ];
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->utc();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc();
    }
}
