<?php

declare(strict_types=1);

namespace Tabula;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Alerts\TableAlert;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exports\ScheduledExport;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;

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

    /** @var array<string, TableAlert> */
    private array $registeredAlerts = [];

    /** @var array<string, Closure> */
    private array $importProfileStoreExtensions = [];

    private ?ArrayImportMappingProfileStore $fakeImportProfileStore = null;

    /** @var array<string, Closure> */
    private array $importIngestionSourceExtensions = [];

    /** @var array<string, ImportIngestionPipeline> */
    private array $registeredImportIngestions = [];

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
