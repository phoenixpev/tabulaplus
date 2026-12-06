<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Lightweight queued demo job recording an AuditLog entry for an inspected order.
 */
final class DemoAuditOrderJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $orderId,
        public readonly string $actorName = 'System',
        public readonly string $note = 'Queued audit job executed',
    ) {}

    public function handle(): void
    {
        $order = Order::query()->find($this->orderId);

        if (! $order instanceof Order) {
            return;
        }

        AuditLog::query()->create([
            'order_id' => $order->id,
            'user_id' => null,
            'event' => 'job_audited',
            'actor_name' => $this->actorName,
            'description' => $this->note,
            'context' => [
                'order_number' => $order->order_number,
                'source' => self::class,
            ],
            'created_at' => now(),
        ]);
    }
}
