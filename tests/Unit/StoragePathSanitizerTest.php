<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\Automations\StoragePathSanitizer;
use Tabula\Exceptions\UnsafeStoragePathException;
use Tabula\Tests\TestCase;

final class StoragePathSanitizerTest extends TestCase
{
    public function test_renders_valid_template_with_all_allowlisted_tokens(): void
    {
        $path = StoragePathSanitizer::render(
            'exports/finance',
            '{tenant}/{table}/{date}/{datetime}_{timestamp}_{export_id}_{schedule_id}_{alert_id}_{trigger_key}_{delivery_id}.{ext}',
            [
                'tenant' => 'team-42',
                'table' => 'orders',
                'date' => '2026-12-23',
                'datetime' => '20261223_190000',
                'timestamp' => 1798052400,
                'export_id' => 'EXP01',
                'schedule_id' => 'SCH01',
                'alert_id' => 'ALT01',
                'trigger_key' => 'sla_overdue',
                'delivery_id' => 'DEL01',
                'ext' => '.CSV',
            ],
        );

        $this->assertSame(
            'exports/finance/team-42/orders/2026-12-23/20261223_190000_1798052400_EXP01_SCH01_ALT01_sla_overdue_DEL01.csv',
            $path,
        );
    }

    public function test_sanitizes_untrusted_token_values_and_defaults_missing_tenant(): void
    {
        $path = StoragePathSanitizer::render(
            '',
            '{tenant}/{table}_{delivery_id}.{ext}',
            [
                'tenant' => null,
                'table' => '../orders/../../secret\\file',
                'delivery_id' => '01JQ..XYZ',
                'ext' => 'xlsx!',
            ],
        );

        $this->assertSame('default/orders_secret_file_01JQ_XYZ.xlsx', $path);
    }

    public function test_defaults_tenant_when_raw_tenant_sanitizes_to_empty(): void
    {
        $path = StoragePathSanitizer::render(
            'drops',
            '{tenant}/{table}.{ext}',
            [
                'tenant' => '...',
                'table' => 'invoices',
                'ext' => 'json',
            ],
        );

        $this->assertSame('drops/default/invoices.json', $path);
    }

    public function test_with_collision_suffix_appends_delivery_id_before_extension(): void
    {
        $this->assertSame(
            'exports/orders/2026-12-23_01DEL.csv',
            StoragePathSanitizer::withCollisionSuffix('exports/orders/2026-12-23.csv', '01DEL'),
        );

        $this->assertSame(
            'exports/orders/report_01DEL',
            StoragePathSanitizer::withCollisionSuffix('exports/orders/report', '01DEL'),
        );
    }

    #[DataProvider('unsafeTemplateProvider')]
    public function test_rejects_unsafe_base_directories_and_templates(string $baseDir, string $template): void
    {
        $this->expectException(UnsafeStoragePathException::class);

        StoragePathSanitizer::render($baseDir, $template, [
            'table' => 'orders',
            'date' => '2026-12-23',
            'delivery_id' => '01DEL',
            'ext' => 'csv',
        ]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unsafeTemplateProvider(): iterable
    {
        yield 'traversal in template' => ['exports', '../{table}.{ext}'];
        yield 'traversal in base dir' => ['../exports', '{table}.{ext}'];
        yield 'dot segment in template' => ['exports', './{table}.{ext}'];
        yield 'dot segment in base dir' => ['exports/.', '{table}.{ext}'];
        yield 'double slash in template' => ['exports', '{table}//{delivery_id}.{ext}'];
        yield 'double slash in base dir' => ['exports//sub', '{table}.{ext}'];
        yield 'leading slash template' => ['exports', '/{table}.{ext}'];
        yield 'leading slash base dir' => ['/etc', '{table}.{ext}'];
        yield 'trailing slash template' => ['exports', '{table}/'];
        yield 'backslash in template' => ['exports', 'sub\\{table}.{ext}'];
        yield 'backslash in base dir' => ['sub\\exports', '{table}.{ext}'];
        yield 'null byte in template' => ['exports', "{table}\0.{ext}"];
        yield 'null byte in base dir' => ["exports\0dir", '{table}.{ext}'];
        yield 'newline in template' => ['exports', "{table}\n.{ext}"];
        yield 'control char in base dir' => ["exports\r", '{table}.{ext}'];
        yield 'empty template' => ['exports', ''];
        yield 'whitespace template' => ['exports', '   '];
        yield 'unknown token' => ['exports', '{table}/{secret}.{ext}'];
        yield 'empty token' => ['exports', '{}.{ext}'];
        yield 'unclosed brace' => ['exports', '{table.{ext}'];
        yield 'stray closing brace' => ['exports', 'table}.{ext}'];
    }

    public function test_rejects_empty_non_tenant_token_value(): void
    {
        $this->expectException(UnsafeStoragePathException::class);

        StoragePathSanitizer::render('exports', '{table}/{export_id}.{ext}', [
            'table' => 'orders',
            'export_id' => '...',
            'ext' => 'csv',
        ]);
    }
}
