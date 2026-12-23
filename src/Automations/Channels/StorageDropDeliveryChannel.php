<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Automations\StoragePathSanitizer;
use Tabula\Exceptions\UnsafeStoragePathException;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * First-party storage drop delivery channel streaming export files and JSON payloads to allowlisted
 * Laravel Storage::disk() destinations with strict path-traversal protection.
 */
final class StorageDropDeliveryChannel extends AbstractNamedTargetChannel
{
    public function key(): string
    {
        return 'storage_drop';
    }

    public function label(): string
    {
        return $this->translateLabel('Storage drop');
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->schedule->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $sourceDisk = $payload->exportRecord['disk'] ?? null;
        $sourcePath = $payload->exportRecord['path'] ?? null;

        if (! is_string($sourceDisk) || $sourceDisk === '' || ! is_string($sourcePath) || $sourcePath === '') {
            throw new RuntimeException('Scheduled export record is missing source disk or path for storage drop.');
        }

        $deliveryId = (string) Str::ulid();
        $now = CarbonImmutable::now('UTC');
        $tableName = $payload->table->name();
        $tokens = [
            'table' => $tableName,
            'date' => $now->format('Y-m-d'),
            'datetime' => $now->format('Ymd_His'),
            'timestamp' => (string) $now->getTimestamp(),
            'tenant' => $payload->tenantScope ?? 'default',
            'export_id' => isset($payload->exportRecord['id']) && is_string($payload->exportRecord['id'])
                ? $payload->exportRecord['id']
                : $deliveryId,
            'schedule_id' => $payload->schedule->id,
            'delivery_id' => $deliveryId,
            'ext' => $payload->format,
        ];

        $delivered = 0;
        $errors = [];
        $firstException = null;

        foreach ($targets as $targetKey => $target) {
            try {
                $destDiskName = (string) $target['disk'];
                $this->assertDiskAllowed($destDiskName);

                $baseDirectory = isset($target['directory']) && is_string($target['directory']) ? $target['directory'] : '';
                $template = isset($target['filename_template']) && is_string($target['filename_template'])
                    ? $target['filename_template']
                    : '{table}/{date}_{export_id}.{ext}';

                $destPath = StoragePathSanitizer::render($baseDirectory, $template, $tokens);
                $overwrite = isset($target['overwrite']) ? (bool) $target['overwrite'] : false;
                $visibility = isset($target['visibility']) && is_string($target['visibility']) && $target['visibility'] !== ''
                    ? $target['visibility']
                    : 'private';

                $sourceStorage = Storage::disk($sourceDisk);
                $destStorage = Storage::disk($destDiskName);

                if (! $sourceStorage->exists($sourcePath)) {
                    throw new RuntimeException('Source export artifact does not exist.');
                }

                if (! $overwrite && $destStorage->exists($destPath)) {
                    $destPath = StoragePathSanitizer::withCollisionSuffix($destPath, $deliveryId);
                }

                $stream = $sourceStorage->readStream($sourcePath);
                if (! is_resource($stream)) {
                    throw new RuntimeException('Unable to open read stream for export artifact.');
                }

                try {
                    $written = $destStorage->writeStream($destPath, $stream, ['visibility' => $visibility]);
                    if ($written === false) {
                        throw new RuntimeException('Failed to write export stream to target storage disk.');
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                $delivered++;
            } catch (UnsafeStoragePathException $exception) {
                if (count($targets) === 1 && $delivered === 0) {
                    throw $exception;
                }

                $errors[] = "{$targetKey}: unsafe storage path";
            } catch (Throwable $exception) {
                $firstException ??= $exception;
                $safeMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $errors[] = $safeMessage !== ''
                    ? "{$targetKey}: storage drop delivery failed ({$safeMessage})"
                    : "{$targetKey}: storage drop delivery failed";
            }
        }

        if ($delivered > 0) {
            $this->dispatchDeliveryEvent(
                $delivered,
                'schedule',
                $tableName,
                $deliveryId,
                $payload->tenantScope,
            );
        }

        if ($errors !== []) {
            throw new RuntimeException(
                'Storage drop delivery failed for target(s): '.implode('; ', $errors),
                0,
                $firstException,
            );
        }
    }

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->alert->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $now = $payload->evaluatedAt->utc();
        $tableName = $payload->table->name();
        $event = $payload->isRecovery ? 'alert.resolved' : 'alert.triggered';

        $envelope = [
            'schema_version' => 1,
            'delivery_id' => $deliveryId,
            'event' => $event,
            'occurred_at' => $now->toIso8601ZuluString(),
            'table' => $tableName,
            'tenant_scope' => $payload->tenantScope,
            'data' => [
                'alert_id' => $payload->alert->id,
                'alert_name' => $payload->alert->name,
                'metric' => $payload->metric->key,
                'metric_label' => $payload->metric->label,
                'operator' => $payload->alert->condition->operator->value,
                'threshold' => $payload->alert->condition->threshold,
                'current_value' => $payload->currentValue,
                'previous_value' => $payload->previousValue,
                'formatted_value' => $payload->formattedValue,
                'is_recovery' => $payload->isRecovery,
            ],
        ];

        $tokens = [
            'table' => $tableName,
            'date' => $now->format('Y-m-d'),
            'datetime' => $now->format('Ymd_His'),
            'timestamp' => (string) $now->getTimestamp(),
            'tenant' => $payload->tenantScope ?? 'default',
            'export_id' => $deliveryId,
            'alert_id' => $payload->alert->id,
            'delivery_id' => $deliveryId,
            'ext' => 'json',
        ];

        $this->deliverJsonPayload($targets, $envelope, $tokens, '{table}/{date}_{alert_id}_{delivery_id}.{ext}', $deliveryId, 'alert', $tableName, $payload->tenantScope);
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $now = $payload->triggeredAt->utc();
        $tableName = $payload->table->name();

        $envelope = [
            'schema_version' => 1,
            'delivery_id' => $payload->deliveryId,
            'event' => 'row_trigger.fired',
            'occurred_at' => $now->toIso8601ZuluString(),
            'table' => $tableName,
            'tenant_scope' => $payload->tenantScope,
            'data' => [
                'trigger_key' => $payload->triggerKey,
                'trigger_label' => $payload->triggerLabel,
                'trigger_event' => $payload->event,
                'row_key' => $payload->rowKey,
                'changed_columns' => $payload->changedColumns,
                'row_summary' => $payload->rowSummary,
                'title' => $payload->title,
                'message' => $payload->message,
            ],
        ];

        $tokens = [
            'table' => $tableName,
            'date' => $now->format('Y-m-d'),
            'datetime' => $now->format('Ymd_His'),
            'timestamp' => (string) $now->getTimestamp(),
            'tenant' => $payload->tenantScope ?? 'default',
            'export_id' => $payload->deliveryId,
            'trigger_key' => $payload->triggerKey,
            'delivery_id' => $payload->deliveryId,
            'ext' => 'json',
        ];

        $this->deliverJsonPayload($targets, $envelope, $tokens, '{table}/{date}_{trigger_key}_{delivery_id}.{ext}', $payload->deliveryId, 'row_trigger', $tableName, $payload->tenantScope);
    }

    /**
     * @param  array<string, mixed>  $target
     */
    protected function isTargetConfigured(array $target): bool
    {
        if (! isset($target['disk']) || ! is_string($target['disk']) || trim($target['disk']) === '') {
            return false;
        }

        $diskName = trim($target['disk']);
        $allowedDisks = ContainerConfig::get('tabula.automations.channels.storage_drop.allowed_disks');

        if (is_array($allowedDisks)) {
            return in_array($diskName, $allowedDisks, true);
        }

        return true;
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets
     * @param  array<string, mixed>  $envelope
     * @param  array<string, string|int|null>  $tokens
     */
    private function deliverJsonPayload(
        array $targets,
        array $envelope,
        array $tokens,
        string $defaultTemplate,
        string $deliveryId,
        string $kind,
        string $tableName,
        ?string $tenantScope,
    ): void {
        $jsonBody = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $delivered = 0;
        $errors = [];
        $firstException = null;

        foreach ($targets as $targetKey => $target) {
            try {
                $destDiskName = (string) $target['disk'];
                $this->assertDiskAllowed($destDiskName);

                $baseDirectory = isset($target['directory']) && is_string($target['directory']) ? $target['directory'] : '';
                $template = isset($target['filename_template']) && is_string($target['filename_template'])
                    ? $target['filename_template']
                    : $defaultTemplate;

                $destPath = StoragePathSanitizer::render($baseDirectory, $template, $tokens);
                $overwrite = isset($target['overwrite']) ? (bool) $target['overwrite'] : false;
                $visibility = isset($target['visibility']) && is_string($target['visibility']) && $target['visibility'] !== ''
                    ? $target['visibility']
                    : 'private';

                $destStorage = Storage::disk($destDiskName);
                if (! $overwrite && $destStorage->exists($destPath)) {
                    $destPath = StoragePathSanitizer::withCollisionSuffix($destPath, $deliveryId);
                }

                $stream = fopen('php://temp', 'r+b');
                if ($stream === false) {
                    throw new RuntimeException('Unable to allocate temporary stream for storage drop payload.');
                }

                try {
                    fwrite($stream, $jsonBody);
                    rewind($stream);
                    $written = $destStorage->writeStream($destPath, $stream, ['visibility' => $visibility]);
                    if ($written === false) {
                        throw new RuntimeException('Failed to write JSON stream to target storage disk.');
                    }
                } finally {
                    fclose($stream);
                }

                $delivered++;
            } catch (UnsafeStoragePathException $exception) {
                if (count($targets) === 1 && $delivered === 0) {
                    throw $exception;
                }

                $errors[] = "{$targetKey}: unsafe storage path";
            } catch (Throwable $exception) {
                $firstException ??= $exception;
                $safeMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $errors[] = $safeMessage !== ''
                    ? "{$targetKey}: storage drop delivery failed ({$safeMessage})"
                    : "{$targetKey}: storage drop delivery failed";
            }
        }

        if ($delivered > 0) {
            $this->dispatchDeliveryEvent(
                $delivered,
                $kind,
                $tableName,
                $deliveryId,
                $tenantScope,
            );
        }

        if ($errors !== []) {
            throw new RuntimeException(
                'Storage drop delivery failed for target(s): '.implode('; ', $errors),
                0,
                $firstException,
            );
        }
    }

    private function assertDiskAllowed(string $disk): void
    {
        $allowedDisks = ContainerConfig::get('tabula.automations.channels.storage_drop.allowed_disks');

        if (is_array($allowedDisks) && ! in_array($disk, $allowedDisks, true)) {
            throw new RuntimeException("Storage disk [{$disk}] is not allowlisted for storage_drop delivery.");
        }
    }
}
