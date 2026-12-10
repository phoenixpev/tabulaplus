<?php

declare(strict_types=1);

namespace Tabula;

use Closure;
use Illuminate\Support\Facades\Facade;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Alerts\TableAlert;
use Tabula\Exports\ScheduledExport;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;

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
 * @method static TabulaManager extendAiDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> aiDriverExtensions()
 * @method static ArrayFakeAiDriver fakeAi(?ArrayFakeAiDriver $fake = null)
 * @method static TabulaManager extendAiPromptLibraryStore(string $driver, Closure $callback)
 * @method static array<string, Closure> aiPromptLibraryStoreExtensions()
 * @method static ArrayAiPromptLibraryStore fakeAiPromptLibrary(?ArrayAiPromptLibraryStore $fake = null)
 * @method static TabulaManager extendAiTokenBudgetStore(string $driver, Closure $callback)
 * @method static array<string, Closure> aiTokenBudgetStoreExtensions()
 * @method static TabulaManager extendImportProfileStore(string $driver, Closure $callback)
 * @method static array<string, Closure> importProfileStoreExtensions()
 * @method static ArrayImportMappingProfileStore fakeImportProfiles(array $profiles = [])
 * @method static ?ArrayImportMappingProfileStore fakeImportProfileStore()
 * @method static TabulaManager clearFakeImportProfiles()
 * @method static TabulaManager extendImportIngestionSource(string $driver, Closure $callback)
 * @method static array<string, Closure> importIngestionSourceExtensions()
 * @method static TabulaManager registerImportIngestion(ImportIngestionPipeline $pipeline)
 * @method static array<string, ImportIngestionPipeline> registeredImportIngestions()
 * @method static TabulaManager clearRegisteredImportIngestions()
 * @method static TabulaManager resolveTenantUsing(Closure|string|null $resolver)
 * @method static Closure|string|null tenantResolver()
 * @method static TabulaManager clearTenantResolver()
 * @method static ArrayAiTokenBudgetStore fakeAiTokenBudgetStore(?ArrayAiTokenBudgetStore $store = null)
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
