<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * First-party signed JSON webhook delivery channel emitting canonical envelopes with HMAC-SHA256
 * signatures, replay-protection timestamps, stable delivery IDs, SSRF protection, and bounded retries.
 */
final class WebhookDeliveryChannel extends AbstractNamedTargetChannel
{
    public function key(): string
    {
        return 'webhook';
    }

    public function label(): string
    {
        return $this->translateLabel('Webhook');
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->schedule->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $tableName = $payload->table->name();
        $occurredAt = CarbonImmutable::now('UTC');

        $data = [
            'schedule_id' => $payload->schedule->id,
            'schedule_name' => $payload->schedule->name,
            'format' => $payload->format,
            'row_count' => $payload->rowCount,
            'filename' => $payload->exportRecord['filename'] ?? null,
            'download_url' => $payload->exportRecord['download_url'] ?? null,
        ];

        $this->dispatchEnvelope(
            $targets,
            'scheduled_export.ready',
            $deliveryId,
            $occurredAt,
            $tableName,
            $payload->tenantScope,
            $data,
            'schedule',
        );
    }

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->alert->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $tableName = $payload->table->name();
        $event = $payload->isRecovery ? 'alert.resolved' : 'alert.triggered';

        $data = [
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
        ];

        $this->dispatchEnvelope(
            $targets,
            $event,
            $deliveryId,
            $payload->evaluatedAt->utc(),
            $tableName,
            $payload->tenantScope,
            $data,
            'alert',
        );
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $tableName = $payload->table->name();

        $data = [
            'trigger_key' => $payload->triggerKey,
            'trigger_label' => $payload->triggerLabel,
            'trigger_event' => $payload->event,
            'row_key' => $payload->rowKey,
            'changed_columns' => $payload->changedColumns,
            'row_summary' => $payload->rowSummary,
            'title' => $payload->title,
            'message' => $payload->message,
        ];

        $this->dispatchEnvelope(
            $targets,
            'row_trigger.fired',
            $payload->deliveryId,
            $payload->triggeredAt->utc(),
            $tableName,
            $payload->tenantScope,
            $data,
            'row_trigger',
        );
    }

    /**
     * @param  array<string, mixed>  $target
     */
    protected function isTargetConfigured(array $target): bool
    {
        return isset($target['url']) && is_string($target['url']) && trim($target['url']) !== '';
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets
     * @param  array<string, mixed>  $data
     */
    private function dispatchEnvelope(
        #[SensitiveParameter] array $targets,
        string $event,
        string $deliveryId,
        CarbonImmutable $occurredAt,
        string $tableName,
        ?string $tenantScope,
        array $data,
        string $kind,
    ): void {
        $envelope = [
            'schema_version' => 1,
            'delivery_id' => $deliveryId,
            'event' => $event,
            'occurred_at' => $occurredAt->toIso8601ZuluString(),
            'table' => $tableName,
            'tenant_scope' => $tenantScope,
            'data' => $data,
        ];

        $jsonBody = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) CarbonImmutable::now('UTC')->getTimestamp();
        $defaultRequireSigning = ContainerConfig::bool('tabula.automations.channels.webhook.require_signing', true);

        $delivered = 0;
        $errors = [];

        foreach ($targets as $targetKey => $target) {
            /** @var string $url */
            $url = trim((string) $target['url']);
            $requireSigning = array_key_exists('require_signing', $target)
                ? (bool) $target['require_signing']
                : $defaultRequireSigning;
            $secret = isset($target['secret']) && is_string($target['secret']) ? $target['secret'] : '';

            if ($requireSigning && $secret === '') {
                $errors[] = "{$targetKey}: signing secret is required";

                continue;
            }

            /** @var array<string, string> $customHeaders */
            $customHeaders = isset($target['headers']) && is_array($target['headers'])
                ? array_filter($target['headers'], static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH)
                : [];

            // Strip any case-variant override of reserved security/envelope headers from custom target headers.
            $headers = $this->stripCaseInsensitiveCollisions($customHeaders, [
                'content-type',
                'user-agent',
                'x-tabula-delivery',
                'x-tabula-event',
                'x-tabula-timestamp',
                'x-tabula-signature',
            ]);

            $headers['Content-Type'] = 'application/json';
            $headers['User-Agent'] = 'TabulaPlus-Webhook/1.0';
            $headers['X-Tabula-Delivery'] = $deliveryId;
            $headers['X-Tabula-Event'] = $event;
            $headers['X-Tabula-Timestamp'] = $timestamp;

            if ($secret !== '') {
                $headers['X-Tabula-Signature'] = 'sha256='.hash_hmac('sha256', "{$timestamp}.{$jsonBody}", $secret);
            }

            /** @var list<string>|null $targetAllowedHosts */
            $targetAllowedHosts = isset($target['allowed_hosts']) && is_array($target['allowed_hosts'])
                ? array_values(array_filter($target['allowed_hosts'], 'is_string'))
                : null;

            try {
                $this->sendGuardedJsonWebhook($url, $jsonBody, $headers, $targetAllowedHosts);
                $delivered++;
            } catch (UnsafeOutboundUrlException $exception) {
                if (count($targets) === 1 && $delivered === 0) {
                    throw $exception;
                }

                $errors[] = "{$targetKey}: blocked by outbound URL policy";
            } catch (Throwable $exception) {
                $secretValues = [];
                if ($secret !== '') {
                    $secretValues[] = $secret;
                }
                foreach ($headers as $headerName => $headerValue) {
                    $lowerName = strtolower(trim($headerName));
                    if (
                        in_array($lowerName, ['authorization', 'proxy-authorization', 'cookie', 'x-tabula-signature', 'x-api-key', 'api-key', 'x-webhook-secret', 'x-signature'], true)
                        || preg_match('/(?:secret|token|signature|auth|key|password|credential)/', $lowerName) === 1
                    ) {
                        $secretValues[] = $headerValue;
                    }
                }

                $safeMessage = $this->sanitizeErrorMessage($exception->getMessage(), $url, $secretValues);
                $errors[] = $safeMessage !== ''
                    ? "{$targetKey}: {$safeMessage}"
                    : "{$targetKey}: delivery failed";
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
            throw new RuntimeException('Webhook delivery failed for target(s): '.implode('; ', $errors));
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $reservedLowerNames
     * @return array<string, string>
     */
    private function stripCaseInsensitiveCollisions(array $headers, array $reservedLowerNames): array
    {
        $filtered = [];

        foreach ($headers as $name => $value) {
            if (! in_array(strtolower(trim($name)), $reservedLowerNames, true)) {
                $filtered[$name] = $value;
            }
        }

        return $filtered;
    }
}
