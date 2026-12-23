<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\HygieneRuleType;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DataHygieneConfig;
use Tabula\Hygiene\HygieneRule;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Tests\TestCase;

final class HygieneScannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('hygiene_customers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });

        Schema::create('hygiene_orders', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('phone')->nullable();
            $table->string('external_uuid')->nullable();
            $table->string('invoice_date')->nullable();
            $table->string('currency')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('sku')->nullable();
            $table->string('status')->nullable();
            $table->decimal('total', 10, 2)->nullable();
            $table->text('notes')->nullable();
            $table->string('tax_id')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function test_evaluates_all_six_rule_types_and_zero_leak_masked_messages(): void
    {
        $now = CarbonImmutable::parse('2026-12-23T12:00:00Z');
        $activeCustomer = HygieneCustomer::query()->create(['name' => 'Active Co']);
        $deletedCustomer = HygieneCustomer::query()->create(['name' => 'Deleted Co']);
        $deletedCustomer->delete();

        $healthy = HygieneOrder::query()->create([
            'customer_id' => $activeCustomer->id,
            'email' => 'ok@acme.test',
            'website' => 'https://acme.test',
            'phone' => '+15551234567',
            'external_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'invoice_date' => '2026-12-20',
            'currency' => 'USD',
            'postal_code' => '78701',
            'sku' => 'SKU-100',
            'status' => 'pending',
            'total' => 250,
            'notes' => 'Looks good',
            'tax_id' => 'XX-999-88-7777',
            'updated_at' => $now->subHours(2),
        ]);

        $problem = HygieneOrder::query()->create([
            'customer_id' => $deletedCustomer->id, // broken (soft-deleted parent)
            'email' => 'not-an-email',
            'website' => 'ftp://invalid.test',
            'phone' => '555-1234',
            'external_uuid' => 'bad-uuid',
            'invoice_date' => '2026-02-30',
            'currency' => 'usd',
            'postal_code' => '!',
            'sku' => 'BAD',
            'status' => 'pending',
            'total' => 50000,
            'notes' => '   ', // missing required
            'tax_id' => '111-22-3333',
            'updated_at' => $now->subHours(72),
        ]);

        $columns = [
            Column::make('tax_id', 'Tax ID')->component(MaskedTextCell::make()),
        ];

        $config = DataHygieneConfig::make()->rules([
            HygieneRule::missingRequired('missing_notes', 'notes', 'Missing notes')
                ->severity(HygieneSeverity::Error)
                ->fixInlineEdit('notes'),
            HygieneRule::staleStatus('stale_pending', 'status', ['pending'], 48, 'updated_at', 'Stale pending order')
                ->severity(HygieneSeverity::Warning)
                ->fixAction('approve_order'),
            HygieneRule::invalidFormat('bad_email', 'email', 'email'),
            HygieneRule::invalidFormat('bad_url', 'website', 'url'),
            HygieneRule::invalidFormat('bad_phone', 'phone', 'e164_phone'),
            HygieneRule::invalidFormat('bad_uuid', 'external_uuid', 'uuid'),
            HygieneRule::invalidFormat('bad_date', 'invoice_date', 'iso_date'),
            HygieneRule::invalidFormat('bad_currency', 'currency', 'iso_currency'),
            HygieneRule::invalidFormat('bad_postal', 'postal_code', 'postal_code'),
            HygieneRule::invalidFormat('bad_sku', 'sku', '/^SKU-\d{3}$/'),
            HygieneRule::invalidFormat('bad_tax', 'tax_id', '/^XX-/'),
            HygieneRule::outlierRange('high_total', 'total', min: 1, max: 10000),
            HygieneRule::brokenRelation('orphan_customer', 'customer_id', 'customer'),
            HygieneRule::custom(
                'custom_flag',
                static fn (HygieneOrder $row, CarbonImmutable $ts): bool|string|null => (float) $row->total > 10000 ? 'Order requires CFO review.' : null,
                label: 'CFO Review',
            )->severity(HygieneSeverity::Info),
            HygieneRule::custom(
                'custom_bool',
                static fn (HygieneOrder $row): bool => $row->notes !== null && trim($row->notes) === '',
                label: 'Blank Note Check',
            ),
        ]);

        $scanner = new HygieneScanner;
        $byRow = $scanner->evaluatePageRows(
            config: $config,
            rows: [$healthy, $problem],
            columns: $columns,
            tableName: 'orders',
            tenantScope: null,
            now: $now,
        );

        $this->assertArrayNotHasKey((string) $healthy->id, $byRow);
        $this->assertArrayHasKey((string) $problem->id, $byRow);

        $ruleKeys = array_map(static fn ($issue): string => $issue->ruleKey, $byRow[(string) $problem->id]);
        sort($ruleKeys);

        $this->assertSame([
            'bad_currency',
            'bad_date',
            'bad_email',
            'bad_phone',
            'bad_postal',
            'bad_sku',
            'bad_tax',
            'bad_url',
            'bad_uuid',
            'custom_bool',
            'custom_flag',
            'high_total',
            'missing_notes',
            'orphan_customer',
            'stale_pending',
        ], $ruleKeys);

        // Zero-leak invariant: masked tax_id plaintext never appears in any message.
        foreach ($byRow[(string) $problem->id] as $issue) {
            $this->assertStringNotContainsString('111-22-3333', $issue->message);

            if ($issue->ruleKey === 'custom_flag') {
                $this->assertSame('Order requires CFO review.', $issue->message);
            }
        }

        $rulesByKey = [];

        foreach ($config->getRules() as $rule) {
            $rulesByKey[$rule->getKey()] = $rule;
        }

        $meta = HygieneScanner::formatRowMeta($byRow[(string) $problem->id], $rulesByKey, str_repeat('b', 64));
        $this->assertSame('error', $meta['severity']);
        $this->assertSame(15, $meta['issue_count']);
        $this->assertSame(str_repeat('b', 64), $meta['duplicate_cluster_key']);
        $this->assertCount(15, $meta['issues']);
    }

    public function test_broken_relation_executes_single_batched_query_with_zero_n_plus_one(): void
    {
        $validCustomer = HygieneCustomer::query()->create(['name' => 'Valid']);

        for ($i = 1; $i <= 25; $i++) {
            HygieneOrder::query()->create([
                'customer_id' => $i <= 20 ? $validCustomer->id : 999000 + $i,
                'status' => 'open',
            ]);
        }

        $rows = HygieneOrder::query()->orderBy('id')->get();
        $config = DataHygieneConfig::make()->rules([
            HygieneRule::brokenRelation('orphan_customer', 'customer_id', 'customer'),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $byRow = (new HygieneScanner)->evaluatePageRows($config, $rows, [], 'orders');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries, 'Expected exactly 1 batched query for broken_relation across 25 rows.');
        $this->assertCount(5, $byRow);
    }

    public function test_scan_from_query_bounds_rows_and_builds_wire_summary_payload(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            HygieneOrder::query()->create([
                'email' => $i <= 3 ? null : "ok{$i}@acme.test",
                'total' => $i === 4 ? -5 : 100,
            ]);
        }

        $config = DataHygieneConfig::make()
            ->maxScanRows(10)
            ->rules([
                HygieneRule::missingRequired('missing_email', 'email'),
                HygieneRule::outlierRange('negative_total', 'total', min: 0),
            ]);

        $now = CarbonImmutable::parse('2026-12-23T19:00:00Z');
        $result = (new HygieneScanner)->scanFromQuery($config, HygieneOrder::query()->orderBy('id'), 'orders', 't1', [], null, $now);

        $this->assertSame(10, $result['scanned_rows']);
        $this->assertTrue($result['truncated']);
        $this->assertCount(4, $result['issues']);

        $payload = $result['summary']->toPayload();
        $this->assertSame([
            'issues_count' => 4,
            'errors_count' => 3,
            'warnings_count' => 1,
            'info_count' => 0,
            'duplicate_clusters_count' => 0,
            'duplicate_rows_count' => 0,
            'scanned_rows' => 10,
            'truncated' => true,
            'last_scanned_at' => '2026-12-23T19:00:00+00:00',
            'stale' => false,
        ], $payload);

        $this->assertSame(3, $result['summary']->ruleCounts['missing_email']);
        $this->assertSame(1, $result['summary']->ruleCounts['negative_total']);
    }

    public function test_rule_schema_and_validation_guards(): void
    {
        $rule = HygieneRule::outlierRange('neg_total', 'total', min: 0, max: 1000, label: 'Total Range')
            ->severity(HygieneSeverity::Error);

        $this->assertSame([
            'key' => 'neg_total',
            'label' => 'Total Range',
            'type' => HygieneRuleType::OutlierRange->value,
            'severity' => HygieneSeverity::Error->value,
            'column' => 'total',
        ], $rule->toSchema());

        $this->expectException(InvalidArgumentException::class);
        HygieneRule::invalidFormat('bad_regex', 'sku', '/[unclosed/');
    }
}

final class HygieneCustomer extends Model
{
    use SoftDeletes;

    protected $table = 'hygiene_customers';

    public $timestamps = false;

    protected $guarded = [];
}

final class HygieneOrder extends Model
{
    protected $table = 'hygiene_orders';

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return BelongsTo<HygieneCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(HygieneCustomer::class, 'customer_id');
    }
}
