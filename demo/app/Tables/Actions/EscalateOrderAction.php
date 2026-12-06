<?php

declare(strict_types=1);

namespace App\Tables\Actions;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\RowAction;
use Tabula\Enums\ActionVariant;

/**
 * Reusable RowAction subclass escalating an order to 5-star enterprise priority with an audit entry.
 *
 * @extends RowAction<Order>
 */
final class EscalateOrderAction extends RowAction
{
    public static function make(string $key = 'escalate_order', ?string $label = 'Escalate Order'): static
    {
        return new self($key, $label);
    }

    protected function setUp(): void
    {
        $this
            ->icon('flag')
            ->variant(ActionVariant::Primary)
            ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
            ->transactional(true)
            ->fields([
                ActionField::textarea('reason', 'Escalation Reason')
                    ->placeholder('Explain why this order needs immediate escalation...')
                    ->required()
                    ->rules(['required', 'string', 'min:3', 'max:500']),
            ])
            ->handle(static function (Order $order, array $input, Request $request): ActionResult {
                $reason = trim((string) ($input['reason'] ?? ''));
                $metadata = is_array($order->metadata) ? $order->metadata : [];
                $metadata['priority_rating'] = 5;
                $metadata['priority_tier'] = 'enterprise';
                $metadata['escalation_reason'] = $reason;

                $order->forceFill(['metadata' => $metadata])->save();
                $fresh = $order->fresh(['customer', 'team']) ?? $order;

                $user = $request->user();

                AuditLog::query()->create([
                    'order_id' => $fresh->id,
                    'user_id' => $user instanceof User ? $user->id : null,
                    'event' => 'order.escalated',
                    'actor_name' => $user instanceof User ? $user->name : 'System',
                    'description' => sprintf('Escalated %s to 5-star enterprise priority: %s', $fresh->order_number, $reason),
                    'context' => [
                        'priority_rating' => 5,
                        'priority_tier' => 'enterprise',
                        'reason' => $reason,
                        'ip' => $request->ip(),
                    ],
                    'created_at' => now()->toImmutable(),
                ]);

                return ActionResult::success("Escalated {$fresh->order_number} to 5-star priority.")
                    ->refreshRow($fresh);
            });
    }
}
