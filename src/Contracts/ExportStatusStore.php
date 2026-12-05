<?php

declare(strict_types=1);

namespace Tabula\Contracts;

/**
 * Stores and prunes queued export job status records and artifact metadata.
 */
interface ExportStatusStore
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function put(string $exportId, array $record, int $ttlMinutes): void;

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $exportId): ?array;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(string $exportId, array $attributes): void;

    public function delete(string $exportId): void;

    public function pruneExpired(): int;
}
