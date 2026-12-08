<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Enums\SearchMode;
use Tabula\Search\SearchConfig;

/**
 * Shared FTS5 trigram substring search configuration and driver-portable fallback for stress shipment tables.
 */
final class StressReferenceSearch
{
    public static function config(): SearchConfig
    {
        return SearchConfig::make()
            ->columns(['reference_code'])
            ->mode(SearchMode::Contains)
            ->placeholder('Search reference (e.g. SHP-0999 or 1049994)...')
            ->query(static function (Builder $query, string $term): void {
                self::apply($query, $term);
            });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function apply(Builder $query, string $term): void
    {
        $trimmed = trim($term);

        if ($trimmed === '') {
            return;
        }

        $driver = $query->getConnection()->getDriverName();

        if ($driver === 'sqlite' && mb_strlen($trimmed, 'UTF-8') >= 3) {
            $escapedPhrase = str_replace('"', '""', $trimmed);
            $matchExpr = '"'.$escapedPhrase.'"';

            $query->whereIn($query->getModel()->qualifyColumn('id'), static function (QueryBuilder $sub) use ($matchExpr): void {
                $sub->select('rowid')
                    ->from('stress_shipments_fts')
                    ->whereRaw('stress_shipments_fts MATCH ?', [$matchExpr]);
            });

            return;
        }

        $escaped = strtr($trimmed, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $qualified = $query->getModel()->qualifyColumn('reference_code');
        $wrapped = $query->getQuery()->getGrammar()->wrap($qualified);

        if ($driver === 'pgsql') {
            $query->whereRaw("LOWER({$wrapped}) LIKE LOWER(?) ESCAPE '!'", ["%{$escaped}%"]);

            return;
        }

        $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
    }
}
