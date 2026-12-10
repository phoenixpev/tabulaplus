<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Trusted, data-free stage-1 intent routing request containing zero column metadata or row data.
 */
final readonly class AiIntentRouteRequest
{
    public const int MAX_OUTPUT_TOKENS = 256;

    public const int MAX_HISTORY_TURNS = 3;

    public const int MAX_HINT_LENGTH = 120;

    /**
     * @param  list<array{key: string, hint: string}>  $capabilities  gated + authorized only
     * @param  list<string>  $history  prior USER prompts only (never model output, never patches)
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public array $capabilities,
        public array $history = [],
        public int $maxCapabilities = 2,
    ) {}

    /**
     * sha256 over table_name + capability keys + max_capabilities (stable, order-independent).
     */
    public function schemaHash(): string
    {
        $keys = [];

        foreach ($this->capabilities as $capability) {
            $keys[] = $capability['key'];
        }

        sort($keys, SORT_STRING);

        return hash('sha256', json_encode([
            'table_name' => $this->tableName,
            'capabilities' => $keys,
            'max_capabilities' => $this->maxCapabilities,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'capabilities' => $this->capabilities,
            'history' => $this->history,
            'max_capabilities' => $this->maxCapabilities,
        ];
    }

    /**
     * Draft 2020-12 schema: capability enum is exactly the gated key list.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $keys = [];

        foreach ($this->capabilities as $capability) {
            if (! in_array($capability['key'], $keys, true)) {
                $keys[] = $capability['key'];
            }
        }

        $capabilitySchema = $keys !== []
            ? ['type' => 'string', 'enum' => $keys]
            : ['type' => 'string'];

        $maxItems = max(1, min(4, $this->maxCapabilities));

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['capabilities', 'reason'],
            'properties' => [
                'capabilities' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => $maxItems,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['capability', 'confidence'],
                        'properties' => [
                            'capability' => $capabilitySchema,
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'reason' => ['type' => 'string', 'maxLength' => 160],
                        ],
                    ],
                ],
                'reason' => ['type' => 'string', 'maxLength' => 160],
                'alternatives' => [
                    'type' => 'array',
                    'maxItems' => 3,
                    'items' => $capabilitySchema,
                ],
            ],
        ];
    }
}
