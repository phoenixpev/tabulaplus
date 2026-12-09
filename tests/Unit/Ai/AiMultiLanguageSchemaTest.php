<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TableExecutionResult;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiMultiLanguageSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
    }

    public function test_config_and_translations_include_multi_language_defaults(): void
    {
        $this->assertFalse(config('tabula.ai.multi_language'));
        $this->assertSame('table_locale', config('tabula.ai.response_locale_mode'));
        $this->assertSame([], config('tabula.ai.allowed_response_locales'));

        $expected = [
            'chip_search' => 'Search',
            'chip_cleared' => 'Cleared',
            'chip_sort_asc' => 'Asc',
            'chip_sort_desc' => 'Desc',
            'chip_tab' => 'Tab',
            'chip_preset' => 'Preset',
            'chip_group_by' => 'Group by',
            'chip_view' => 'View',
            'chip_date_window' => 'Date window',
            'chip_date_range_to' => ':from to :to',
            'chip_rule_singular' => '1 rule',
            'chip_rule_plural' => ':count rules',
            'response_locale_badge' => 'Response language: :locale',
            'summary_based_on_rows' => 'Based on :count matching rows',
            'import_rationale' => 'Rationale',
        ];

        foreach ($expected as $key => $value) {
            $this->assertSame($value, trans("tabula::tabula.ai.{$key}", [], 'en'));
        }
    }

    public function test_ai_config_fluent_api_validates_inputs_and_sanitizes_enum_synonyms(): void
    {
        $default = AiConfig::make();
        $this->assertFalse($default->allowsMultiLanguage());
        $this->assertSame('table_locale', $default->getResponseLocaleMode());
        $this->assertSame([], $default->getAllowedResponseLocales());
        $this->assertSame([], $default->getEnumSynonyms());

        $configured = AiConfig::make()
            ->multiLanguage(true)
            ->allowedResponseLocales(['en_us', 'AR', 'pt_BR', 'ar']);

        $this->assertTrue($configured->allowsMultiLanguage());
        $this->assertSame('table_locale', $configured->getResponseLocaleMode());
        $this->assertSame(['en-US', 'ar', 'pt-BR'], $configured->getAllowedResponseLocales());

        $configured->multiLanguage(true, 'MATCH_PROMPT');
        $this->assertSame('match_prompt', $configured->getResponseLocaleMode());

        // Loads defaults from config repository.
        config()->set('tabula.ai.multi_language', true);
        config()->set('tabula.ai.response_locale_mode', 'match_prompt');
        config()->set('tabula.ai.allowed_response_locales', ['es_es', 'fr', 'bad;locale']);
        $fromConfig = AiConfig::make();
        $this->assertTrue($fromConfig->allowsMultiLanguage());
        $this->assertSame('match_prompt', $fromConfig->getResponseLocaleMode());
        $this->assertSame(['es-ES', 'fr'], $fromConfig->getAllowedResponseLocales());

        // Sanitizes enumSynonyms: strips BiDi/control, trims, caps at 60 chars, deduplicates, caps at 12 entries.
        $longSynonym = str_repeat('a', 80);
        $manyAliases = [];
        for ($i = 1; $i <= 15; $i++) {
            $manyAliases[] = "alias_{$i}";
        }
        $synonymsConfig = AiConfig::make()->enumSynonyms([
            'status' => [
                'pending' => [" \x00\u{202E}pendiente ", 'pendiente', $longSynonym, ''],
                'paid' => $manyAliases,
            ],
            '' => ['x' => ['ignored']],
        ]);
        $synonyms = $synonymsConfig->getEnumSynonyms();
        $this->assertSame(['pendiente', str_repeat('a', 60)], $synonyms['status']['pending']);
        $this->assertCount(12, $synonyms['status']['paid']);
        $this->assertArrayNotHasKey('', $synonyms);

        $this->expectException(InvalidArgumentException::class);
        AiConfig::make()->responseLocaleMode('invalid_mode');
    }

    public function test_ai_config_rejects_malformed_and_non_string_allowed_locales(): void
    {
        try {
            AiConfig::make()->allowedResponseLocales(['bad;locale']);
            $this->fail('Expected InvalidArgumentException for malformed BCP-47 tag.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore-next-line */
        AiConfig::make()->allowedResponseLocales([123]);
    }

    public function test_disabled_multi_language_preserves_feat09_schema_hash_and_output_json_schema(): void
    {
        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;

        $plainConfig = AiConfig::make()->excludeFilters(['excluded_filter']);
        $synonymsDisabledConfig = AiConfig::make()
            ->excludeFilters(['excluded_filter'])
            ->enumSynonyms([
                'status' => ['pending' => ['pendiente', 'معلق']],
            ]);

        $plainSchema = $sanitizer->buildSchema($table, $config, $plainConfig, $request);
        $synonymDisabledSchema = $sanitizer->buildSchema($table, $config, $synonymsDisabledConfig, $request);

        $this->assertSame($plainSchema->schemaHash, $synonymDisabledSchema->schemaHash);
        $this->assertSame($plainSchema->toArray(), $synonymDisabledSchema->toArray());
        $this->assertSame($plainSchema->toOutputJsonSchema(), $synonymDisabledSchema->toOutputJsonSchema());

        $arr = $plainSchema->toArray();
        $this->assertArrayNotHasKey('multi_language', $arr);

        $jsonSchema = $plainSchema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], $jsonSchema['required']);
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], array_keys($jsonSchema['properties']));

        foreach ($plainSchema->filters as $filter) {
            foreach ($filter['options'] ?? [] as $option) {
                $this->assertArrayNotHasKey('synonyms', $option);
            }
        }

        $importRequest = $sanitizer->buildImportAssistRequest(
            'orders',
            ImportConfig::make()->columns([ImportColumn::make('order_number')]),
            $plainConfig,
            ['headers' => ['Order #']],
            $request,
        );
        $this->assertArrayNotHasKey('multi_language', $importRequest->toArray());
        $this->assertArrayNotHasKey('response_locale', $importRequest->toArray());
    }

    public function test_enabled_multi_language_attaches_synonyms_only_to_exposed_options_and_locks_canonical_json_schema(): void
    {
        app()->setLocale('ar_SA');

        $table = $this->makeTestTable();
        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;

        $aiConfig = AiConfig::make()
            ->multiLanguage(true, 'match_prompt')
            ->allowedResponseLocales(['en', 'es', 'ar'])
            ->excludeFilters(['excluded_filter'])
            ->enumSynonyms([
                'status' => [
                    'pending' => ['pendiente', 'معلق'],
                    'nonexistent_option' => ['must_never_appear'],
                ],
                'tags' => [
                    'vip' => ['كبار الشخصيات'],
                ],
                'trashed' => [
                    'with' => ['مع المحذوفات'],
                ],
                'customer_id' => ['1' => ['must_not_attach_async']],
                'hidden_filter' => ['x' => ['secret']],
                'secret_filter' => ['s' => ['secret']],
                'excluded_filter' => ['e' => ['secret']],
            ]);

        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $disabledSchema = $sanitizer->buildSchema(
            $table,
            $config,
            AiConfig::make()->excludeFilters(['excluded_filter']),
            $request,
        );

        $this->assertNotSame($disabledSchema->schemaHash, $schema->schemaHash);
        $this->assertSame('rtl', $schema->tableDirection);
        $this->assertTrue($schema->multiLanguageEnabled);
        $this->assertSame('match_prompt', $schema->responseLocaleMode);
        $this->assertSame(['en', 'es', 'ar'], $schema->allowedResponseLocales);

        $arr = $schema->toArray();
        $this->assertSame([
            'enabled' => true,
            'response_locale_mode' => 'match_prompt',
            'allowed_response_locales' => ['en', 'es', 'ar'],
            'table_dir' => 'rtl',
        ], $arr['multi_language']);

        $filtersByKey = [];
        foreach ($schema->filters as $filter) {
            $filtersByKey[$filter['key']] = $filter;
        }

        $this->assertArrayNotHasKey('hidden_filter', $filtersByKey);
        $this->assertArrayNotHasKey('secret_filter', $filtersByKey);
        $this->assertArrayNotHasKey('excluded_filter', $filtersByKey);
        $this->assertArrayNotHasKey('options', $filtersByKey['customer_id']);

        $statusOpts = array_column($filtersByKey['status']['options'], null, 'value');
        $this->assertSame(['pendiente', 'معلق'], $statusOpts['pending']['synonyms']);
        $this->assertArrayNotHasKey('synonyms', $statusOpts['paid']);
        $this->assertArrayNotHasKey('nonexistent_option', $statusOpts);

        $tagOpts = array_column($filtersByKey['tags']['options'], null, 'value');
        $this->assertSame(['كبار الشخصيات'], $tagOpts['vip']['synonyms']);

        $trashedOpts = array_column($filtersByKey['trashed']['options'], null, 'value');
        $this->assertSame(['مع المحذوفات'], $trashedOpts['with']['synonyms']);

        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities', 'response_locale'], $jsonSchema['required']);
        $this->assertSame(['en', 'es', 'ar'], $jsonSchema['properties']['response_locale']['enum']);

        // Proposed state remains locked to canonical PHP keys and enum values.
        $statusSchema = $jsonSchema['properties']['proposed_state']['properties']['filters']['properties']['status'];
        $this->assertSame(['pending', 'paid', null], $statusSchema['enum']);
        $this->assertSame(['asc', 'desc'], $jsonSchema['properties']['proposed_state']['properties']['sort']['items']['properties']['direction']['enum']);

        // Import assist clamps response_locale to allowlist when table locale is outside allowlist.
        app()->setLocale('de');
        $importReq = $sanitizer->buildImportAssistRequest(
            'orders',
            ImportConfig::make()->columns([ImportColumn::make('order_number')]),
            $aiConfig,
            ['headers' => ['Bestellnummer']],
            $request,
        );
        $this->assertTrue($importReq->multiLanguage);
        $this->assertSame('en', $importReq->responseLocale);
        $this->assertSame('en', $importReq->toArray()['response_locale']);
    }

    public function test_payload_serializer_emits_ai_multi_language_capabilities_and_strips_for_embed(): void
    {
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $disabledTable = $this->makeTestTable(AiConfig::make()->query(true)->multiLanguage(false));
        $enabledTable = $this->makeTestTable(AiConfig::make()->query(true)->multiLanguage(true, 'match_prompt'));
        $unauthorizedTable = $this->makeTestTable(AiConfig::make()->query(true)->authorize(false)->multiLanguage(true));

        $disabledPayload = $this->serializeTable($serializer, $disabledTable);
        $this->assertFalse($disabledPayload['schema']['capabilities']['ai_multi_language']);
        $this->assertFalse($disabledPayload['schema']['ai']['multi_language']);
        $this->assertArrayNotHasKey('response_locale_mode', $disabledPayload['schema']['ai']);

        $enabledPayload = $this->serializeTable($serializer, $enabledTable);
        $this->assertTrue($enabledPayload['schema']['capabilities']['ai_multi_language']);
        $this->assertTrue($enabledPayload['schema']['ai']['multi_language']);
        $this->assertSame('match_prompt', $enabledPayload['schema']['ai']['response_locale_mode']);

        $unauthorizedPayload = $this->serializeTable($serializer, $unauthorizedTable);
        $this->assertFalse($unauthorizedPayload['schema']['capabilities']['ai_multi_language']);
        $this->assertNull($unauthorizedPayload['schema']['ai']);

        $stripped = $serializer->stripPayloadForEmbed(
            $enabledPayload,
            $enabledTable,
            $enabledTable->resolveConfig(),
            Request::create('/orders'),
        );
        $this->assertFalse($stripped['schema']['capabilities']['ai_multi_language']);
        $this->assertNull($stripped['schema']['ai']);
    }

    private function serializeTable(TablePayloadSerializer $serializer, AbstractTable $table): array
    {
        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $state = new TableQueryState(now: '2026-12-08T00:00:00Z', timezone: 'UTC');
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $table->columns(),
            visibleFilters: $table->filters(),
            endpoint: 'get',
        );
        $execution = new TableExecutionResult(
            result: new DataSourceResult(rows: collect(), mode: PaginationMode::Offset, total: 0),
            context: $context,
        );

        return $serializer->serialize($table, $config, $state, $execution, $request);
    }

    private function makeTestTable(?AiConfig $aiConfig = null): AbstractTable
    {
        return new class($aiConfig) extends AbstractTable
        {
            public function __construct(private readonly ?AiConfig $customAi) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                if ($this->customAi !== null) {
                    $config->ai($this->customAi);
                }
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    MultiSelectFilter::make('tags')->options(['vip' => 'VIP', 'urgent' => 'Urgent']),
                    TrashedFilter::make('trashed'),
                    SelectFilter::make('customer_id')->asyncOptions(static fn (): Builder => Order::query()),
                    SelectFilter::make('hidden_filter')->options(['x' => 'X'])->visible(false),
                    SelectFilter::make('secret_filter')->column('internal_secret')->options(['s' => 'S']),
                    SelectFilter::make('excluded_filter')->options(['e' => 'E']),
                ];
            }

            public function tabs(): array
            {
                return [TableTab::make('all', 'All')];
            }
        };
    }
}
