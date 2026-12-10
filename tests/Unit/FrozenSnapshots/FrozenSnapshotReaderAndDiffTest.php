<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use JsonException;
use Tabula\AbstractTable;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Enums\SummaryScope;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\FrozenSnapshots\FrozenSnapshotCaptureService;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotDiffService;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\FrozenSnapshots\FrozenSnapshotReader;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FrozenSnapshotReaderAndDiffTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Tabula::fakeFrozenSnapshots();
    }

    public function test_streaming_reader_supports_search_multi_sort_pagination_and_column_intersection(): void
    {
        Order::create([
            'order_number' => 'INV-001',
            'status' => 'posted',
            'amount_cents' => 5000,
            'currency' => 'USD',
            'is_priority' => false,
            'ordered_at' => '2026-09-02 10:00:00',
            'internal_secret' => '123-45-6789',
        ]);
        Order::create([
            'order_number' => 'INV-002',
            'status' => 'posted',
            'amount_cents' => 25000,
            'currency' => 'USD',
            'is_priority' => true,
            'ordered_at' => '2026-09-01 09:00:00',
            'internal_secret' => '987-65-4321',
        ]);
        Order::create([
            'order_number' => 'INV-003',
            'status' => 'posted',
            'amount_cents' => 15000,
            'currency' => 'USD',
            'is_priority' => true,
            'ordered_at' => null,
            'internal_secret' => '555-55-5555',
        ]);
        Order::create([
            'order_number' => 'MISC-004',
            'status' => 'draft',
            'amount_cents' => 99999,
            'currency' => 'USD',
            'is_priority' => false,
            'ordered_at' => '2026-09-03 12:00:00',
            'internal_secret' => '000-11-2222',
        ]);

        $table = new ReaderAndDiffOrdersTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $admin = new GenericUser(['id' => 1, 'is_admin' => true, 'can_view_secret' => true]);
        $adminReq = Request::create('/orders');
        $adminReq->setUserResolver(static fn () => $admin);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);
        $captured = $capture->capture($table, $config, $frozenConfig, $adminReq, [
            'period_label' => 'September Close',
        ]);
        $record = $captured['snapshot'];

        /** @var FrozenSnapshotReader $reader */
        $reader = $this->app->make(FrozenSnapshotReader::class);

        // Search + multi-column sort (is_priority:desc, amount_cents:asc) as restricted user who cannot unmask or see order_number hidden flag when toggled.
        $restricted = new GenericUser(['id' => 2, 'is_admin' => false, 'can_view_secret' => true]);
        $restrictedReq = Request::create('/orders');
        $restrictedReq->setUserResolver(static fn () => $restricted);

        $viewPayload = $reader->read($table, $config, $frozenConfig, $record, $restrictedReq, [
            'search' => 'INV-',
            'sort' => 'is_priority:desc,amount_cents:asc',
            'page' => 1,
            'per_page' => 2,
        ]);

        $this->assertSame(1, $viewPayload['contract_version']);
        $this->assertTrue($viewPayload['read_only']);
        $this->assertSame('verified', $viewPayload['integrity']['status']);
        $this->assertSame(3, $viewPayload['meta']['total']);
        $this->assertSame(2, $viewPayload['meta']['last_page']);
        $this->assertCount(2, $viewPayload['data']);

        // is_priority=true rows come first, sorted by amount_cents ASC (15000 then 25000).
        $this->assertSame('INV-003', $viewPayload['data'][0]['cells']['order_number']);
        $this->assertSame('INV-002', $viewPayload['data'][1]['cells']['order_number']);
        $this->assertStringStartsWith('frozen:'.$record->id.':', $viewPayload['data'][0]['_key']);
        $this->assertFalse($viewPayload['data'][0]['_selectable']);

        // Snapshot was captured with AllowUnmaskedIfAuthorized by admin -> restricted viewer gets re-masked secret!
        $this->assertSame('•••••••5555', $viewPayload['data'][0]['cells']['internal_secret']);

        // Admin viewer gets unmasked secret.
        $adminViewPayload = $reader->read($table, $config, $frozenConfig, $record, $adminReq, [
            'search' => 'INV-003',
        ]);
        $this->assertSame('555-55-5555', $adminViewPayload['data'][0]['cells']['internal_secret']);

        // Viewer missing 'internal_secret' visibility has column, cell, and summary stripped.
        $noSecretUser = new GenericUser(['id' => 3, 'is_admin' => false, 'can_view_secret' => false]);
        $noSecretReq = Request::create('/orders');
        $noSecretReq->setUserResolver(static fn () => $noSecretUser);
        $strippedPayload = $reader->read($table, $config, $frozenConfig, $record, $noSecretReq);
        $colKeys = array_column($strippedPayload['columns'], 'key');
        $this->assertNotContains('internal_secret', $colKeys);
        $this->assertArrayNotHasKey('internal_secret', $strippedPayload['data'][0]['cells']);
    }

    public function test_reader_enforces_max_sortable_offset_guardrail(): void
    {
        Order::create(['order_number' => 'ORD-1', 'amount_cents' => 1000]);

        $table = new ReaderAndDiffOrdersTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $admin = new GenericUser(['id' => 1, 'is_admin' => true, 'can_view_secret' => true]);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $admin);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);
        $record = $capture->capture($table, $config, $frozenConfig, $req, [
            'period_label' => 'Offset Test',
        ])['snapshot'];

        config()->set('tabula.frozen_snapshots.max_sortable_offset', 5);

        /** @var FrozenSnapshotReader $reader */
        $reader = $this->app->make(FrozenSnapshotReader::class);

        try {
            $reader->read($table, $config, $frozenConfig, $record, $req, [
                'page' => 2,
                'per_page' => 5,
                'sort' => 'amount_cents:asc',
            ]);
            $this->fail('Expected FrozenSnapshotLimitException for excessive sort offset.');
        } catch (FrozenSnapshotLimitException $e) {
            $rendered = $e->render($req);
            $this->assertSame(422, $rendered->getStatusCode());
            $this->assertSame('frozen_snapshot_sort_offset_exceeded', $rendered->getData(true)['code']);
            $this->assertSame('frozen_snapshot_sort_offset_exceeded', $rendered->getData(true)['error_code']);
        }
    }

    public function test_live_diff_computes_added_removed_modified_summary_deltas_and_survives_key_rotation(): void
    {
        Config::set('tabula.frozen_snapshots.signing.keys', [
            'k1' => 'base64:'.base64_encode(random_bytes(32)),
            'k2' => 'base64:'.base64_encode(random_bytes(32)),
        ]);
        Config::set('tabula.frozen_snapshots.signing.active_key_id', 'k1');

        $unchanged = Order::create(['order_number' => 'ORD-UNCH', 'amount_cents' => 1000, 'status' => 'posted', 'internal_secret' => '111-11-1111']);
        $modified = Order::create(['order_number' => 'ORD-MOD', 'amount_cents' => 2000, 'status' => 'posted', 'internal_secret' => '222-22-2222']);
        $removed = Order::create(['order_number' => 'ORD-REM', 'amount_cents' => 3000, 'status' => 'posted', 'internal_secret' => '333-33-3333']);

        $table = new ReaderAndDiffOrdersTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $viewer = new GenericUser(['id' => 9, 'is_admin' => false, 'can_view_secret' => true]);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $viewer);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);
        $record = $capture->capture($table, $config, $frozenConfig, $req, [
            'period_label' => 'Diff Baseline',
        ])['snapshot'];

        // Rotate signing key AND mutate live data.
        Config::set('tabula.frozen_snapshots.signing.active_key_id', 'k2');

        $modified->update(['amount_cents' => 4500]);
        $removed->delete();
        Order::create(['order_number' => 'ORD-ADD', 'amount_cents' => 5000, 'status' => 'posted', 'internal_secret' => '444-44-4444']);

        /** @var FrozenSnapshotDiffService $diffService */
        $diffService = $this->app->make(FrozenSnapshotDiffService::class);
        $diff = $diffService->diff($table, $config, $frozenConfig, $record, $req, ['filter' => 'all']);

        $this->assertSame(FrozenSnapshotIntegrityStatus::Verified, $diff->integrity->status);
        $this->assertSame(3, $diff->frozenRowCount);
        $this->assertSame(3, $diff->liveRowCount);
        $this->assertSame(1, $diff->addedCount);
        $this->assertSame(1, $diff->removedCount);
        $this->assertSame(1, $diff->modifiedCount);
        $this->assertSame(1, $diff->unchangedCount);

        $this->assertArrayHasKey('amount_cents', $diff->summaryDeltas);
        $amountSumDelta = $diff->summaryDeltas['amount_cents'][0];
        $this->assertSame(6000, (int) $amountSumDelta['frozen']);
        $this->assertSame(10500, (int) $amountSumDelta['live']);
        $this->assertSame(4500, (int) $amountSumDelta['delta']);

        // Modified filter isolates the modified row and shows changed_columns.
        $modOnly = $diffService->diff($table, $config, $frozenConfig, $record, $req, ['filter' => 'modified']);
        $this->assertCount(1, $modOnly->changes);
        $this->assertSame('modified', $modOnly->changes[0]['type']);
        $this->assertSame('ORD-MOD', $modOnly->changes[0]['row_ref']);
        $this->assertSame('amount_cents', $modOnly->changes[0]['changed_columns'][0]['column']);
        $this->assertSame(2000, $modOnly->changes[0]['changed_columns'][0]['frozen']);
        $this->assertSame(4500, $modOnly->changes[0]['changed_columns'][0]['live']);

        // maxDiffRows guardrail throws 422.
        $strictDiffConfig = FrozenSnapshotConfig::make()->allowLiveDiff(true, maxDiffRows: 2);

        try {
            $diffService->diff($table, $config, $strictDiffConfig, $record, $req);
            $this->fail('Expected FrozenSnapshotLimitException when diff row count exceeds maxDiffRows.');
        } catch (FrozenSnapshotLimitException $e) {
            $resp = $e->render($req);
            $this->assertSame(422, $resp->getStatusCode());
            $this->assertSame('frozen_snapshot_diff_limit_exceeded', $resp->getData(true)['error_code']);
        }
    }

    public function test_omitted_live_columns_are_excluded_when_enforce_visibility_is_true_and_included_when_false(): void
    {
        Order::create([
            'order_number' => 'OMIT-1',
            'amount_cents' => 1200,
            'currency' => 'USD',
            'notes' => 'Private formula value',
            'internal_secret' => 'SEC-99-4321',
        ]);

        OmittedLiveColumnsTable::$includeExtraColumns = true;
        $table = new OmittedLiveColumnsTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $admin = new GenericUser(['id' => 1, 'is_admin' => true]);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $admin);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);
        $record = $capture->capture($table, $config, $frozenConfig, $req, [
            'period_label' => 'Omitted Column Visibility Test',
        ])['snapshot'];

        // Now omit the private/conditional columns from the viewer's resolved builder columns ($liveCol === null).
        OmittedLiveColumnsTable::$includeExtraColumns = false;
        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn () => $admin);

        /** @var FrozenSnapshotReader $reader */
        $reader = $this->app->make(FrozenSnapshotReader::class);

        try {
            // enforceViewerColumnVisibility(true): absent live columns MUST be excluded from columns, cells, and summaries.
            $enforcedPayload = $reader->read($table, $config, $frozenConfig->enforceViewerColumnVisibility(true), $record, $viewerReq);
            $enforcedKeys = array_column($enforcedPayload['columns'], 'key');
            $this->assertSame(['order_number', 'amount_cents'], $enforcedKeys);
            $this->assertArrayNotHasKey('notes', $enforcedPayload['data'][0]['cells']);
            $this->assertArrayNotHasKey('internal_secret', $enforcedPayload['data'][0]['cells']);

            // enforceViewerColumnVisibility(false): absent live columns remain visible (and masked columns are re-masked).
            $relaxedPayload = $reader->read($table, $config, $frozenConfig->enforceViewerColumnVisibility(false), $record, $viewerReq);
            $relaxedKeys = array_column($relaxedPayload['columns'], 'key');
            $this->assertSame(['order_number', 'amount_cents', 'notes', 'internal_secret'], $relaxedKeys);
            $this->assertSame('Private formula value', $relaxedPayload['data'][0]['cells']['notes']);
            $this->assertSame('•••••••4321', $relaxedPayload['data'][0]['cells']['internal_secret']);
        } finally {
            OmittedLiveColumnsTable::$includeExtraColumns = true;
        }
    }

    public function test_stream_blob_rows_handles_malformed_ndjson_and_unreadable_streams(): void
    {
        Order::create(['order_number' => 'STR-1', 'amount_cents' => 500]);

        $table = new ReaderAndDiffOrdersTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $admin = new GenericUser(['id' => 1, 'is_admin' => true, 'can_view_secret' => true]);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $admin);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);
        $record = $capture->capture($table, $config, $frozenConfig, $req, [
            'period_label' => 'Stream Safety',
        ])['snapshot'];

        $blobs = $this->app->make(FrozenSnapshotManager::class)->blobsForConfig($frozenConfig);
        $this->assertInstanceOf(ArrayFrozenSnapshotBlobStorage::class, $blobs);
        $validJson = (string) gzdecode((string) $blobs->getRawBytes($record->storagePath));
        $blobs->corruptBlob($record->storagePath, (string) gzencode("{bad\n".$validJson.'{trailing-bad'));

        /** @var FrozenSnapshotReader $reader */
        $reader = $this->app->make(FrozenSnapshotReader::class);

        $rowsIgnored = iterator_to_array($reader->streamBlobRows($blobs, $record, ignoreMalformed: true), false);
        $this->assertCount(1, $rowsIgnored);
        $this->assertSame('STR-1', $rowsIgnored[0]['cells']['order_number']);

        // Verify fread() === false breaks immediately instead of looping infinitely while feof() remains false.
        FailReadStreamWrapper::$reads = 0;
        stream_wrapper_register('tabula-failread', FailReadStreamWrapper::class);

        try {
            $failingBlobs = new class implements FrozenSnapshotBlobStorage
            {
                public function writeStream(string $path, mixed $stream, ?CarbonImmutable $lockedUntil = null, array $options = []): void {}

                public function readStream(string $path): mixed
                {
                    return fopen('tabula-failread://blob', 'r');
                }

                public function exists(string $path): bool
                {
                    return true;
                }

                public function size(string $path): ?int
                {
                    return 0;
                }

                public function delete(string $path): bool
                {
                    return true;
                }
            };
            $this->assertSame([], iterator_to_array($reader->streamBlobRows($failingBlobs, $record), false));
            $this->assertSame(1, FailReadStreamWrapper::$reads);
        } finally {
            stream_wrapper_unregister('tabula-failread');
        }

        $this->expectException(JsonException::class);
        iterator_to_array($reader->streamBlobRows($blobs, $record, ignoreMalformed: false), false);
    }

    public function test_default_capture_uses_keyset_pagination_and_explicit_select_projects_row_key_for_capture_and_diff(): void
    {
        $orders = [];

        for ($i = 1; $i <= 5; $i++) {
            $orders[] = Order::create([
                'order_number' => "KEY-{$i}",
                'amount_cents' => 1000 * $i,
                'currency' => 'USD',
            ]);
        }

        $table = new ExplicitSelectOrdersTable;
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();
        $this->assertNotNull($frozenConfig);

        $user = new GenericUser(['id' => 1, 'name' => 'Keyset Tester']);
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $user);

        /** @var FrozenSnapshotCaptureService $capture */
        $capture = $this->app->make(FrozenSnapshotCaptureService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $captured = $capture->capture($table, $config, $frozenConfig, $req, [
                'period_label' => 'Keyset Chunk Capture',
            ]);
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }

        $record = $captured['snapshot'];
        $this->assertSame(5, $record->rowCount);

        $orderSelectQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'from "orders"') !== false && stripos($sql, 'count(*)') === false,
        ));
        $this->assertGreaterThanOrEqual(3, count($orderSelectQueries));

        foreach ($orderSelectQueries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('offset', $sql);
        }

        $this->assertTrue(
            collect($orderSelectQueries)->contains(static fn (string $sql): bool => str_contains($sql, '"orders"."id" > ?')),
            'Expected keyset pagination query using "orders"."id" > ?',
        );

        // Mutate row 4 and delete row 2, then diff across multiple chunks (chunkSize = 2) to verify row_key projection in both capture & diff.
        $orders[3]->update(['amount_cents' => 9999]);
        $orders[1]->delete();

        /** @var FrozenSnapshotDiffService $diffService */
        $diffService = $this->app->make(FrozenSnapshotDiffService::class);
        $diff = $diffService->diff($table, $config, $frozenConfig, $record, $req);

        $this->assertSame(5, $diff->frozenRowCount);
        $this->assertSame(4, $diff->liveRowCount);
        $this->assertSame(1, $diff->modifiedCount);
        $this->assertSame(1, $diff->removedCount);
        $this->assertSame(3, $diff->unchangedCount);

        // Explicit sort still projects row_key across OFFSET chunks when select() omits id.
        $sortedCapture = $capture->capture($table, $config, $frozenConfig, $req, [
            'period_label' => 'Sorted Explicit Select Capture',
            'state' => [
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
        ])['snapshot'];
        $this->assertSame(4, $sortedCapture->rowCount);

        /** @var FrozenSnapshotReader $reader */
        $reader = $this->app->make(FrozenSnapshotReader::class);
        $sortedPayload = $reader->read($table, $config, $frozenConfig, $sortedCapture, $req);
        $this->assertSame('KEY-4', $sortedPayload['data'][0]['cells']['order_number']);
    }
}

