<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\AiFormattingFieldResolver;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormattingSchemaBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();
        TableConfig::flushMacros();
    }

    protected function tearDown(): void
    {
        TableConfig::flushMacros();
        ConditionalFormattingBridge::resetForTesting();
        AiFormattingSchemaBuilder::flushRequestCache();

        parent::tearDown();
    }

    public function test_bridge_is_absent_and_fails_closed_when_feat06_is_unavailable(): void
    {
        ConditionalFormattingBridge::fakeUnavailable(true);
        $bridge = new ConditionalFormattingBridge;
        $config = new TableConfig;
        $request = Request::create('/orders/ai/conditional-formatting', 'POST');

        $this->assertFalse($bridge->isFeaturePresent());
        $this->assertNull($bridge->resolveFieldResolver());
        $this->assertNull($bridge->resolveRuleSanitizer());
        $this->assertFalse($bridge->allowsConditionalFormatting($config));
        $this->assertFalse($bridge->canManageConditionalFormatting($config, $request));

        // Even if allowsConditionalFormatting macro exists, missing canManageConditionalFormatting fails closed.
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        $this->assertTrue($bridge->allowsConditionalFormatting($config));
        $this->assertFalse($bridge->canManageConditionalFormatting($config, $request));

        $builder = new AiFormattingSchemaBuilder;
        $table = $this->makeTable();
        $aiConfig = AiConfig::make()->conditionalFormatting(true);

        $this->expectException(NotFoundHttpException::class);
        $builder->build($table, $config, $aiConfig, $request);
    }

    public function test_builds_actor_scoped_schema_excludes_sensitive_columns_caps_options_and_never_collects_rows(): void
    {
        Order::create([
            'order_number' => 'ORD-001',
            'status' => 'pending',
            'amount_cents' => 9999,
            'internal_secret' => 'SSN-999-00-1111',
            'notes' => 'Confidential margin note',
        ]);

        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => true);
        TableConfig::macro('getFormattingMaxRules', static fn (): int => 99);
        TableConfig::macro('getFormattingMaxConditionDepth', static fn (): int => 3);
        TableConfig::macro('getFormattingMaxPredicatesPerRule', static fn (): int => 12);
        TableConfig::macro('allowsFormattingRowScope', static fn (): bool => true);
        TableConfig::macro('allowsFormattingCellScope', static fn (): bool => true);
        TableConfig::macro('allowsFormattingColumnComparison', static fn (): bool => false);
        TableConfig::macro('allowsFormattingCuratedPalette', static fn (): bool => false);

        $resolverCalls = 0;
        $stubResolver = new class($resolverCalls) implements AiFormattingFieldResolver
        {
            public function __construct(public int &$calls) {}

            public function resolve(array $visibleColumns, TableBuilder $builder, Request $request): array
            {
                $this->calls++;
                $fields = [];

                foreach ($visibleColumns as $column) {
                    $key = $column->getKey();
                    if ($key === 'status') {
                        $fields[] = [
                            'key' => 'status',
                            'label' => 'Status',
                            'type' => 'enum',
                            'operators' => ['equals', 'not_equals', 'in', 'not_in'],
                            'column_compare_operators' => ['equals', 'not_equals'],
                            'options' => [
                                ['value' => 'pending', 'label' => 'Pending'],
                                ['value' => 'paid', 'label' => 'Paid'],
                                ['value' => 'refunded', 'label' => 'Refunded'],
                                ['value' => 'cancelled', 'label' => 'Cancelled'],
                                ['value' => 'archived', 'label' => 'Archived'],
                                ['value' => 'extra', 'label' => 'Extra'],
                            ],
                        ];
                    } else {
                        $fields[] = [
                            'key' => $key,
                            'label' => $column->getLabel(),
                            'type' => $key === 'amount_cents' ? 'number' : 'text',
                            'operators' => ['equals', 'gt', 'lt'],
                            'column_compare_operators' => ['equals', 'gt', 'lt'],
                            'multiplier' => $key === 'amount_cents' ? 100 : null,
                        ];
                    }
                }

                // Attempted sneaky injection of an unvisible/masked field from resolver is also stripped defense-in-depth.
                $fields[] = [
                    'key' => 'internal_secret',
                    'label' => 'Secret',
                    'type' => 'text',
                    'operators' => ['equals'],
                    'column_compare_operators' => [],
                ];

                return $fields;
            }
        };

        $this->app->instance(AiFormattingFieldResolver::class, $stubResolver);
        $this->app->instance(AiFormattingRuleSanitizer::class, $this->makeNoopSanitizer());

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->conditionalFormatting(true)
            ->excludeColumns(['notes'])
            ->maxEnumOptions(5)
            ->allowRowSample(true, 5)
            ->systemContext('Amounts are in cents.');

        $viewerRequest = Request::create('/orders/ai/conditional-formatting', 'POST');
        $viewerRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'role' => 'viewer']));

        /** @var AiFormattingSchemaBuilder $schemaBuilder */
        $schemaBuilder = $this->app->make(AiFormattingSchemaBuilder::class);
        $viewerSchema = $schemaBuilder->build($table, $config, $aiConfig, $viewerRequest);

        // Cached in WeakMap on same Request.
        $viewerSchemaAgain = $schemaBuilder->build($table, $config, $aiConfig, $viewerRequest);
        $this->assertSame($viewerSchema, $viewerSchemaAgain);
        $this->assertSame(1, $resolverCalls);

        // Flush single request cache triggers rebuild.
        AiFormattingSchemaBuilder::flushRequestCache($viewerRequest);
        $schemaBuilder->build($table, $config, $aiConfig, $viewerRequest);
        $this->assertSame(2, $resolverCalls);

        $fieldKeys = array_column($viewerSchema->fields, 'key');
        $this->assertContains('order_number', $fieldKeys);
        $this->assertContains('status', $fieldKeys);
        $this->assertContains('amount_cents', $fieldKeys);
        $this->assertNotContains('internal_secret', $fieldKeys);
        $this->assertNotContains('secret_alias', $fieldKeys);
        $this->assertNotContains('notes', $fieldKeys);
        $this->assertNotContains('admin_only', $fieldKeys);

        // Enum options capped at 5, column comparison stripped when disabled, limits clamped (99 -> 50).
        $statusField = array_values(array_filter($viewerSchema->fields, static fn (array $f): bool => $f['key'] === 'status'))[0];
        $this->assertCount(5, $statusField['options']);
        $this->assertSame([], $statusField['column_compare_operators']);
        $this->assertSame(50, $viewerSchema->maxRules);
        $this->assertSame(3, $viewerSchema->maxConditionDepth);
        $this->assertSame(12, $viewerSchema->maxPredicatesPerRule);
        $this->assertFalse($viewerSchema->allowColumnComparison);
        $this->assertFalse($viewerSchema->allowCuratedPalette);
        $this->assertSame([], $viewerSchema->allowedPalettes);

        // Zero row data in schema array or JSON schema.
        $serialized = json_encode($viewerSchema->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SSN-999-00-1111', $serialized);
        $this->assertStringNotContainsString('Confidential margin note', $serialized);
        $this->assertStringNotContainsString('ORD-001', $serialized);

        // Admin user with extra visible column gets a distinct schemaHash.
        $adminRequest = Request::create('/orders/ai/conditional-formatting', 'POST');
        $adminRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 11, 'role' => 'admin']));
        $adminSchema = $schemaBuilder->build($table, $config, $aiConfig, $adminRequest);

        $adminFieldKeys = array_column($adminSchema->fields, 'key');
        $this->assertContains('admin_only', $adminFieldKeys);
        $this->assertNotSame($viewerSchema->schemaHash, $adminSchema->schemaHash);
    }

    public function test_output_json_schema_unrolls_condition_depth_and_constrains_all_enums(): void
    {
        $baseFields = [
            [
                'key' => 'status',
                'label' => 'Status',
                'type' => 'enum',
                'operators' => ['equals', 'in'],
                'column_compare_operators' => ['equals'],
            ],
            [
                'key' => 'amount_cents',
                'label' => 'Amount',
                'type' => 'number',
                'operators' => ['gt', 'gte'],
                'column_compare_operators' => ['gt'],
            ],
        ];

        $depth1 = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: $baseFields,
            allowRowScope: true,
            allowCellScope: true,
            allowColumnComparison: true,
            allowCuratedPalette: true,
            maxRules: 20,
            maxConditionDepth: 1,
            maxPredicatesPerRule: 10,
            schemaHash: 'h1',
        );

        $schema1 = $depth1->toOutputJsonSchema(5);
        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema1['$schema']);
        $this->assertSame(['explanation', 'proposed_rules', 'confidence', 'ambiguities'], array_keys($schema1['properties']));
        $this->assertSame(5, $schema1['properties']['proposed_rules']['maxItems']);

        $ruleProps = $schema1['properties']['proposed_rules']['items']['properties'];
        $this->assertSame(['cell', 'row'], $ruleProps['scope']['enum']);
        $this->assertSame(['status', 'amount_cents', null], $ruleProps['target_column']['enum']);

        // Depth 1: rules items is a leaf object (no anyOf nested group).
        $cond1Items = $ruleProps['condition']['properties']['rules']['items'];
        $this->assertArrayNotHasKey('anyOf', $cond1Items);
        $this->assertSame(['status', 'amount_cents'], $cond1Items['properties']['field']['enum']);
        $this->assertSame(['status', 'amount_cents', null], $cond1Items['properties']['compare_column']['enum']);
        $this->assertSame(['equals', 'in', 'gt', 'gte'], $cond1Items['properties']['operator']['enum']);
        $this->assertSame(['literal', 'column'], $cond1Items['properties']['value_type']['enum']);

        $styleProps = $ruleProps['style']['properties'];
        $this->assertSame([...AiFormattingSchema::DEFAULT_TONES, null], $styleProps['tone']['enum']);
        $this->assertSame([...AiFormattingSchema::DEFAULT_PALETTES, null], $styleProps['palette']['enum']);
        $this->assertSame(AiFormattingSchema::DEFAULT_EMPHASES, $styleProps['emphasis']['enum']);
        $this->assertSame([...AiFormattingSchema::DEFAULT_FONT_WEIGHTS, null], $styleProps['font_weight']['enum']);
        $this->assertSame([...AiFormattingSchema::DEFAULT_TEXT_DECORATIONS, null], $styleProps['text_decoration']['enum']);
        $this->assertSame(AiFormattingSchema::DEFAULT_INDICATOR_TYPES, $styleProps['indicator']['properties']['type']['enum']);
        $this->assertSame([...AiFormattingSchema::DEFAULT_INDICATOR_ICONS, null], $styleProps['indicator']['properties']['icon']['enum']);

        // Depth 3: unrolled cleanly with zero $ref keys.
        $depth3 = new AiFormattingSchema(
            tableName: 'orders',
            locale: 'en',
            timezone: 'UTC',
            currentDate: '2026-12-09',
            fields: $baseFields,
            maxConditionDepth: 3,
        );

        $schema3 = $depth3->toOutputJsonSchema(10);
        $json3 = json_encode($schema3, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('"$ref"', $json3);

        $level1Items = $schema3['properties']['proposed_rules']['items']['properties']['condition']['properties']['rules']['items'];
        $this->assertArrayHasKey('anyOf', $level1Items);
        $level2Items = $level1Items['anyOf'][1]['properties']['rules']['items'];
        $this->assertArrayHasKey('anyOf', $level2Items);
        $level3Items = $level2Items['anyOf'][1]['properties']['rules']['items'];
        $this->assertArrayNotHasKey('anyOf', $level3Items);
    }

    private function makeTable(): AbstractTable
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
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('status', 'Status'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('internal_secret', 'SSN')->component(MaskedTextCell::make()),
                    TextColumn::make('secret_alias', 'Tax Alias')->attribute('internal_secret'),
                    TextColumn::make('notes', 'Notes'),
                    TextColumn::make('admin_only', 'Admin')->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                    BooleanColumn::make('is_priority', 'Priority'),
                    DateColumn::make('ordered_at', 'Ordered At'),
                ];
            }
        };
    }

    private function makeNoopSanitizer(): AiFormattingRuleSanitizer
    {
        return new class implements AiFormattingRuleSanitizer
        {
            public function validateOrFail(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                return array_values($rawRules);
            }

            public function sanitizeForRead(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                return array_values($rawRules);
            }
        };
    }
}
