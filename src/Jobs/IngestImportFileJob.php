<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\ImportIngestionSource;
use Tabula\Enums\ImportMatchMode;
use Tabula\Events\ImportIngestionCompleted;
use Tabula\Exceptions\IngestionFileTooLargeException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Ingestion\ClaimedIngestionFile;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Imports\Ingestion\IngestionRunOutcome;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableResponseCache;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Throwable;

/**
 * Queued automated drop-in file ingestion job reusing ImportPreviewService, ImportMappingProfileResolver, and ImportExecutor.
 */
final class IngestImportFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>  $serializableConfigPayload
     */
    public function __construct(
        public readonly string $pipelineKey,
        public readonly string $tableClass,
        public readonly ClaimedIngestionFile $claimedFile,
        public readonly ?string $routeNamePrefix = null,
        public readonly ?string $explicitTenantScope = null,
        public readonly array $serializableConfigPayload = [],
    ) {}

    public function handle(
        ImportIngestionManager $ingestionManager,
        ImportPreviewService $previewService,
        ImportExecutor $executor,
        ImportMappingProfileResolver $profileResolver,
    ): void {
        $startedAtNs = hrtime(true);
        $ingestionConfig = ImportIngestionConfig::fromArray($this->serializableConfigPayload)
            ->pipelineKey($this->pipelineKey);
        $source = $ingestionManager->resolveForConfig($ingestionConfig);
        $tableName = class_basename($this->tableClass);

        $runAsUserId = $ingestionConfig->getRunAsUserId();
        $runAsUserClass = $ingestionConfig->getRunAsUserClass();
        $systemActorId = $ingestionConfig->getSystemActorId();
        $actorId = $runAsUserId !== null
            ? 'user:'.$runAsUserId
            : ($systemActorId ?? 'system:unconfigured');

        $executionContext = new TableExecutionContext(
            tableClass: $this->tableClass,
            userId: $runAsUserId,
            userClass: $runAsUserClass,
            guard: null,
            routeParams: [],
            parents: [],
            locale: app()->getLocale(),
            timezone: 'UTC',
            queryState: [],
            urlParamPrefix: null,
            routeNamePrefix: $this->routeNamePrefix,
            scopeChain: [],
            actorId: $actorId,
            ip: '127.0.0.1',
            scopeToken: null,
            rootTableClass: null,
            rootRoutePrefix: null,
            tenantScope: $this->explicitTenantScope ?? $ingestionConfig->getTenantScope(),
        );

        $localTempPath = null;
        $errorReportLocalPath = null;

        try {
            ['table' => $table, 'request' => $request, 'config' => $config] = $executionContext->rehydrate();
            $tableName = $table->name();

            if (! $this->resolveAndVerifyActor($request, $runAsUserId, $runAsUserClass, $systemActorId)) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'actor_unauthorized',
                    message: 'Automated ingestion actor could not be verified or is inactive.',
                    startedAtNs: $startedAtNs,
                );

                return;
            }

            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'table_unauthorized',
                    message: 'Table authorization denied for automated ingestion actor.',
                    startedAtNs: $startedAtNs,
                );

                return;
            }

            $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

            if (! $importConfig instanceof ImportConfig) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'import_disabled',
                    message: 'Import configuration is not enabled on target table.',
                    startedAtNs: $startedAtNs,
                );

                return;
            }

            if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'import_unauthorized',
                    message: 'Import authorization denied for automated ingestion actor.',
                    startedAtNs: $startedAtNs,
                );

                return;
            }

            $maxBytes = $importConfig->getMaxFileSizeKb() * 1024;

            try {
                $localTempPath = $source->downloadToTempPath($ingestionConfig, $this->claimedFile, $maxBytes);
            } catch (IngestionFileTooLargeException $e) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'file_too_large',
                    message: $e->getMessage(),
                    startedAtNs: $startedAtNs,
                );

                return;
            }

            $checksum = hash_file('sha256', $localTempPath);

            if ($checksum === false) {
                throw new RuntimeException("Unable to compute SHA-256 checksum for [{$localTempPath}].");
            }

            $tenantScope = $this->explicitTenantScope ?? $ingestionConfig->getTenantScope();
            $dedupCache = ContainerConfig::optionalCacheStore(ContainerConfig::nullableString('tabula.imports.ingestion.dedup_cache_store'));
            $dedupWindowHours = $ingestionConfig->getDedupWindowHours();
            $dedupKey = sprintf(
                'tabula:ingest:dedup:%s:%s:%s',
                $this->pipelineKey,
                $tenantScope ?? 'global',
                $checksum,
            );

            if ($ingestionConfig->shouldDeduplicateByChecksum()
                && $dedupCache !== null
                && $dedupWindowHours > 0
                && $dedupCache->has($dedupKey)) {
                $completedAt = CarbonImmutable::now('UTC');
                $message = sprintf('Skipped duplicate ingestion file [%s] (matching checksum %s).', $this->claimedFile->originalFilename, $checksum);
                $outcome = new IngestionRunOutcome(
                    pipelineKey: $this->pipelineKey,
                    tableName: $tableName,
                    runId: $this->claimedFile->runId,
                    status: 'skipped',
                    filename: $this->claimedFile->originalFilename,
                    checksumSha256: $checksum,
                    durationMs: $this->elapsedMs($startedAtNs),
                    reasonCode: 'duplicate_checksum',
                    message: $message,
                    completedAt: $completedAt,
                );
                $archivedPath = $source->markQuarantined($ingestionConfig, $this->claimedFile, $outcome, null);

                ImportIngestionCompleted::dispatch(
                    pipelineKey: $this->pipelineKey,
                    tableName: $tableName,
                    runId: $this->claimedFile->runId,
                    status: 'skipped',
                    filename: $this->claimedFile->originalFilename,
                    archivedPath: $archivedPath,
                    reasonCode: 'duplicate_checksum',
                    message: $message,
                );

                return;
            }

            try {
                $parsed = $previewService->parseLocalFile(
                    localPath: $localTempPath,
                    originalFilename: $this->claimedFile->originalFilename,
                    importConfig: $importConfig,
                    request: $request,
                    sheetMappings: null,
                    captureUnmappedSheets: true,
                );
            } catch (ValidationException $e) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'invalid_file',
                    message: $e->getMessage(),
                    startedAtNs: $startedAtNs,
                    checksumSha256: $checksum,
                );

                return;
            }

            $headers = $parsed['headers'];
            $rawRows = $parsed['rows'];
            $companionSheets = $parsed['companion_sheets'];
            $detectedSheets = $parsed['detected_sheets'];
            $primarySheetName = $parsed['primary_sheet_name'];
            $sheetNames = $this->extractDetectedSheetNames($detectedSheets, $companionSheets);

            $explicitProfileId = $ingestionConfig->getProfileId();
            $matchResult = null;

            if ($explicitProfileId !== null) {
                $matchResult = $profileResolver->resolveForIngestion(
                    table: $table,
                    importConfig: $importConfig,
                    syntheticRequest: $request,
                    headers: $headers,
                    detectedSheetNames: $sheetNames,
                    explicitProfileId: $explicitProfileId,
                    autoMatch: false,
                    tenantScope: $tenantScope,
                );

                if ($matchResult === null) {
                    $this->quarantineAndDispatch(
                        source: $source,
                        ingestionConfig: $ingestionConfig,
                        tableName: $tableName,
                        reasonCode: 'profile_not_found',
                        message: "Configured import mapping profile [{$explicitProfileId}] was not found or is inaccessible.",
                        startedAtNs: $startedAtNs,
                        profileId: $explicitProfileId,
                        checksumSha256: $checksum,
                    );

                    return;
                }
            } elseif ($importConfig->hasMappingProfiles()) {
                if (! $ingestionConfig->shouldAutoMatchProfiles()) {
                    $this->quarantineAndDispatch(
                        source: $source,
                        ingestionConfig: $ingestionConfig,
                        tableName: $tableName,
                        reasonCode: 'no_matching_profile',
                        message: 'Automated ingestion requires a configured profileId or autoMatchProfiles enabled.',
                        startedAtNs: $startedAtNs,
                        checksumSha256: $checksum,
                    );

                    return;
                }

                $matchResult = $profileResolver->resolveForIngestion(
                    table: $table,
                    importConfig: $importConfig,
                    syntheticRequest: $request,
                    headers: $headers,
                    detectedSheetNames: $sheetNames,
                    explicitProfileId: null,
                    autoMatch: true,
                    minConfidence: $ingestionConfig->getMinAutoMatchConfidence(),
                    tenantScope: $tenantScope,
                );

                if ($matchResult === null) {
                    $this->quarantineAndDispatch(
                        source: $source,
                        ingestionConfig: $ingestionConfig,
                        tableName: $tableName,
                        reasonCode: 'no_matching_profile',
                        message: 'No authorized import mapping profile matched file headers above confidence threshold.',
                        startedAtNs: $startedAtNs,
                        checksumSha256: $checksum,
                    );

                    return;
                }
            } elseif (! $ingestionConfig->shouldAutoMatchProfiles()) {
                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'no_matching_profile',
                    message: 'Automated ingestion auto-matching is disabled and no mapping profile was specified.',
                    startedAtNs: $startedAtNs,
                    checksumSha256: $checksum,
                );

                return;
            }

            $profile = $matchResult?->profile;
            $profileId = $profile?->id;

            $slotInput = match (true) {
                $matchResult !== null && $matchResult->resolvedSlotMappings !== [] => $matchResult->resolvedSlotMappings,
                $profile !== null && $profile->slotMappings !== [] => $profile->slotMappings,
                default => null,
            };
            $detectedSlotMappings = $previewService->detectSlotMappings($importConfig, $headers, $slotInput);

            $mappingInput = match (true) {
                $matchResult !== null && $matchResult->resolvedMapping !== [] => $matchResult->resolvedMapping,
                $profile !== null && $profile->mapping !== [] => $profile->mapping,
                default => null,
            };
            $mapping = $previewService->resolveMapping($importConfig, $headers, $mappingInput, $detectedSlotMappings);

            $sheetMappings = match (true) {
                $matchResult !== null && $matchResult->resolvedSheetMappings !== [] => $matchResult->resolvedSheetMappings,
                $profile !== null => $profile->sheetMappings,
                default => [],
            };
            $transforms = $profile?->transforms ?? [];
            $columnDefaults = $profile?->columnDefaults ?? [];
            $matchMode = $profile?->matchMode ?? ImportMatchMode::defaultForUpsertBy($importConfig->getUpsertBy());

            $evaluation = $previewService->evaluateRows(
                importConfig: $importConfig,
                headers: $headers,
                rawRows: $rawRows,
                mapping: $mapping,
                request: $request,
                slotMappings: $detectedSlotMappings,
                companionSheets: $companionSheets,
                table: $table,
                transforms: $transforms,
                columnDefaults: $columnDefaults,
                sheetMappings: $sheetMappings,
                matchMode: $matchMode,
                timezone: $config->resolveTimezone($request),
            );

            $invalidCount = (int) $evaluation['invalid_count'];

            if ($invalidCount > 0 && ! $ingestionConfig->shouldSkipInvalidRows()) {
                if ($evaluation['rejected_rows'] !== []) {
                    $errorReportLocalPath = $previewService->writeErrorReportToLocalTemp(
                        $headers,
                        $evaluation['rejected_rows'],
                        $primarySheetName,
                    );
                }

                $this->quarantineAndDispatch(
                    source: $source,
                    ingestionConfig: $ingestionConfig,
                    tableName: $tableName,
                    reasonCode: 'validation_failed',
                    message: "Automated ingestion failed validation on {$invalidCount} row(s).",
                    startedAtNs: $startedAtNs,
                    profileId: $profileId,
                    checksumSha256: $checksum,
                    invalid: $invalidCount,
                    errorReportLocalPath: $errorReportLocalPath,
                );

                return;
            }

            /** @var list<array<string, mixed>> $validRows */
            $validRows = $evaluation['valid_rows'];
            $externalParents = is_array($evaluation['external_parents'] ?? null) ? $evaluation['external_parents'] : [];
            $imported = 0;
            $updated = 0;
            $skipped = $invalidCount;
            $chunkSize = max(1, $importConfig->getChunkSize());

            foreach (array_chunk($validRows, $chunkSize) as $chunk) {
                $chunkSkipped = 0;
                $counts = $executor->persistChunk($table, $importConfig, $chunk, $request, $matchMode, $chunkSkipped);
                $imported += $counts['imported'];
                $updated += $counts['updated'];
                $skipped += $chunkSkipped;
            }

            if ($externalParents !== []) {
                $executor->persistExternalParents($table, $importConfig, $externalParents, $request);
            }

            if ($config->usesResponseCache()) {
                TableResponseCache::flushIfConfigured($table, $config);
            }

            $executor->recordProfileUsage($importConfig, $profileId);

            if ($ingestionConfig->shouldDeduplicateByChecksum() && $dedupCache !== null && $dedupWindowHours > 0) {
                $dedupCache->put($dedupKey, $this->claimedFile->runId, CarbonImmutable::now('UTC')->addHours($dedupWindowHours));
            }

            $completedAt = CarbonImmutable::now('UTC');
            $outcome = new IngestionRunOutcome(
                pipelineKey: $this->pipelineKey,
                tableName: $tableName,
                runId: $this->claimedFile->runId,
                status: 'processed',
                filename: $this->claimedFile->originalFilename,
                profileId: $profileId,
                checksumSha256: $checksum,
                imported: $imported,
                updated: $updated,
                skipped: $skipped,
                invalid: $invalidCount,
                durationMs: $this->elapsedMs($startedAtNs),
                completedAt: $completedAt,
            );
            $archivedPath = $source->markProcessed($ingestionConfig, $this->claimedFile, $outcome);

            ImportIngestionCompleted::dispatch(
                pipelineKey: $this->pipelineKey,
                tableName: $tableName,
                runId: $this->claimedFile->runId,
                status: 'processed',
                filename: $this->claimedFile->originalFilename,
                profileId: $profileId,
                imported: $imported,
                updated: $updated,
                skipped: $skipped,
                invalid: $invalidCount,
                archivedPath: $archivedPath,
            );
        } finally {
            if ($localTempPath !== null && is_file($localTempPath)) {
                @unlink($localTempPath);
            }

            if ($errorReportLocalPath !== null && is_file($errorReportLocalPath)) {
                @unlink($errorReportLocalPath);
            }

            $executionContext->finalizeTenancy();
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        try {
            $container = Container::getInstance();

            if (! $container->bound(ImportIngestionManager::class)) {
                return;
            }

            /** @var ImportIngestionManager $ingestionManager */
            $ingestionManager = $container->make(ImportIngestionManager::class);
            $ingestionConfig = ImportIngestionConfig::fromArray($this->serializableConfigPayload)
                ->pipelineKey($this->pipelineKey);
            $source = $ingestionManager->resolveForConfig($ingestionConfig);
            $tableName = class_basename($this->tableClass);
            $message = $exception?->getMessage() ?? 'Automated ingestion job failed.';

            $outcome = new IngestionRunOutcome(
                pipelineKey: $this->pipelineKey,
                tableName: $tableName,
                runId: $this->claimedFile->runId,
                status: 'quarantined',
                filename: $this->claimedFile->originalFilename,
                reasonCode: 'job_failed',
                message: $message,
                completedAt: CarbonImmutable::now('UTC'),
            );

            $archivedPath = $source->markQuarantined($ingestionConfig, $this->claimedFile, $outcome, null);

            ImportIngestionCompleted::dispatch(
                pipelineKey: $this->pipelineKey,
                tableName: $tableName,
                runId: $this->claimedFile->runId,
                status: 'quarantined',
                filename: $this->claimedFile->originalFilename,
                archivedPath: $archivedPath,
                reasonCode: 'job_failed',
                message: $message,
            );
        } catch (Throwable) {
            // Avoid masking the terminal queue failure exception.
        }
    }

    private function resolveAndVerifyActor(
        Request $request,
        string|int|null $runAsUserId,
        ?string $runAsUserClass,
        ?string $systemActorId,
    ): bool {
        if ($runAsUserId !== null) {
            $configuredUserModel = ContainerConfig::nullableString('auth.providers.users.model');
            $resolvedClass = $runAsUserClass ?? $configuredUserModel;

            if ($resolvedClass === GenericUser::class) {
                $user = new GenericUser(['id' => $runAsUserId]);

                if (! OwnerAuthorizationGuard::isOwnerActive($user)) {
                    return false;
                }

                $request->setUserResolver(static fn (): GenericUser => $user);
                $request->attributes->set('tabula.actor_id', 'user:'.$runAsUserId);

                return true;
            }

            if (is_string($resolvedClass) && $resolvedClass !== '' && is_subclass_of($resolvedClass, Model::class)) {
                $ownerCheck = OwnerAuthorizationGuard::loadActiveOwner($resolvedClass, (string) $runAsUserId);
                $owner = $ownerCheck['owner'];

                if (! $owner instanceof Authenticatable) {
                    return false;
                }

                $request->setUserResolver(static fn (): Model&Authenticatable => $owner);
                $request->attributes->set('tabula.actor_id', 'user:'.$runAsUserId);

                return true;
            }

            return false;
        }

        if ($systemActorId !== null && $systemActorId !== '') {
            $request->attributes->set('tabula.actor_id', $systemActorId);

            return true;
        }

        return false;
    }

    private function quarantineAndDispatch(
        ImportIngestionSource $source,
        ImportIngestionConfig $ingestionConfig,
        string $tableName,
        string $reasonCode,
        string $message,
        int $startedAtNs,
        ?string $profileId = null,
        ?string $checksumSha256 = null,
        int $invalid = 0,
        ?string $errorReportLocalPath = null,
    ): void {
        $completedAt = CarbonImmutable::now('UTC');
        $outcome = new IngestionRunOutcome(
            pipelineKey: $this->pipelineKey,
            tableName: $tableName,
            runId: $this->claimedFile->runId,
            status: 'quarantined',
            filename: $this->claimedFile->originalFilename,
            profileId: $profileId,
            checksumSha256: $checksumSha256,
            invalid: $invalid,
            durationMs: $this->elapsedMs($startedAtNs),
            reasonCode: $reasonCode,
            message: $message,
            completedAt: $completedAt,
        );

        $archivedPath = $source->markQuarantined($ingestionConfig, $this->claimedFile, $outcome, $errorReportLocalPath);

        ImportIngestionCompleted::dispatch(
            pipelineKey: $this->pipelineKey,
            tableName: $tableName,
            runId: $this->claimedFile->runId,
            status: 'quarantined',
            filename: $this->claimedFile->originalFilename,
            profileId: $profileId,
            invalid: $invalid,
            archivedPath: $archivedPath,
            reasonCode: $reasonCode,
            message: $message,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $detectedSheets
     * @param  array<string, mixed>  $companionSheets
     * @return list<string>
     */
    private function extractDetectedSheetNames(array $detectedSheets, array $companionSheets): array
    {
        $sheetNames = [];

        foreach ($detectedSheets as $meta) {
            if (is_array($meta) && is_string($meta['name'] ?? null) && $meta['name'] !== '') {
                $sheetNames[] = $meta['name'];
            }
        }

        foreach (array_keys((array) ($companionSheets['unmapped'] ?? [])) as $unmappedName) {
            $unmappedStr = (string) $unmappedName;

            if ($unmappedStr !== '' && ! in_array($unmappedStr, $sheetNames, true)) {
                $sheetNames[] = $unmappedStr;
            }
        }

        return $sheetNames;
    }

    private function elapsedMs(int $startedAtNs): int
    {
        return max(0, (int) round((hrtime(true) - $startedAtNs) / 1_000_000));
    }
}
