<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertMetric;
use Tabula\Alerts\TableAlertRecord;

/**
 * Immutable delivery payload passed to DeliveryChannelDriver::deliverAlert().
 */
final readonly class AlertDeliveryPayload
{
    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function __construct(
        public TableAlertRecord $alert,
        public AlertMetric $metric,
        public AbstractTable $table,
        public Authenticatable $owner,
        public Request $request,
        public RecipientPolicy $policy,
        public ?string $tenantScope,
        public int|float|null $currentValue,
        public int|float|null $previousValue,
        public ?string $formattedValue,
        public bool $isRecovery,
        public CarbonImmutable $evaluatedAt,
    ) {}
}
