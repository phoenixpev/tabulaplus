<?php

declare(strict_types=1);

namespace Tabula;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Facade;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Alerts\TableAlert;
use Tabula\Attachments\Providers\ArrayAttachmentProvider;
use Tabula\Attachments\Scanners\ArrayFakeAttachmentScanner;
use Tabula\Automations\RowTriggers\Stores\ArrayRowTriggerStore;
use Tabula\Comments\Stores\ArrayCommentStore;
use Tabula\Contracts\PartnerPortalOtpSender;
use Tabula\Exports\ScheduledExport;
use Tabula\Feeds\Stores\ArrayFeedTokenStore;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\History\Drivers\ArrayChangeHistoryDriver;
use Tabula\Hygiene\Stores\ArrayHygieneStore;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\Portals\Stores\ArrayPartnerPortalStore;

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
 * @method static TabulaManager extendPiiRevealAuditStore(string $driver, Closure $callback)
 * @method static array<string, Closure> piiRevealAuditStoreExtensions()
 * @method static TabulaManager extendPiiRevealRateLimiter(string $driver, Closure $callback)
 * @method static array<string, Closure> piiRevealRateLimiterExtensions()
 * @method static TabulaManager extendApprovalStore(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalStoreExtensions()
 * @method static TabulaManager extendApprovalSubmissionDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalSubmissionDriverExtensions()
 * @method static TabulaManager extendCommentStore(string $driver, Closure $callback)
 * @method static array<string, Closure> commentStoreExtensions()
 * @method static ArrayCommentStore fakeComments(?ArrayCommentStore $store = null)
 * @method static ArrayCommentStore|null fakeCommentStore()
 * @method static TabulaManager clearFakeComments()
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
 * @method static TabulaManager extendChangeHistoryDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> changeHistoryDriverExtensions()
 * @method static ArrayChangeHistoryDriver fakeChangeHistory(?ArrayChangeHistoryDriver $driver = null)
 * @method static TabulaManager clearFakeChangeHistory()
 * @method static TabulaManager extendFrozenSnapshotStore(string $driver, Closure $callback)
 * @method static array<string, Closure> frozenSnapshotStoreExtensions()
 * @method static TabulaManager extendFrozenSnapshotBlobStorage(string $driver, Closure $callback)
 * @method static array<string, Closure> frozenSnapshotBlobStorageExtensions()
 * @method static ArrayFrozenSnapshotStore fakeFrozenSnapshots(?ArrayFrozenSnapshotStore $store = null, ?ArrayFrozenSnapshotBlobStorage $blobs = null)
 * @method static TabulaManager extendAttachmentProvider(string $driver, Closure $callback)
 * @method static array<string, Closure> attachmentProviderExtensions()
 * @method static TabulaManager extendAttachmentScanner(string $driver, Closure $callback)
 * @method static array<string, Closure> attachmentScannerExtensions()
 * @method static ArrayFakeAttachmentScanner fakeAttachmentScanner(?ArrayFakeAttachmentScanner $fake = null)
 * @method static ArrayAttachmentProvider fakeAttachments(?ArrayAttachmentProvider $fake = null)
 * @method static TabulaManager extendFxRateProvider(string $driver, Closure $callback)
 * @method static array<string, Closure> fxRateProviderExtensions()
 * @method static StaticFxRateProvider fakeFx(array|StaticFxRateProvider $rates = [], ?string $baseCurrency = null, string $source = 'fake', bool $allowInverse = true, CarbonImmutable|string|null $asOf = null)
 * @method static StaticFxRateProvider|null fakeFxProvider()
 * @method static TabulaManager clearFakeFx()
 * @method static TabulaManager extendDataSource(string $driver, Closure $callback)
 * @method static array<string, Closure> dataSourceExtensions()
 * @method static TabulaManager extendPdfRenderer(string $name, Closure $callback)
 * @method static array<string, Closure> pdfRendererExtensions()
 * @method static TabulaManager extendFeedTokenStore(string $driver, Closure $callback)
 * @method static array<string, Closure> feedTokenStoreExtensions()
 * @method static ArrayFeedTokenStore fakeFeeds(?ArrayFeedTokenStore $store = null)
 * @method static ArrayFeedTokenStore|null fakeFeedTokenStore()
 * @method static TabulaManager clearFakeFeeds()
 * @method static TabulaManager extendPartnerPortalStore(string $driver, Closure $callback)
 * @method static array<string, Closure> partnerPortalStoreExtensions()
 * @method static ArrayPartnerPortalStore fakePartnerPortals(?ArrayPartnerPortalStore $store = null)
 * @method static ArrayPartnerPortalStore|null fakePartnerPortalStore()
 * @method static TabulaManager clearFakePartnerPortals()
 * @method static TabulaManager sendPortalOtpUsing(Closure|PartnerPortalOtpSender|string|null $resolver)
 * @method static Closure|PartnerPortalOtpSender|string|null portalOtpSenderResolver()
 * @method static TabulaManager clearPortalOtpSenderResolver()
 * @method static TabulaManager extendRowTriggerStore(string $driver, Closure $callback)
 * @method static array<string, Closure> rowTriggerStoreExtensions()
 * @method static ArrayRowTriggerStore fakeRowTriggers(?ArrayRowTriggerStore $store = null)
 * @method static ArrayRowTriggerStore|null fakeRowTriggerStore()
 * @method static TabulaManager clearFakeRowTriggers()
 * @method static TabulaManager extendHygieneStore(string $driver, Closure $callback)
 * @method static array<string, Closure> hygieneStoreExtensions()
 * @method static ArrayHygieneStore fakeHygiene(?ArrayHygieneStore $store = null)
 * @method static ArrayHygieneStore|null fakeHygieneStore()
 * @method static TabulaManager clearFakeHygiene()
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
