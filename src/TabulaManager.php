<?php

declare(strict_types=1);

namespace Tabula;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Alerts\TableAlert;
use Tabula\Attachments\Providers\ArrayAttachmentProvider;
use Tabula\Attachments\Scanners\ArrayFakeAttachmentScanner;
use Tabula\Automations\RowTriggers\Stores\ArrayRowTriggerStore;
use Tabula\Comments\CommentManager;
use Tabula\Comments\CommentService;
use Tabula\Comments\Stores\ArrayCommentStore;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Contracts\FxRateProvider;
use Tabula\Contracts\HygieneStore;
use Tabula\Contracts\PartnerPortalOtpSender;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Contracts\RowTriggerStore;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exports\ScheduledExport;
use Tabula\Feeds\Stores\ArrayFeedTokenStore;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\History\ChangeHistoryManager;
use Tabula\History\Drivers\ArrayChangeHistoryDriver;
use Tabula\Hygiene\Stores\ArrayHygieneStore;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\Portals\Stores\ArrayPartnerPortalStore;

/**
 * Central package manager for contract versioning, configuration lookup, and custom driver extensions.
 */
class TabulaManager
{
    public const int CONTRACT_VERSION = 1;

    /** @var array<string, Closure> */
    private array $preferenceDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $stateDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $exportDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $rowKeyEncoderExtensions = [];

    /** @var array<string, Closure> */
    private array $exportQuotaStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $exportApprovalStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $exportAuditStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $piiRevealAuditStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $piiRevealRateLimiterExtensions = [];

    /** @var array<string, Closure> */
    private array $approvalStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $approvalSubmissionDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $aiDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $aiPromptLibraryStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $aiTokenBudgetStoreExtensions = [];

    private Closure|string|null $tenantResolver = null;

    /** @var array<string, ScheduledExport> */
    private array $scheduledExports = [];

    /** @var array<string, Closure> */
    private array $scheduledExportDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $alertDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $deliveryChannelExtensions = [];

    /** @var array<string, Closure> */
    private array $frozenSnapshotStoreExtensions = [];

    /** @var array<string, Closure> */
    private array $frozenSnapshotBlobStorageExtensions = [];

    /** @var array<string, Closure> */
    private array $commentStoreExtensions = [];

    private ?ArrayCommentStore $fakeCommentStore = null;

    /** @var array<string, TableAlert> */
    private array $registeredAlerts = [];

    /** @var array<string, Closure> */
    private array $changeHistoryDriverExtensions = [];

    /** @var array<string, Closure> */
    private array $attachmentProviderExtensions = [];

    /** @var array<string, Closure> */
    private array $attachmentScannerExtensions = [];

    /** @var array<string, Closure> */
    private array $importProfileStoreExtensions = [];

    private ?ArrayImportMappingProfileStore $fakeImportProfileStore = null;

    /** @var array<string, Closure> */
    private array $importIngestionSourceExtensions = [];

    /** @var array<string, ImportIngestionPipeline> */
    private array $registeredImportIngestions = [];

    /** @var array<string, Closure> */
    private array $fxRateProviderExtensions = [];

    private ?StaticFxRateProvider $fakeFxProvider = null;

    private ?string $previousFxDriver = null;

    /** @var array<string, Closure> */
    private array $dataSourceExtensions = [];

    /** @var array<string, Closure> */
    private array $pdfRendererExtensions = [];

    /** @var array<string, Closure> */
    private array $feedTokenStoreExtensions = [];

    private ?ArrayFeedTokenStore $fakeFeedTokenStore = null;

    private ?string $previousFeedDriver = null;

    /** @var array<string, Closure> */
    private array $partnerPortalStoreExtensions = [];

    private ?ArrayPartnerPortalStore $fakePartnerPortalStore = null;

    private ?string $previousPartnerPortalDriver = null;

    private Closure|PartnerPortalOtpSender|string|null $portalOtpSenderResolver = null;

    /** @var array<string, Closure> */
    private array $rowTriggerStoreExtensions = [];

    private ?ArrayRowTriggerStore $fakeRowTriggerStore = null;

    private ?string $previousRowTriggerStore = null;

    /** @var array<string, Closure> */
    private array $hygieneStoreExtensions = [];

    private ?ArrayHygieneStore $fakeHygieneStore = null;

    private ?string $previousHygieneStore = null;

