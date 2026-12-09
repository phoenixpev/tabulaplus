<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated threshold-alert pre-fill proposal hydrated into TableAlertsModal for human confirmation.
 */
final readonly class AiAlertPrefill
{
    /**
     * @param  array{metric: string, operator: string, threshold: float|int, only_on_state_change: bool, notify_on_recovery: bool, cooldown_minutes: int}  $condition
     * @param  array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int}  $cadence
     * @param  list<string>  $recipients
     */
    public function __construct(
        public ?string $name,
        public array $condition,
        public array $cadence,
        public string $timezone,
        public string $channel,
        public array $recipients = ['self'],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }

        $data['condition'] = $this->condition;
        $data['cadence'] = $this->cadence;
        $data['timezone'] = $this->timezone;
        $data['channel'] = $this->channel;
        $data['recipients'] = $this->recipients;

        return $data;
    }
}
