<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiColumnVisibilitySchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
    }

    public function test_ai_config_column_visibility_is_opt_in_and_disabled_by_default(): void
    {
        $defaultConfig = AiConfig::make();
        $this->assertFalse($defaultConfig->allowsColumnVisibility());

        $enabledConfig = AiConfig::make()->columnVisibility(true);
        $this->assertTrue($enabledConfig->allowsColumnVisibility());

        $toggledOff = $enabledConfig->columnVisibility(false);
        $this->assertSame($enabledConfig, $toggledOff);
        $this->assertFalse($toggledOff->allowsColumnVisibility());
    }

    public function test_disabled_column_visibility_produces_identical_schema_hash_and_json_schema_and_skips_column_sets(): void
    {
        $columnSetVisibilityEvaluated = false;

        $table = new class($columnSetVisibilityEvaluated) extends AbstractTable
        {
            public function __construct(private bool &$evaluated) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->toggleable(false),
                    TextColumn::make('status', 'Status'),
                    TextColumn::make('currency', 'Currency')->hiddenByDefault(true),
                    TextColumn::make('notes', 'Notes'),
                ];
            }

            public function columnSets(): array
            {
                return [
                    ColumnSet::make('compact', 'Compact', ['order_number', 'status'])
                        ->visible(function (): bool {
                            $this->evaluated = true;

                            return true;
                        }),
                ];
            }
        };

        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;

        // Baseline: default AiConfig (columnVisibility = false) + default TableConfig (columnVisibility = true).
        $defaultSchema = $sanitizer->buildSchema($table, $table->resolveConfig(), AiConfig::make(), $request);

        $this->assertFalse($columnSetVisibilityEvaluated, 'ColumnSet visibility closures must not run when AI columnVisibility is disabled.');
        $this->assertFalse($defaultSchema->columnVisibilityEnabled);
        $this->assertSame([], $defaultSchema->toggleableColumns);
        $this->assertSame([], $defaultSchema->columnSets);

        $array = $defaultSchema->toArray();
        $this->assertArrayNotHasKey('column_visibility_enabled', $array);
        $this->assertArrayNotHasKey('toggleable_columns', $array);
        $this->assertArrayNotHasKey('column_sets', $array);
        foreach ($array['columns'] as $col) {
            $this->assertArrayNotHasKey('toggleable', $col);
            $this->assertArrayNotHasKey('hidden_by_default', $col);
        }

        $jsonSchema = $defaultSchema->toOutputJsonSchema();
        $this->assertArrayNotHasKey('ui_patch', $jsonSchema['properties']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $jsonSchema['required']);

        // Second gate: TableConfig::allowColumnVisibility(false) overrides AiConfig::columnVisibility(true).
        $tableDisabledConfig = $table->resolveConfig()->allowColumnVisibility(false);
        $aiEnabledConfig = AiConfig::make()->columnVisibility(true);
        $overriddenSchema = $sanitizer->buildSchema($table, $tableDisabledConfig, $aiEnabledConfig, $request);

        $this->assertFalse($columnSetVisibilityEvaluated);
        $this->assertFalse($overriddenSchema->columnVisibilityEnabled);
        $this->assertSame($defaultSchema->schemaHash, $overriddenSchema->schemaHash);
        $this->assertSame($defaultSchema->toArray(), $overriddenSchema->toArray());
        $this->assertSame(
            json_encode($defaultSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
            json_encode($overriddenSchema->toOutputJsonSchema(), JSON_THROW_ON_ERROR),
        );
    }

    public function test_enabled_column_visibility_sanitizes_toggleable_columns_column_sets_and_isolates_actor_hashes(): void
    {
        $table = $this->makeVisibilityTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(true)
            ->columnVisibility(true)
            ->excludeColumns(['excluded_col']);

        $viewerRequest = Request::create('/orders');
        $viewerRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $adminRequest = Request::create('/orders');
        $adminRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'role' => 'admin']));

        $sanitizer = new AiSchemaSanitizer;
        $viewerSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $viewerRequest);
        $adminSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $adminRequest);

        $this->assertTrue($viewerSchema->columnVisibilityEnabled);
        $this->assertNotSame($viewerSchema->schemaHash, $adminSchema->schemaHash);

        // Exposed columns should exclude MaskedTextCell, excludedColumns, and unauthorized columns.
        $viewerColKeys = array_column($viewerSchema->columns, 'key');
        $this->assertSame(['order_number', 'status', 'currency', 'notes', 'amount_cents'], $viewerColKeys);
        $this->assertNotContains('internal_secret', $viewerColKeys);
        $this->assertNotContains('excluded_col', $viewerColKeys);
        $this->assertNotContains('admin_only', $viewerColKeys);

        // Columns include toggleable & hidden_by_default flags when enabled.
        $columnsByKey = [];
        foreach ($viewerSchema->columns as $col) {
            $columnsByKey[$col['key']] = $col;
        }
        $this->assertFalse($columnsByKey['order_number']['toggleable']);
        $this->assertFalse($columnsByKey['order_number']['hidden_by_default']);
        $this->assertTrue($columnsByKey['currency']['toggleable']);
        $this->assertTrue($columnsByKey['currency']['hidden_by_default']);

        // Toggleable columns exclude toggleable(false), MaskedTextCell, excludedColumns, and unauthorized columns,
        // while keeping hiddenByDefault(true) toggleable columns.
        $viewerToggleableKeys = array_column($viewerSchema->toggleableColumns, 'key');
        $this->assertSame(['status', 'currency', 'notes', 'amount_cents'], $viewerToggleableKeys);
        $this->assertNotContains('order_number', $viewerToggleableKeys);

        // Admin sees admin_only in toggleableColumns and admin_finance ColumnSet.
        $adminToggleableKeys = array_column($adminSchema->toggleableColumns, 'key');
        $this->assertContains('admin_only', $adminToggleableKeys);

        // ColumnSets strip sensitive/excluded/unauthorized columns and omit empty/unauthorized sets.
        $viewerSetKeys = array_column($viewerSchema->columnSets, 'key');
        $this->assertSame(['finance', 'compact'], $viewerSetKeys);
        $this->assertSame(['order_number', 'currency', 'amount_cents'], $viewerSchema->columnSets[0]['columns']);

        $adminSetKeys = array_column($adminSchema->columnSets, 'key');
        $this->assertSame(['finance', 'compact', 'admin_finance'], $adminSetKeys);

        // toArray() emits FEAT-12 fields when enabled.
        $viewerArr = $viewerSchema->toArray();
        $this->assertTrue($viewerArr['column_visibility_enabled']);
        $this->assertSame($viewerSchema->toggleableColumns, $viewerArr['toggleable_columns']);
        $this->assertSame($viewerSchema->columnSets, $viewerArr['column_sets']);

        // Draft 2020-12 JSON schema includes optional ui_patch with strict enums.
        $jsonSchema = $viewerSchema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $jsonSchema['required']);
        $this->assertStringContainsString('ui_patch', (string) $jsonSchema['properties']['proposed_state']['description']);

        $uiPatchSchema = $jsonSchema['properties']['ui_patch'];
        $this->assertSame(['object', 'null'], $uiPatchSchema['type']);
        $this->assertFalse($uiPatchSchema['additionalProperties']);
        $this->assertSame(['status', 'currency', 'notes', 'amount_cents'], $uiPatchSchema['properties']['show_columns']['items']['enum']);
        $this->assertSame(['status', 'currency', 'notes', 'amount_cents'], $uiPatchSchema['properties']['hide_columns']['items']['enum']);
        $this->assertSame(['order_number', 'status', 'currency', 'notes', 'amount_cents'], $uiPatchSchema['properties']['visible_columns']['items']['enum']);
        $this->assertSame(['finance', 'compact', null], $uiPatchSchema['properties']['column_set']['enum']);
    }

    public function test_omits_ui_patch_from_output_schema_when_no_toggleable_columns_or_column_sets_exist(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->toggleable(false),
                ];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->query(true)->columnVisibility(true),
            Request::create('/orders'),
        );

        $this->assertTrue($schema->columnVisibilityEnabled);
        $this->assertSame([], $schema->toggleableColumns);
        $this->assertSame([], $schema->columnSets);
        $this->assertArrayNotHasKey('ui_patch', $schema->toOutputJsonSchema()['properties']);
    }

    public function test_table_payload_serializer_emits_gated_flags_and_embed_strips_them(): void
    {
        $table = $this->makeVisibilityTable();
        $config = $table->resolveConfig()
            ->allowColumnVisibility(true)
            ->publicEmbed(true)
            ->ai(AiConfig::make()->query(true)->columnVisibility(true));

        Route::table('/orders-vis-schema', $table::class)->name('orders.vis_schema');

        $request = Request::create('/orders-vis-schema', 'GET');
        $state = new TableQueryState(now: '2026-12-09T00:00:00Z', timezone: 'UTC');
        $execution = $this->app->make(TableQueryEngine::class)->execute($table, $config, $state, $request);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $payload = $serializer->serialize($table, $config, $state, $execution, $request);

        $this->assertTrue($payload['schema']['capabilities']['ai_column_visibility']);
        $this->assertTrue($payload['schema']['ai']['column_visibility']);

        // Public embed forces ai_column_visibility = false and ai = null.
        $embedded = $serializer->stripPayloadForEmbed($payload, $table, $config, $request);
        $this->assertFalse($embedded['schema']['capabilities']['ai_column_visibility']);
        $this->assertFalse($embedded['schema']['capabilities']['ai_query']);
        $this->assertNull($embedded['schema']['ai']);
        $this->assertNull($embedded['endpoints']['ai_query']);

        // When TableConfig disables columnVisibility, capabilities and schema.ai reflect false.
        TablePayloadSerializer::flushRequestCache();
        $disabledConfig = (clone $config)->allowColumnVisibility(false);
        $disabledPayload = $serializer->serialize($table, $disabledConfig, $state, $execution, $request);
        $this->assertFalse($disabledPayload['schema']['capabilities']['ai_column_visibility']);
        $this->assertFalse($disabledPayload['schema']['ai']['column_visibility']);
    }

    private function makeVisibilityTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->toggleable(false),
                    TextColumn::make('status', 'Status'),
                    TextColumn::make('currency', 'Currency')->hiddenByDefault(true),
                    TextColumn::make('notes', 'Notes'),
                    MoneyColumn::make('amount_cents', 'Total'),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('excluded_col', 'Excluded'),
                    TextColumn::make('admin_only', 'Admin Note')
                        ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }

            public function columnSets(): array
            {
                return [
                    ColumnSet::make('finance', 'Finance', ['order_number', 'currency', 'amount_cents', 'internal_secret', 'excluded_col']),
                    ColumnSet::make('compact', 'Compact', ['order_number', 'status', 'amount_cents']),
                    ColumnSet::make('secret_only', 'Secret Only', ['internal_secret', 'excluded_col']),
                    ColumnSet::make('hidden_set', 'Hidden Set', ['order_number', 'notes'])->visible(false),
                    ColumnSet::make('admin_finance', 'Admin Finance', ['order_number', 'admin_only', 'amount_cents'])
                        ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }
        };
    }
}
