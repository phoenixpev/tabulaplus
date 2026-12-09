<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Traits\Macroable;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Alerts\TableAlert;
use Tabula\Console\Generator\TableGenerationOrchestrator;
use Tabula\Console\Generator\TableSchemaIntrospector;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\Alignment;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PinPosition;
use Tabula\Enums\RouteDispatch;
use Tabula\Enums\SearchMode;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\TabCountMode;
use Tabula\Enums\TableDensity;
use Tabula\Enums\TransportMode;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\Tabula;
use Tabula\TabulaManager;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\TestCase;

final class ServiceProviderTest extends TestCase
{
    public function test_registers_singleton_manager_alias_and_facade(): void
    {
        $manager = $this->app->make(TabulaManager::class);
        $aliased = $this->app->make('tabula');

        $this->assertInstanceOf(TabulaManager::class, $manager);
        $this->assertSame($manager, $aliased);
        $this->assertSame($manager, Tabula::getFacadeRoot());
        $this->assertSame(1, Tabula::contractVersion());
    }

    public function test_merges_complete_default_configuration(): void
    {
        $config = Tabula::config();

        $this->assertIsArray($config);

        foreach ([
            'transport',
            'defaults',
            'expandable',
            'imports',
            'snapshots',
            'undo',
            'locking',
            'localization',
            'charts',
            'theme',
            'plugins',
            'guardrails',
            'idempotency',
            'observability',
            'queue',
            'typegen',
            'generator',
            'debug',
            'preferences',
            'state',
            'exports',
            'security',
            'routing',
            'automations',
            'scheduled_reports',
            'alerts',
        ] as $topLevelKey) {
            $this->assertArrayHasKey($topLevelKey, $config);
        }

        $this->assertSame('tanstack-query', Tabula::config('transport'));
        $this->assertSame([], Tabula::config('plugins'));
        $this->assertSame('encrypted', Tabula::config('security.row_key_encoder'));
        $this->assertSame('fallback', Tabula::config('defaults.invalid_web_query_behavior'));
        $this->assertSame('fallback_default', Tabula::config('missing.key', 'fallback_default'));
        $this->assertNull(Tabula::config('queue.tenancy_finalizer'));
        $this->assertSame('null', Tabula::config('scheduled_reports.driver'));
        $this->assertSame('null', Tabula::config('alerts.driver'));
        $this->assertSame(5, Tabula::config('automations.max_consecutive_failures'));
        $this->assertSame(5, Tabula::config('automations.test_throttle_per_minute'));
    }

    public function test_registers_generate_table_command_without_eager_generator_bindings(): void
    {
        $this->assertFalse($this->app->bound(TableGenerationOrchestrator::class));
        $this->assertFalse($this->app->bound(TableSchemaIntrospector::class));

        $commands = Artisan::all();
        $this->assertArrayHasKey('tabula:generate', $commands);
        $this->assertArrayHasKey('make:table', $commands);

        $tabulaCommands = array_filter(
            array_keys($commands),
            static fn (string $name): bool => str_starts_with($name, 'tabula:') || str_starts_with($name, 'make:table'),
        );
        $this->assertCount(14, $tabulaCommands);
    }

