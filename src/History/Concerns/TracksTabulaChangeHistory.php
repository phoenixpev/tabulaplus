<?php

declare(strict_types=1);

namespace Tabula\History\Concerns;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Tabula\History\TabulaChangeHistoryObserver;

/**
 * Attaches TabulaChangeHistoryObserver to an Eloquent model for automatic out-of-band change history tracking.
 */
trait TracksTabulaChangeHistory
{
    public static function bootTracksTabulaChangeHistory(): void
    {
        foreach (['created', 'updated', 'restored'] as $event) {
            static::registerModelEvent($event, static function (Model $model) use ($event): void {
                Container::getInstance()->make(TabulaChangeHistoryObserver::class)->{$event}($model);
            });
        }
    }
}
