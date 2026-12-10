<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable driver response returned by TableAiDriver::summarizeAggregates().
 */
final readonly class AiSummaryDriverResponse
{
    /**
     * @param  list<string>  $bullets
     * @param  list<array{severity: string, title: string, detail: string, metric?: string|null}>  $anomalies
     * @param  list<string>  $suggestedFollowUps
     */
    public function __construct(
        public string $headline,
        public array $bullets,
        public array $anomalies = [],
        public array $suggestedFollowUps = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public ?string $responseLocale = null,
        public bool $schemaFallback = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'headline' => $this->headline,
            'bullets' => $this->bullets,
            'anomalies' => $this->anomalies,
            'suggested_follow_ups' => $this->suggestedFollowUps,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];

        if ($this->responseLocale !== null) {
            $data['response_locale'] = $this->responseLocale;
        }

        return $data;
    }
}
