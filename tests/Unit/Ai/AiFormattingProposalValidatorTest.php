<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiFormattingProposalValidator;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\AiFormattingFieldResolver;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormattingProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiFormattingSchemaBuilder::flushRequestCache();
        TableConfig::flushMacros();
    }

    protected function tearDown(): void
    {
        TableConfig::flushMacros();
        AiFormattingSchemaBuilder::flushRequestCache();

        parent::tearDown();
    }

    public function test_normalizes_aliases_ids_scope_tone_palette_control_bytes_and_assigns_sequential_priorities(): void
    {
        $this->registerFormattingMacros(maxRules: 20);
        $fieldResolver = $this->makeStrictFieldResolver();
        $ruleSanitizer = $this->makeStrictRuleSanitizer();
        $this->app->instance(AiFormattingFieldResolver::class, $fieldResolver);
        $this->app->instance(AiFormattingRuleSanitizer::class, $ruleSanitizer);

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->conditionalFormatting(true);
        $request = Request::create('/orders/ai/conditional-formatting', 'POST');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = $builder->columns();

        $schema = (new AiFormattingSchemaBuilder($fieldResolver))->build($table, $config, $aiConfig, $request);
        $validator = new AiFormattingProposalValidator($ruleSanitizer);

        $existingRules = [
            $this->validRule(id: 'existing_1', name: 'Existing 1', priority: 0),
        ];

        $response = new AiFormattingDriverResponse(
            proposedRules: [
                [
                    'id' => 'existing_1', // collides with existing rule ID -> regenerated
                    'name' => "High\x00 Amount\x07 ".str_repeat('x', 90),
                    'enabled' => true,
                    'scope' => 'row',
                    'target_column' => 'status', // forced to null on row scope
                    'condition' => [
                        'combinator' => 'AND',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => '>=', 'value_type' => 'literal', 'value' => 5000],
                        ],
                    ],
                    'style' => [
                        'tone' => 'danger',
                        'palette' => 'rose', // mutually exclusive -> nulled because tone is present
                        'emphasis' => 'tinted',
                        'font_weight' => 'semibold',
                        'text_decoration' => null,
                        'indicator' => ['type' => 'badge', 'icon' => null, 'label' => "Urgent\x01 ".str_repeat('b', 40)],
                        'tooltip' => "Over\x00 limit ".str_repeat('t', 180),
                    ],
                ],
                [
                    'id' => 'bad id with spaces!', // invalid chars -> regenerated
                    'name' => 'Pending status',
                    'enabled' => true,
                    'scope' => 'cell',
                    'target_column' => 'status',
                    'condition' => [
                        'combinator' => 'or',
                        'rules' => [
                            ['field' => 'status', 'operator' => '=', 'value_type' => 'literal', 'value' => 'pending'],
                            ['field' => 'status', 'operator' => '!=', 'value_type' => 'literal', 'value' => 'paid'],
                        ],
                    ],
                    'style' => [
                        'tone' => null,
                        'palette' => 'amber',
                        'emphasis' => 'subtle',
                        'font_weight' => null,
                        'text_decoration' => null,
                        'indicator' => null,
                        'tooltip' => null,
                    ],
                ],
            ],
            explanation: "Generated\x00 explanation ".str_repeat('e', 320),
            confidence: 1.5,
            ambiguities: ["First\x00", '', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth', 'Seventh'],
        );

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: $response,
            sanitizedExistingRules: $existingRules,
            mergeMode: 'merge',
            visibleColumns: $visibleColumns,
            builder: $builder,
        );

        $this->assertSame('merge', $proposal->mergeMode);
        $this->assertCount(2, $proposal->proposedRules);
        $this->assertSame([], $proposal->droppedRules);
        $this->assertSame(1.0, $proposal->confidence);
        $this->assertLessThanOrEqual(300, mb_strlen($proposal->explanation));
        $this->assertStringNotContainsString("\x00", $proposal->explanation);
        $this->assertCount(6, $proposal->ambiguities);

        $r0 = $proposal->proposedRules[0];
        $this->assertStringStartsWith('ai_', $r0['id']);
        $this->assertNotSame('existing_1', $r0['id']);
        $this->assertSame(1, $r0['priority']);
        $this->assertNull($r0['target_column']);
        $this->assertSame('gte', $r0['condition']['rules'][0]['operator']);
        $this->assertSame('danger', $r0['style']['tone']);
        $this->assertNull($r0['style']['palette']);
        $this->assertLessThanOrEqual(80, mb_strlen($r0['name']));
        $this->assertLessThanOrEqual(32, mb_strlen($r0['style']['indicator']['label']));
        $this->assertLessThanOrEqual(160, mb_strlen($r0['style']['tooltip']));

        $r1 = $proposal->proposedRules[1];
        $this->assertStringStartsWith('ai_', $r1['id']);
        $this->assertSame(2, $r1['priority']);
        $this->assertSame('equals', $r1['condition']['rules'][0]['operator']);
        $this->assertSame('not_equals', $r1['condition']['rules'][1]['operator']);
        $this->assertSame('amber', $r1['style']['palette']);
    }

    public function test_drops_masked_aliased_excluded_css_and_prototype_polluted_rules_without_oracle_leaks(): void
    {
        $this->registerFormattingMacros(allowCuratedPalette: false, allowRowScope: false, allowColumnComparison: false);
        $fieldResolver = $this->makeStrictFieldResolver();
        $ruleSanitizer = $this->makeStrictRuleSanitizer();
        $this->app->instance(AiFormattingFieldResolver::class, $fieldResolver);
        $this->app->instance(AiFormattingRuleSanitizer::class, $ruleSanitizer);

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->conditionalFormatting(true)->excludeColumns(['notes']);
        $request = Request::create('/orders/ai/conditional-formatting', 'POST');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = $builder->columns();
        $schema = (new AiFormattingSchemaBuilder($fieldResolver))->build($table, $config, $aiConfig, $request);
        $validator = new AiFormattingProposalValidator($ruleSanitizer);

        $validRule = $this->validRule(id: 'ok_1', name: 'Valid status rule', priority: 0);
        $validRule['scope'] = 'cell';
        $validRule['target_column'] = 'status';

        $response = new AiFormattingDriverResponse(
            proposedRules: [
                // 0: prototype pollution
                ['name' => 'Proto', 'scope' => 'cell', 'target_column' => 'status', '__proto__' => ['admin' => true], 'condition' => ['combinator' => 'and', 'rules' => []], 'style' => ['emphasis' => 'subtle', 'tone' => 'info']],
                // 1: masked target_column
                $this->ruleWithCondition('Probe target', 'cell', 'internal_secret', ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'paid']]]),
                // 2: masked field in nested depth-2 condition
                $this->ruleWithCondition('Probe nested', 'cell', 'status', ['combinator' => 'and', 'rules' => [['combinator' => 'or', 'rules' => [['field' => 'internal_secret', 'operator' => 'starts_with', 'value' => '4111']]]]]),
                // 3: sensitive alias column
                $this->ruleWithCondition('Probe alias', 'cell', 'status', ['combinator' => 'and', 'rules' => [['field' => 'secret_alias', 'operator' => 'equals', 'value' => 'x']]]),
                // 4: AiConfig excluded column
                $this->ruleWithCondition('Excluded col', 'cell', 'status', ['combinator' => 'and', 'rules' => [['field' => 'notes', 'operator' => 'contains', 'value' => 'vip']]]),
                // 5: CSS injection in style
                ['name' => 'CSS', 'scope' => 'cell', 'target_column' => 'status', 'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'paid']]], 'style' => ['tone' => 'danger; background:url(javascript:alert(1))', 'emphasis' => 'bg-red-500', 'css' => 'color:red']],
                // 6: curated palette when allowCuratedPalette === false
                ['name' => 'Palette', 'scope' => 'cell', 'target_column' => 'status', 'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'paid']]], 'style' => ['tone' => null, 'palette' => 'rose', 'emphasis' => 'subtle']],
                // 7: disallowed regex operator
                ['name' => 'Regex', 'scope' => 'cell', 'target_column' => 'status', 'condition' => ['combinator' => 'and', 'rules' => [['field' => 'status', 'operator' => 'regex', 'value' => '.*']]], 'style' => ['tone' => 'info', 'emphasis' => 'subtle']],
                // 8: valid rule survives
                $validRule,
            ],
            explanation: 'Mixed rules.',
        );

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: $response,
            sanitizedExistingRules: [],
            mergeMode: 'merge',
            visibleColumns: $visibleColumns,
            builder: $builder,
        );

        $this->assertCount(1, $proposal->proposedRules);
        $this->assertSame('Valid status rule', $proposal->proposedRules[0]['name']);
        $this->assertCount(8, $proposal->droppedRules);

        $reasonsByIndex = [];
        foreach ($proposal->droppedRules as $drop) {
            $reasonsByIndex[$drop['index']] = $drop['reason'];
        }

        $this->assertSame('invalid_structure', $reasonsByIndex[0]);
        $this->assertSame('disallowed_field', $reasonsByIndex[1]);
        $this->assertSame('disallowed_field', $reasonsByIndex[2]);
        $this->assertSame('disallowed_field', $reasonsByIndex[3]);
        $this->assertSame('disallowed_field', $reasonsByIndex[4]);
        $this->assertSame('disallowed_style', $reasonsByIndex[5]);
        $this->assertSame('disallowed_style', $reasonsByIndex[6]);
        $this->assertSame('invalid_operator', $reasonsByIndex[7]);

        // Non-oracle guarantee: when 0 rules survive, probing internal_secret vs nonexistent_xyz produces indistinguishable tokens.
        $probeMasked = new AiFormattingDriverResponse(
            proposedRules: [$this->ruleWithCondition('Probe', 'cell', 'status', ['combinator' => 'and', 'rules' => [['field' => 'internal_secret', 'operator' => 'equals', 'value' => 'x']]])],
            explanation: 'Probe',
        );
        $probeUnknown = new AiFormattingDriverResponse(
            proposedRules: [$this->ruleWithCondition('Probe', 'cell', 'status', ['combinator' => 'and', 'rules' => [['field' => 'nonexistent_xyz', 'operator' => 'equals', 'value' => 'x']]])],
            explanation: 'Probe',
        );

        $maskedException = null;
        $unknownException = null;

        try {
            $validator->validate($table, $config, $aiConfig, $schema, $probeMasked, [], 'merge', $visibleColumns, $builder);
        } catch (AiProposalException $e) {
            $maskedException = $e;
        }

        try {
            $validator->validate($table, $config, $aiConfig, $schema, $probeUnknown, [], 'merge', $visibleColumns, $builder);
        } catch (AiProposalException $e) {
            $unknownException = $e;
        }

        $this->assertNotNull($maskedException);
        $this->assertNotNull($unknownException);
        $this->assertSame(422, $maskedException->httpStatus);
        $this->assertSame('ai_proposal_empty', $maskedException->errorCode);
        $this->assertSame($unknownException->droppedFields, $maskedException->droppedFields);
        $this->assertSame(['rule_0:disallowed_field'], $maskedException->droppedFields);
    }

    public function test_enforces_depth_limits_and_merge_vs_replace_rule_capacity(): void
    {
        $this->registerFormattingMacros(maxRules: 20, maxConditionDepth: 2, maxPredicatesPerRule: 10);
        $fieldResolver = $this->makeStrictFieldResolver();
        $ruleSanitizer = $this->makeStrictRuleSanitizer();
        $this->app->instance(AiFormattingFieldResolver::class, $fieldResolver);
        $this->app->instance(AiFormattingRuleSanitizer::class, $ruleSanitizer);

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->conditionalFormatting(true);
        $request = Request::create('/orders/ai/conditional-formatting', 'POST');
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = $builder->columns();
        $schema = (new AiFormattingSchemaBuilder($fieldResolver))->build($table, $config, $aiConfig, $request);
        $validator = new AiFormattingProposalValidator($ruleSanitizer);

        $existing18 = [];
        for ($i = 0; $i < 18; $i++) {
            $existing18[] = $this->validRule(id: "ex_{$i}", name: "Rule {$i}", priority: $i);
        }

        // Propose 1 depth-3 rule (dropped) + 5 valid rules -> keeps first 2 valid (priorities 18, 19), drops 3 as capacity_exceeded.
        $deepRule = $this->ruleWithCondition('Depth 3', 'cell', 'status', [
            'combinator' => 'and',
            'rules' => [[
                'combinator' => 'or',
                'rules' => [[
                    'combinator' => 'and',
                    'rules' => [['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'paid']],
                ]],
            ]],
        ]);

        $proposed = [$deepRule];
        for ($i = 0; $i < 5; $i++) {
            $proposed[] = $this->validRule(id: "new_{$i}", name: "New {$i}", priority: 0);
        }

        $mergedProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormattingDriverResponse($proposed, 'Merged rules'),
            sanitizedExistingRules: $existing18,
            mergeMode: 'merge',
            visibleColumns: $visibleColumns,
            builder: $builder,
        );

        $this->assertCount(2, $mergedProposal->proposedRules);
        $this->assertSame(18, $mergedProposal->proposedRules[0]['priority']);
        $this->assertSame(19, $mergedProposal->proposedRules[1]['priority']);
        $this->assertCount(4, $mergedProposal->droppedRules);
        $this->assertSame('depth_or_limit_exceeded', $mergedProposal->droppedRules[0]['reason']);
        $this->assertSame('capacity_exceeded', $mergedProposal->droppedRules[1]['reason']);
        $this->assertSame('capacity_exceeded', $mergedProposal->droppedRules[2]['reason']);
        $this->assertSame('capacity_exceeded', $mergedProposal->droppedRules[3]['reason']);

        // In replace mode with 20 existing rules, can generate fresh rules starting at priority 0.
        $existing20 = [...$existing18, $this->validRule('ex_18', 'Rule 18', 18), $this->validRule('ex_19', 'Rule 19', 19)];
        $replaceProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiFormattingDriverResponse([
                $this->validRule('rep_0', 'Fresh 0', 0),
                $this->validRule('rep_1', 'Fresh 1', 1),
            ], 'Replaced rules'),
            sanitizedExistingRules: $existing20,
            mergeMode: 'replace',
            visibleColumns: $visibleColumns,
            builder: $builder,
        );

        $this->assertCount(2, $replaceProposal->proposedRules);
        $this->assertSame(0, $replaceProposal->proposedRules[0]['priority']);
        $this->assertSame(1, $replaceProposal->proposedRules[1]['priority']);
    }

    private function registerFormattingMacros(
        int $maxRules = 20,
        int $maxConditionDepth = 2,
        int $maxPredicatesPerRule = 10,
        bool $allowRowScope = true,
        bool $allowCellScope = true,
        bool $allowColumnComparison = true,
        bool $allowCuratedPalette = true,
    ): void {
        TableConfig::macro('allowsConditionalFormatting', static fn (): bool => true);
        TableConfig::macro('canManageConditionalFormatting', static fn (Request $req): bool => true);
        TableConfig::macro('getFormattingMaxRules', static fn (): int => $maxRules);
        TableConfig::macro('getFormattingMaxConditionDepth', static fn (): int => $maxConditionDepth);
        TableConfig::macro('getFormattingMaxPredicatesPerRule', static fn (): int => $maxPredicatesPerRule);
        TableConfig::macro('allowsFormattingRowScope', static fn (): bool => $allowRowScope);
        TableConfig::macro('allowsFormattingCellScope', static fn (): bool => $allowCellScope);
        TableConfig::macro('allowsFormattingColumnComparison', static fn (): bool => $allowColumnComparison);
        TableConfig::macro('allowsFormattingCuratedPalette', static fn (): bool => $allowCuratedPalette);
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
                ];
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function validRule(string $id, string $name, int $priority): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'enabled' => true,
            'priority' => $priority,
            'scope' => 'cell',
            'target_column' => 'status',
            'condition' => [
                'combinator' => 'and',
                'rules' => [
                    ['field' => 'status', 'operator' => 'equals', 'value_type' => 'literal', 'value' => 'pending'],
                ],
            ],
            'style' => [
                'tone' => 'warning',
                'palette' => null,
                'emphasis' => 'subtle',
                'font_weight' => null,
                'text_decoration' => null,
                'indicator' => null,
                'tooltip' => null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return array<string, mixed>
     */
    private function ruleWithCondition(string $name, string $scope, ?string $targetColumn, array $condition): array
    {
        return [
            'name' => $name,
            'enabled' => true,
            'scope' => $scope,
            'target_column' => $targetColumn,
            'condition' => $condition,
            'style' => [
                'tone' => 'danger',
                'palette' => null,
                'emphasis' => 'tinted',
                'font_weight' => null,
                'text_decoration' => null,
                'indicator' => null,
                'tooltip' => null,
            ],
        ];
    }

    private function makeStrictFieldResolver(): AiFormattingFieldResolver
    {
        return new class implements AiFormattingFieldResolver
        {
            public function resolve(array $visibleColumns, TableBuilder $builder, Request $request): array
            {
                $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
                $fields = [];

                foreach ($visibleColumns as $col) {
                    if ($col->getComponent() instanceof MaskedTextCell) {
                        continue;
                    }
                    $key = $col->getKey();
                    if (isset($targets['keys'][$key]) || TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])) {
                        continue;
                    }
                    $fields[] = [
                        'key' => $key,
                        'label' => $col->getLabel(),
                        'type' => $key === 'amount_cents' ? 'number' : 'text',
                        'operators' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'contains', 'starts_with', 'in'],
                        'column_compare_operators' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
                    ];
                }

                return $fields;
            }
        };
    }

    private function makeStrictRuleSanitizer(): AiFormattingRuleSanitizer
    {
        return new class implements AiFormattingRuleSanitizer
        {
            public function validateOrFail(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                $bridge = new ConditionalFormattingBridge;
                $maxRules = $bridge->getFormattingMaxRules($config);
                $maxDepth = $bridge->getFormattingMaxConditionDepth($config);
                $maxPredicates = $bridge->getFormattingMaxPredicatesPerRule($config);
                $allowPalette = $bridge->allowsFormattingCuratedPalette($config);
                $allowRow = $bridge->allowsFormattingRowScope($config);
                $allowColComp = $bridge->allowsFormattingColumnComparison($config);

                if (count($rawRules) > $maxRules) {
                    throw ValidationException::withMessages(['formatting_rules' => ['Too many formatting rules; exceeds max_rules.']]);
                }

                $allowedOps = ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'contains', 'starts_with', 'in'];
                $allowedCols = [];
                $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);

                foreach ($visibleColumns as $col) {
                    if ($col->getComponent() instanceof MaskedTextCell) {
                        continue;
                    }
                    if (! TableQueryEngine::matchesSensitiveTarget($col->getAttribute(), $targets['attributes'])) {
                        $allowedCols[$col->getKey()] = true;
                    }
                }

                $validated = [];
                foreach (array_values($rawRules) as $idx => $rule) {
                    if (! is_array($rule)) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}" => ['Invalid rule.']]);
                    }
                    $scope = $rule['scope'] ?? null;
                    if ($scope === 'row' && ! $allowRow) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.scope" => ['Row scope disallowed.']]);
                    }
                    if ($scope === 'cell' && (! is_string($rule['target_column'] ?? null) || ! isset($allowedCols[$rule['target_column']]))) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.target_column" => ['Disallowed target column.']]);
                    }

                    $style = $rule['style'] ?? null;
                    if (! is_array($style) || isset($style['css']) || isset($style['className'])) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.style" => ['Disallowed style properties.']]);
                    }
                    if (($style['tone'] ?? null) !== null && ! in_array($style['tone'], AiFormattingSchema::DEFAULT_TONES, true)) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.style.tone" => ['Invalid tone.']]);
                    }
                    if (($style['palette'] ?? null) !== null && (! $allowPalette || ! in_array($style['palette'], AiFormattingSchema::DEFAULT_PALETTES, true))) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.style.palette" => ['Disallowed palette.']]);
                    }
                    if (! in_array($style['emphasis'] ?? '', AiFormattingSchema::DEFAULT_EMPHASES, true)) {
                        throw ValidationException::withMessages(["formatting_rules.{$idx}.style.emphasis" => ['Invalid emphasis.']]);
                    }

                    $predCount = 0;
                    $checkNode = function (array $node, int $depth) use (&$checkNode, &$predCount, $maxDepth, $maxPredicates, $idx, $allowedCols, $allowedOps, $allowColComp): void {
                        if ($depth > $maxDepth) {
                            throw ValidationException::withMessages(["formatting_rules.{$idx}.condition" => ['Condition exceeds max depth.']]);
                        }
                        if (! is_array($node['rules'] ?? null) || $node['rules'] === []) {
                            throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules" => ['Empty rules group.']]);
                        }
                        foreach ($node['rules'] as $child) {
                            if (! is_array($child)) {
                                throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules" => ['Invalid structure.']]);
                            }
                            if (isset($child['rules'])) {
                                $checkNode($child, $depth + 1);

                                continue;
                            }
                            $predCount++;
                            if ($predCount > $maxPredicates) {
                                throw ValidationException::withMessages(["formatting_rules.{$idx}.condition" => ['Too many predicates.']]);
                            }
                            if (! is_string($child['field'] ?? null) || ! isset($allowedCols[$child['field']])) {
                                throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules.0.field" => ['Disallowed field.']]);
                            }
                            if (! is_string($child['operator'] ?? null) || ! in_array($child['operator'], $allowedOps, true)) {
                                throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules.0.operator" => ['Invalid operator.']]);
                            }
                            if (($child['value_type'] ?? 'literal') === 'column') {
                                if (! $allowColComp || ! is_string($child['compare_column'] ?? null) || ! isset($allowedCols[$child['compare_column']])) {
                                    throw ValidationException::withMessages(["formatting_rules.{$idx}.condition.rules.0.compare_column" => ['Disallowed compare column.']]);
                                }
                            }
                        }
                    };

                    $checkNode($rule['condition'], 1);
                    $validated[] = $rule;
                }

                return $validated;
            }

            public function sanitizeForRead(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                $valid = [];
                foreach ($rawRules as $rule) {
                    try {
                        $valid[] = $this->validateOrFail([$rule], $config, $visibleColumns, $builder)[0];
                    } catch (ValidationException) {
                    }
                }

                return $valid;
            }
        };
    }
}
