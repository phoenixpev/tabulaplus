<?php

declare(strict_types=1);

namespace Tabula\Broadcasting;

use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast event dispatched when a table row is updated for real-time PatchRow / Banner synchronization.
 */
final class TableRowBroadcasted implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public readonly string $timestamp;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $tableName,
        public readonly string $ref,
        public readonly ?string $rowKey = null,
        public readonly string $event = 'OrderUpdated',
        public readonly array $meta = [],
        public readonly string $eventType = 'updated',
        ?string $timestamp = null,
    ) {
        $this->timestamp = $timestamp ?? CarbonImmutable::now('UTC')->toIso8601ZuluString();
    }

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        if (str_starts_with($this->channel, 'private:')) {
            return [new PrivateChannel(substr($this->channel, 8))];
        }

        return [new Channel($this->channel)];
    }

    public function broadcastAs(): string
    {
        return ltrim($this->event, '.');
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'table' => $this->tableName,
            '_ref' => $this->ref,
            '_key' => $this->rowKey,
            'event_type' => $this->eventType,
            'timestamp' => $this->timestamp,
            'meta' => $this->meta,
        ];
    }
}
