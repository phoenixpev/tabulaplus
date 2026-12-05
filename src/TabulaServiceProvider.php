<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

/**
 * Registers Tabula configuration, translations, singleton services, and publishable assets.
 */
final class TabulaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tabula.php', 'tabula');

        $this->app->singleton(
            TabulaManager::class,
            static fn (Container $app): TabulaManager => new TabulaManager($app),
        );

        $this->app->alias(TabulaManager::class, 'tabula');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'tabula');

        if ($this->app->runningInConsole()) {
            $this->registerPublishables();
        }
    }

    private function registerPublishables(): void
    {
        $this->publishes([
            __DIR__.'/../config/tabula.php' => config_path('tabula.php'),
        ], 'tabula-config');

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/tabula'),
        ], 'tabula-lang');

        $this->publishes([
            __DIR__.'/../resources/js/components' => resource_path('js/vendor/tabula/components'),
        ], 'tabula-components');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'tabula-migrations');

        $this->publishes([
            __DIR__.'/../stubs' => base_path('stubs/tabula'),
        ], 'tabula-stubs');
    }
}