    public function __construct(
        private readonly Container $app,
    ) {}

    public function extendPreferenceDriver(string $driver, Closure $callback): static
    {
        $this->preferenceDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function preferenceDriverExtensions(): array
    {
        return $this->preferenceDriverExtensions;
    }

    public function extendStateDriver(string $driver, Closure $callback): static
    {
        $this->stateDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function stateDriverExtensions(): array
    {
        return $this->stateDriverExtensions;
    }

    public function extendExportDriver(string $driver, Closure $callback): static
    {
        $this->exportDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function exportDriverExtensions(): array
    {
        return $this->exportDriverExtensions;
    }

    public function extendRowKeyEncoder(string $driver, Closure $callback): static
    {
        $this->rowKeyEncoderExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function rowKeyEncoderExtensions(): array
    {
        return $this->rowKeyEncoderExtensions;
    }

    public function extendExportQuotaStore(string $driver, Closure $callback): static
    {
        $this->exportQuotaStoreExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function exportQuotaStoreExtensions(): array
    {
        return $this->exportQuotaStoreExtensions;
    }

    public function extendExportApprovalStore(string $driver, Closure $callback): static
    {
        $this->exportApprovalStoreExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function exportApprovalStoreExtensions(): array
    {
        return $this->exportApprovalStoreExtensions;
    }

    public function extendExportAuditStore(string $driver, Closure $callback): static
    {
        $this->exportAuditStoreExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function exportAuditStoreExtensions(): array
    {
        return $this->exportAuditStoreExtensions;
    }

    public function extendPiiRevealAuditStore(string $driver, Closure $callback): static
    {
        $this->piiRevealAuditStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function piiRevealAuditStoreExtensions(): array
    {
        return $this->piiRevealAuditStoreExtensions;
    }

    public function extendPiiRevealRateLimiter(string $driver, Closure $callback): static
    {
        $this->piiRevealRateLimiterExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function piiRevealRateLimiterExtensions(): array
    {
        return $this->piiRevealRateLimiterExtensions;
    }

    public function extendApprovalStore(string $driver, Closure $callback): static
    {
        $this->approvalStoreExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function approvalStoreExtensions(): array
    {
        return $this->approvalStoreExtensions;
    }

    public function extendApprovalSubmissionDriver(string $driver, Closure $callback): static
    {
        $this->approvalSubmissionDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function approvalSubmissionDriverExtensions(): array
    {
        return $this->approvalSubmissionDriverExtensions;
    }

    public function extendAiDriver(string $driver, Closure $callback): static
    {
        $this->aiDriverExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function aiDriverExtensions(): array
    {
        return $this->aiDriverExtensions;
    }

    public function forgetAiDriverExtension(string $driver): static
    {
        unset($this->aiDriverExtensions[strtolower(trim($driver))]);

        return $this;
    }

    public function fakeAi(?ArrayFakeAiDriver $fake = null): ArrayFakeAiDriver
    {
        $instance = $fake ?? new ArrayFakeAiDriver;
        $this->extendAiDriver('fake', static fn (): TableAiDriver => $instance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.ai.driver', 'fake');
        }

        return $instance;
    }

    public function extendAiPromptLibraryStore(string $driver, Closure $callback): static
    {
        $this->aiPromptLibraryStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function aiPromptLibraryStoreExtensions(): array
    {
        return $this->aiPromptLibraryStoreExtensions;
    }

    public function fakeAiPromptLibrary(?ArrayAiPromptLibraryStore $fake = null): ArrayAiPromptLibraryStore
    {
        $instance = $fake ?? new ArrayAiPromptLibraryStore(
            scopeResolver: function (Request $request): ?string {
                if ($this->app->bound(AiPromptLibraryManager::class)) {
                    return $this->app->make(AiPromptLibraryManager::class)->resolveTenantScope($request);
                }

                return null;
            },
        );
        $this->extendAiPromptLibraryStore('fake', static fn (): AiPromptLibraryStore => $instance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.ai.prompt_library.driver', 'fake');
        }

        return $instance;
    }

    public function extendAiTokenBudgetStore(string $driver, Closure $callback): static
    {
        $this->aiTokenBudgetStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function aiTokenBudgetStoreExtensions(): array
    {
        return $this->aiTokenBudgetStoreExtensions;
    }

    public function resolveTenantUsing(Closure|string|null $resolver): static
    {
        $this->tenantResolver = is_string($resolver)
            ? (trim($resolver) !== '' ? trim($resolver) : null)
            : $resolver;

        return $this;
    }

    public function tenantResolver(): Closure|string|null
    {
        return $this->tenantResolver;
    }

    public function clearTenantResolver(): static
    {
        $this->tenantResolver = null;

        return $this;
    }

    public function fakeAiTokenBudgetStore(?ArrayAiTokenBudgetStore $store = null): ArrayAiTokenBudgetStore
    {
        $instance = $store ?? new ArrayAiTokenBudgetStore;
        $this->extendAiTokenBudgetStore('array', static fn (): AiTokenBudgetStore => $instance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.ai.token_budgets.store', 'array');
        }

        return $instance;
    }

    public function scheduleExport(ScheduledExport $schedule): static
    {
        $this->scheduledExports[$schedule->getKey()] = $schedule;

        return $this;
    }

    /**
     * @return array<string, ScheduledExport>
     */
    public function scheduledExports(): array
    {
        return $this->scheduledExports;
    }

    public function clearScheduledExports(): static
    {
        $this->scheduledExports = [];

        return $this;
    }

    public function extendScheduledExportDriver(string $driver, Closure $callback): static
    {
        $this->scheduledExportDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function scheduledExportDriverExtensions(): array
    {
        return $this->scheduledExportDriverExtensions;
    }

    public function extendAlertDriver(string $driver, Closure $callback): static
    {
        $this->alertDriverExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function alertDriverExtensions(): array
    {
        return $this->alertDriverExtensions;
    }

    public function extendDeliveryChannel(string $channel, Closure $callback): static
    {
        $this->deliveryChannelExtensions[$channel] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function deliveryChannelExtensions(): array
    {
        return $this->deliveryChannelExtensions;
    }

    public function registerAlert(TableAlert $alert): static
    {
        $this->registeredAlerts[$alert->getKey()] = $alert;

        return $this;
    }

    /**
     * @return array<string, TableAlert>
     */
    public function registeredAlerts(): array
    {
        return $this->registeredAlerts;
    }

    public function clearRegisteredAlerts(): static
    {
        $this->registeredAlerts = [];

        return $this;
    }

    public function extendChangeHistoryDriver(string $driver, Closure $callback): static
    {
        $this->changeHistoryDriverExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function changeHistoryDriverExtensions(): array
    {
        return $this->changeHistoryDriverExtensions;
    }

    public function fakeChangeHistory(?ArrayChangeHistoryDriver $driver = null): ArrayChangeHistoryDriver
    {
        $manager = $this->app->bound(ChangeHistoryManager::class)
            ? $this->app->make(ChangeHistoryManager::class)
            : new ChangeHistoryManager($this);

        if (! $this->app->bound(ChangeHistoryManager::class)) {
            $this->app->instance(ChangeHistoryManager::class, $manager);
        }

        $instance = $manager->fake($driver);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.change_history.driver', 'array');
        }

        return $instance;
    }

    public function clearFakeChangeHistory(): static
    {
        if ($this->app->bound(ChangeHistoryManager::class)) {
            $this->app->make(ChangeHistoryManager::class)->clearFake();
        }

        if ($this->app->bound('config') && $this->config('change_history.driver') === 'array') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.change_history.driver', 'null');
        }

        return $this;
    }

    public function extendCommentStore(string $driver, Closure $callback): static
    {
        $this->commentStoreExtensions[$driver] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function commentStoreExtensions(): array
    {
        return $this->commentStoreExtensions;
    }

    public function fakeComments(?ArrayCommentStore $store = null): ArrayCommentStore
    {
        $this->fakeCommentStore = $store ?? new ArrayCommentStore;
        CommentService::flushRequestCache();

        return $this->fakeCommentStore;
    }

    public function fakeCommentStore(): ?ArrayCommentStore
    {
        return $this->fakeCommentStore;
    }

    public function clearFakeComments(): static
    {
        $this->fakeCommentStore?->reset();
        $this->fakeCommentStore = null;

        if ($this->app->bound(CommentManager::class)) {
            $this->app->make(CommentManager::class)->resetArrayStore();
        }

        CommentService::flushRequestCache();

        return $this;
    }

    public function extendFrozenSnapshotStore(string $driver, Closure $callback): static
    {
        $this->frozenSnapshotStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function frozenSnapshotStoreExtensions(): array
    {
        return $this->frozenSnapshotStoreExtensions;
    }

    public function extendFrozenSnapshotBlobStorage(string $driver, Closure $callback): static
    {
        $this->frozenSnapshotBlobStorageExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function frozenSnapshotBlobStorageExtensions(): array
    {
        return $this->frozenSnapshotBlobStorageExtensions;
    }

    public function fakeFrozenSnapshots(
        ?ArrayFrozenSnapshotStore $store = null,
        ?ArrayFrozenSnapshotBlobStorage $blobs = null,
    ): ArrayFrozenSnapshotStore {
        $storeInstance = $store ?? new ArrayFrozenSnapshotStore;
        $blobInstance = $blobs ?? new ArrayFrozenSnapshotBlobStorage;

        $this->extendFrozenSnapshotStore('array', static fn (): FrozenSnapshotStore => $storeInstance);
        $this->extendFrozenSnapshotBlobStorage('array', static fn (): FrozenSnapshotBlobStorage => $blobInstance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.frozen_snapshots.driver', 'array');
            $repository->set('tabula.frozen_snapshots.blob.driver', 'array');
        }

        return $storeInstance;
    }

    public function extendAttachmentProvider(string $driver, Closure $callback): static
    {
        $this->attachmentProviderExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function attachmentProviderExtensions(): array
    {
        return $this->attachmentProviderExtensions;
    }

    public function extendAttachmentScanner(string $driver, Closure $callback): static
    {
        $this->attachmentScannerExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function attachmentScannerExtensions(): array
    {
        return $this->attachmentScannerExtensions;
    }

    public function fakeAttachmentScanner(?ArrayFakeAttachmentScanner $fake = null): ArrayFakeAttachmentScanner
    {
        $instance = $fake ?? new ArrayFakeAttachmentScanner;
        $this->extendAttachmentScanner('fake', static fn (): AttachmentScanner => $instance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.attachments.scan.driver', 'fake');
        }

        return $instance;
    }

    public function fakeAttachments(?ArrayAttachmentProvider $fake = null): ArrayAttachmentProvider
    {
        $instance = $fake ?? new ArrayAttachmentProvider;
        $this->extendAttachmentProvider('array', static fn (): AttachmentProvider => $instance);

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.attachments.default_provider', 'array');
        }

        return $instance;
    }

    public function extendImportProfileStore(string $driver, Closure $callback): static
    {
        $this->importProfileStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function importProfileStoreExtensions(): array
    {
        return $this->importProfileStoreExtensions;
    }

    /**
     * @param  list<ImportMappingProfileData>  $profiles
     */
    public function fakeImportProfiles(array $profiles = []): ArrayImportMappingProfileStore
    {
        $this->fakeImportProfileStore = new ArrayImportMappingProfileStore(
            seedProfiles: $profiles,
            scopeResolver: function (Request $request): ?string {
                if ($this->app->bound(ImportMappingProfileManager::class)) {
                    return $this->app->make(ImportMappingProfileManager::class)->resolveTenantScope($request);
                }

                return (new ImportMappingProfileManager($this))->resolveTenantScope($request);
            },
        );

        return $this->fakeImportProfileStore;
    }

    public function fakeImportProfileStore(): ?ArrayImportMappingProfileStore
    {
        return $this->fakeImportProfileStore;
    }

    public function clearFakeImportProfiles(): static
    {
        $this->fakeImportProfileStore = null;

        return $this;
    }

    public function extendImportIngestionSource(string $driver, Closure $callback): static
    {
        $this->importIngestionSourceExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function importIngestionSourceExtensions(): array
    {
        return $this->importIngestionSourceExtensions;
    }

    public function registerImportIngestion(ImportIngestionPipeline $pipeline): static
    {
        $this->registeredImportIngestions[$pipeline->getKey()] = $pipeline;

        return $this;
    }

    /**
     * @return array<string, ImportIngestionPipeline>
     */
    public function registeredImportIngestions(): array
    {
        return $this->registeredImportIngestions;
    }

    public function clearRegisteredImportIngestions(): static
    {
        $this->registeredImportIngestions = [];

        return $this;
    }

    public function extendFxRateProvider(string $driver, Closure $callback): static
    {
        $this->fxRateProviderExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function fxRateProviderExtensions(): array
    {
        return $this->fxRateProviderExtensions;
    }

    /**
     * @param  array<string, mixed>|StaticFxRateProvider  $rates
     */
    public function fakeFx(
        array|StaticFxRateProvider $rates = [],
        ?string $baseCurrency = null,
        string $source = 'fake',
        bool $allowInverse = true,
        CarbonImmutable|string|null $asOf = null,
    ): StaticFxRateProvider {
        $instance = $rates instanceof StaticFxRateProvider
            ? $rates
            : new StaticFxRateProvider(
                rates: $rates,
                baseCurrency: $baseCurrency,
                allowInverse: $allowInverse,
                source: $source,
                asOf: $asOf,
            );

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $current = $repository->get('tabula.fx.driver');

            if ($this->fakeFxProvider === null && is_string($current) && $current !== 'fake') {
                $this->previousFxDriver = $current;
            }

            $repository->set('tabula.fx.driver', 'fake');
        }

        $this->fakeFxProvider = $instance;
        $this->extendFxRateProvider('fake', static fn (): FxRateProvider => $instance);

        return $instance;
    }

    public function fakeFxProvider(): ?StaticFxRateProvider
    {
        return $this->fakeFxProvider;
    }

    public function clearFakeFx(): static
    {
        $this->fakeFxProvider = null;
        unset($this->fxRateProviderExtensions['fake']);

        if ($this->app->bound('config') && $this->config('fx.driver') === 'fake') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.fx.driver', $this->previousFxDriver ?? 'null');
        }

        $this->previousFxDriver = null;

        return $this;
    }

    public function extendDataSource(string $driver, Closure $callback): static
    {
        $this->dataSourceExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function dataSourceExtensions(): array
    {
        return $this->dataSourceExtensions;
    }

    public function extendPdfRenderer(string $name, Closure $callback): static
    {
        $this->pdfRendererExtensions[strtolower(trim($name))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function pdfRendererExtensions(): array
    {
        return $this->pdfRendererExtensions;
    }

    public function extendFeedTokenStore(string $driver, Closure $callback): static
    {
        $this->feedTokenStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function feedTokenStoreExtensions(): array
    {
        return $this->feedTokenStoreExtensions;
    }

    public function fakeFeeds(?ArrayFeedTokenStore $store = null): ArrayFeedTokenStore
    {
        $instance = $store ?? new ArrayFeedTokenStore;

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $current = $repository->get('tabula.feeds.driver');

            if ($this->fakeFeedTokenStore === null && is_string($current) && $current !== 'array') {
                $this->previousFeedDriver = $current;
            }

            $repository->set('tabula.feeds.driver', 'array');
        }

        $this->fakeFeedTokenStore = $instance;
        $this->extendFeedTokenStore('array', static fn (): FeedTokenStore => $instance);

        return $instance;
    }

    public function fakeFeedTokenStore(): ?ArrayFeedTokenStore
    {
        return $this->fakeFeedTokenStore;
    }

    public function clearFakeFeeds(): static
    {
        $this->fakeFeedTokenStore?->flush();
        $this->fakeFeedTokenStore = null;
        unset($this->feedTokenStoreExtensions['array']);

        if ($this->app->bound('config') && $this->config('feeds.driver') === 'array') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.feeds.driver', $this->previousFeedDriver ?? 'cache');
        }

        $this->previousFeedDriver = null;

        return $this;
    }

    public function extendPartnerPortalStore(string $driver, Closure $callback): static
    {
        $this->partnerPortalStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function partnerPortalStoreExtensions(): array
    {
        return $this->partnerPortalStoreExtensions;
    }

    public function fakePartnerPortals(?ArrayPartnerPortalStore $store = null): ArrayPartnerPortalStore
    {
        $instance = $store ?? new ArrayPartnerPortalStore;

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $current = $repository->get('tabula.partner_portals.driver');

            if ($this->fakePartnerPortalStore === null && is_string($current) && $current !== 'array') {
                $this->previousPartnerPortalDriver = $current;
            }

            $repository->set('tabula.partner_portals.driver', 'array');
        }

        $this->fakePartnerPortalStore = $instance;
        $this->extendPartnerPortalStore('array', static fn (): PartnerPortalStore => $instance);

        return $instance;
    }

    public function fakePartnerPortalStore(): ?ArrayPartnerPortalStore
    {
        return $this->fakePartnerPortalStore;
    }

    public function clearFakePartnerPortals(): static
    {
        $this->fakePartnerPortalStore?->reset();
        $this->fakePartnerPortalStore = null;
        unset($this->partnerPortalStoreExtensions['array']);

        if ($this->app->bound('config') && $this->config('partner_portals.driver') === 'array') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.partner_portals.driver', $this->previousPartnerPortalDriver ?? 'cache');
        }

        $this->previousPartnerPortalDriver = null;

        return $this;
    }

    public function sendPortalOtpUsing(Closure|PartnerPortalOtpSender|string|null $resolver): static
    {
        $this->portalOtpSenderResolver = is_string($resolver)
            ? (trim($resolver) !== '' ? trim($resolver) : null)
            : $resolver;

        return $this;
    }

    public function portalOtpSenderResolver(): Closure|PartnerPortalOtpSender|string|null
    {
        return $this->portalOtpSenderResolver;
    }

    public function clearPortalOtpSenderResolver(): static
    {
        $this->portalOtpSenderResolver = null;

        return $this;
    }

    public function extendRowTriggerStore(string $driver, Closure $callback): static
    {
        $this->rowTriggerStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function rowTriggerStoreExtensions(): array
    {
        return $this->rowTriggerStoreExtensions;
    }

    public function fakeRowTriggers(?ArrayRowTriggerStore $store = null): ArrayRowTriggerStore
    {
        $instance = $store ?? new ArrayRowTriggerStore;

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $current = $repository->get('tabula.row_triggers.store');

            if ($this->fakeRowTriggerStore === null && is_string($current) && $current !== 'array') {
                $this->previousRowTriggerStore = $current;
            }

            $repository->set('tabula.row_triggers.store', 'array');
        }

        $this->fakeRowTriggerStore = $instance;
        $this->extendRowTriggerStore('array', static fn (): RowTriggerStore => $instance);

        return $instance;
    }

    public function fakeRowTriggerStore(): ?ArrayRowTriggerStore
    {
        return $this->fakeRowTriggerStore;
    }

    public function clearFakeRowTriggers(): static
    {
        $this->fakeRowTriggerStore?->flush();
        $this->fakeRowTriggerStore = null;
        unset($this->rowTriggerStoreExtensions['array']);

        if ($this->app->bound('config') && $this->config('row_triggers.store') === 'array') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.row_triggers.store', $this->previousRowTriggerStore ?? 'cache');
        }

        $this->previousRowTriggerStore = null;

        return $this;
    }

    public function extendHygieneStore(string $driver, Closure $callback): static
    {
        $this->hygieneStoreExtensions[strtolower(trim($driver))] = $callback;

        return $this;
    }

    /**
     * @return array<string, Closure>
     */
    public function hygieneStoreExtensions(): array
    {
        return $this->hygieneStoreExtensions;
    }

    public function fakeHygiene(?ArrayHygieneStore $store = null): ArrayHygieneStore
    {
        $instance = $store ?? new ArrayHygieneStore;

        if ($this->app->bound('config')) {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $current = $repository->get('tabula.hygiene.store');

            if ($this->fakeHygieneStore === null && is_string($current) && $current !== 'array') {
                $this->previousHygieneStore = $current;
            }

            $repository->set('tabula.hygiene.store', 'array');
        }

        $this->fakeHygieneStore = $instance;
        $this->extendHygieneStore('array', static fn (): HygieneStore => $instance);

        return $instance;
    }

    public function fakeHygieneStore(): ?ArrayHygieneStore
    {
        return $this->fakeHygieneStore;
    }

    public function clearFakeHygiene(): static
    {
        $this->fakeHygieneStore?->clear();
        $this->fakeHygieneStore = null;
        unset($this->hygieneStoreExtensions['array']);

        if ($this->app->bound('config') && $this->config('hygiene.store') === 'array') {
            /** @var ConfigRepository $repository */
            $repository = $this->app->make('config');
            $repository->set('tabula.hygiene.store', $this->previousHygieneStore ?? 'cache');
        }

        $this->previousHygieneStore = null;

        return $this;
    }

    public function contractVersion(): int
    {
        return self::CONTRACT_VERSION;
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        if (! $this->app->bound('config')) {
            return $default;
        }

        /** @var ConfigRepository $repository */
        $repository = $this->app->make('config');
        $fullKey = $key === null || $key === '' ? 'tabula' : "tabula.{$key}";

        return $repository->get($fullKey, $default);
    }
}
