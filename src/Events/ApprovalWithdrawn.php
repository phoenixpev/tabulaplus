<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;

/**
 * Dispatched when a pending approval submission is withdrawn/recalled.
 */
final readonly class ApprovalWithdrawn
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public string $driver,
        public int $submissionAttempt,
        public mixed $actor = null,
        public ?string $reason = null,
        public ?ApprovalRequestData $approvalRequest = null,
        public ?string $tenantScope = null,
    ) {}
}
