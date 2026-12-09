<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Console;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Console\Generator\Data\IntrospectedColumn;
use Tabula\Console\Generator\Data\TableSchemaSnapshot;
use Tabula\Console\Generator\ModelRelationDiscoverer;
use Tabula\Console\Generator\SensitiveColumnClassifier;
use Tabula\Console\Generator\TableBlueprintBuilder;
use Tabula\Console\Generator\TableSchemaIntrospector;
use Tabula\Filters\SelectFilter;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableSchemaIntrospectorTest extends TestCase
{
    public function test_normalizes_cross_driver_column_types_decimal_scale_and_mysql_enums(): void
    {
        $introspector = new TableSchemaIntrospector;

        $mysqlTinyint = $introspector->normalizeColumn([
            'name' => 'is_active',
            'type' => 'tinyint(1)',
            'type_name' => 'tinyint',
            'nullable' => false,
            'auto_increment' => false,
            'default' => 0,
        ]);
        $this->assertSame('boolean', $mysqlTinyint->typeName);

        $pgsqlBool = $introspector->normalizeColumn([
            'name' => 'verified',
            'type' => 'boolean',
            'type_name' => 'bool',
            'nullable' => false,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('boolean', $pgsqlBool->typeName);

        $decimal = $introspector->normalizeColumn([
            'name' => 'exchange_rate',
            'type' => 'decimal(12,4)',
            'type_name' => 'decimal',
            'nullable' => true,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('decimal', $decimal->typeName);
        $this->assertSame(4, $decimal->decimalScale);

        $mysqlEnum = $introspector->normalizeColumn([
            'name' => 'status',
            'type' => "enum('draft','published','it''s_live')",
            'type_name' => 'enum',
            'nullable' => false,
            'auto_increment' => false,
            'default' => 'draft',
        ]);
        $this->assertSame('enum', $mysqlEnum->typeName);
        $this->assertSame(['draft', 'published', "it's_live"], $mysqlEnum->sqlEnumValues);

        $bytea = $introspector->normalizeColumn([
            'name' => 'payload',
            'type' => 'bytea',
            'type_name' => 'bytea',
            'nullable' => true,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('blob', $bytea->typeName);

        $jsonb = $introspector->normalizeColumn([
            'name' => 'settings',
            'type' => 'jsonb',
            'type_name' => 'jsonb',
            'nullable' => true,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('jsonb', $jsonb->typeName);

        $timestamptz = $introspector->normalizeColumn([
            'name' => 'occurred_at',
            'type' => 'timestamp with time zone',
            'type_name' => 'timestamptz',
            'nullable' => true,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('datetime', $timestamptz->typeName);

        $dateOnly = $introspector->normalizeColumn([
            'name' => 'birth_date',
            'type' => 'date',
            'type_name' => 'date',
            'nullable' => false,
            'auto_increment' => false,
            'default' => null,
        ]);
        $this->assertSame('date', $dateOnly->typeName);
    }

    public function test_introspects_sqlite_indexes_leading_columns_foreign_keys_and_row_threshold(): void
    {
        Schema::dropAllTables();

        Schema::create('accounts', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('ledgers', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->string('code')->unique();
            $table->string('status');
            $table->timestamp('posted_at')->nullable();
            $table->index(['status', 'posted_at']);
            $table->timestamps();
        });

        $introspector = new TableSchemaIntrospector;
        $snapshot = $introspector->introspect('ledgers');

        $this->assertSame('sqlite', $snapshot->driver);
        $this->assertSame(['id'], $snapshot->primaryKeyColumns);
        $this->assertTrue($snapshot->findColumn('id')?->isLeadingIndexed);
        $this->assertTrue($snapshot->findColumn('code')?->isLeadingIndexed);
        $this->assertTrue($snapshot->findColumn('code')?->isUnique);
        $this->assertTrue($snapshot->findColumn('status')?->isLeadingIndexed);
        $this->assertFalse($snapshot->findColumn('status')?->isUnique);
        // Second column in composite index (status, posted_at) must NOT be treated as leading-indexed.
        $this->assertFalse($snapshot->findColumn('posted_at')?->isLeadingIndexed);
        $this->assertFalse($snapshot->findColumn('created_at')?->isLeadingIndexed);

        $this->assertCount(1, $snapshot->foreignKeys);
        $this->assertTrue($snapshot->foreignKeys[0]->isSimpleSingleColumn);
        $this->assertSame(['account_id'], $snapshot->foreignKeys[0]->columns);
        $this->assertSame('accounts', $snapshot->foreignKeys[0]->foreignTable);
        $this->assertSame(['id'], $snapshot->foreignKeys[0]->foreignColumns);
        $this->assertSame([], $snapshot->incomingForeignKeys);

        $accountsSnapshot = $introspector->introspect('accounts', includeIncomingFks: true);
        $this->assertCount(1, $accountsSnapshot->incomingForeignKeys);
        $this->assertSame('ledgers', $accountsSnapshot->incomingForeignKeys[0]->localTable);
        $this->assertSame('account_id', $accountsSnapshot->incomingForeignKeys[0]->localColumn);

        DB::table('accounts')->insert([
            ['name' => 'A'],
            ['name' => 'B'],
            ['name' => 'C'],
        ]);

        $this->assertFalse($introspector->exceedsRowThreshold('accounts', 3));
        $this->assertTrue($introspector->exceedsRowThreshold('accounts', 2));
    }

    public function test_validates_connection_names_and_sql_table_identifiers(): void
    {
        $introspector = new TableSchemaIntrospector;

        $this->expectException(InvalidArgumentException::class);
        $introspector->validateConnection('non_existent_conn');
    }

    public function test_rejects_malicious_table_identifiers(): void
    {
        $introspector = new TableSchemaIntrospector;

        $this->expectException(InvalidArgumentException::class);
        $introspector->validateTableIdentifier('orders; DROP TABLE users;--');
    }

    public function test_sensitive_column_classifier_enforces_hard_blocks_defaults_hidden_encrypted_and_custom_patterns(): void
    {
        $classifier = new SensitiveColumnClassifier;

        foreach (['password', 'passwd', 'passphrase', 'password_hash', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'otp_secret', 'pin_hash'] as $blocked) {
            $res = $classifier->classify($blocked);
            $this->assertSame(SensitiveColumnClassifier::STATUS_HARD_BLOCKED, $res['status'], "Expected [{$blocked}] to be hard-blocked.");
        }

        foreach (['api_key', 'webhook_secret', 'stripe_access_token', 'ssn', 'tax_id', 'credit_card', 'cvv', 'iban'] as $sensitive) {
            $res = $classifier->classify($sensitive);
            $this->assertSame(SensitiveColumnClassifier::STATUS_SENSITIVE, $res['status'], "Expected [{$sensitive}] to be sensitive.");
        }

        $hidden = $classifier->classify('internal_notes', modelHidden: ['internal_notes']);
        $this->assertSame(SensitiveColumnClassifier::STATUS_SENSITIVE, $hidden['status']);

        $encrypted = $classifier->classify('license_blob', modelCast: 'encrypted:array');
        $this->assertSame(SensitiveColumnClassifier::STATUS_SENSITIVE, $encrypted['status']);

        $custom = $classifier->classify('legacy_secret_code', extraPatterns: ['*_secret_code']);
        $this->assertSame(SensitiveColumnClassifier::STATUS_SENSITIVE, $custom['status']);

        $customRegex = $classifier->classify('internal_audit_key', extraPatterns: ['/^internal_.*$/i']);
        $this->assertSame(SensitiveColumnClassifier::STATUS_SENSITIVE, $customRegex['status']);

        $allowed = $classifier->classify('order_number');
        $this->assertSame(SensitiveColumnClassifier::STATUS_ALLOWED, $allowed['status']);
    }

    public function test_blueprint_builder_infers_semantic_column_types_filters_and_mixed_timestamp_indexes(): void
    {
        $snapshot = new TableSchemaSnapshot(
            connection: null,
            driver: 'mysql',
            table: 'invoices',
            displayTable: 'invoices',
            primaryKeyColumns: ['id'],
            columns: [
                new IntrospectedColumn('id', 'bigint', 'integer', false, true, null, null, [], true, true),
                new IntrospectedColumn('amount_cents', 'int', 'integer', false, false, 0, null, [], true, false),
                new IntrospectedColumn('currency', 'varchar(3)', 'varchar', false, false, 'USD', null, [], false, false),
                new IntrospectedColumn('tax_cents', 'int', 'integer', false, false, 0, null, [], false, false),
                new IntrospectedColumn('exchange_rate', 'decimal(12,4)', 'decimal', true, false, null, 4, [], false, false),
                new IntrospectedColumn('has_verified_email', 'tinyint(1)', 'boolean', false, false, 0, null, [], true, false),
                new IntrospectedColumn('issued_on', 'date', 'date', false, false, null, null, [], true, false),
                new IntrospectedColumn('status', "enum('draft','published')", 'enum', false, false, 'draft', null, ['draft', 'published'], true, false),
                new IntrospectedColumn('description', 'longtext', 'text', true, false, null, null, [], false, false),
                new IntrospectedColumn('payload', 'json', 'json', true, false, null, null, [], false, false),
                new IntrospectedColumn('raw_file', 'longblob', 'blob', true, false, null, null, [], false, false),
                new IntrospectedColumn('password', 'varchar(255)', 'varchar', false, false, null, null, [], false, false),
                new IntrospectedColumn('api_key', 'varchar(255)', 'varchar', true, false, null, null, [], false, false),
                new IntrospectedColumn('created_at', 'timestamp', 'datetime', true, false, null, null, [], true, false),
                new IntrospectedColumn('updated_at', 'timestamp', 'datetime', true, false, null, null, [], false, false),
            ],
            foreignKeys: [],
            incomingForeignKeys: [],
        );

        $builder = new TableBlueprintBuilder(
            new SensitiveColumnClassifier,
            new TableSchemaIntrospector,
        );

        $blueprint = $builder->build($snapshot, null, [
            'withFilters' => true,
            'includeSensitive' => true,
        ]);

        // Mixed timestamp indexing: created_at indexed, updated_at unindexed => split!
        $this->assertSame(['created' => true, 'updated' => false, 'sortable' => true], $blueprint->timestampsPlugin);

        $colsByKey = [];
        foreach ($blueprint->columns as $col) {
            $colsByKey[$col->key] = $col;
        }

        $this->assertSame(NumberColumn::class, $colsByKey['id']->columnClass);
        $this->assertSame('desc', $colsByKey['id']->defaultSort);

        $this->assertSame(MoneyColumn::class, $colsByKey['amount_cents']->columnClass);
        $this->assertTrue($colsByKey['amount_cents']->inCents);
        $this->assertSame('currency', $colsByKey['amount_cents']->currencyColumn);

        $this->assertSame(TextColumn::class, $colsByKey['currency']->columnClass);
        $this->assertTrue($colsByKey['currency']->hiddenByDefault);

        $this->assertSame(NumberColumn::class, $colsByKey['exchange_rate']->columnClass);
        $this->assertSame(4, $colsByKey['exchange_rate']->decimals);

        $this->assertSame(BooleanColumn::class, $colsByKey['has_verified_email']->columnClass);
        $this->assertSame(DateColumn::class, $colsByKey['issued_on']->columnClass);
        $this->assertSame('date', $colsByKey['issued_on']->format);

        $this->assertSame(TextColumn::class, $colsByKey['description']->columnClass);
        $this->assertSame(TruncatedTextCell::class, $colsByKey['description']->cellComponent);
        $this->assertSame(80, $colsByKey['description']->cellMaxLength);

        $this->assertSame(DateColumn::class, $colsByKey['updated_at']->columnClass);
        $this->assertFalse($colsByKey['updated_at']->sortable);
        $this->assertTrue($colsByKey['updated_at']->hiddenByDefault);

        // Hard-blocked password stays omitted even with --include-sensitive; api_key becomes MaskedTextCell.
        $this->assertArrayNotHasKey('password', $colsByKey);
        $this->assertArrayNotHasKey('payload', $colsByKey);
        $this->assertArrayNotHasKey('raw_file', $colsByKey);
        $this->assertCount(1, $blueprint->jsonCommentHints);
        $this->assertSame('payload', $blueprint->jsonCommentHints[0]['name']);

        $this->assertSame(MaskedTextCell::class, $colsByKey['api_key']->cellComponent);
        $this->assertFalse($colsByKey['api_key']->sortable);
        $this->assertFalse($colsByKey['api_key']->searchable);
        $this->assertFalse($colsByKey['api_key']->exportable);

        // MySQL inline enum parsed into static SelectFilter options.
        $statusFilter = null;
        foreach ($blueprint->filters as $filter) {
            if ($filter->key === 'status') {
                $statusFilter = $filter;
            }
        }

        $this->assertNotNull($statusFilter);
        $this->assertSame(SelectFilter::class, $statusFilter->filterClass);
        $this->assertSame(['draft' => 'Draft', 'published' => 'Published'], $statusFilter->staticOptions);
    }

    public function test_introspects_prefixed_tables_and_strips_table_prefix(): void
    {
        Config::set('database.connections.prefixed_sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => 'app_',
        ]);
        DB::purge('prefixed_sqlite');

        $schema = DB::connection('prefixed_sqlite')->getSchemaBuilder();
        $schema->create('vendors', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $schema->create('bills', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_id')->constrained('vendors');
            $table->integer('total_cents');
        });

        $introspector = new TableSchemaIntrospector;
        $this->assertTrue($introspector->tableExists('bills', 'prefixed_sqlite'));
        $this->assertTrue($introspector->tableExists('app_bills', 'prefixed_sqlite'));
        $this->assertSame(['bills', 'vendors'], $introspector->listTableNames('prefixed_sqlite'));

        $snapshot = $introspector->introspect('bills', 'prefixed_sqlite', includeIncomingFks: true);
        $this->assertSame('bills', $snapshot->table);
        $this->assertCount(1, $snapshot->foreignKeys);
        $this->assertSame('vendors', $snapshot->foreignKeys[0]->foreignTable);

        $vendorSnapshot = $introspector->introspect('vendors', 'prefixed_sqlite', includeIncomingFks: true);
        $this->assertCount(1, $vendorSnapshot->incomingForeignKeys);
        $this->assertSame('bills', $vendorSnapshot->incomingForeignKeys[0]->localTable);
    }

    public function test_model_relation_discoverer_never_invokes_arbitrary_untyped_or_void_side_effect_methods(): void
    {
        TestSchema::migrate();

        $introspector = new TableSchemaIntrospector;
        $snapshot = $introspector->introspect('orders', includeIncomingFks: true);

        $discoverer = new ModelRelationDiscoverer(
            new Filesystem,
            $introspector,
            new SensitiveColumnClassifier,
        );

        $discovered = $discoverer->inspectModel(UnsafeSideEffectOrderModel::class, null, $snapshot);

        $this->assertSame('orders', $discovered->table);
        $this->assertCount(1, $discovered->belongsTo);
        $this->assertSame('customer', $discovered->belongsTo[0]->method);
        $this->assertSame('name', $discovered->belongsTo[0]->displayColumn);
        $this->assertCount(1, $discovered->hasMany);
        $this->assertSame('items', $discovered->hasMany[0]->method);
    }

    public function test_introspect_caps_incoming_fk_scan_at_100_tables_and_discovers_only_safe_models(): void
    {
        Schema::dropAllTables();

        Schema::create('parent_items', static function (Blueprint $table): void {
            $table->id();
        });

        for ($i = 1; $i <= 105; $i++) {
            Schema::create("child_table_{$i}", static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('parent_item_id')->constrained('parent_items');
            });
        }

        $introspector = new TableSchemaIntrospector;
        $snapshot = $introspector->introspect('parent_items', includeIncomingFks: true);

        // 100 tables total scanned (parent_items + 99 child tables), so incoming FKs <= 100.
        $this->assertLessThanOrEqual(100, count($snapshot->incomingForeignKeys));
        $this->assertGreaterThanOrEqual(99, count($snapshot->incomingForeignKeys));

        $tmpDir = sys_get_temp_dir().'/tabula-models-'.bin2hex(random_bytes(4));
        $files = new Filesystem;
        $files->ensureDirectoryExists($tmpDir);

        try {
            $files->put($tmpDir.'/AbstractParentItem.php', "<?php\nnamespace TempModelsTest;\nuse Illuminate\\Database\\Eloquent\\Model;\nabstract class AbstractParentItem extends Model { protected \$table = 'parent_items'; }\n");
            $files->put($tmpDir.'/RequiredArgParentItem.php', "<?php\nnamespace TempModelsTest;\nuse Illuminate\\Database\\Eloquent\\Model;\nfinal class RequiredArgParentItem extends Model { protected \$table = 'parent_items'; public function __construct(string \$required) { parent::__construct(); } }\n");
            $files->put($tmpDir.'/ArchivedParentItem.php', "<?php\nnamespace TempModelsTest;\nuse Illuminate\\Database\\Eloquent\\Model;\nfinal class ArchivedParentItem extends Model { protected \$table = 'parent_items'; }\n");
            $files->put($tmpDir.'/ParentItem.php', "<?php\nnamespace TempModelsTest;\nuse Illuminate\\Database\\Eloquent\\Model;\nfinal class ParentItem extends Model { protected \$table = 'parent_items'; }\n");

            config()->set('tabula.generator.model_paths', [$tmpDir]);
            $discoverer = new ModelRelationDiscoverer($files, $introspector, new SensitiveColumnClassifier);
            $models = $discoverer->findModelsForTable('parent_items');

            $this->assertCount(2, $models);
            $this->assertSame('TempModelsTest\\ParentItem', $models[0]->fqcn);
            $this->assertSame('TempModelsTest\\ArchivedParentItem', $models[1]->fqcn);
        } finally {
            $files->deleteDirectory($tmpDir);
        }
    }
}

/**
 * @internal
 */
final class UnsafeSideEffectOrderModel extends Model
{
    protected $table = 'orders';

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function explode(): void
    {
        throw new RuntimeException('must not be called');
    }

    public function untypedSideEffect()
    {
        throw new RuntimeException('untyped non-FK method must not be called');
    }
}