    public function test_registers_driver_extensions_on_tabula_manager(): void
    {
        $prefCallback = static fn (): string => 'pref';
        $stateCallback = static fn (): string => 'state';
        $exportCallback = static fn (): string => 'export';
        $encoderCallback = static fn (): string => 'encoder';
        $schedCallback = static fn (): string => 'sched';
        $alertCallback = static fn (): string => 'alert';
        $channelCallback = static fn (): string => 'channel';

        Tabula::extendPreferenceDriver('redis', $prefCallback);
        Tabula::extendStateDriver('cookie', $stateCallback);
        Tabula::extendExportDriver('pdf', $exportCallback);
        Tabula::extendRowKeyEncoder('custom', $encoderCallback);
        Tabula::extendScheduledExportDriver('custom_sched', $schedCallback);
        Tabula::extendAlertDriver('custom_alert', $alertCallback);
        Tabula::extendDeliveryChannel('slack', $channelCallback);

        $this->assertSame(['redis' => $prefCallback], Tabula::preferenceDriverExtensions());
        $this->assertSame(['cookie' => $stateCallback], Tabula::stateDriverExtensions());
        $this->assertSame(['pdf' => $exportCallback], Tabula::exportDriverExtensions());
        $this->assertSame(['custom' => $encoderCallback], Tabula::rowKeyEncoderExtensions());
        $this->assertSame(['custom_sched' => $schedCallback], Tabula::scheduledExportDriverExtensions());
        $this->assertSame(['custom_alert' => $alertCallback], Tabula::alertDriverExtensions());
        $this->assertSame(['slack' => $channelCallback], Tabula::deliveryChannelExtensions());
    }

    public function test_loads_english_translations_under_tabula_namespace(): void
    {
        $this->assertSame(
            'Showing 1 to 10 of 50 results',
            trans('tabula::tabula.pagination.showing', ['from' => 1, 'to' => 10, 'total' => 50]),
        );
        $this->assertSame('Last 30 days', trans('tabula::tabula.filters.presets.last_30_days'));
        $this->assertSame('Equals', trans('tabula::tabula.filters.operators.equals'));
        $this->assertSame('Data table', trans('tabula::tabula.accessibility.table_label'));
    }

    public function test_registers_all_five_vendor_publish_groups(): void
    {
        $expectedGroups = [
            'tabula-config',
            'tabula-lang',
            'tabula-components',
            'tabula-migrations',
            'tabula-stubs',
        ];

        foreach ($expectedGroups as $group) {
            $paths = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, $group);
            $this->assertNotEmpty($paths, "Publish group [{$group}] was not registered.");
        }

        $baseMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $this->assertCount(4, $baseMigrations);

        $automationMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-automations-migrations');
        $this->assertCount(3, $automationMigrations);

        $joined = implode('|', array_keys($automationMigrations));
        $this->assertStringContainsString('create_tabula_scheduled_exports_table.php.stub', $joined);
        $this->assertStringContainsString('create_tabula_table_alerts_table.php.stub', $joined);
        $this->assertStringContainsString('create_tabula_alert_runs_table.php.stub', $joined);

        $dummyTableClass = (new class extends AbstractTable
        {
            public function columns(): array
            {
                return [];
            }
        })::class;

        $dummyAlert = TableAlert::make('test_code_alert', $dummyTableClass);
        $this->assertInstanceOf(TableAlert::class, $dummyAlert);

