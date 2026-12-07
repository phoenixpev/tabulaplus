<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionMethod;
use Tabula\Enums\PaginationMode;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class TableConfigTest extends TestCase
{
    public function test_resolves_invokable_class_string_timezone_resolver_from_config(): void
    {
        config()->set('app.timezone', 'Europe/Berlin');
        config()->set('tabula.localization.timezone_resolver', RequestHeaderTimezoneResolver::class);

        $config = TableConfig::make();
        $request = Request::create('/orders', 'GET', server: ['HTTP_X_TIMEZONE' => 'America/Los_Angeles']);

        $this->assertSame('America/Los_Angeles', $config->resolveTimezone($request));
        $this->assertSame('Europe/Berlin', $config->resolveTimezone(Request::create('/orders')));
    }

    public function test_resolves_container_bound_timezone_resolver_with_dependencies(): void
    {
        $this->app->bind(DependencyAwareTimezoneResolver::class, static fn (): DependencyAwareTimezoneResolver => new DependencyAwareTimezoneResolver('Asia/Tokyo'));
        config()->set('tabula.localization.timezone_resolver', DependencyAwareTimezoneResolver::class);

        $config = TableConfig::make();

        $this->assertSame('Asia/Tokyo', $config->resolveTimezone(Request::create('/orders')));
    }

    public function test_resolves_valid_timezone_identifier_and_rejects_non_timezone_strings(): void
    {
        config()->set('app.timezone', 'Europe/Paris');
        config()->set('tabula.localization.timezone_resolver', 'America/Chicago');

        $this->assertSame('America/Chicago', TableConfig::make()->resolveTimezone());

        config()->set('tabula.localization.timezone_resolver', 'App\\NonExistent\\TimezoneResolver');

        $this->assertSame('Europe/Paris', TableConfig::make()->resolveTimezone());
    }

    public function test_resolve_timezone_handles_invokable_class_string_passed_to_fluent_timezone(): void
    {
        $config = TableConfig::make()->timezone(RequestHeaderTimezoneResolver::class);
        $request = Request::create('/orders', 'GET', server: ['HTTP_X_TIMEZONE' => 'Australia/Sydney']);

        $this->assertSame('Australia/Sydney', $config->resolveTimezone($request));
        $this->assertSame('UTC', $config->resolveTimezone(Request::create('/orders')));
    }

    public function test_config_enum_guards_backing_type_against_type_errors(): void
    {
        config()->set('tabula.defaults.pagination_mode', 999);

        $config = TableConfig::make();
        $this->assertSame(PaginationMode::Offset, $config->getPaginationMode());

        // Also test an int-backed enum receiving a string value directly via configEnum().
        config()->set('tabula.test_int_enum', '1');

        $method = new ReflectionMethod($config, 'configEnum');
        $result = $method->invoke(
            $config,
            $this->app->make('config'),
            'tabula.test_int_enum',
            SampleIntBackedEnum::class,
            SampleIntBackedEnum::Two,
        );

        $this->assertSame(SampleIntBackedEnum::Two, $result);

        config()->set('tabula.test_int_enum', 1);
        $validResult = $method->invoke(
            $config,
            $this->app->make('config'),
            'tabula.test_int_enum',
            SampleIntBackedEnum::class,
            SampleIntBackedEnum::Two,
        );

        $this->assertSame(SampleIntBackedEnum::One, $validResult);
    }

    public function test_virtualize_config_defaults_clamping_validation_and_pagination_mode_coupling(): void
    {
        $defaultConfig = TableConfig::make();
        $this->assertFalse($defaultConfig->isVirtualized());
        $this->assertSame(200, $defaultConfig->getVirtualChunkSize());
        $this->assertNull($defaultConfig->getVirtualRowHeight());

        // Enabling virtualization forces PaginationMode::None and clamps chunkSize to 50..1000
        $config = TableConfig::make()
            ->paginationMode(PaginationMode::Offset)
            ->virtualize(true, 10, 44);

        $this->assertTrue($config->isVirtualized());
        $this->assertSame(PaginationMode::None, $config->getPaginationMode());
        $this->assertSame(50, $config->getVirtualChunkSize());
        $this->assertSame(44, $config->getVirtualRowHeight());

        $config->virtualize(true, 5000, null);
        $this->assertSame(1000, $config->getVirtualChunkSize());
        $this->assertNull($config->getVirtualRowHeight());

        // Switching paginationMode away from None disables virtualization
        $config->paginationMode(PaginationMode::Cursor);
        $this->assertFalse($config->isVirtualized());

        // Switching back to None without re-enabling virtualize keeps it disabled
        $config->withoutPagination();
        $this->assertFalse($config->isVirtualized());

        // Explicit virtualize(false) disables virtualization
        $config->virtualize(true, 300, 40)->virtualize(false, 250, 36);
        $this->assertFalse($config->isVirtualized());
        $this->assertSame(250, $config->getVirtualChunkSize());
        $this->assertSame(36, $config->getVirtualRowHeight());

        // Config defaults can enable virtualization and clamp chunk_size
        config()->set('tabula.defaults.virtualize', true);
        config()->set('tabula.defaults.virtual_chunk_size', 2500);
        config()->set('tabula.defaults.virtual_row_height', 48);

        $fromDefaults = TableConfig::make();
        $this->assertTrue($fromDefaults->isVirtualized());
        $this->assertSame(PaginationMode::None, $fromDefaults->getPaginationMode());
        $this->assertSame(1000, $fromDefaults->getVirtualChunkSize());
        $this->assertSame(48, $fromDefaults->getVirtualRowHeight());

        // Non-positive rowHeight throws InvalidArgumentException
        foreach ([0, -1, -44] as $invalidHeight) {
            try {
                TableConfig::make()->virtualize(true, 200, $invalidHeight);
                $this->fail('Expected InvalidArgumentException for rowHeight '.$invalidHeight);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

final class RequestHeaderTimezoneResolver
{
    public function __invoke(?Request $request = null): ?string
    {
        $header = $request?->headers->get('X-Timezone');

        return is_string($header) && $header !== '' ? $header : null;
    }
}

final readonly class DependencyAwareTimezoneResolver
{
    public function __construct(
        private string $timezone,
    ) {}

    public function __invoke(?Request $request = null): string
    {
        return $this->timezone;
    }
}

enum SampleIntBackedEnum: int
{
    case One = 1;
    case Two = 2;
}
