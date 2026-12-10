<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Shared normalization, cursor encoding, and query-builder helpers for CommentStore drivers.
 *
 * @internal
 */
final class CommentStoreSupport
{
    public const string GLOBAL_TENANT_SCOPE = '__global__';

    public static function normalizeTenantScope(?string $tenantScope): string
    {
        return ($tenantScope === null || $tenantScope === '') ? self::GLOBAL_TENANT_SCOPE : $tenantScope;
    }

    /**
     * @param  list<string>|null  $allowedCellColumns
     * @return array<string, true>
     */
    public static function normalizeAllowedCellMap(?array $allowedCellColumns): array
    {
        if ($allowedCellColumns === null || $allowedCellColumns === []) {
            return [];
        }

        $map = [];

        foreach ($allowedCellColumns as $columnKey) {
            if (is_string($columnKey) && $columnKey !== '') {
                $map[$columnKey] = true;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, true>  $allowedMap
     */
    public static function isColumnVisible(?string $columnKey, array $allowedMap): bool
    {
        if ($columnKey === null || $columnKey === '') {
            return true;
        }

        return isset($allowedMap[$columnKey]);
    }

    public static function encodeCursor(CarbonImmutable $createdAt, string $id): string
    {
        $json = json_encode([
            't' => $createdAt->utc()->format('Y-m-d H:i:s'),
            'id' => $id,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{t: string, id: string}|null
     */
    public static function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $padded = strtr($cursor, '-_', '+/');
        $mod = strlen($padded) % 4;

        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);

        if (! is_string($decoded) || $decoded === '') {
            return null;
        }

        $data = json_decode($decoded, true);

        if (! is_array($data) || ! is_string($data['t'] ?? null) || ! is_string($data['id'] ?? null)) {
            return null;
        }

        if ($data['t'] === '' || $data['id'] === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['t']) !== 1) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $data['t'], 'UTC');
        } catch (Throwable) {
            return null;
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d H:i:s') !== $data['t']) {
            return null;
        }

        return [
            't' => $data['t'],
            'id' => $data['id'],
        ];
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  list<string>  $rawSubjectIds
     */
    public static function constrainBySubjectIds(
        EloquentBuilder|QueryBuilder $query,
        string $rowKeyColumn,
        array $rawSubjectIds,
        bool $negate = false,
    ): void {
        $castInt = false;

        if ($query instanceof EloquentBuilder) {
            $model = $query->getModel();
            $bareCol = str_contains($rowKeyColumn, '.')
                ? substr($rowKeyColumn, (int) strrpos($rowKeyColumn, '.') + 1)
                : $rowKeyColumn;
            $castInt = $bareCol === $model->getKeyName()
                && in_array($model->getKeyType(), ['int', 'integer'], true);
        }

        $ids = [];

        foreach ($rawSubjectIds as $rawId) {
            $str = ScalarNormalizer::toNullableString($rawId, allowBool: false);

            if ($str === null || $str === '') {
                continue;
            }

            if ($castInt && preg_match('/^-?\d+$/', $str) === 1) {
                $ids[] = (int) $str;
            } else {
                $ids[] = $str;
            }
        }

        $ids = array_values(array_unique($ids, SORT_REGULAR));

        if ($ids === []) {
            if (! $negate) {
                $query->whereRaw('1 = 0');
            }

            return;
        }

        if ($negate) {
            if (count($ids) <= 500) {
                $query->whereNotIn($rowKeyColumn, $ids);

                return;
            }

            foreach (array_chunk($ids, 500) as $chunk) {
                $query->whereNotIn($rowKeyColumn, $chunk);
            }

            return;
        }

        if (count($ids) <= 500) {
            $query->whereIn($rowKeyColumn, $ids);

            return;
        }

        $query->where(static function ($nested) use ($rowKeyColumn, $ids): void {
            foreach (array_chunk($ids, 500) as $chunk) {
                $nested->orWhereIn($rowKeyColumn, $chunk);
            }
        });
    }
}
