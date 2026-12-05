<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\UndoTokenStore;
use Tabula\Console\MakeTableCommand;
use Tabula\Console\MakeTableComponentCommand;
use Tabula\Query\DebugTelemetryCollector;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\RouteMacroRegistrar;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchQueryApplier;
use Tabula\Security\ActorResolver;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PlainRowKeyEncoder;
use Tabula\Security\RowKeyEncoderManager;

/**
 * Registers Tabula configuration, translations, singleton services, Route::table() macro, and publishable assets.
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

        $this->app->singleton(
            TableRouteRegistry::class,
            static fn (Container $app): TableRouteRegistry => new TableRouteRegistry($app->make('router')),
        );

        $this->app->singleton(DeterministicEncryptedRowKeyEncoder::class);
        $this->app->singleton(PlainRowKeyEncoder::class);

        $this->app->singleton(
            RowKeyEncoderManager::class,
            static fn (Container $app): RowKeyEncoderManager => new RowKeyEncoderManager($app->make(TabulaManager::class)),
        );

        $this->app->singleton(SearchQueryApplier::class);
        $this->app->singleton(TableRequestValidator::class);

        $this->app->singleton(
            TableQueryEngine::class,
            static fn (Container $app): TableQueryEngine => new TableQueryEngine($app->make(SearchQueryApplier::class)),
        );

        $this->app->singleton(
            TablePayloadSerializer::class,
            static fn (Container $app): TablePayloadSerializer => new TablePayloadSerializer(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TableRouteRegistry::class),
            ),
        );

        $this->app->singleton(ActorResolver::class);
        $this->app->singleton(
            IdempotencyStore::class,
            static fn (Container $app): IdempotencyStore => new IdempotencyStore($app->make(ActorResolver::class)),
        );
        $this->app->singleton(UndoTokenStore::class);

        $this->app->singleton(
            ActionExecutor::class,
            static fn (Container $app): ActionExecutor => new ActionExecutor(
                $app->make(RowKeyEncoderManager::class),
                $app->make(TableRequestValidator::class),
                $app->make(TableQueryEngine::class),
                $app->make(TablePayloadSerializer::class),
                $app->make(TableRouteRegistry::class),
                $app->make(UndoTokenStore::class),
                $app->make(ActorResolver::class),
            ),
        );
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'tabula');

        DebugTelemetryCollector::registerListener();

        if ($this->app->bound('router')) {
            /** @var Router $router */
            $router = $this->app->make('router');
            (new RouteMacroRegistrar)->register($router, $this->app->make(TableRouteRegistry::class));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                MakeTableCommand::class,
                MakeTableComponentCommand::class,
            ]);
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
