<?php

declare(strict_types=1);

namespace Tabula;

use Closure;
use Illuminate\Support\Facades\Facade;
use Tabula\Alerts\TableAlert;
use Tabula\Exports\ScheduledExport;

/**
 * @method static TabulaManager extendPreferenceDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> preferenceDriverExtensions()
 * @method static TabulaManager extendStateDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> stateDriverExtensions()
 * @method static TabulaManager extendExportDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> exportDriverExtensions()
 * @method static TabulaManager extendRowKeyEncoder(string $driver, Closure $callback)
 * @method static array<string, Closure> rowKeyEncoderExtensions()
 * @method static TabulaManager scheduleExport(ScheduledExport $schedule)
 * @method static array<string, ScheduledExport> scheduledExports()
 * @method static TabulaManager clearScheduledExports()
 * @method static TabulaManager extendScheduledExportDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> scheduledExportDriverExtensions()
 * @method static TabulaManager extendAlertDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> alertDriverExtensions()
 * @method static TabulaManager extendDeliveryChannel(string $channel, Closure $callback)
 * @method static array<string, Closure> deliveryChannelExtensions()
 * @method static TabulaManager registerAlert(TableAlert $alert)
 * @method static array<string, TableAlert> registeredAlerts()
 * @method static TabulaManager clearRegisteredAlerts()
 * @method static TabulaManager extendExportQuotaStore(string $driver, Closure $callback)
 * @method static array<string, Closure> exportQuotaStoreExtensions()
 * @method static TabulaManager extendExportApprovalStore(string $driver, Closure $callback)
 * @method static array<string, Closure> exportApprovalStoreExtensions()
 * @method static TabulaManager extendExportAuditStore(string $driver, Closure $callback)
 * @method static array<string, Closure> exportAuditStoreExtensions()
 * @method static TabulaManager extendApprovalStore(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalStoreExtensions()
 * @method static TabulaManager extendApprovalSubmissionDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalSubmissionDriverExtensions()
 * @method static int contractVersion()
 * @method static mixed config(?string $key = null, mixed $default = null)
 *
 * @see TabulaManager
 */
class Tabula extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return TabulaManager::class;
    }
}
