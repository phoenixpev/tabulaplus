<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\CustomFields\CustomFieldDefinition;

/**
 * Contract for providing tenant-scoped custom field definitions and schema drift fingerprints.
 */
interface CustomFieldProvider
{
    /**
     * Return active custom field definitions for the given table and request/tenant.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<CustomFieldDefinition>
     */
    public function fieldsFor(AbstractTable $table, Request $request): array;

    /**
     * Return a deterministic fingerprint for the current tenant's field schema.
     * Used by TablePayloadSerializer and TableResponseCache to isolate and bust caches on schema drift.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function fingerprintFor(AbstractTable $table, Request $request): string;
}
