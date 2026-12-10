<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Contracts\ImportIngestionSource;
use Tabula\Exceptions\IngestionFileTooLargeException;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Laravel Storage::disk()-backed automated ingestion source with atomic Cache::lock claims, byte-capped streaming, and date-bucketed archiving.
 */
final class FilesystemDiskIngestionSource implements ImportIngestionSource
{
    private const array TEMP_SUFFIXES = ['.tmp', '.part', '.crdownload', '.uploading'];

    private const array ALLOWED_EXTENSIONS = ['csv', 'txt', 'xlsx'];

    private const int DOWNLOAD_CHUNK_BYTES = 8192;

    public function listPendingFiles(ImportIngestionConfig $config, int $maxFiles = 50): array
    {
        $disk = $this->resolveDisk($config);
        $storage = Storage::disk($disk);
        $inbox = $config->getInbox();

        try {
            $files = $storage->files($inbox);
        } catch (Throwable) {
            return [];
        }

        $nowTimestamp = CarbonImmutable::now('UTC')->getTimestamp();
        $minAge = $config->getMinFileAgeSeconds();
        $patterns = $config->getPatterns();
        $descriptors = [];

        foreach ($files as $path) {
            $filename = basename($path);

            if (! $this->isEligiblePendingFilename($filename, $patterns)) {
                continue;
            }

            try {
                $lastModified = $storage->lastModified($path);

                if (($nowTimestamp - $lastModified) < $minAge) {
                    continue;
                }

                $sizeBytes = max(0, (int) $storage->size($path));
            } catch (Throwable) {
                continue;
            }

            $descriptors[] = new IngestionFileDescriptor(
                path: $path,
                filename: $filename,
                sizeBytes: $sizeBytes,
                lastModifiedAt: CarbonImmutable::createFromTimestamp($lastModified, 'UTC'),
                disk: $disk,
            );
        }

        usort($descriptors, static function (IngestionFileDescriptor $a, IngestionFileDescriptor $b): int {
            $tsCmp = $a->lastModifiedAt->getTimestamp() <=> $b->lastModifiedAt->getTimestamp();

            return $tsCmp !== 0 ? $tsCmp : strcmp($a->path, $b->path);
        });

        return array_slice($descriptors, 0, max(1, $maxFiles));
    }

    public function claimFile(ImportIngestionConfig $config, IngestionFileDescriptor $file, string $runId): ?ClaimedIngestionFile
    {
        $disk = $this->resolveDisk($config);

        if ($file->disk !== $disk || ! $this->isSafeDescriptorForInbox($file, $config->getInbox())) {
            return null;
        }

        $lockKey = 'tabula:ingest:claim:'.hash('sha256', $disk.'|'.$file->path);

        $executeClaim = function () use ($disk, $config, $file, $runId): ?ClaimedIngestionFile {
            $storage = Storage::disk($disk);

            if (! $storage->exists($file->path)) {
                return null;
            }

            try {
                $lastModified = $storage->lastModified($file->path);
            } catch (Throwable) {
                return null;
            }

            if ((CarbonImmutable::now('UTC')->getTimestamp() - $lastModified) < $config->getMinFileAgeSeconds()) {
                return null;
            }

            $safeRunId = $this->sanitizeRunId($runId);
            $safeFilename = $this->sanitizeFilename($file->filename);
            $processingPath = $this->joinPrefix($config->getProcessing(), "{$safeRunId}_{$safeFilename}");

            try {
                $sizeBytes = max(0, (int) $storage->size($file->path));
            } catch (Throwable) {
                $sizeBytes = max(0, $file->sizeBytes);
            }

            if (! $storage->move($file->path, $processingPath)) {
                return null;
            }

            return new ClaimedIngestionFile(
                runId: $safeRunId,
                disk: $disk,
                inboxPath: $file->path,
                processingPath: $processingPath,
                originalFilename: $file->filename,
                sizeBytes: $sizeBytes,
                claimedAt: CarbonImmutable::now('UTC'),
                pipelineKey: $config->getPipelineKey(),
            );
        };

        if (Container::getInstance()->bound('cache')) {
            $lock = Cache::lock($lockKey, 30);

            if (! $lock->get()) {
                return null;
            }

            try {
                return $executeClaim();
            } finally {
                $lock->release();
            }
        }

        return $executeClaim();
    }

