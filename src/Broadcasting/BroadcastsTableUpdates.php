<?php

declare(strict_types=1);

namespace Tabula\Broadcasting;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Security\RowKeyEncoderManager;

/**
 * Optional Eloquent model helper trait for broadcasting Tabula row refs and route-scoped row keys.
 */
trait BroadcastsTableUpdates
{
    public static function bootBroadcastsTableUpdates(): void
    {
        foreach (['created', 'updated', 'deleted'] as $eventType) {
            static::{$eventType}(static function ($model) use ($eventType): void {
                $rawId = method_exists($model, 'getKey') ? $model->getKey() : null;

                if (! is_int($rawId) && ! is_string($rawId)) {
                    return;
                }

                $tableName = $model->broadcastTableName();

                if ($tableName === '') {
                    return;
                }

                $channels = $model->broadcastTableChannels($eventType);
                $channelList = is_array($channels) ? $channels : [$channels];
                $channelList = array_values(array_filter(
                    array_map(static fn (mixed $c): string => is_string($c) ? trim($c) : '', $channelList),
                    static fn (string $c): bool => $c !== '',
                ));

                if ($channelList === []) {
                    return;
                }

                $eventName = $model->broadcastTableEventName($eventType);
                $routeScope = $model->broadcastTableRouteScope();
                $ref = TableBroadcastHelper::encodeRef($tableName, $rawId);
                $rowKey = $model->encodeBroadcastRowKey($tableName, $tableName, $rawId, $routeScope);
                $timestamp = CarbonImmutable::now('UTC')->toIso8601ZuluString();

                DB::afterCommit(static function () use ($channelList, $tableName, $ref, $rowKey, $eventName, $eventType, $timestamp): void {
                    $container = Container::getInstance();

                    if (! $container->bound('events')) {
                        return;
                    }

                    /** @var Dispatcher $events */
                    $events = $container->make('events');

                    foreach ($channelList as $channel) {
                        $events->dispatch(new TableRowBroadcasted(
                            channel: $channel,
                            tableName: $tableName,
                            ref: $ref,
                            rowKey: $rowKey,
                            event: $eventName,
                            meta: [],
                            eventType: $eventType,
                            timestamp: $timestamp,
                        ));
                    }
                });
            });
        }
    }

    public function broadcastTableName(): string
    {
        return method_exists($this, 'getTable') ? (string) $this->getTable() : '';
    }

    /**
     * @return array<int, string>|string
     */
    public function broadcastTableChannels(string $eventType = 'updated'): array|string
    {
        return ["private:table.{$this->broadcastTableName()}"];
    }

    public function broadcastTableEventName(string $eventType): string
    {
        return match ($eventType) {
            'created' => 'RowCreated',
            'deleted' => 'RowDeleted',
            default => 'RowUpdated',
        };
    }

    public function broadcastTableRouteScope(): string
    {
        return '';
    }

    public function makeTableBroadcastRef(string $tableName): string
    {
        $rawId = method_exists($this, 'getKey') ? $this->getKey() : null;

        if (! is_int($rawId) && ! is_string($rawId)) {
            return '';
        }

        return TableBroadcastHelper::encodeRef($tableName, $rawId);
    }

    /**
     * @param  AbstractTable<mixed>|string  $tableOrName
     * @param  array<string, mixed>  $meta
     */
    public function broadcastTableRowUpdated(
        AbstractTable|string $tableOrName,
        ?string $channel = null,
        string $event = 'RowUpdated',
        array $meta = [],
        string $routeScope = '',
    ): TableRowBroadcasted {
        $tableName = $tableOrName instanceof AbstractTable
            ? $tableOrName->name()
            : $tableOrName;

        $keyCol = $tableOrName instanceof AbstractTable
            ? $tableOrName->resolveConfig()->getRowKey()
            : (method_exists($this, 'getKeyName') ? $this->getKeyName() : 'id');

        /** @var int|string $rawId */
        $rawId = method_exists($this, 'getAttribute')
            ? $this->getAttribute($keyCol)
            : $this->getKey();

        $ref = TableBroadcastHelper::encodeRef($tableName, $rawId);
        $resolvedChannel = $channel ?? "private:table.{$tableName}";
        $rowKey = $this->encodeBroadcastRowKey($tableOrName, $tableName, $rawId, $routeScope);

        $broadcastEvent = new TableRowBroadcasted(
            channel: $resolvedChannel,
            tableName: $tableName,
            ref: $ref,
            rowKey: $rowKey,
            event: $event,
            meta: $meta,
        );

        $container = Container::getInstance();

        if ($container->bound('events')) {
            /** @var Dispatcher $events */
            $events = $container->make('events');
            $events->dispatch($broadcastEvent);
        }

        return $broadcastEvent;
    }

    private function encodeBroadcastRowKey(
        AbstractTable|string $tableOrName,
        string $tableName,
        string|int $rawId,
        string $routeScope,
    ): ?string {
        $container = Container::getInstance();

        if (! $container->bound(RowKeyEncoderManager::class)) {
            return null;
        }

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $container->make(RowKeyEncoderManager::class);

        try {
            if ($tableOrName instanceof AbstractTable) {
                $config = $tableOrName->resolveConfig();

                return $encoders->encoder($config->getRowKeyEncoder())->encode(
                    $rawId,
                    $encoders->tableScope($tableOrName),
                    $routeScope !== '' ? $routeScope : $encoders->routeScope($tableOrName),
                    null,
                );
            }

            $driver = 'encrypted';
            $tableScope = $tableName;
            $effectiveRouteScope = $routeScope;

            if ($container->bound('config')) {
                /** @var ConfigRepository $repo */
                $repo = $container->make('config');
                $configured = $repo->get('tabula.security.row_key_encoder', 'encrypted');

                if (is_string($configured) && $configured !== '') {
                    $driver = $configured;
                }

                if ($repo->get('tabula.security.bind_row_keys_to_table', true) !== true) {
                    $tableScope = '';
                }

                if ($repo->get('tabula.security.bind_row_keys_to_route_scope', true) !== true) {
                    $effectiveRouteScope = '';
                }
            }

            return $encoders->encoder($driver)->encode($rawId, $tableScope, $effectiveRouteScope, null);
        } catch (\Throwable) {
            return null;
        }
    }
}