final class FailReadStreamWrapper
{
    public mixed $context = null;

    public static int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        self::$reads++;

        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }
}

final class ExplicitSelectOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->select(['order_number', 'amount_cents']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            MoneyColumn::make('amount_cents')->sortable(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->chunkSize(2)
                ->allowLiveDiff(true, maxDiffRows: 100),
        );
    }
}

final class ReaderAndDiffOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable()->searchable(),
            MoneyColumn::make('amount_cents')
                ->currencyColumn('currency')
                ->sortable()
                ->summarize([
                    Sum::make('Total')->scope(SummaryScope::Filtered),
                    Count::make('Rows')->scope(SummaryScope::Filtered),
                ]),
            BooleanColumn::make('is_priority')->sortable(),
            DateColumn::make('ordered_at')->sortable(),
            TextColumn::make('internal_secret')
                ->visible(static fn (Request $req): bool => (bool) data_get($req->user(), 'can_view_secret', false))
                ->component(
                    MaskedTextCell::make()
                        ->revealable(true)
                        ->exportUnmasked(static fn (Request $req): bool => (bool) data_get($req->user(), 'is_admin', false)),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->maskedColumnPolicy(MaskedColumnPolicy::AllowUnmaskedIfAuthorized)
                ->enforceViewerColumnVisibility(true)
                ->allowLiveDiff(true, maxDiffRows: 5000),
        );
    }
}

final class OmittedLiveColumnsTable extends AbstractTable
{
    public static bool $includeExtraColumns = true;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        $cols = [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];

        if (self::$includeExtraColumns) {
            $cols[] = TextColumn::make('notes');
            $cols[] = TextColumn::make('internal_secret')
                ->component(MaskedTextCell::make()->exportUnmasked(true));
        }

        return $cols;
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->maskedColumnPolicy(MaskedColumnPolicy::AllowUnmaskedIfAuthorized)
                ->enforceViewerColumnVisibility(true),
        );
    }
}
