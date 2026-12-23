<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\RowTriggerDeliveryPayload;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Throwable;

/**
 * First-party Microsoft Teams webhook delivery channel emitting Adaptive Card v1.4 payloads to named targets.
 */
final class TeamsDeliveryChannel extends AbstractNamedTargetChannel
{
    public function key(): string
    {
        return 'teams';
    }

    public function label(): string
    {
        return $this->translateLabel('Microsoft Teams');
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->schedule->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $tableName = $payload->table->name();
        $link = $this->includeLinks() ? $this->safeLinkUrl($payload->exportRecord['download_url'] ?? null) : null;

        $facts = [
            'Report' => $payload->schedule->name,
            'Table' => $tableName,
            'Rows' => (string) $payload->rowCount,
            'Format' => strtoupper($payload->format),
        ];

        $this->dispatchCard(
            $targets,
            'Scheduled report ready',
            null,
            $facts,
            $link !== null ? [['type' => 'Action.OpenUrl', 'title' => 'Download report', 'url' => $link]] : [],
            $deliveryId,
            'schedule',
            $tableName,
            $payload->tenantScope,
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
        $heading = $payload->isRecovery ? 'Alert resolved' : 'Alert triggered';
        $valueStr = $payload->formattedValue ?? ($payload->currentValue !== null ? (string) $payload->currentValue : 'N/A');

        $facts = [
            'Alert' => $payload->alert->name,
            'Table' => $tableName,
            'Metric' => $payload->metric->label,
            'Value' => $valueStr,
            'Condition' => $payload->alert->condition->operator->label().' '.$payload->alert->condition->threshold,
        ];

        $this->dispatchCard($targets, $heading, null, $facts, [], $deliveryId, 'alert', $tableName, $payload->tenantScope);
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $tableName = $payload->table->name();
        $facts = [
            'Trigger' => $payload->triggerLabel,
            'Table' => $tableName,
            'Event' => $payload->event,
        ];

        foreach (array_slice($payload->rowSummary, 0, 7, true) as $field => $value) {
            $facts[(string) $field] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => '—',
                default => (string) $value,
            };
        }

        $this->dispatchCard(
            $targets,
            $payload->title ?? $payload->triggerLabel,
            $payload->message,
            $facts,
            [],
            $payload->deliveryId,
            'row_trigger',
            $tableName,
            $payload->tenantScope,
        );
    }

    /**
     * @return list<string>
     */
    protected function defaultAllowedHosts(): array
    {
        return [
            '*.webhook.office.com',
            '*.logic.azure.com',
            '*.powerplatform.com',
            '*.environment.api.powerplatform.com',
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    protected function isTargetConfigured(array $target): bool
    {
        return isset($target['webhook_url']) && is_string($target['webhook_url']) && trim($target['webhook_url']) !== '';
    }

    /**
     * @param  array<string, array<string, mixed>>  $targets
     * @param  array<string, string>  $facts
     * @param  list<array<string, string>>  $actions
     */
    private function dispatchCard(
        #[SensitiveParameter] array $targets,
        string $title,
        ?string $message,
        array $facts,
        array $actions,
        string $deliveryId,
        string $kind,
        string $tableName,
        ?string $tenantScope,
    ): void {
        $body = [
            [
                'type' => 'TextBlock',
                'size' => 'Medium',
                'weight' => 'Bolder',
                'text' => $title,
                'wrap' => true,
            ],
        ];

        if ($message !== null && $message !== '') {
            $body[] = [
                'type' => 'TextBlock',
                'text' => $message,
                'wrap' => true,
            ];
        }

        $factItems = [];
        foreach ($facts as $factTitle => $factValue) {
            $factItems[] = [
                'title' => $factTitle,
                'value' => $factValue,
            ];
        }

        $body[] = [
            'type' => 'FactSet',
            'facts' => $factItems,
        ];

        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => '1.4',
            'body' => $body,
        ];

        if ($actions !== []) {
            $card['actions'] = $actions;
        }

        $envelope = [
            'type' => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => $card,
                ],
            ],
        ];

        $jsonBody = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $delivered = 0;
        $errors = [];

        foreach ($targets as $targetKey => $target) {
            /** @var string $url */
            $url = trim((string) $target['webhook_url']);
            /** @var list<string>|null $targetAllowedHosts */
            $targetAllowedHosts = isset($target['allowed_hosts']) && is_array($target['allowed_hosts'])
                ? array_values(array_filter($target['allowed_hosts'], 'is_string'))
                : null;

            try {
                $this->sendGuardedJsonWebhook($url, $jsonBody, [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'TabulaPlus-Teams/1.0',
                    'X-Tabula-Delivery' => $deliveryId,
                ], $targetAllowedHosts);
                $delivered++;
            } catch (UnsafeOutboundUrlException $exception) {
                if (count($targets) === 1 && $delivered === 0) {
                    throw $exception;
                }

                $errors[] = "{$targetKey}: blocked by outbound URL policy";
            } catch (Throwable $exception) {
                $safeMessage = $this->sanitizeErrorMessage($exception->getMessage(), $url);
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
            throw new RuntimeException('Teams delivery failed for target(s): '.implode('; ', $errors));
        }
    }

    private function includeLinks(): bool
    {
        $config = $this->channelConfig();

        return isset($config['include_links']) ? (bool) $config['include_links'] : true;
    }
}
