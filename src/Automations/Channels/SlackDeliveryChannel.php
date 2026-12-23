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
 * First-party Slack Incoming Webhook delivery channel emitting escaped Block Kit payloads to named targets.
 */
final class SlackDeliveryChannel extends AbstractNamedTargetChannel
{
    public function key(): string
    {
        return 'slack';
    }

    public function label(): string
    {
        return $this->translateLabel('Slack');
    }

    public function deliverScheduledExport(ScheduledExportDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->schedule->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $name = $payload->schedule->name;
        $tableName = $payload->table->name();
        $format = strtoupper($payload->format);
        $fallback = sprintf('Scheduled report ready: %s (%s, %d rows, %s)', $name, $tableName, $payload->rowCount, $format);
        $link = $this->includeLinks() ? $this->safeLinkUrl($payload->exportRecord['download_url'] ?? null) : null;

        $blocks = [
            $this->headerBlock('Scheduled report ready'),
            $this->fieldsBlock([
                'Report' => $name,
                'Table' => $tableName,
                'Rows' => (string) $payload->rowCount,
                'Format' => $format,
            ]),
        ];

        if ($link !== null) {
            $blocks[] = $this->linkActionBlock('Download report', $link);
        }

        $this->dispatchBlocks($targets, $fallback, $blocks, $deliveryId, 'schedule', $tableName, $payload->tenantScope);
    }

    public function deliverAlert(AlertDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->alert->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $deliveryId = (string) Str::ulid();
        $statusLabel = $payload->isRecovery ? 'Alert resolved' : 'Alert triggered';
        $name = $payload->alert->name;
        $tableName = $payload->table->name();
        $valueStr = $payload->formattedValue ?? ($payload->currentValue !== null ? (string) $payload->currentValue : 'N/A');
        $conditionStr = $payload->alert->condition->operator->label().' '.$payload->alert->condition->threshold;
        $fallback = sprintf('%s: %s on %s (%s = %s)', $statusLabel, $name, $tableName, $payload->metric->label, $valueStr);

        $blocks = [
            $this->headerBlock($statusLabel),
            $this->fieldsBlock([
                'Alert' => $name,
                'Table' => $tableName,
                'Metric' => $payload->metric->label,
                'Value' => $valueStr,
                'Condition' => $conditionStr,
            ]),
        ];

        $this->dispatchBlocks($targets, $fallback, $blocks, $deliveryId, 'alert', $tableName, $payload->tenantScope);
    }

    public function deliverRowTrigger(RowTriggerDeliveryPayload $payload): void
    {
        $targets = $this->resolveAuthorizedTargets($payload->recipients, $payload->request, $payload->policy);
        if ($targets === []) {
            return;
        }

        $title = $payload->title ?? $payload->triggerLabel;
        $tableName = $payload->table->name();
        $fallback = sprintf('%s on %s (%s)', $title, $tableName, $payload->event);

        $fields = [
            'Trigger' => $payload->triggerLabel,
            'Table' => $tableName,
            'Event' => $payload->event,
        ];

        foreach (array_slice($payload->rowSummary, 0, 7, true) as $field => $value) {
            $fields[(string) $field] = $this->scalarToString($value);
        }

        $blocks = [
            $this->headerBlock($title),
        ];

        if ($payload->message !== null && $payload->message !== '') {
            $blocks[] = [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $this->escapeMrkdwn($payload->message),
                ],
            ];
        }

        $blocks[] = $this->fieldsBlock($fields);

        $this->dispatchBlocks($targets, $fallback, $blocks, $payload->deliveryId, 'row_trigger', $tableName, $payload->tenantScope);
    }

    /**
     * @return list<string>
     */
    protected function defaultAllowedHosts(): array
    {
        return ['hooks.slack.com', 'hooks.slack-gov.com'];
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
     * @param  list<array<string, mixed>>  $blocks
     */
    private function dispatchBlocks(
        #[SensitiveParameter] array $targets,
        string $fallbackText,
        array $blocks,
        string $deliveryId,
        string $kind,
        string $tableName,
        ?string $tenantScope,
    ): void {
        $jsonBody = json_encode([
            'text' => $this->escapeMrkdwn($fallbackText),
            'blocks' => $blocks,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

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
                    'User-Agent' => 'TabulaPlus-Slack/1.0',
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
            throw new RuntimeException('Slack delivery failed for target(s): '.implode('; ', $errors));
        }
    }

    /**
     * Escape Slack mrkdwn control sequences to prevent mention or spoofed link injection.
     */
    private function escapeMrkdwn(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function headerBlock(string $text): array
    {
        return [
            'type' => 'header',
            'text' => [
                'type' => 'plain_text',
                'text' => mb_substr($text, 0, 150),
                'emoji' => false,
            ],
        ];
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    private function fieldsBlock(array $fields): array
    {
        $items = [];
        foreach (array_slice($fields, 0, 10, true) as $label => $value) {
            $items[] = [
                'type' => 'mrkdwn',
                'text' => sprintf("*%s*\n%s", $this->escapeMrkdwn($label), $this->escapeMrkdwn($value)),
            ];
        }

        return [
            'type' => 'section',
            'fields' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function linkActionBlock(string $text, string $url): array
    {
        return [
            'type' => 'actions',
            'elements' => [
                [
                    'type' => 'button',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => mb_substr($text, 0, 75),
                        'emoji' => false,
                    ],
                    'url' => $url,
                ],
            ],
        ];
    }

    private function includeLinks(): bool
    {
        $config = $this->channelConfig();

        return isset($config['include_links']) ? (bool) $config['include_links'] : true;
    }

    private function scalarToString(int|float|string|bool|null $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '—',
            default => (string) $value,
        };
    }
}
