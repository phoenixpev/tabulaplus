<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;

/**
 * Dispatched when a record is submitted or re-submitted for approval.
 */
final readonly class ApprovalSubmitted
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public string $driver,
        public int $submissionAttempt,
        public mixed $actor = null,
        public ?string $externalId = null,
        public ?string $externalUrl = null,
        public ?string $note = null,
        public ?ApprovalRequestData $approvalRequest = null,
        public ?string $tenantScope = null,
    ) {}
}
