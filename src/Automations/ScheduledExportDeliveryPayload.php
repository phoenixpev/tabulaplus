<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Exports\ScheduledExportRecord;

/**
 * Immutable delivery payload passed to DeliveryChannelDriver::deliverScheduledExport().
 */
final readonly class ScheduledExportDeliveryPayload
{
    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $exportRecord
     */
    public function __construct(
        public ScheduledExportRecord $schedule,
        public AbstractTable $table,
        public Authenticatable $owner,
        public Request $request,
        public RecipientPolicy $policy,
        public ?string $tenantScope,
        public array $exportRecord,
        public string $format,
        public int $rowCount,
    ) {}
}
