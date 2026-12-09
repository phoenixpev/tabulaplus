<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable, strictly PII-free approval queue triage request passed to TableAiApprovalTriageDriver::triageApprovals().
 */
final readonly class AiApprovalTriageRequest
{
    /**
     * @param  list<array{key: string, label: string, order: int, min_approvals: int, sla_hours: int|float|null}>  $stageDescriptors
     * @param  array<string, mixed>  $activeStateSummary
     */
    public function __construct(
        public string $tableName,
        public string $chainKey,
        public ?string $prompt,
        public AiTableSchema $schema,
        public array $stageDescriptors,
        public ?string $approvalFilterKey,
        public ?string $pendingMyApprovalTabKey,
        public array $activeStateSummary,
        public AiApprovalTriageSnapshot $snapshot,
        public int $maxOutputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'chain_key' => $this->chainKey,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'stage_descriptors' => $this->stageDescriptors,
            'approval_filter_key' => $this->approvalFilterKey,
            'pending_my_approval_tab_key' => $this->pendingMyApprovalTabKey,
            'active_state_summary' => $this->activeStateSummary,
            'snapshot' => $this->snapshot->toArray(),
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM approval triage output.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $querySchema = $this->schema->toOutputJsonSchema();
        $patchSchema = $querySchema['properties']['proposed_state'] ?? [
            'type' => 'object',
            'additionalProperties' => false,
        ];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['headline', 'bullets', 'priority_callouts', 'filter_chips'],
            'properties' => [
                'headline' => [
                    'type' => 'string',
                    'maxLength' => 240,
                ],
                'bullets' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'string',
                        'maxLength' => 280,
                    ],
                ],
                'priority_callouts' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'category', 'severity', 'title', 'detail', 'metric', 'filter_chip_id'],
                        'properties' => [
                            'id' => [
                                'type' => 'string',
                                'maxLength' => 64,
                            ],
                            'category' => [
                                'type' => 'string',
                                'enum' => [
                                    'sla_breach',
                                    'high_value',
                                    'quorum_waiting',
                                    'maker_checker_blocked',
                                    'delegated',
                                    'stage_bottleneck',
                                ],
                            ],
                            'severity' => [
                                'type' => 'string',
                                'enum' => ['critical', 'warning', 'info'],
                            ],
                            'title' => [
                                'type' => 'string',
                                'maxLength' => 120,
                            ],
                            'detail' => [
                                'type' => 'string',
                                'maxLength' => 300,
                            ],
                            'metric' => [
                                'type' => ['string', 'null'],
                                'maxLength' => 80,
                            ],
                            'filter_chip_id' => [
                                'type' => ['string', 'null'],
                                'maxLength' => 64,
                            ],
                        ],
                    ],
                ],
                'filter_chips' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'label', 'description', 'tone', 'estimated_count', 'merge_mode', 'patch'],
                        'properties' => [
                            'id' => [
                                'type' => 'string',
                                'maxLength' => 64,
                            ],
                            'label' => [
                                'type' => 'string',
                                'maxLength' => 80,
                            ],
                            'description' => [
                                'type' => 'string',
                                'maxLength' => 200,
                            ],
                            'tone' => [
                                'type' => 'string',
                                'enum' => ['danger', 'warning', 'info', 'neutral'],
                            ],
                            'estimated_count' => [
                                'type' => ['integer', 'null'],
                                'minimum' => 0,
                            ],
                            'merge_mode' => [
                                'type' => 'string',
                                'enum' => ['merge', 'replace'],
                            ],
                            'patch' => $patchSchema,
                        ],
                    ],
                ],
            ],
        ];
    }
}
