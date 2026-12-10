<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

/**
 * Aggregated row-level and visible-cell comment counts and unread indicator.
 */
final readonly class RowCommentsSummary
{
    /**
     * @param  array<string, CellCommentsSummary>  $cells
     */
    public function __construct(
        public int $total,
        public int $unresolved,
        public int $resolved,
        public bool $unread = false,
        public int $rowUnresolved = 0,
        public array $cells = [],
    ) {}

    /**
     * @return array{
     *     total: int,
     *     unresolved: int,
     *     resolved: int,
     *     unread: bool,
     *     row_unresolved: int,
     *     cells?: array<string, array{total: int, unresolved: int, resolved: int, unread: bool}>,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'total' => $this->total,
            'unresolved' => $this->unresolved,
            'resolved' => $this->resolved,
            'unread' => $this->unread,
            'row_unresolved' => $this->rowUnresolved,
        ];

        if ($this->cells !== []) {
            $cells = [];

            foreach ($this->cells as $columnKey => $cell) {
                $cells[$columnKey] = $cell->toArray();
            }

            $payload['cells'] = $cells;
        }

        return $payload;
    }

    /**
     * Build keyed RowCommentsSummary instances from grouped (subject_id, column_key) buckets.
     *
     * @param  iterable<int, array{subject_id: string, column_key: ?string, total: int, unresolved: int, resolved: int, unread: bool}>  $buckets
     * @return array<string, self>
     */
    public static function buildFromBuckets(iterable $buckets): array
    {
        /** @var array<string, array{total: int, unresolved: int, resolved: int, unread: bool, row_unresolved: int, cells: array<string, CellCommentsSummary>}> $acc */
        $acc = [];

        foreach ($buckets as $bucket) {
            $total = max(0, (int) $bucket['total']);

            if ($total === 0) {
                continue;
            }

            $subjectId = (string) $bucket['subject_id'];
            $columnKey = $bucket['column_key'];
            $unresolved = max(0, (int) $bucket['unresolved']);
            $resolved = max(0, (int) $bucket['resolved']);
            $unread = (bool) $bucket['unread'];

            $acc[$subjectId] ??= [
                'total' => 0,
                'unresolved' => 0,
                'resolved' => 0,
                'unread' => false,
                'row_unresolved' => 0,
                'cells' => [],
            ];

            $acc[$subjectId]['total'] += $total;
            $acc[$subjectId]['unresolved'] += $unresolved;
            $acc[$subjectId]['resolved'] += $resolved;
            $acc[$subjectId]['unread'] = $acc[$subjectId]['unread'] || $unread;

            if ($columnKey === null || $columnKey === '') {
                $acc[$subjectId]['row_unresolved'] += $unresolved;
            } else {
                $acc[$subjectId]['cells'][$columnKey] = new CellCommentsSummary(
                    total: $total,
                    unresolved: $unresolved,
                    resolved: $resolved,
                    unread: $unread,
                );
            }
        }

        $result = [];

        foreach ($acc as $subjectId => $row) {
            if ($row['total'] <= 0) {
                continue;
            }

            $result[$subjectId] = new self(
                total: $row['total'],
                unresolved: $row['unresolved'],
                resolved: $row['resolved'],
                unread: $row['unread'],
                rowUnresolved: $row['row_unresolved'],
                cells: $row['cells'],
            );
        }

        return $result;
    }
}
