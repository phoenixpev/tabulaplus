<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated scheduled-report pre-fill proposal hydrated into TableScheduleModal for human confirmation.
 */
final readonly class AiSchedulePrefill
{
    /**
     * @param  list<string>|null  $columns
     * @param  array{preset: string, hour?: ?int, minute: int, day_of_week?: ?int, day_of_month?: ?int}  $cadence
     * @param  list<string>  $recipients
     */
    public function __construct(
        public ?string $name,
        public string $format,
        public ?array $columns,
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

        $data['format'] = $this->format;

        if ($this->columns !== null) {
            $data['columns'] = $this->columns;
        }

        $data['cadence'] = $this->cadence;
        $data['timezone'] = $this->timezone;
        $data['channel'] = $this->channel;
        $data['recipients'] = $this->recipients;

        return $data;
    }
}
