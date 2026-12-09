<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Bridge-resolved approval chain, store, filter/tab/action metadata, and safe monetary column descriptors.
 */
final readonly class ResolvedApprovalTriageContext
{
    /**
     * @param  list<array{key: string, label: string, order: int, min_approvals: int, sla_hours: int|float|null}>  $stages
     * @param  list<string>  $approvalFilterOptions
     */
    public function __construct(
        public object $chain,
        public string $chainKey,
        public object $store,
        public array $stages,
        public ?string $approvalFilterKey = null,
        public array $approvalFilterOptions = [],
        public ?string $pendingMyApprovalTabKey = null,
        public ?string $amountColumnKey = null,
        public ?string $amountAttribute = null,
        public ?string $amountJsonPath = null,
        public float $amountDivisor = 1.0,
        public ?string $currencyColumnKey = null,
        public ?string $currencyAttribute = null,
        public string $defaultCurrency = 'USD',
        public ?string $amountFilterKey = null,
        public float $amountFilterMultiplier = 1.0,
        public ?string $reviewBulkActionKey = null,
        public ?string $reviewBulkActionLabel = null,
        public bool $reviewBulkAllowsPartialFailures = false,
        public bool $hasMakerChecker = false,
        public ?string $handoffMode = null,
    ) {}
}