    public function downloadToTempPath(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, int $maxBytes): string
    {
        $disk = $this->resolveDisk($config);

        if ($claimed->disk !== $disk) {
            throw new InvalidArgumentException("Claimed ingestion file disk [{$claimed->disk}] does not match configured disk [{$disk}].");
        }

        $storage = Storage::disk($disk);
        $readStream = $storage->readStream($claimed->processingPath);

        if (! is_resource($readStream)) {
            throw new RuntimeException("Unable to open read stream for claimed ingestion file [{$claimed->processingPath}].");
        }

        $ext = strtolower(pathinfo($claimed->originalFilename, PATHINFO_EXTENSION));
        $safeExt = in_array($ext, self::ALLOWED_EXTENSIONS, true) ? $ext : 'dat';

        $baseTemp = tempnam(sys_get_temp_dir(), 'tabula_ingest_');

        if ($baseTemp === false) {
            fclose($readStream);

            throw new RuntimeException('Unable to allocate temporary file for ingestion download.');
        }

        $tempPath = $baseTemp.'.'.$safeExt;

        if (! @rename($baseTemp, $tempPath)) {
            @unlink($baseTemp);
            $tempPath = $baseTemp;
        }

        $writeStream = fopen($tempPath, 'wb');

        if (! is_resource($writeStream)) {
            fclose($readStream);
            @unlink($tempPath);

            throw new RuntimeException("Unable to open temporary ingestion file [{$tempPath}] for writing.");
        }

        $totalBytes = 0;
        $maxLimit = max(1, $maxBytes);

        try {
            while (! feof($readStream)) {
                $chunk = fread($readStream, self::DOWNLOAD_CHUNK_BYTES);

                if ($chunk === false) {
                    throw new RuntimeException("Failed reading claimed ingestion file [{$claimed->processingPath}].");
                }

                if ($chunk === '') {
                    continue;
                }

                $totalBytes += strlen($chunk);

                if ($totalBytes > $maxLimit) {
                    throw new IngestionFileTooLargeException($totalBytes, $maxLimit, $claimed->originalFilename);
                }

                $written = fwrite($writeStream, $chunk);

                if ($written === false || $written !== strlen($chunk)) {
                    throw new RuntimeException("Failed writing ingestion temporary file [{$tempPath}].");
                }
            }
        } catch (Throwable $e) {
            fclose($writeStream);
            fclose($readStream);
            @unlink($tempPath);

            throw $e;
        }

        fclose($writeStream);
        fclose($readStream);

        return $tempPath;
    }

