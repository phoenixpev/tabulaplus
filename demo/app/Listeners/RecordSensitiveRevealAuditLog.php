<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Security\RowKeyEncoderManager;
use Throwable;

/**
 * Persists MaskedTextCell reveal events into the demo audit_logs feed.
 */
final class RecordSensitiveRevealAuditLog
{
    public function handle(TableSensitiveValueRevealed $event): void
    {
        $decodedId = $this->decodeRowId($event);
        $orderId = is_numeric($decodedId) && Order::withTrashed()->whereKey((int) $decodedId)->exists()
            ? (int) $decodedId
            : null;

        $actorName = $event->user instanceof User
            ? $event->user->name
            : (is_object($event->user) && isset($event->user->name) && is_string($event->user->name)
                ? $event->user->name
                : 'Guest');

        AuditLog::query()->create([
            'order_id' => $orderId,
            'user_id' => $event->user instanceof User ? $event->user->id : null,
            'event' => 'customer.tax_id_revealed',
            'actor_name' => $actorName,
            'description' => sprintf(
                'Revealed sensitive column [%s] on %s.',
                $event->columnKey,
                class_basename($event->tableClass),
            ),
            'context' => [
                'table' => class_basename($event->tableClass),
                'column' => $event->columnKey,
                'row_key' => $event->rowKey,
                'decoded_id' => $decodedId,
                'ip' => $event->ip,
            ],
            'created_at' => now()->toImmutable(),
        ]);
    }

    private function decodeRowId(TableSensitiveValueRevealed $event): int|string|null
    {
        try {
            $container = Container::getInstance();
            $table = $container->make($event->tableClass);

            if (! $table instanceof AbstractTable) {
                return null;
            }

            /** @var RowKeyEncoderManager $encoders */
            $encoders = $container->make(RowKeyEncoderManager::class);
            $request = $container->bound('request') ? $container->make('request') : null;
            $resolvedRequest = $request instanceof Request ? $request : null;

            return $encoders
                ->encoder($table->resolveConfig()->getRowKeyEncoder())
                ->decode(
                    $event->rowKey,
                    $encoders->tableScope($table),
                    $encoders->routeScope($table),
                    $encoders->actorScope($resolvedRequest),
                );
        } catch (Throwable) {
            return null;
        }
    }
}
