<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Controls how imported rows interact with existing records matching ImportConfig::getUpsertBy().
 */
enum ImportMatchMode: string
{
    case InsertOnly = 'insert_only';
    case Upsert = 'upsert';
    case UpdateOnly = 'update_only';
    case SkipDuplicates = 'skip_duplicates';

    public function requiresUpsertBy(): bool
    {
        return $this !== self::InsertOnly;
    }

    /**
     * @param  list<string>  $upsertBy
     * @return list<self>
     */
    public static function availableForUpsertBy(array $upsertBy): array
    {
        if ($upsertBy === []) {
            return [self::InsertOnly];
        }

        return [
            self::InsertOnly,
            self::Upsert,
            self::UpdateOnly,
            self::SkipDuplicates,
        ];
    }

    /**
     * @param  list<string>  $upsertBy
     */
    public static function defaultForUpsertBy(array $upsertBy): self
    {
        return $upsertBy === [] ? self::InsertOnly : self::Upsert;
    }
}
