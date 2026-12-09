<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\CustomFields;

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\CustomFieldProvider;
use Tabula\Contracts\DataSource;
use Tabula\CustomFields\CustomFieldDefinition;
use Tabula\CustomFields\CustomFieldRuleSanitizer;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\CustomFieldStorage;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\CustomFieldType;
use Tabula\Exports\ExportConfig;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Plugins\CustomFieldsPlugin;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class CustomFieldsPluginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CustomFieldsPlugin::flushRequestCache();
        DatabaseCustomFieldProvider::flushRequestCache();

        TestSchema::migrate();

        Schema::create('custom_field_values', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('field_key', 64);
            $table->text('value')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'field_key']);
        });

        $cfMigration = require __DIR__.'/../../../database/migrations/create_tabula_custom_fields_table.php.stub';
        $cfMigration->up();

        Storage::fake('local');
        config()->set('tabula.exports.queue.status_store', null);
    }

    public function test_json_custom_fields_support_all_seven_types_filter_sort_search_edit_export_and_import(): void
    {
        $team = Team::create(['name' => 'Acme', 'slug' => 'acme']);

        Order::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-1',
            'status' => 'paid',
            'amount_cents' => 1000,
            'metadata' => [
                'po_number' => 'PO-ALPHA',
                'seat_count' => 15,
                'arr_cents' => 25000,
                'is_vip' => true,
                'renewal_date' => '2026-05-15',
                'tier' => 'enterprise',
                'tags' => ['priority', 'annual'],
            ],
        ]);
        Order::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-2',
            'status' => 'paid',
            'amount_cents' => 2000,
            'metadata' => [
                'po_number' => 'PO-BETA',
                'seat_count' => 5,
                'arr_cents' => 5000,
                'is_vip' => false,
                'renewal_date' => '2026-08-20',
                'tier' => 'starter',
                'tags' => ['trial'],
            ],
        ]);
        Order::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-3',
            'status' => 'pending',
            'amount_cents' => 3000,
            'metadata' => [
                'po_number' => '=CMD|calc!A1',
                'seat_count' => 30,
                'arr_cents' => 90000,
                'is_vip' => true,
                'renewal_date' => '2026-06-01',
                'tier' => 'enterprise',
                'tags' => ['annual', 'partner'],
            ],
        ]);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                return [
                    new CustomFieldDefinition(
                        key: 'po_number',
                        label: 'PO Number',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::json('metadata', 'po_number'),
                        sortable: true,
                        searchable: true,
                        editable: true,
                        importable: true,
                        validationRules: ['max:20', 'regex:/^PO-[A-Z0-9]+$/'],
                        position: 1,
                        trustedRules: true,
                    ),
                    new CustomFieldDefinition(
                        key: 'seat_count',
                        label: 'Seats',
                        type: CustomFieldType::Number,
                        storage: CustomFieldStorage::json('metadata', 'seat_count'),
                        sortable: true,
                        editable: true,
                        importable: true,
                        decimals: 0,
                        validationRules: ['min:1', 'max:500'],
                        position: 2,
                    ),
                    new CustomFieldDefinition(
                        key: 'arr_cents',
                        label: 'ARR',
                        type: CustomFieldType::Money,
                        storage: CustomFieldStorage::json('metadata', 'arr_cents'),
                        sortable: true,
                        editable: true,
                        importable: true,
                        currency: 'USD',
                        minorUnits: true,
                        decimals: 2,
                        position: 3,
                    ),
                    new CustomFieldDefinition(
                        key: 'is_vip',
                        label: 'VIP',
                        type: CustomFieldType::Boolean,
                        storage: CustomFieldStorage::json('metadata', 'is_vip'),
                        sortable: true,
                        editable: true,
                        importable: true,
                        position: 4,
                    ),
                    new CustomFieldDefinition(
                        key: 'renewal_date',
                        label: 'Renewal Date',
                        type: CustomFieldType::Date,
                        storage: CustomFieldStorage::json('metadata', 'renewal_date'),
                        sortable: true,
                        editable: true,
                        importable: true,
                        position: 5,
                    ),
                    new CustomFieldDefinition(
                        key: 'tier',
                        label: 'Tier',
                        type: CustomFieldType::Select,
                        storage: CustomFieldStorage::json('metadata', 'tier'),
                        sortable: true,
                        editable: true,
                        importable: true,
                        options: [
                            ['value' => 'starter', 'label' => 'Starter', 'tone' => 'neutral'],
                            ['value' => 'enterprise', 'label' => 'Enterprise', 'tone' => 'success'],
                        ],
                        position: 6,
                    ),
                    new CustomFieldDefinition(
                        key: 'tags',
                        label: 'Tags',
                        type: CustomFieldType::MultiSelect,
                        storage: CustomFieldStorage::json('metadata', 'tags'),
                        editable: true,
                        importable: true,
                        options: [
                            'priority' => 'Priority',
                            'annual' => 'Annual',
                            'trial' => 'Trial',
                            'partner' => 'Partner',
                        ],
                        position: 7,
                    ),
                ];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'json-v1';
            }
        };

        $table = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable(),
                    MoneyColumn::make('amount_cents', 'Amount'),
                ];
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number']);
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make()->formats(['csv'])->sanitizeFormulas(true);
            }

            public function import(): ?ImportConfig
            {
                return ImportConfig::make()
                    ->formats(['csv'])
                    ->upsertBy(['order_number'])
                    ->columns([
                        ImportColumn::make('order_number', 'order_number')->required(),
                        ImportColumn::make('status', 'status')->default('paid'),
                    ]);
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowGuestMutations()
                    ->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                        ->keyPrefix('cf_')
                        ->allowedJsonColumns(['metadata'])
                        ->columnGroup('Custom Attributes')
                        ->authorizeEdit(static fn (Request $r): bool => $r->header('X-Allow-Edit') !== '0'));
            }
        };

        Route::table('/cf-orders', $table::class)->name('cf.orders');

        // 1. Schema includes all 7 custom fields with ColumnGroup + meta.origin
        $schemaRes = $this->getJson('/cf-orders?include=schema,rows');
        $schemaRes->assertOk();
        $colsByKey = collect($schemaRes->json('schema.columns'))->keyBy('key');
        $this->assertSame('custom_field', $colsByKey['cf_po_number']['meta']['origin'] ?? null);
        $this->assertSame('text', $colsByKey['cf_po_number']['meta']['custom_field_type'] ?? null);
        $this->assertSame('json', $colsByKey['cf_po_number']['meta']['custom_field_storage'] ?? null);
        $this->assertSame('multiselect', $colsByKey['cf_tags']['meta']['custom_field_type'] ?? null);
        $this->assertSame('Custom Attributes', $schemaRes->json('schema.column_groups.0.label'));

        // 2. Numeric & Money sorting
        $sorted = $this->getJson('/cf-orders?include=rows&sort=cf_seat_count&direction=desc');
        $sorted->assertOk();
        $this->assertSame(
            ['ORD-3', 'ORD-1', 'ORD-2'],
            array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $sorted->json('data')),
        );

        // 3. Filtering across all 7 types
        $this->assertCount(1, $this->getJson('/cf-orders?include=rows&filters[cf_po_number]=ALPHA')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_seat_count][min]=10')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_arr_cents][min]=200')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_is_vip]=1')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_renewal_date][from]=2026-05-01&filters[cf_renewal_date][to]=2026-06-30')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_tier]=enterprise')->json('data'));
        $this->assertCount(2, $this->getJson('/cf-orders?include=rows&filters[cf_tags][]=annual')->json('data'));
        $this->assertCount(1, $this->getJson('/cf-orders?include=rows&filters[cf_tags][]=partner')->json('data'));

        // 4. Global search merges cf_po_number into explicit SearchConfig columns(['order_number'])
        $searchRes = $this->getJson('/cf-orders?include=rows&search=ALPHA');
        $searchRes->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertSame('ORD-1', $searchRes->json('data.0.cells.order_number'));

        // 5. Inline edit + Precognition validation rules + forbidden auth gate
        $rowKey = (string) $schemaRes->json('data.0._key');
        $this->postJson('/cf-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'cf_po_number',
            'interaction' => 'update',
            'payload' => ['value' => 'PO-UPDATED'],
        ], ['X-Allow-Edit' => '0'])->assertForbidden();

        $this->postJson('/cf-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'cf_po_number',
            'interaction' => 'update',
            'payload' => ['value' => 'bad-po'],
        ], ['Precognition' => 'true'])->assertUnprocessable();

        $this->postJson('/cf-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'cf_po_number',
            'interaction' => 'update',
            'payload' => ['value' => 'PO-NEW99'],
        ], ['Precognition' => 'true'])->assertNoContent();

        $editRes = $this->postJson('/cf-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'cf_po_number',
            'interaction' => 'update',
            'payload' => ['value' => 'PO-NEW99'],
        ]);
        $editRes->assertOk();
        $this->assertSame('PO-NEW99', Order::where('order_number', 'ORD-1')->first()?->metadata['po_number'] ?? null);

        // 6. CSV export includes custom fields and sanitizes formula payloads
        $exportRes = $this->post('/cf-orders/export?format=csv');
        $exportRes->assertOk();
        $csv = $exportRes->streamedContent();
        $this->assertStringContainsString('PO Number', $csv);
        $this->assertStringContainsString("'=CMD|calc!A1", $csv);
        $this->assertStringContainsString('priority, annual', $csv);

        // 7. Import template includes custom fields & CSV import updates JSON custom fields (minor units + multiselect split)
        $templateRes = $this->get('/cf-orders/import/template?format=csv');
        $templateRes->assertOk();
        $templateCsv = $templateRes->streamedContent();
        $this->assertStringContainsString('cf_po_number', $templateCsv);
        $this->assertStringContainsString('cf_arr_cents', $templateCsv);
        $this->assertStringContainsString('cf_tags', $templateCsv);

        $uploadCsv = implode("\n", [
            'order_number,status,cf_po_number,cf_seat_count,cf_arr_cents,cf_is_vip,cf_renewal_date,cf_tier,cf_tags',
            'ORD-1,paid,PO-IMP1,42,123.45,false,2026-07-04,starter,"trial,partner"',
            'ORD-BAD,paid,invalid-format,5,10.00,true,2026-07-04,starter,trial',
        ]);
        $importer = new CfTestUser(['id' => 1]);
        $file = UploadedFile::fake()->createWithContent('import.csv', $uploadCsv);

        $previewRes = $this->actingAs($importer)->post('/cf-orders/import/preview', ['file' => $file]);
        $previewRes->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1);

        $token = (string) $previewRes->json('import_token');
        $mapping = (array) $previewRes->json('detected_mapping');

        $commitRes = $this->actingAs($importer)->postJson('/cf-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ]);
        $commitRes->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 1);

        $updated = Order::where('order_number', 'ORD-1')->firstOrFail();
        $this->assertSame('PO-IMP1', $updated->metadata['po_number'] ?? null);
        $this->assertSame(42, $updated->metadata['seat_count'] ?? null);
        $this->assertSame(12345, $updated->metadata['arr_cents'] ?? null);
        $this->assertFalse($updated->metadata['is_vip'] ?? true);
        $this->assertSame('2026-07-04', $updated->metadata['renewal_date'] ?? null);
        $this->assertSame('starter', $updated->metadata['tier'] ?? null);
        $this->assertSame(['trial', 'partner'], $updated->metadata['tags'] ?? null);
    }

    public function test_eav_custom_fields_eliminate_n_plus_one_and_support_sort_filter_search_edit_and_import(): void
    {
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);

        for ($i = 1; $i <= 25; $i++) {
            $order = CfEavOrder::create([
                'team_id' => $team->id,
                'order_number' => sprintf('EAV-%02d', $i),
                'status' => 'paid',
                'amount_cents' => $i * 100,
            ]);

            for ($f = 1; $f <= 8; $f++) {
                CfEavFieldValue::create([
                    'order_id' => $order->id,
                    'field_key' => "note_{$f}",
                    'value' => "row-{$i}-field-{$f}",
                ]);
            }

            CfEavFieldValue::create([
                'order_id' => $order->id,
                'field_key' => 'score',
                'value' => (string) ((26 - $i) * 10),
            ]);
            CfEavFieldValue::create([
                'order_id' => $order->id,
                'field_key' => 'labels',
                'value' => json_encode($i % 2 === 0 ? ['even', 'vip'] : ['odd'], JSON_THROW_ON_ERROR),
            ]);
        }

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                $defs = [];

                for ($f = 1; $f <= 8; $f++) {
                    $defs[] = new CustomFieldDefinition(
                        key: "note_{$f}",
                        label: "Note {$f}",
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::eav('customFieldValues'),
                        searchable: $f === 1,
                        editable: $f === 1,
                        importable: $f === 1,
                        position: $f,
                    );
                }

                $defs[] = new CustomFieldDefinition(
                    key: 'score',
                    label: 'Score',
                    type: CustomFieldType::Number,
                    storage: CustomFieldStorage::eav('customFieldValues'),
                    sortable: true,
                    editable: true,
                    decimals: 0,
                    position: 9,
                );

                $defs[] = new CustomFieldDefinition(
                    key: 'labels',
                    label: 'Labels',
                    type: CustomFieldType::MultiSelect,
                    storage: CustomFieldStorage::eav('customFieldValues'),
                    editable: true,
                    importable: true,
                    options: ['even' => 'Even', 'odd' => 'Odd', 'vip' => 'VIP'],
                    position: 10,
                );

                return $defs;
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'eav-v1';
            }
        };

        $table = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return CfEavOrder::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function import(): ?ImportConfig
            {
                return ImportConfig::make()
                    ->formats(['csv'])
                    ->upsertBy(['order_number'])
                    ->columns([
                        ImportColumn::make('order_number', 'order_number')->required(),
                        ImportColumn::make('status', 'status')->default('paid'),
                    ]);
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowGuestMutations()
                    ->defaultPerPage(25)
                    ->perPageOptions([25])
                    ->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                        ->keyPrefix('cf_')
                        ->allowedEavRelations(['customFieldValues']));
            }
        };

        Route::table('/eav-orders', $table::class)->name('eav.orders');

        // 1. Constant query count check across 25 rows x 10 EAV fields (must be well below 25 queries — 1 count, 1 page, 1 eager load)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/eav-orders?include=schema,rows');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();
        $this->assertCount(25, $res->json('data'));
        $this->assertSame('eav', $res->json('schema.columns.1.meta.custom_field_storage'));
        $this->assertLessThanOrEqual(5, count($queries), 'Expected constant eager-loaded query count without N+1.');

        // 2. EAV numeric sorting & filtering & search
        $sorted = $this->getJson('/eav-orders?include=rows&sort=cf_score');
        $sorted->assertOk();
        $this->assertSame('EAV-25', $sorted->json('data.0.cells.order_number'));

        $this->assertCount(6, $this->getJson('/eav-orders?include=rows&filters[cf_score][min]=200')->json('data'));
        $this->assertCount(12, $this->getJson('/eav-orders?include=rows&filters[cf_labels][]=vip')->json('data'));
        $this->assertCount(1, $this->getJson('/eav-orders?include=rows&search=row-7-field-1')->json('data'));

        // 3. Inline EAV upsert edits DB record cleanly
        $rowKey = (string) $res->json('data.0._key');
        $edit = $this->postJson('/eav-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'cf_score',
            'interaction' => 'update',
            'payload' => ['value' => 999],
        ]);
        $edit->assertOk();
        $this->assertSame(999, $edit->json('row.cells.cf_score'));
        $this->assertSame('999', CfEavFieldValue::where('order_id', 1)->where('field_key', 'score')->value('value'));

        // 4. CSV import persists EAV values after parent save
        $importer = new CfTestUser(['id' => 1]);
        $file = UploadedFile::fake()->createWithContent('eav.csv', "order_number,status,cf_note_1,cf_labels\nEAV-NEW,paid,hello eav,\"odd,vip\"\n");
        $preview = $this->actingAs($importer)->post('/eav-orders/import/preview', ['file' => $file]);
        $preview->assertOk()->assertJsonPath('valid_rows', 1);

        $commit = $this->actingAs($importer)->postJson('/eav-orders/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ]);
        $commit->assertOk()->assertJsonPath('imported', 1);

        $createdOrder = CfEavOrder::where('order_number', 'EAV-NEW')->firstOrFail();
        $this->assertSame('hello eav', CfEavFieldValue::where('order_id', $createdOrder->id)->where('field_key', 'note_1')->value('value'));
        $this->assertSame('["odd","vip"]', CfEavFieldValue::where('order_id', $createdOrder->id)->where('field_key', 'labels')->value('value'));
    }

    public function test_enforces_storage_confinement_rule_sanitization_collision_protection_and_field_caps(): void
    {
        // Rule sanitizer strips DB/code and regex rules unless trustedRules: true
        $sanitized = CustomFieldRuleSanitizer::sanitize([
            'required',
            'exists:users,email',
            'unique:orders,order_number',
            'min:3',
            'max:40',
            'regex:/^[a-z0-9]+$/i',
            'regex:/^(a+)+$/',
            'custom_callback_string',
        ], trusted: false);
        $this->assertSame(['required', 'min:3', 'max:40'], $sanitized);

        $trustedSanitized = CustomFieldRuleSanitizer::sanitize([
            'required',
            'regex:/^PO-[A-Z0-9]+$/',
        ], trusted: true);
        $this->assertSame(['required', 'regex:/^PO-[A-Z0-9]+$/'], $trustedSanitized);

        config()->set('tabula.custom_fields.max_fields_per_table', 50);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                $fields = [
                    // Static column collision (must never overwrite static order_number!)
                    new CustomFieldDefinition(
                        key: 'order_number',
                        label: 'Evil Override',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::json('metadata', 'hacked'),
                        position: 0,
                    ),
                    // Disallowed JSON base column (must be rejected!)
                    new CustomFieldDefinition(
                        key: 'leak_secret',
                        label: 'Secret Leak',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::json('internal_secret', 'token'),
                        position: 0,
                    ),
                    // Disallowed EAV relation / method (must be rejected!)
                    new CustomFieldDefinition(
                        key: 'bad_rel',
                        label: 'Bad Rel',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::eav('delete'),
                        position: 0,
                    ),
                ];

                // 60 valid fields -> should cap cleanly at max_fields_per_table (50) minus invalid skipped
                for ($i = 1; $i <= 60; $i++) {
                    $fields[] = new CustomFieldDefinition(
                        key: sprintf('attr_%02d', $i),
                        label: "Attr {$i}",
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::json('metadata', sprintf('attr_%02d', $i)),
                        position: $i,
                    );
                }

                return $fields;
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'cap-v1';
            }
        };

        $table = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Static Order #'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                    ->allowedJsonColumns(['metadata']));
            }
        };

        Route::table('/guard-orders', $table::class)->name('guard.orders');
        $res = $this->getJson('/guard-orders?include=schema');
        $res->assertOk();

        $cols = collect($res->json('schema.columns'))->keyBy('key');
        $this->assertSame('Static Order #', $cols['order_number']['label']);
        $this->assertArrayNotHasKey('origin', $cols['order_number']['meta']);
        $this->assertArrayNotHasKey('leak_secret', $cols->all());
        $this->assertArrayNotHasKey('bad_rel', $cols->all());
        // Total allowed custom fields capped before column resolution (50 total input defs minus the 3 invalid => <= 50 columns + 1 static)
        $this->assertLessThanOrEqual(51, $cols->count());
        $this->assertGreaterThan(40, $cols->count());
    }

    public function test_database_custom_field_provider_scopes_by_tenant_and_fails_closed_when_unscoped(): void
    {
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $r): ?string => $r->header('X-Tenant-Id'));

        DB::table('tabula_custom_fields')->insert([
            [
                'id' => '01CF0000000000000000000001',
                'table_name' => 'orders_db_cf',
                'tenant_scope' => 'tenant-a',
                'key' => 'tier',
                'label' => 'Tier A',
                'type' => 'select',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->tier',
                'options' => json_encode(['vip' => 'VIP', 'std' => 'Standard']),
                'validation_rules' => json_encode(['required', 'exists:users,email']),
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => '01CF0000000000000000000002',
                'table_name' => 'orders_db_cf',
                'tenant_scope' => 'tenant-b',
                'key' => 'region',
                'label' => 'Region B',
                'type' => 'text',
                'storage_mode' => 'json',
                'storage_target' => 'metadata->region',
                'options' => null,
                'validation_rules' => null,
                'position' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'orders_db_cf';
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->customFields(DatabaseCustomFieldProvider::class, static fn (CustomFieldsConfig $cf) => $cf
                    ->allowedJsonColumns(['metadata']));
            }
        };

        $provider = Container::getInstance()->make(DatabaseCustomFieldProvider::class);

        $unscopedReq = Request::create('/');
        $this->assertSame([], $provider->fieldsFor($table, $unscopedReq));

        $reqA = Request::create('/', 'GET', server: ['HTTP_X_TENANT_ID' => 'tenant-a']);
        $fieldsA = $provider->fieldsFor($table, $reqA);
        $this->assertCount(1, $fieldsA);
        $this->assertSame('tier', $fieldsA[0]->key);
        $this->assertFalse($fieldsA[0]->trustedRules);

        $reqB = Request::create('/', 'GET', server: ['HTTP_X_TENANT_ID' => 'tenant-b']);
        $fieldsB = $provider->fieldsFor($table, $reqB);
        $this->assertCount(1, $fieldsB);
        $this->assertSame('region', $fieldsB[0]->key);
    }

    public function test_eav_field_id_supports_normalized_fk_reads_sorts_filters_search_edits_imports_and_guarded_sql(): void
    {
        Schema::create('normalized_eav_values', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('field_id', 64);
            $table->text('value')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'field_id']);
        });

        $team = Team::create(['name' => 'Norm', 'slug' => 'norm']);
        $o1 = CfNormEavOrder::create(['team_id' => $team->id, 'order_number' => 'N-1', 'status' => 'paid', 'amount_cents' => 100]);
        $o2 = CfNormEavOrder::create(['team_id' => $team->id, 'order_number' => 'N-2', 'status' => 'paid', 'amount_cents' => 200]);

        // Mix plain text, comma-separated CSV, JSON arrays, numeric strings, date, and +00:00 vs Z datetimes
        CfNormEavFieldValue::create(['order_id' => $o1->id, 'field_id' => 'fld_note', 'value' => '[ticket-123] plain text']);
        CfNormEavFieldValue::create(['order_id' => $o1->id, 'field_id' => 'fld_score', 'value' => '250']);
        CfNormEavFieldValue::create(['order_id' => $o1->id, 'field_id' => 'fld_tags', 'value' => 'odd, vip']);
        CfNormEavFieldValue::create(['order_id' => $o1->id, 'field_id' => 'fld_due', 'value' => '2026-05-15']);
        CfNormEavFieldValue::create(['order_id' => $o1->id, 'field_id' => 'fld_due_at', 'value' => '2026-05-15T23:30:00Z']);

        CfNormEavFieldValue::create(['order_id' => $o2->id, 'field_id' => 'fld_note', 'value' => 'alpha note']);
        CfNormEavFieldValue::create(['order_id' => $o2->id, 'field_id' => 'fld_score', 'value' => '50']);
        CfNormEavFieldValue::create(['order_id' => $o2->id, 'field_id' => 'fld_tags', 'value' => '["even","vip"]']);
        CfNormEavFieldValue::create(['order_id' => $o2->id, 'field_id' => 'fld_due', 'value' => '2026-08-01']);
        CfNormEavFieldValue::create(['order_id' => $o2->id, 'field_id' => 'fld_due_at', 'value' => '2026-08-01T10:00:00+00:00']);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                return [
                    new CustomFieldDefinition(
                        key: 'note',
                        label: 'Note',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::eav('normalizedValues', 'field_id', 'value', 'fld_note'),
                        searchable: true,
                        editable: true,
                        importable: true,
                        position: 1,
                    ),
                    new CustomFieldDefinition(
                        key: 'score',
                        label: 'Score',
                        type: CustomFieldType::Number,
                        storage: CustomFieldStorage::eav('normalizedValues', 'field_id', 'value', 'fld_score'),
                        sortable: true,
                        editable: true,
                        decimals: 0,
                        position: 2,
                    ),
                    new CustomFieldDefinition(
                        key: 'tags',
                        label: 'Tags',
                        type: CustomFieldType::MultiSelect,
                        storage: CustomFieldStorage::eav('normalizedValues', 'field_id', 'value', 'fld_tags'),
                        editable: true,
                        options: ['even' => 'Even', 'odd' => 'Odd', 'vip' => 'VIP'],
                        position: 3,
                    ),
                    new CustomFieldDefinition(
                        key: 'due',
                        label: 'Due Date',
                        type: CustomFieldType::Date,
                        storage: CustomFieldStorage::eav('normalizedValues', 'field_id', 'value', 'fld_due'),
                        dateFormat: 'date',
                        position: 4,
                    ),
                    new CustomFieldDefinition(
                        key: 'due_at',
                        label: 'Due At',
                        type: CustomFieldType::Date,
                        storage: CustomFieldStorage::eav('normalizedValues', 'field_id', 'value', 'fld_due_at'),
                        dateFormat: 'datetime',
                        position: 5,
                    ),
                ];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'norm-eav-v1';
            }
        };

        $table = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return CfNormEavOrder::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function import(): ?ImportConfig
            {
                return ImportConfig::make()
                    ->formats(['csv'])
                    ->upsertBy(['order_number'])
                    ->columns([
                        ImportColumn::make('order_number', 'order_number')->required(),
                        ImportColumn::make('status', 'status')->default('paid'),
                    ]);
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->allowGuestMutations()
                    ->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                        ->keyPrefix('cf_')
                        ->allowedEavRelations(['normalizedValues']));
            }
        };

        Route::table('/norm-eav-orders', $table::class)->name('norm.eav.orders');

        // 1. Read + sort + search + filters (all using eavFieldId = fld_*)
        $res = $this->getJson('/norm-eav-orders?include=rows&sort=cf_score&direction=asc');
        $res->assertOk();
        $this->assertSame(['N-2', 'N-1'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $res->json('data')));
        $this->assertSame(50, $res->json('data.0.cells.cf_score'));
        $this->assertSame(250, $res->json('data.1.cells.cf_score'));

        $this->assertCount(1, $this->getJson('/norm-eav-orders?include=rows&search=ticket-123')->json('data'));
        $this->assertCount(1, $this->getJson('/norm-eav-orders?include=rows&filters[cf_score][min]=100')->json('data'));
        $this->assertCount(1, $this->getJson('/norm-eav-orders?include=rows&filters[cf_tags][]=odd')->json('data'));
        $this->assertCount(2, $this->getJson('/norm-eav-orders?include=rows&filters[cf_tags][]=vip')->json('data'));
        $this->assertCount(1, $this->getJson('/norm-eav-orders?include=rows&filters[cf_due][from]=2026-05-01&filters[cf_due][to]=2026-05-31')->json('data'));
        // Verify Z-suffixed timestamp <= 2026-05-15T23:59:59Z matches N-1 (was broken with +00:00 string compare!)
        $this->assertCount(1, $this->getJson('/norm-eav-orders?include=rows&filters[cf_due_at][from]=2026-05-15&filters[cf_due_at][to]=2026-05-15')->json('data'));

        // 2. Inline EAV upsert writes fld_score, NOT score
        $rowKeyN2 = (string) $res->json('data.0._key');
        $this->postJson('/norm-eav-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKeyN2,
            'column' => 'cf_score',
            'interaction' => 'update',
            'payload' => ['value' => 777],
        ])->assertOk();
        $this->assertSame('777', CfNormEavFieldValue::where('order_id', $o2->id)->where('field_id', 'fld_score')->value('value'));
        $this->assertNull(CfNormEavFieldValue::where('order_id', $o2->id)->where('field_id', 'score')->value('value'));

        // 3. Import EAV upsert writes fld_note, NOT note
        $importer = new CfTestUser(['id' => 1]);
        $file = UploadedFile::fake()->createWithContent('norm-eav.csv', "order_number,status,cf_note\nN-IMP,paid,normalized note\n");
        $preview = $this->actingAs($importer)->post('/norm-eav-orders/import/preview', ['file' => $file]);
        $preview->assertOk()->assertJsonPath('valid_rows', 1);
        $this->actingAs($importer)->postJson('/norm-eav-orders/import', [
            'import_token' => (string) $preview->json('import_token'),
            'mapping' => (array) $preview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()->assertJsonPath('imported', 1);

        $created = CfNormEavOrder::where('order_number', 'N-IMP')->firstOrFail();
        $this->assertSame('normalized note', CfNormEavFieldValue::where('order_id', $created->id)->where('field_id', 'fld_note')->value('value'));

        // 4. DatabaseCustomFieldProvider hydrates integer or string settings.eav_field_id cleanly
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $r): ?string => 'tenant-norm');
        DB::table('tabula_custom_fields')->insert([
            'id' => '01CFNORM000000000000000001',
            'table_name' => 'norm_eav_db',
            'tenant_scope' => 'tenant-norm',
            'key' => 'ext_code',
            'label' => 'External Code',
            'type' => 'text',
            'storage_mode' => 'eav',
            'storage_target' => 'normalizedValues',
            'settings' => json_encode(['eav_key_column' => 'field_id', 'eav_value_column' => 'value', 'eav_field_id' => 42], JSON_THROW_ON_ERROR),
            'position' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dbProvider = Container::getInstance()->make(DatabaseCustomFieldProvider::class);
        $dummyTable = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'norm_eav_db';
            }

            public function query(): Builder
            {
                return CfNormEavOrder::query();
            }

            public function columns(): array
            {
                return [];
            }
        };
        $hydrated = $dbProvider->fieldsFor($dummyTable, Request::create('/'));
        $this->assertCount(1, $hydrated);
        $this->assertSame('42', $hydrated[0]->storage->eavFieldId);

        // 5. Generated SQL for pgsql/mysql guards jsonb/numeric/date/JSON_CONTAINS against non-JSON and mixed-type rows
        $plugin = new CustomFieldsPlugin($provider, CustomFieldsConfig::make()->keyPrefix('cf_')->allowedJsonColumns(['metadata'])->allowedEavRelations(['normalizedValues']));
        $jsonMulti = new CustomFieldDefinition('tags_json', 'JSON Tags', CustomFieldType::MultiSelect, CustomFieldStorage::json('metadata', 'tags'));
        $eavMulti = $provider->fieldsFor($table, Request::create('/'))[2];
        $eavScore = $provider->fieldsFor($table, Request::create('/'))[1];
        $eavDate = $provider->fieldsFor($table, Request::create('/'))[3];
        $eavDatetime = $provider->fieldsFor($table, Request::create('/'))[4];

        $buildFilterRef = new \ReflectionMethod($plugin, 'buildFilter');
        $buildFilterRef->setAccessible(true);

        $ctx = new TableQueryContext(
            table: $table,
            config: $table->resolveConfig(),
            state: new TableQueryState(now: '2026-05-15T12:00:00Z', timezone: 'UTC'),
            request: Request::create('/'),
            visibleColumns: [],
            visibleFilters: [],
        );

        foreach (['pgsql' => PostgresGrammar::class, 'mysql' => MySqlGrammar::class] as $drv => $grammarClass) {
            $pdo = DB::connection()->getPdo();
            $conn = new class($pdo, '', '', ['driver' => $drv], $drv) extends Connection
            {
                public function __construct(mixed $pdo, string $db, string $prefix, array $config, private readonly string $drv)
                {
                    parent::__construct($pdo, $db, $prefix, $config);
                }

                public function getDriverName(): string
                {
                    return $this->drv;
                }
            };
            $conn->setQueryGrammar(new $grammarClass($conn));

            $fakeConnName = "tabula_fake_{$drv}";
            config()->set("database.connections.{$fakeConnName}", ['driver' => $drv]);
            $this->app['db']->extend($fakeConnName, static fn (): Connection => $conn);

            $makeEloquent = static function () use ($fakeConnName): Builder {
                $m = new class extends CfNormEavOrder
                {
                    public function normalizedValues(): HasMany
                    {
                        $rel = parent::normalizedValues();
                        $rel->getRelated()->setConnection($this->getConnectionName());
                        $rel->getQuery()->getQuery()->connection = $rel->getRelated()->getConnection();
                        $rel->getQuery()->getQuery()->grammar = $rel->getRelated()->getConnection()->getQueryGrammar();

                        return $rel;
                    }
                };
                $m->setConnection($fakeConnName);

                return $m->newQuery();
            };

            $qJson = $makeEloquent();
            $buildFilterRef->invoke($plugin, $jsonMulti, 'cf_tags_json', [])->apply($qJson, ['vip'], $ctx);
            $qEavMulti = $makeEloquent();
            $buildFilterRef->invoke($plugin, $eavMulti, 'cf_tags', [])->apply($qEavMulti, ['vip'], $ctx);
            $qEavNum = $makeEloquent();
            $buildFilterRef->invoke($plugin, $eavScore, 'cf_score', [])->apply($qEavNum, ['min' => 10], $ctx);
            $qEavDate = $makeEloquent();
            $buildFilterRef->invoke($plugin, $eavDate, 'cf_due', [])->apply($qEavDate, ['from' => '2026-05-01'], $ctx);
            $qEavDt = $makeEloquent();
            $buildFilterRef->invoke($plugin, $eavDatetime, 'cf_due_at', [])->apply($qEavDt, ['from' => '2026-05-01'], $ctx);

            if ($drv === 'pgsql') {
                $this->assertStringContainsString("CASE WHEN jsonb_typeof((\"orders\".\"metadata\"::jsonb -> 'tags')) = 'array' THEN EXISTS", $qJson->toSql());
                $this->assertStringContainsString('CASE WHEN COALESCE(', $qEavMulti->toSql());
                $this->assertStringContainsString('string_to_array(', $qEavMulti->toSql());
                $this->assertStringContainsString("CASE WHEN BTRIM(COALESCE(\"normalized_eav_values\".\"value\", '')) ~ '^-?[0-9]+(?:[.][0-9]+)?$' THEN BTRIM(\"normalized_eav_values\".\"value\")::numeric ELSE NULL END", $qEavNum->toSql());
                $this->assertStringContainsString('SUBSTRING(BTRIM("normalized_eav_values"."value") FROM 1 FOR 10)', $qEavDate->toSql());
                $this->assertStringContainsString('::timestamptz ELSE NULL END', $qEavDt->toSql());
            } else {
                $this->assertStringContainsString('JSON_VALID(`orders`.`metadata`) = 1', $qJson->toSql());
                $this->assertStringContainsString('JSON_VALID(`normalized_eav_values`.`value`) = 1', $qEavMulti->toSql());
                $this->assertStringContainsString('FIND_IN_SET(', $qEavMulti->toSql());
                $this->assertStringContainsString('REGEXP', $qEavNum->toSql());
                $this->assertStringContainsString('LEFT(TRIM(`normalized_eav_values`.`value`), 10)', $qEavDate->toSql());
            }
        }
    }

    public function test_formula_column_referencing_eav_closure_and_computed_columns_works_with_explicit_select(): void
    {
        $team = Team::create(['name' => 'Select Team', 'slug' => 'select-team']);

        $o1 = CfEavOrder::create([
            'team_id' => $team->id,
            'order_number' => 'SEL-1',
            'status' => 'paid',
            'amount_cents' => 1000,
            'is_priority' => true,
            'currency' => 'EUR',
        ]);
        $o2 = CfEavOrder::create([
            'team_id' => $team->id,
            'order_number' => 'SEL-2',
            'status' => 'paid',
            'amount_cents' => 2000,
            'is_priority' => false,
            'currency' => 'USD',
        ]);

        CfEavFieldValue::create(['order_id' => $o1->id, 'field_key' => 'score', 'value' => '250']);
        CfEavFieldValue::create(['order_id' => $o2->id, 'field_key' => 'score', 'value' => '100']);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                return [
                    new CustomFieldDefinition(
                        key: 'score',
                        label: 'Score',
                        type: CustomFieldType::Number,
                        storage: CustomFieldStorage::eav('customFieldValues'),
                        decimals: 0,
                        position: 1,
                    ),
                ];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'explicit-select-eav-v1';
            }
        };

        $table = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function query(): Builder
            {
                return CfEavOrder::query()->select(['id', 'order_number', 'amount_cents']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    NumberColumn::make('amount_cents', 'Amount')->decimals(0),
                    NumberColumn::make('bonus_amount', 'Bonus')
                        ->select(['is_priority'])
                        ->value(static fn (CfEavOrder $order): int => $order->is_priority ? 500 : 0),
                    ComputedColumn::make('computed_fee', 'Fee')
                        ->dependsOn(['currency'])
                        ->value(static fn (CfEavOrder $order): int => $order->currency === 'EUR' ? 200 : 100),
                    FormulaColumn::make('total_with_cf', 'Total')
                        ->expression('amount_cents + cf_score + bonus_amount + computed_fee')
                        ->formatNumber(decimals: 0)
                        ->compileToSql(),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                    ->keyPrefix('cf_')
                    ->allowedEavRelations(['customFieldValues']));
            }
        };

        Route::table('/explicit-select-cf-formula', $table::class)->name('explicit.select.cf.formula');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/explicit-select-cf-formula?include=schema,rows');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $res->assertOk();

        $selectQueries = array_values(array_filter(
            array_column($queries, 'query'),
            static fn (string $sql): bool => str_contains($sql, '"order_number"'),
        ));
        $this->assertNotEmpty($selectQueries);
        $this->assertStringContainsString('"is_priority"', $selectQueries[0]);
        $this->assertStringContainsString('"currency"', $selectQueries[0]);
        $this->assertStringNotContainsString('cf_score', $selectQueries[0]);
        $this->assertStringNotContainsString('bonus_amount', $selectQueries[0]);
        $this->assertStringNotContainsString('computed_fee', $selectQueries[0]);

        $rows = collect($res->json('data'))->keyBy('cells.order_number');
        $this->assertEquals(1950, $rows['SEL-1']['cells']['total_with_cf']);
        $this->assertEquals(2200, $rows['SEL-2']['cells']['total_with_cf']);

        $resolvedBuilder = TableBuilder::resolve($table, $table->resolveConfig(), Request::create('/explicit-select-cf-formula'));
        $formulaCol = collect($resolvedBuilder->columns())->first(static fn ($col): bool => $col->getKey() === 'total_with_cf');
        $this->assertInstanceOf(FormulaColumn::class, $formulaCol);

        $selectDeps = $formulaCol->getSelectColumns();
        $this->assertContains('amount_cents', $selectDeps);
        $this->assertContains('is_priority', $selectDeps);
        $this->assertContains('currency', $selectDeps);
        $this->assertNotContains('cf_score', $selectDeps);
        $this->assertNotContains('bonus_amount', $selectDeps);
        $this->assertNotContains('computed_fee', $selectDeps);
        $this->assertContains('customFieldValues', $formulaCol->getEagerLoads());
    }

    public function test_json_custom_field_text_and_multiselect_filters_work_on_query_builder_and_collection_datasources(): void
    {
        DB::table('orders')->insert([
            [
                'order_number' => 'CFDS-1',
                'status' => 'paid',
                'amount_cents' => 1000,
                'metadata' => json_encode(['po_number' => 'PO-ALPHA', 'tags' => ['priority', 'annual']]),
            ],
            [
                'order_number' => 'CFDS-2',
                'status' => 'paid',
                'amount_cents' => 2000,
                'metadata' => json_encode(['po_number' => 'PO-BETA', 'tags' => ['trial']]),
            ],
            [
                'order_number' => 'CFDS-3',
                'status' => 'pending',
                'amount_cents' => 3000,
                'metadata' => json_encode(['po_number' => 'PO-GAMMA', 'tags' => 'annual']),
            ],
        ]);

        $provider = new class implements CustomFieldProvider
        {
            public function fieldsFor(AbstractTable $table, Request $request): array
            {
                return [
                    new CustomFieldDefinition(
                        key: 'po_number',
                        label: 'PO Number',
                        type: CustomFieldType::Text,
                        storage: CustomFieldStorage::json('metadata', 'po_number'),
                        position: 1,
                    ),
                    new CustomFieldDefinition(
                        key: 'tags',
                        label: 'Tags',
                        type: CustomFieldType::MultiSelect,
                        storage: CustomFieldStorage::json('metadata', 'tags'),
                        options: [
                            'priority' => 'Priority',
                            'annual' => 'Annual',
                            'trial' => 'Trial',
                        ],
                        position: 2,
                    ),
                ];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'json-ds-v1';
            }
        };

        $qbTable = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function dataSource(): ?DataSource
            {
                return QueryBuilderDataSource::make(static fn () => DB::table('orders as o')->select(['o.*']), 'o.id');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                    ->keyPrefix('cf_')
                    ->allowedJsonColumns(['metadata']));
            }
        };

        Route::table('/cf-qb-orders', $qbTable::class)->name('cf.qb.orders');

        $qbText = $this->getJson('/cf-qb-orders?include=rows&filters[cf_po_number]=alpha');
        $qbText->assertOk();
        $this->assertSame(['CFDS-1'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $qbText->json('data')));

        $qbMulti = $this->getJson('/cf-qb-orders?include=rows&filters[cf_tags][]=annual');
        $qbMulti->assertOk();
        // CFDS-3 has scalar string 'annual' (not a JSON array), so only CFDS-1 matches
        $this->assertSame(['CFDS-1'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $qbMulti->json('data')));

        $qbMultiTrial = $this->getJson('/cf-qb-orders?include=rows&filters[cf_tags][]=trial');
        $qbMultiTrial->assertOk();
        $this->assertSame(['CFDS-2'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $qbMultiTrial->json('data')));

        $colTable = new class($provider) extends AbstractTable
        {
            public static CustomFieldProvider $cfProvider;

            public function __construct(?CustomFieldProvider $provider = null)
            {
                if ($provider !== null) {
                    self::$cfProvider = $provider;
                }
            }

            public function authorize(Request $request): bool
            {
                return true;
            }

            public function dataSource(): ?DataSource
            {
                return CollectionDataSource::make([
                    ['id' => 1, 'order_number' => 'COLCF-1', 'metadata' => ['po_number' => 'PO-ALPHA', 'tags' => ['priority', 'annual']]],
                    ['id' => 2, 'order_number' => 'COLCF-2', 'metadata' => json_encode(['po_number' => 'PO-BETA', 'tags' => '["trial","annual"]'], JSON_THROW_ON_ERROR)],
                    ['id' => 3, 'order_number' => 'COLCF-3', 'metadata' => ['po_number' => 'PO-GAMMA', 'tags' => 'annual']],
                ]);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->customFields(self::$cfProvider, static fn (CustomFieldsConfig $cf) => $cf
                    ->keyPrefix('cf_')
                    ->allowedJsonColumns(['metadata']));
            }
        };

        Route::table('/cf-col-orders', $colTable::class)->name('cf.col.orders');

        $colText = $this->getJson('/cf-col-orders?include=rows&filters[cf_po_number]=beta');
        $colText->assertOk();
        $this->assertSame(['COLCF-2'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $colText->json('data')));

        $colMulti = $this->getJson('/cf-col-orders?include=rows&filters[cf_tags][]=annual');
        $colMulti->assertOk();
        $this->assertSame(['COLCF-1', 'COLCF-2'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $colMulti->json('data')));

        $colMultiPriority = $this->getJson('/cf-col-orders?include=rows&filters[cf_tags][]=priority');
        $colMultiPriority->assertOk();
        $this->assertSame(['COLCF-1'], array_map(static fn (array $r): string => (string) $r['cells']['order_number'], $colMultiPriority->json('data')));
    }
}

final class CfTestUser extends Authenticatable
{
    protected $guarded = [];
}

final class CfEavFieldValue extends Model
{
    protected $table = 'custom_field_values';

    protected $guarded = [];
}

final class CfEavOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'is_priority' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /**
     * @return HasMany<CfEavFieldValue, $this>
     */
    public function customFieldValues(): HasMany
    {
        return $this->hasMany(CfEavFieldValue::class, 'order_id');
    }
}

final class CfNormEavFieldValue extends Model
{
    protected $table = 'normalized_eav_values';

    protected $guarded = [];
}

class CfNormEavOrder extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    /**
     * @return HasMany<CfNormEavFieldValue, $this>
     */
    public function normalizedValues(): HasMany
    {
        return $this->hasMany(CfNormEavFieldValue::class, 'order_id');
    }
}