    public function markProcessed(ImportIngestionConfig $config, ClaimedIngestionFile $claimed, IngestionRunOutcome $outcome): string
    {
        $disk = $this->resolveDisk($config);
        $storage = Storage::disk($disk);
        $completedAt = $outcome->completedAt ?? CarbonImmutable::now('UTC');
        $dateBucket = $completedAt->format('Y/m/d');
        $safeFilename = $this->sanitizeFilename($claimed->originalFilename);
        $dir = $this->joinPrefix($config->getProcessed(), $dateBucket);
        $archivedPath = $this->joinPrefix($dir, "{$claimed->runId}_{$safeFilename}");
        $receiptPath = $this->joinPrefix($dir, "{$claimed->runId}_receipt.json");

        if ($config->shouldDeleteAfterProcessing()) {
            if ($storage->exists($claimed->processingPath)) {
                $storage->delete($claimed->processingPath);
            }

            $storage->put($receiptPath, json_encode($outcome->toReceiptArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return $receiptPath;
        }

        if ($storage->exists($claimed->processingPath)) {
            $storage->move($claimed->processingPath, $archivedPath);
        }

        $storage->put($receiptPath, json_encode($outcome->toReceiptArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $archivedPath;
    }

    public function markQuarantined(
        ImportIngestionConfig $config,
        ClaimedIngestionFile $claimed,
        IngestionRunOutcome $outcome,
        ?string $errorReportLocalPath = null,
    ): string {
        $disk = $this->resolveDisk($config);
        $storage = Storage::disk($disk);
        $completedAt = $outcome->completedAt ?? CarbonImmutable::now('UTC');
        $dateBucket = $completedAt->format('Y/m/d');
        $safeFilename = $this->sanitizeFilename($claimed->originalFilename);
        $dir = $this->joinPrefix($config->getFailed(), $dateBucket);
        $quarantinedPath = $this->joinPrefix($dir, "{$claimed->runId}_{$safeFilename}");
        $failurePath = $this->joinPrefix($dir, "{$claimed->runId}_failure.json");
        $errorsPath = $this->joinPrefix($dir, "{$claimed->runId}_errors.csv");

        if ($storage->exists($claimed->processingPath)) {
            $storage->move($claimed->processingPath, $quarantinedPath);
        }

        $archivedErrorPath = null;

        if ($config->shouldArchiveErrorReport() && $errorReportLocalPath !== null && is_file($errorReportLocalPath)) {
            $stream = fopen($errorReportLocalPath, 'rb');

            if (is_resource($stream)) {
                try {
                    $storage->put($errorsPath, $stream);
                    $archivedErrorPath = $errorsPath;
                } finally {
                    fclose($stream);
                }
            }
        }

        $failurePayload = $outcome->toFailureArray();
        $failurePayload['quarantined_path'] = $quarantinedPath;

        if ($archivedErrorPath !== null) {
            $failurePayload['error_report_path'] = $archivedErrorPath;
        }

        $storage->put($failurePath, json_encode($failurePayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $quarantinedPath;
    }

    public function recoverStaleProcessingFiles(ImportIngestionConfig $config, int $staleAfterMinutes = 60): int
    {
        $disk = $this->resolveDisk($config);
        $storage = Storage::disk($disk);
        $processingPrefix = $config->getProcessing();
        $inboxPrefix = $config->getInbox();

        try {
            $files = $storage->files($processingPrefix);
        } catch (Throwable) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subMinutes(max(1, $staleAfterMinutes))->getTimestamp();
        $recovered = 0;

        foreach ($files as $file) {
            try {
                if ($storage->lastModified($file) > $cutoff) {
                    continue;
                }
            } catch (Throwable) {
                continue;
            }

            $base = basename($file);
            $restoredName = preg_match('/^[A-Za-z0-9_-]{10,64}_(.+)$/', $base, $matches) === 1
                ? $matches[1]
                : $base;
            $target = $this->joinPrefix($inboxPrefix, $restoredName);

            if ($storage->exists($target)) {
                $target = $this->joinPrefix($inboxPrefix, $base);
            }

            if (! $storage->exists($target) && $storage->move($file, $target)) {
                $recovered++;
            }
        }

        return $recovered;
    }

    public function pruneAgedArtifacts(ImportIngestionConfig $config, int $retentionDays, CarbonImmutable $now): int
    {
        if ($retentionDays < 1) {
            return 0;
        }

        try {
            $disk = $this->resolveDisk($config);
        } catch (Throwable) {
            return 0;
        }

        $storage = Storage::disk($disk);
        $cutoffTimestamp = $now->subDays($retentionDays)->getTimestamp();
        $pruned = 0;

        foreach (array_unique([$config->getProcessed(), $config->getFailed()]) as $prefix) {
            if ($prefix === '') {
                continue;
            }

            try {
                $files = $storage->allFiles($prefix);
            } catch (Throwable) {
                continue;
            }

            foreach ($files as $file) {
                try {
                    if ($storage->lastModified($file) <= $cutoffTimestamp && $storage->delete($file)) {
                        $pruned++;
                    }
                } catch (Throwable) {
                    // Ignore transient race during retention pruning.
                }
            }
        }

        return $pruned;
    }

    private function resolveDisk(ImportIngestionConfig $config): string
    {
        $disk = $config->getDisk() ?? ContainerConfig::string('tabula.imports.disk', 'local');

        if ($disk === '') {
            throw new InvalidArgumentException('Automated import ingestion disk must not be empty.');
        }

        $allowedDisks = ContainerConfig::get('tabula.imports.ingestion.allowed_disks');

        if (is_array($allowedDisks)) {
            $normalizedAllowed = array_values(array_filter(
                array_map(static fn (mixed $d): string => trim((string) $d), $allowedDisks),
                static fn (string $d): bool => $d !== '',
            ));

            if (! in_array($disk, $normalizedAllowed, true)) {
                throw new InvalidArgumentException("Automated import ingestion disk [{$disk}] is not listed in tabula.imports.ingestion.allowed_disks.");
            }
        }

        return $disk;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function isEligiblePendingFilename(string $filename, array $patterns): bool
    {
        if (! $this->isSafeFilenameString($filename)) {
            return false;
        }

        $lower = strtolower($filename);

        foreach (self::TEMP_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return false;
            }
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            return false;
        }

        $flags = defined('FNM_CASEFOLD') ? FNM_CASEFOLD : 0;

        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $filename, $flags)) {
                return true;
            }
        }

        return false;
    }

    private function isSafeDescriptorForInbox(IngestionFileDescriptor $file, string $inboxPrefix): bool
    {
        if (str_contains($file->path, "\0") || str_contains($file->path, '..') || str_contains($file->path, '\\')) {
            return false;
        }

        if (! $this->isSafeFilenameString($file->filename)) {
            return false;
        }

        $expectedPath = $this->joinPrefix($inboxPrefix, $file->filename);

        return $file->path === $expectedPath;
    }

    private function isSafeFilenameString(string $filename): bool
    {
        if ($filename === '' || str_starts_with($filename, '.')) {
            return false;
        }

        if (str_contains($filename, "\0") || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
            return false;
        }

        return true;
    }

    private function sanitizeRunId(string $runId): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $runId);

        return is_string($clean) && $clean !== '' ? substr($clean, 0, 64) : 'run';
    }

    private function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $sanitized = is_string($sanitized) ? ltrim($sanitized, '.') : '';

        if ($sanitized === '') {
            return 'import.dat';
        }

        if (strlen($sanitized) > 180) {
            $ext = pathinfo($sanitized, PATHINFO_EXTENSION);
            $suffix = $ext !== '' ? '.'.substr($ext, 0, 16) : '';
            $stem = substr($sanitized, 0, max(1, 180 - strlen($suffix)));

            return $stem.$suffix;
        }

        return $sanitized;
    }

    private function joinPrefix(string $prefix, string $leaf): string
    {
        $cleanPrefix = trim($prefix, '/');
        $cleanLeaf = ltrim($leaf, '/');

        return $cleanPrefix !== '' ? $cleanPrefix.'/'.$cleanLeaf : $cleanLeaf;
    }
}
