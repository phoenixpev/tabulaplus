<?php

declare(strict_types=1);

namespace Tabula\Approvals;

/**
 * Out-of-office / forwarding delegation context resolved for an acting user on a specific approval stage.
 */
final readonly class DelegationResolution
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public mixed $actingUser = null,
        public string|int $delegatedFromId = '',
        public ?string $delegatedFromType = null,
        public ?string $delegatedFromLabel = null,
        public ?string $delegationId = null,
        public array $metadata = [],
        public mixed $delegatedFromUser = null,
    ) {}

    public function delegatedFromIdString(): string
    {
        return (string) $this->delegatedFromId;
    }
}
