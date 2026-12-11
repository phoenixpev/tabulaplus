<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\DemoEnterpriseController;
use App\Models\Order;
use App\Models\Team;
use App\Policies\OrderPolicy;
use App\Tables\ExtensionsShowcaseTable;
use App\Tables\ImportExportOrdersTable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tabula\Events\TableActionExecuted;
use Tabula\Events\TableComponentInteracted;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exports\ScheduledExport;
use Tabula\TabulaManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Route::model('team', Team::class);
        Gate::policy(Order::class, OrderPolicy::class);

        $this->registerObservabilityListeners();

        // App\Listeners\RecordSensitiveRevealAuditLog is auto-discovered for TableSensitiveValueRevealed.

        $registerScheduledExports = static function (TabulaManager $manager): void {
            $manager->scheduleExport(
                ScheduledExport::make('daily-orders-ops', ImportExportOrdersTable::class)
                    ->dailyAt('06:00')
                    ->timezone('UTC')
                    ->format('csv')
                    ->scope('filtered')
                    ->filename('daily-orders-ops')
                    ->store('local', 'tabula/scheduled-exports'),
            );

            $manager->scheduleExport(
                ScheduledExport::make('weekly-completed-orders', ExtensionsShowcaseTable::class)
                    ->weekly()
                    ->timezone('UTC')
                    ->format('csv')
                    ->scope('filtered')
                    ->state(['filters' => ['status' => 'completed']])
                    ->filename('weekly-completed-orders')
                    ->store('local', 'tabula/scheduled-exports'),
            );
        };

        $this->app->afterResolving(TabulaManager::class, $registerScheduledExports);

        if ($this->app->resolved(TabulaManager::class)) {
            $registerScheduledExports($this->app->make(TabulaManager::class));
        }
    }

    private function registerObservabilityListeners(): void
    {
        Event::listen(TableQueryExecuted::class, static function (TableQueryExecuted $event): void {
            DemoEnterpriseController::recordObservabilityEvent([
                'event_type' => 'TableQueryExecuted',
                'table_name' => $event->tableName,
                'table_class' => class_basename($event->tableClass),
                'actor' => DemoEnterpriseController::formatActorLabel($event->user),
                'summary' => sprintf(
                    'Query [%s] returned %d row(s) in %.2f ms (%d SQL)',
                    $event->endpoint,
                    $event->rowCount,
                    $event->durationMs,
                    $event->queryCount,
                ),
                'details' => [
                    'endpoint' => $event->endpoint,
                    'duration_ms' => round($event->durationMs, 2),
                    'query_count' => $event->queryCount,
                    'row_count' => $event->rowCount,
                    'pagination_mode' => $event->paginationMode->value,
                    'fqcn' => $event->tableClass,
                ],
            ]);
        });

        Event::listen(TableActionExecuted::class, static function (TableActionExecuted $event): void {
            DemoEnterpriseController::recordObservabilityEvent([
                'event_type' => 'TableActionExecuted',
                'table_name' => $event->tableName,
                'table_class' => class_basename($event->tableClass),
                'actor' => DemoEnterpriseController::formatActorLabel($event->user),
                'summary' => sprintf(
                    'Action [%s] (%s) affected %d row(s)',
                    $event->actionKey,
                    $event->scope,
                    $event->affectedCount,
                ),
                'details' => [
                    'action_key' => $event->actionKey,
                    'scope' => $event->scope,
                    'affected_count' => $event->affectedCount,
                    'changed_fields' => $event->changedFields,
                    'fqcn' => $event->tableClass,
                ],
            ]);
        });

        Event::listen(TableComponentInteracted::class, static function (TableComponentInteracted $event): void {
            DemoEnterpriseController::recordObservabilityEvent([
                'event_type' => 'TableComponentInteracted',
                'table_name' => $event->tableName,
                'table_class' => class_basename($event->tableClass),
                'actor' => DemoEnterpriseController::formatActorLabel($event->user),
                'summary' => sprintf(
                    'Interaction [%s] on [%s]',
                    $event->interaction,
                    $event->columnKey ?? '_row',
                ),
                'details' => [
                    'column_key' => $event->columnKey,
                    'interaction' => $event->interaction,
                    'row_key' => $event->rowKey,
                    'meta' => self::sanitizeInteractionMeta($event->meta, $event->interaction),
                    'fqcn' => $event->tableClass,
                ],
            ]);
        });
    }

    /**
     * Sanitize TableComponentInteracted metadata before storing it in the observability feed.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function sanitizeInteractionMeta(array $meta, string $interaction): array
    {
        if ($interaction !== 'reveal') {
            unset($meta['revealed_value']);
        } elseif (array_key_exists('revealed_value', $meta)) {
            $meta['revealed_value'] = '[REDACTED]';
        }

        /** @var array<string, mixed> */
        return DemoEnterpriseController::redactSensitiveDetails($meta);
    }
}
