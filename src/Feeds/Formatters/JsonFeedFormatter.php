<?php

declare(strict_types=1);

namespace Tabula\Feeds\Formatters;

use Carbon\CarbonImmutable;

/**
 * Bounded JSON formatter for live read-only data feeds supporting structured envelope and flat array shapes.
 */
final class JsonFeedFormatter
{
    public const MIME_TYPE = 'application/json; charset=UTF-8';

    /**
     * @param  list<array{key: string, label: string}>  $columns
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array{id?: string, table?: string, name?: string, generated_at?: string}  $meta
     */
    public function format(
        array $columns,
        iterable $rows,
        array $meta = [],
        int $maxRows = 1000,
        bool $flat = false,
    ): string {
        $limit = max(0, $maxRows);
        $data = [];
        $truncated = false;
        $count = 0;

        foreach ($rows as $row) {
            if ($count >= $limit) {
                $truncated = true;
                break;
            }

            $data[] = $row;
            $count++;
        }

        if ($flat) {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $payload = [
            'feed' => [
                'id' => (string) ($meta['id'] ?? ''),
                'table' => (string) ($meta['table'] ?? ''),
                'name' => (string) ($meta['name'] ?? ''),
                'generated_at' => (string) ($meta['generated_at'] ?? CarbonImmutable::now('UTC')->toIso8601ZuluString()),
                'row_count' => $count,
                'truncated' => $truncated,
            ],
            'columns' => array_values($columns),
            'data' => $data,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
