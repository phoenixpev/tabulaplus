<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;

/**
 * Always dispatched when an authorized break-glass override bypasses maker-checker controls.
 */
final readonly class ApprovalBreakGlassUsed
{
    use Dispatchable;

    /**
     * @param  list<string>  $violatedColumns
     */
    public function __construct(
        public Model $model,
        public mixed $actor,
        public ?string $reason,
        public array $violatedColumns = [],
        public ?string $chainKey = null,
        public ?string $stageKey = null,
        public ?string $actionKey = null,
        public ?string $ipAddress = null,
        public ?ApprovalRequestData $approvalRequest = null,
    ) {}
}
