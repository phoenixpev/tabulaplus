<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Team;
use App\Tables\ExtensionsShowcaseTable;
use App\Tables\ViewsAndIoOrdersTable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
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

        // App\Listeners\RecordSensitiveRevealAuditLog is auto-discovered for TableSensitiveValueRevealed.

        $registerScheduledExports = static function (TabulaManager $manager): void {
            $manager->scheduleExport(
                ScheduledExport::make('daily-orders-ops', ViewsAndIoOrdersTable::class)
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
}