        Tabula::registerAlert($dummyAlert);
        $this->assertArrayHasKey('test_code_alert', Tabula::registeredAlerts());
        Tabula::clearRegisteredAlerts();
        $this->assertSame([], Tabula::registeredAlerts());
    }

    public function test_table_context_is_immutable_and_extracts_route_parameters(): void
    {
        $empty = TableContext::empty();
        $this->assertSame([], $empty->routeParameters());
        $this->assertSame([], $empty->parents());
        $this->assertSame('fallback', $empty->route('team', 'fallback'));
        $this->assertNull($empty->parent('order'));

        $team = new stdClass;
        $order = new stdClass;

        $withParams = $empty->withRouteParams(['team' => $team, 'nullable' => null]);
        $this->assertSame([], $empty->routeParameters());
        $this->assertSame($team, $withParams->route('team'));
        $this->assertNull($withParams->route('nullable', 'not-used'));

        $withParent = $withParams->withParent('order', $order);
        $this->assertSame([], $withParams->parents());
        $this->assertSame($order, $withParent->parent('order'));
        $this->assertSame($team, $withParent->route('team'));

        $request = Request::create('/teams/acme/orders');
        $route = new Route('GET', '/teams/{team}/orders', static fn (): string => 'ok');
        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);

        $fromRequest = TableContext::fromRequest($request);
        $this->assertSame('acme', $fromRequest->route('team'));

        $bareRequest = Request::create('/plain');
        $this->assertSame([], TableContext::fromRequest($bareRequest)->routeParameters());
    }

    public function test_table_config_loads_defaults_from_laravel_config_and_supports_fluent_overrides(): void
    {
        config()->set('tabula.defaults.per_page', 25);
        config()->set('tabula.defaults.pagination_mode', 'cursor');
        config()->set('tabula.transport', 'inertia');
        config()->set('tabula.security.row_key_encoder', 'laravel_crypt');

        $config = TableConfig::make();

        $this->assertSame('id', $config->getRowKey());
        $this->assertSame('laravel_crypt', $config->getRowKeyEncoder());
        $this->assertSame('updated_at', $config->getVersionColumn());
        $this->assertFalse($config->hasExplicitVersionColumn());
        $this->assertSame(PaginationMode::Cursor, $config->getPaginationMode());
        $this->assertSame(CountStrategy::Exact, $config->getCountStrategy());
        $this->assertSame(10000, $config->getCountCap());
        $this->assertSame(60, $config->getCountCacheTtl());
        $this->assertNull($config->getReadConnection());
        $this->assertTrue($config->shouldForceWriteAfterMutation());
        $this->assertSame([10, 25, 50], $config->getPerPageOptions());
        $this->assertSame(25, $config->getDefaultPerPage());
        $this->assertNull($config->getMaxPage());
        $this->assertFalse($config->shouldClampOutOfRangePage());
        $this->assertFalse($config->allowsMultiSort());
        $this->assertSame(3, $config->getMaxSortColumns());
        $this->assertTrue($config->allowsColumnVisibility());
        $this->assertTrue($config->allowsColumnOrdering());
        $this->assertTrue($config->allowsColumnPinning());
        $this->assertTrue($config->allowsColumnResizing());
        $this->assertSame(TableDensity::Comfortable, $config->getDefaultDensity());
        $this->assertTrue($config->allowsDensityToggle());
        $this->assertFalse($config->allowsKeyboardNavigation());
        $this->assertSame(TabCountMode::Auto, $config->getTabCountsMode());
        $this->assertFalse($config->allowsRowSelection());
        $this->assertTrue($config->allowsSelectAllMatching());
        $this->assertTrue($config->highlightsSearch());
        $this->assertSame('default', $config->getTheme());
        $this->assertSame('UTC', $config->getTimezone());
        $this->assertTrue($config->allowsSavedViews());
        $this->assertFalse($config->allowsSharedViews());
        $this->assertNull($config->getUrlParamPrefix());
        $this->assertFalse($config->hasExplicitUrlParamPrefix());
        $this->assertSame(TransportMode::Inertia, $config->getTransport());
        $this->assertSame('client', $config->getPreferenceDriver());
        $this->assertSame('url', $config->getStateDriver());
        $this->assertNull($config->getRouteNamePrefix());
        $this->assertNull($config->getInertiaPropName());
        $this->assertSame('auto', $config->getEncryptInertiaHistory());
        $this->assertTrue($config->usesStrictApiValidation());
        $this->assertFalse($config->shouldIncludeCursorTotal());
        $this->assertFalse($config->isDebug());

        $config
            ->rowKey('uuid')
            ->rowKeyEncoder('plain')
            ->versionColumn(null)
            ->paginationMode(PaginationMode::Simple)
            ->countStrategy(CountStrategy::Capped, 5000, 120)
            ->connection('read', false)
            ->perPageOptions([20, 40])
            ->defaultPerPage(20)
            ->maxPage(500)
            ->clampOutOfRangePage()
            ->allowMultiSort(true, 5)
            ->allowColumnVisibility(false)
            ->allowColumnOrdering(false)
            ->allowColumnPinning(false)
            ->allowColumnResizing(false)
            ->defaultDensity(TableDensity::Compact)
            ->allowDensityToggle(false)
            ->keyboardNavigation()
            ->tabCounts(TabCountMode::Grouped)
            ->allowRowSelection(true, false)
            ->highlightSearch(false)
            ->theme('minimal')
            ->timezone('America/New_York')
            ->allowSavedViews(true, true)
            ->urlParamPrefix('orders')
            ->transport(TransportMode::Fetch)
            ->preferenceDriver('database')
            ->stateDriver('session')
            ->routeNamePrefix('admin.orders')
            ->inertiaPropName('ordersTable')
            ->encryptInertiaHistory(true)
            ->strictApiValidation(false)
            ->includeCursorTotal()
            ->debug();

        $this->assertSame('uuid', $config->getRowKey());
        $this->assertSame('plain', $config->getRowKeyEncoder());
        $this->assertNull($config->getVersionColumn());
        $this->assertTrue($config->hasExplicitVersionColumn());
        $this->assertSame(PaginationMode::Simple, $config->getPaginationMode());
        $this->assertSame(CountStrategy::Capped, $config->getCountStrategy());
        $this->assertSame(5000, $config->getCountCap());
        $this->assertSame(120, $config->getCountCacheTtl());
        $this->assertSame('read', $config->getReadConnection());
        $this->assertFalse($config->shouldForceWriteAfterMutation());
        $this->assertSame([20, 40], $config->getPerPageOptions());
        $this->assertSame(20, $config->getDefaultPerPage());
        $this->assertSame(500, $config->getMaxPage());

        $config->maxPage(null);
        $this->assertNull($config->getMaxPage());

        $config->maxPage(0);
        $this->assertSame(1, $config->getMaxPage());

        config()->set('tabula.defaults.max_page', 2500);
        $this->assertSame(2500, TableConfig::make()->getMaxPage());

        foreach ([0, -1, 'invalid', false, null] as $invalidMaxPage) {
            config()->set('tabula.defaults.max_page', $invalidMaxPage);
            $this->assertNull(TableConfig::make()->getMaxPage());
        }
        $this->assertTrue($config->shouldClampOutOfRangePage());
        $this->assertTrue($config->allowsMultiSort());
        $this->assertSame(5, $config->getMaxSortColumns());
        $this->assertFalse($config->allowsColumnVisibility());
        $this->assertFalse($config->allowsColumnOrdering());
        $this->assertFalse($config->allowsColumnPinning());
        $this->assertFalse($config->allowsColumnResizing());
        $this->assertSame(TableDensity::Compact, $config->getDefaultDensity());
        $this->assertFalse($config->allowsDensityToggle());
        $this->assertTrue($config->allowsKeyboardNavigation());
        $this->assertSame(TabCountMode::Grouped, $config->getTabCountsMode());
        $this->assertTrue($config->allowsRowSelection());
        $this->assertFalse($config->allowsSelectAllMatching());
        $this->assertFalse($config->highlightsSearch());
        $this->assertSame('minimal', $config->getTheme());
        $this->assertSame('America/New_York', $config->getTimezone());
        $this->assertTrue($config->allowsSavedViews());
        $this->assertTrue($config->allowsSharedViews());
        $this->assertSame('orders', $config->getUrlParamPrefix());
        $this->assertTrue($config->hasExplicitUrlParamPrefix());
        $this->assertSame(TransportMode::Fetch, $config->getTransport());
        $this->assertSame('database', $config->getPreferenceDriver());
        $this->assertSame('session', $config->getStateDriver());
        $this->assertSame('admin.orders', $config->getRouteNamePrefix());
        $this->assertSame('ordersTable', $config->getInertiaPropName());
        $this->assertTrue($config->getEncryptInertiaHistory());
        $this->assertFalse($config->usesStrictApiValidation());
        $this->assertTrue($config->shouldIncludeCursorTotal());
        $this->assertTrue($config->isDebug());

        $config->timezone(static fn (?Request $req): string => $req?->path() === 'orders' ? 'Europe/London' : 'UTC');
        $this->assertSame('Europe/London', $config->resolveTimezone(Request::create('/orders')));

        $this->assertContains(Macroable::class, class_uses_recursive(TableConfig::class));

        TableConfig::macro(
            'compactOps',
            static fn (): TableConfig => TableConfig::make()->defaultDensity(TableDensity::Compact)->theme('compact-ops'),
        );

        try {
            $this->assertTrue(TableConfig::hasMacro('compactOps'));
            /** @var TableConfig $macroed */
            $macroed = TableConfig::make()->__call('compactOps', []);
            $this->assertSame(TableDensity::Compact, $macroed->getDefaultDensity());
            $this->assertSame('compact-ops', $macroed->getTheme());
        } finally {
            TableConfig::flushMacros();
        }
    }

    public function test_ambiguous_table_route_exception_lists_table_and_all_prefixes(): void
    {
        $exception = AmbiguousTableRouteException::forTable('App\\Tables\\OrdersTable', [
            'admin.orders',
            'portal.orders',
        ]);

        $this->assertSame('App\\Tables\\OrdersTable', $exception->tableClass);
        $this->assertSame(['admin.orders', 'portal.orders'], $exception->routePrefixes);
        $this->assertStringContainsString('App\\Tables\\OrdersTable', $exception->getMessage());
        $this->assertStringContainsString('admin.orders', $exception->getMessage());
        $this->assertStringContainsString('portal.orders', $exception->getMessage());
        $this->assertStringContainsString('forRoutePrefix', $exception->getMessage());
    }

    public function test_data_source_dtos_and_enums_expose_exact_contract_values(): void
    {
        $allCapabilities = DataSourceCapabilities::all();
        $minimalCapabilities = DataSourceCapabilities::minimal();

        $this->assertTrue($allCapabilities->cursorPagination);
        $this->assertTrue($allCapabilities->relations);
        $this->assertFalse($minimalCapabilities->cursorPagination);
        $this->assertTrue($minimalCapabilities->toArray()['offset_pagination']);

        $result = new DataSourceResult(
            rows: new Collection([['id' => 1]]),
            mode: PaginationMode::Offset,
            currentPage: 1,
            perPage: 10,
            total: 1,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: 1,
            from: 1,
            to: 1,
            nextCursor: null,
            prevCursor: null,
            hasMore: false,
            hasPrevious: false,
        );

        $this->assertSame([
            'mode' => 'offset',
            'current_page' => 1,
            'per_page' => 10,
            'total' => 1,
            'total_is_estimate' => false,
            'total_capped' => false,
            'last_page' => 1,
            'from' => 1,
            'to' => 1,
            'next_cursor' => null,
            'prev_cursor' => null,
            'has_more' => false,
            'has_previous' => false,
        ], $result->toMetaArray());

        $this->assertSame('left', Alignment::Left->value);
        $this->assertSame('function', ActionType::Function->value);
        $this->assertSame('danger', ActionVariant::Danger->value);
        $this->assertSame('capped', CountStrategy::Capped->value);
        $this->assertSame('last_30_days', DatePreset::Last30Days->value);
        $this->assertSame('auto', ExecutionMode::Auto->value);
        $this->assertSame('lazy', ExpandMode::Lazy->value);
        $this->assertSame('last', NullsPosition::Last->value);
        $this->assertSame('load_more', PaginationMode::LoadMore->value);
        $this->assertSame('right', PinPosition::Right->value);
        $this->assertSame('inertia', RouteDispatch::Inertia->value);
        $this->assertSame('starts_with', SearchMode::StartsWith->value);
        $this->assertSame('both', SummaryScope::Both->value);
        $this->assertSame('grouped', TabCountMode::Grouped->value);
        $this->assertSame('spacious', TableDensity::Spacious->value);
        $this->assertSame('tanstack-query', TransportMode::TanStackQuery->value);
        $this->assertSame('truncate', WrapMode::Truncate->value);
    }
}
