<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportReasonConfig;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Governance\ExportValueRedactor;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Exports\XlsxWorkbookPlanner;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class XlsxGovernanceIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
    }

    protected function tearDown(): void
    {
        GovSlotsOrdersTable::$mode = ExecutionMode::Sync;
        GovParentKeyOrdersTable::$scenario = 'redacted_email_parent';
        GovChildRedactionOrdersTable::$mode = ExecutionMode::Sync;
        GovChildRedactionOrdersTable::$csvRejectOnlyRedactedColChild = false;
        GovCsvFallbackOrdersTable::$mode = ExecutionMode::Sync;
        GovCompositeChildOmitTable::$mode = ExecutionMode::Sync;
        GovNoGovMaskedChildOmitTable::$mode = ExecutionMode::Sync;
        GovCompositeChildRedactTable::$mode = ExecutionMode::Sync;
        GovMultiEmailPartialMaskTable::$mode = ExecutionMode::Sync;

        parent::tearDown();
    }

    public function test_xlsx_export_with_governance_redaction_and_slots_mode_redacts_slot_values_and_omits_non_allow_lookups(): void
    {
        $customer = Customer::create(['name' => 'Jane Doe', 'email' => 'jane.doe@secret.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-SLOT-1',
            'status' => 'pending',
            'internal_secret' => 'TOP-SECRET-999',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'ALPHA-SECRET', 'qty' => 1]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'BETA-SECRET', 'qty' => 2]);

        Route::table('/gov-slots-orders', GovSlotsOrdersTable::class)->name('gov.slots.orders');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        // Schema emits BOTH governance and FEAT-11 xlsx_layouts metadata.
        $schemaRes = $this->actingAs($user)->getJson('/gov-slots-orders')->assertOk();
        $schemaRes->assertJsonPath('schema.exports.governance.redaction_profile', 'analyst')
            ->assertJsonPath('schema.exports.governance.column_redactions.tags', 'partial_mask')
            ->assertJsonPath('schema.exports.governance.column_redactions.email', 'partial_mask')
            ->assertJsonPath('schema.exports.governance.column_redactions.internal_secret', 'omit')
            ->assertJsonPath('schema.exports.default_xlsx_layout', 'delimited')
            ->assertJsonPath('schema.exports.xlsx_layouts.0.key', 'delimited')
            ->assertJsonPath('schema.exports.xlsx_layouts.1.key', 'slots');

        // Requesting policy-omitted column fails validation with 422.
        $this->actingAs($user)->postJson('/gov-slots-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
            'columns' => ['order_number', 'internal_secret'],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Sync XLSX export in slots mode redacts each slot value and omits Ref_* sheets for non-Allow columns.
        $response = $this->actingAs($user)->postJson('/gov-slots-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
            'columns' => ['order_number', 'status', 'tags', 'email'],
        ])->assertOk();

        $sheets = $this->readSheetsFromBytes($response->streamedContent());

        $this->assertArrayHasKey('Ref_Status', $sheets);
        $this->assertArrayNotHasKey('Ref_Tags', $sheets);
        $this->assertArrayNotHasKey('Ref_Email', $sheets);
        $this->assertArrayNotHasKey('Ref_InternalSecret', $sheets);

        $primarySheet = $sheets['Gov Slots Orders'] ?? reset($sheets);
        $this->assertIsArray($primarySheet);
        $this->assertSame(
            ['Order #', 'Status', 'Tags [1]', 'Tags [2]', 'Tags [3]', 'Email'],
            $primarySheet[0] ?? null,
        );

        $row = $primarySheet[1] ?? [];
        $this->assertSame('ORD-SLOT-1', $row[0] ?? null);
        $this->assertSame('pending', $row[1] ?? null);
        $this->assertSame('A******ET', $row[2] ?? null);
        $this->assertSame('B******ET', $row[3] ?? null);
        $this->assertSame('', $row[4] ?? null);
        $this->assertSame('j***@s***.org', $row[5] ?? null);

        $serialized = json_encode($sheets, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ALPHA-SECRET', $serialized);
        $this->assertStringNotContainsString('BETA-SECRET', $serialized);
        $this->assertStringNotContainsString('jane.doe@secret.org', $serialized);
        $this->assertStringNotContainsString('TOP-SECRET-999', $serialized);

        // Queued parity preserves redaction + slots layout.
        GovSlotsOrdersTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $init = $this->actingAs($user)->postJson('/gov-slots-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
            'columns' => ['order_number', 'status', 'tags', 'email'],
        ])->assertStatus(202);

        $job = Queue::pushedJobs()[GenerateTableExportJob::class][0]['job'];
        $this->assertInstanceOf(GenerateTableExportJob::class, $job);
        $this->assertSame('slots', $job->xlsxLayout);

        /** @var GenerateTableExportJob $unserialized */
        $unserialized = unserialize(serialize($job));
        $this->app->call([$unserialized, 'handle']);

        $statusRes = $this->actingAs($user)->getJson((string) $init->json('status_url'))->assertOk();
        $statusRes->assertJsonPath('status', 'completed');

        $queuedBytes = $this->actingAs($user)->get((string) $statusRes->json('download_url'))->assertOk()->streamedContent();
        $queuedSheets = $this->readSheetsFromBytes($queuedBytes);

        $this->assertArrayHasKey('Ref_Status', $queuedSheets);
        $this->assertArrayNotHasKey('Ref_Tags', $queuedSheets);
        $queuedPrimary = reset($queuedSheets);
        $this->assertSame('A******ET', $queuedPrimary[1][2] ?? null);
        $this->assertSame('B******ET', $queuedPrimary[1][3] ?? null);
        $this->assertSame('j***@s***.org', $queuedPrimary[1][5] ?? null);
    }

    public function test_pending_approval_xlsx_export_preserves_xlsx_layout_across_approval_to_redacted_child_sheet_workbook(): void
    {
        $customer = Customer::create(['name' => 'John Doe', 'email' => 'john.doe@domain.com']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-APP-1',
            'status' => 'pending',
            'internal_secret' => 'SECRET-XYZ',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'WIDGET-1', 'qty' => 2]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'GADGET-9', 'qty' => 5]);

        Route::table('/gov-child-orders', GovChildSheetApprovalTable::class)->name('gov.child.orders');

        $requester = new GenericUser(['id' => 10, 'role' => 'analyst']);
        $approver = new GenericUser(['id' => 20, 'role' => 'approver']);

        Queue::fake();

        // Compute fingerprints to ensure xlsx_layout is folded in while null remains unchanged.
        $evaluator = $this->app->make(ExportGovernanceEvaluator::class);
        $table = new GovChildSheetApprovalTable;
        $state = new TableQueryState;
        $plan = $evaluator->resolveRedactionPlan(
            $table->columns(),
            ['order_number', 'email', 'status'],
            $table->export()->getGovernance(),
            Request::create('/gov-child-orders'),
        );
        $fpChild = $evaluator->computeFingerprint($table, null, 'xlsx', 'filtered', ['order_number', 'email', 'status'], $plan, $state, xlsxLayout: XlsxMultiSelectMode::ChildSheet);
        $fpDelim = $evaluator->computeFingerprint($table, null, 'xlsx', 'filtered', ['order_number', 'email', 'status'], $plan, $state, xlsxLayout: XlsxMultiSelectMode::Delimited);
        $this->assertNotSame($fpChild, $fpDelim);

        // 1. Requester requests XLSX export with child_sheet layout -> 202 pending_approval.
        $init = $this->actingAs($requester)->postJson('/gov-child-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'child_sheet',
            'reason_code' => 'audit',
            'columns' => ['order_number', 'email', 'status'],
        ])->assertStatus(202)
            ->assertJsonPath('mode', 'pending_approval')
            ->assertJsonPath('status', 'pending_approval')
            ->assertJsonPath('fingerprint', $fpChild);

        $exportId = (string) $init->json('export_id');
        $statusUrl = (string) $init->json('status_url');
        Queue::assertNothingPushed();

        $approvalRecord = $this->app->make(ExportApprovalManager::class)->store()->get($exportId);
        $this->assertNotNull($approvalRecord);
        $this->assertSame('child_sheet', $approvalRecord->envelope['xlsx_layout'] ?? null);

        // 2. Approver approves -> GenerateTableExportJob preserves both redactionPlan and xlsxLayout: 'child_sheet'.
        $this->actingAs($approver)->postJson("/gov-child-orders/export/{$exportId}/approve")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('approval.status', 'approved');

        Queue::assertPushed(GenerateTableExportJob::class, 1);
        $pushedJob = Queue::pushedJobs()[GenerateTableExportJob::class][0]['job'];
        $this->assertInstanceOf(GenerateTableExportJob::class, $pushedJob);
        $this->assertSame('child_sheet', $pushedJob->xlsxLayout);
        $this->assertNotNull($pushedJob->redactionPlan);

        /** @var GenerateTableExportJob $job */
        $job = unserialize(serialize($pushedJob));
        $this->app->call([$job, 'handle']);

        // 3. Owner downloads completed workbook and verifies Rel_* child sheet, omitted secret sheet, and DLP redaction.
        $ownerStatus = $this->actingAs($requester)->getJson($statusUrl)->assertOk();
        $ownerStatus->assertJsonPath('status', 'completed');

        $downloadUrl = (string) $ownerStatus->json('download_url');
        $xlsxBytes = $this->actingAs($requester)->get($downloadUrl)->assertOk()->streamedContent();
        $sheets = $this->readSheetsFromBytes($xlsxBytes);

        $this->assertArrayHasKey('Rel_OrderItems', $sheets);
        $this->assertArrayNotHasKey('Rel_SecretNotes', $sheets);
        $this->assertArrayHasKey('Ref_Status', $sheets);
        $this->assertArrayNotHasKey('Ref_Email', $sheets);

        $primarySheet = reset($sheets);
        $this->assertSame('ORD-APP-1', $primarySheet[1][0] ?? null);
        $this->assertSame('j***@d***.com', $primarySheet[1][1] ?? null);
        $this->assertSame('pending', $primarySheet[1][2] ?? null);

        $this->assertSame(['Order Number', 'SKU', 'Qty'], $sheets['Rel_OrderItems'][0] ?? null);
        $this->assertSame(['ORD-APP-1', 'WIDGET-1', '2'], $sheets['Rel_OrderItems'][1] ?? null);
        $this->assertSame(['ORD-APP-1', 'GADGET-9', '5'], $sheets['Rel_OrderItems'][2] ?? null);

        $serialized = json_encode($sheets, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('john.doe@domain.com', $serialized);
        $this->assertStringNotContainsString('SECRET-XYZ', $serialized);
    }

    public function test_parent_key_dlp_protection_redacts_or_suppresses_rel_and_matrix_sheets(): void
    {
        $customer = Customer::create(['name' => 'Alice Secret', 'email' => 'alice.parent@secret.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-PKEY-1',
            'status' => 'pending',
            'internal_secret' => 'PKEY-SECRET-9999',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-PK-1', 'qty' => 2]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-PK-2', 'qty' => 3]);

        Route::table('/gov-pkey-orders', GovParentKeyOrdersTable::class)->name('gov.pkey.orders');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        // 1. Permitted redacted parentKey (email -> PartialMask): works both when email is selected and when unselected.
        GovParentKeyOrdersTable::$scenario = 'redacted_email_parent';

        foreach ([['order_number', 'email', 'tags'], ['order_number', 'tags']] as $selectedCols) {
            $res = $this->actingAs($user)->postJson('/gov-pkey-orders/export', [
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => $selectedCols,
            ])->assertOk();

            $sheets = $this->readSheetsFromBytes($res->streamedContent());
            $this->assertArrayHasKey('Rel_OrderItems', $sheets);
            $this->assertArrayHasKey('Matrix_Tags', $sheets);
            $this->assertArrayHasKey('Ref_Toggle', $sheets);

            $this->assertSame('Email', $sheets['Rel_OrderItems'][0][0] ?? null);
            $this->assertSame('a***@s***.org', $sheets['Rel_OrderItems'][1][0] ?? null);
            $this->assertSame('Email', $sheets['Matrix_Tags'][0][0] ?? null);
            $this->assertSame('a***@s***.org', $sheets['Matrix_Tags'][1][0] ?? null);

            $serialized = json_encode($sheets, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('alice.parent@secret.org', $serialized);
        }

        // 2. Policy-omitted parentKey suppresses Rel_* and Matrix_* (falling back Matrix to Delimited without Ref_Toggle).
        GovParentKeyOrdersTable::$scenario = 'omitted_secret_parent';

        $omittedRes = $this->actingAs($user)->postJson('/gov-pkey-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'tags'],
        ])->assertOk();

        $omittedSheets = $this->readSheetsFromBytes($omittedRes->streamedContent());
        $this->assertArrayNotHasKey('Rel_OrderItems', $omittedSheets);
        $this->assertArrayNotHasKey('Matrix_Tags', $omittedSheets);
        $this->assertArrayNotHasKey('Ref_Toggle', $omittedSheets);
        $this->assertStringNotContainsString('PKEY-SECRET-9999', json_encode($omittedSheets, JSON_THROW_ON_ERROR));

        // 3. Unpermitted MaskedTextCell parentKey without governance ALSO suppresses Rel_* and Matrix_* (no Ref_Toggle).
        GovParentKeyOrdersTable::$scenario = 'unpermitted_masked_no_governance';

        $noGovRes = $this->actingAs($user)->postJson('/gov-pkey-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'tags'],
        ])->assertOk();

        $noGovSheets = $this->readSheetsFromBytes($noGovRes->streamedContent());
        $this->assertArrayNotHasKey('Rel_OrderItems', $noGovSheets);
        $this->assertArrayNotHasKey('Matrix_Tags', $noGovSheets);
        $this->assertArrayNotHasKey('Ref_Toggle', $noGovSheets);
        $this->assertStringNotContainsString('PKEY-SECRET-9999', json_encode($noGovSheets, JSON_THROW_ON_ERROR));

        // 4. Permitted MaskedTextCell parentKey (maskMaskedCells) unselected in columns masks parent key on Rel_* & Matrix_*.
        GovParentKeyOrdersTable::$scenario = 'permitted_masked_parent';

        $maskedParentRes = $this->actingAs($user)->postJson('/gov-pkey-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'tags'],
        ])->assertOk();

        $maskedParentSheets = $this->readSheetsFromBytes($maskedParentRes->streamedContent());
        $this->assertArrayHasKey('Rel_OrderItems', $maskedParentSheets);
        $this->assertArrayHasKey('Matrix_Tags', $maskedParentSheets);
        $this->assertSame('Internal Secret', $maskedParentSheets['Rel_OrderItems'][0][0] ?? null);
        $this->assertSame('••••••••9999', $maskedParentSheets['Rel_OrderItems'][1][0] ?? null);
        $this->assertSame('Internal Secret', $maskedParentSheets['Matrix_Tags'][0][0] ?? null);
        $this->assertSame('••••••••9999', $maskedParentSheets['Matrix_Tags'][1][0] ?? null);
        $this->assertStringNotContainsString('PKEY-SECRET-9999', json_encode($maskedParentSheets, JSON_THROW_ON_ERROR));

        // 5. Hidden redacted parentKey (visible: false) uses column/profile redaction when unselected.
        GovParentKeyOrdersTable::$scenario = 'hidden_redacted_parent';

        $hiddenParentRes = $this->actingAs($user)->postJson('/gov-pkey-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'tags'],
        ])->assertOk();

        $hiddenParentSheets = $this->readSheetsFromBytes($hiddenParentRes->streamedContent());
        $this->assertArrayHasKey('Rel_OrderItems', $hiddenParentSheets);
        $this->assertSame('a***@s***.org', $hiddenParentSheets['Rel_OrderItems'][1][0] ?? null);
        $this->assertStringNotContainsString('alice.parent@secret.org', json_encode($hiddenParentSheets, JSON_THROW_ON_ERROR));
    }

    public function test_companion_rel_sheets_column_child_sheets_and_ref_lookups_enforce_redaction_and_precedence(): void
    {
        $customer = Customer::create(['name' => 'Bob Builder', 'email' => 'bob.secret@corp.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-CHILD-1',
            'status' => 'pending',
            'notes' => 'PRIMARY-NOTE-PLAIN',
            'internal_secret' => 'CHILD-MASKED-7788',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-RAW-ALPHA', 'qty' => 4]);

        Route::table('/gov-child-redaction-orders', GovChildRedactionOrdersTable::class)->name('gov.child.redaction');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        config()->set('tabula.exports.governance.hash_salt', 'child-sheet-test-salt');

        $res = $this->actingAs($user)->postJson('/gov-child-redaction-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'notes', 'col_tags', 'col_sheet_secret'],
        ])->assertOk();

        $sheets = $this->readSheetsFromBytes($res->streamedContent());

        // Rel_OrderItems is emitted with omitted child column stripped.
        $this->assertArrayHasKey('Rel_OrderItems', $sheets);
        $this->assertSame(['Order #', 'SKU', 'Qty'], $sheets['Rel_OrderItems'][0] ?? null);
        // Precedence: items.sku (PartialMask) > sku (Hash) > items (StaticPlaceholder).
        // items.qty (Allow) overrides items (StaticPlaceholder).
        $this->assertSame('S******HA', $sheets['Rel_OrderItems'][1][1] ?? null);
        $this->assertSame('4', $sheets['Rel_OrderItems'][1][2] ?? null);

        // Rel_SheetRedacted has sheet-level StaticPlaceholder applied even though primary table has 'notes' ('allow'),
        // while sheet_redacted.masked_ref applies Mask and sheet_redacted.custom_ref applies custom Closure.
        $this->assertArrayHasKey('Rel_SheetRedacted', $sheets);
        $this->assertSame(['Order #', 'Qty', 'Notes', 'Masked', 'Custom'], $sheets['Rel_SheetRedacted'][0] ?? null);
        $this->assertSame('[REDACTED]', $sheets['Rel_SheetRedacted'][1][1] ?? null);
        $this->assertSame('[REDACTED]', $sheets['Rel_SheetRedacted'][1][2] ?? null);
        $this->assertSame('••••••••LPHA', $sheets['Rel_SheetRedacted'][1][3] ?? null);
        $this->assertSame('CUSTOM:SKU***', $sheets['Rel_SheetRedacted'][1][4] ?? null);
        $this->assertStringNotContainsString('CHILD-NOTE-RAW', json_encode($sheets, JSON_THROW_ON_ERROR));

        // All-omitted Rel_AllOmitted and unpermitted-MaskedTextCell single-column sheet are suppressed.
        $this->assertArrayNotHasKey('Rel_AllOmitted', $sheets);
        $this->assertArrayNotHasKey('Rel_MaskedAttrOnly', $sheets);

        // Simple-values sheet with Hash strategy hashes values and suppresses BOTH lookupSheet and $lookupByKey Ref_* fallback.
        $this->assertArrayHasKey('Rel_HashedValues', $sheets);
        $expectedHash = substr(hash_hmac('sha256', 'SKU-RAW-ALPHA', 'child-sheet-test-salt'), 0, 16);
        $this->assertSame($expectedHash, $sheets['Rel_HashedValues'][1][1] ?? null);
        $this->assertArrayNotHasKey('Ref_HashedValLookup', $sheets);
        $this->assertArrayNotHasKey('Ref_HashedValuesPrimary', $sheets);

        // Ref_* lookups gated strictly on Allow across sheetKey, attr, and sheetKey.attr:
        // - 'items' is StaticPlaceholder -> Ref_ItemsQty is suppressed even though items.qty is Allow.
        // - 'allowed_items' is Allow -> Ref_AllowedQty IS emitted, while Ref_AllowedSku ('sku' => Hash) and Ref_OrderSecret (belongsTo, 'order_secret' => PartialMask) are suppressed!
        $this->assertArrayNotHasKey('Ref_ChildSku', $sheets);
        $this->assertArrayNotHasKey('Ref_ItemsQty', $sheets);
        $this->assertArrayHasKey('Ref_AllowedQty', $sheets);
        $this->assertArrayNotHasKey('Ref_AllowedSku', $sheets);
        $this->assertArrayNotHasKey('Ref_OrderSecret', $sheets);
        $this->assertArrayNotHasKey('Ref_SheetRedactedQty', $sheets);
        $this->assertSame('C******88', $sheets['Rel_AllowedItems'][1][3] ?? null);

        // Verify ExportRunner::collectActiveChildSheets() parity for Column::exportChildSheet() & omitted sheets.
        $tableForCollect = new GovChildRedactionOrdersTable;
        $collectReq = Request::create('/gov-child-redaction-orders');
        $collectEvaluator = $this->app->make(ExportGovernanceEvaluator::class);
        $collectGov = $tableForCollect->export()->getGovernance();
        $collectPlan = $collectEvaluator->resolveRedactionPlan($tableForCollect->columns(), [], $collectGov, $collectReq);
        $activeKeys = array_map(
            static fn (XlsxChildSheet $s): string => $s->getKey(),
            ExportRunner::collectActiveChildSheets(
                $tableForCollect->export(),
                $tableForCollect->columns(),
                $collectReq,
                null,
                $collectPlan,
                $tableForCollect,
                $tableForCollect->resolveConfig(),
                $tableForCollect->columns(),
            ),
        );
        $this->assertNotContains('col_tags', $activeKeys);
        $this->assertNotContains('sheet_secret', $activeKeys);
        $this->assertNotContains('all_omitted', $activeKeys);
        $this->assertNotContains('masked_attr_only', $activeKeys);
        $this->assertContains('items', $activeKeys);

        // Queued XLSX parity preserves child sheet redaction and Ref_* suppression.
        GovChildRedactionOrdersTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedInit = $this->actingAs($user)->postJson('/gov-child-redaction-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'notes', 'col_tags', 'col_sheet_secret'],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedJob */
        $queuedJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedJob, 'handle']);

        $queuedStatus = $this->actingAs($user)->getJson((string) $queuedInit->json('status_url'))->assertOk();
        $queuedSheets = $this->readSheetsFromBytes(
            $this->actingAs($user)->get((string) $queuedStatus->json('download_url'))->assertOk()->streamedContent(),
        );
        $this->assertSame('S******HA', $queuedSheets['Rel_OrderItems'][1][1] ?? null);
        $this->assertSame('••••••••LPHA', $queuedSheets['Rel_SheetRedacted'][1][3] ?? null);
        $this->assertSame('CUSTOM:SKU***', $queuedSheets['Rel_SheetRedacted'][1][4] ?? null);
        $this->assertArrayNotHasKey('Ref_OrderSecret', $queuedSheets);
        $this->assertArrayHasKey('Ref_AllowedQty', $queuedSheets);
        $this->assertStringNotContainsString('SKU-RAW-ALPHA', json_encode($queuedSheets, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('CHILD-MASKED-7788', json_encode($queuedSheets, JSON_THROW_ON_ERROR));
        GovChildRedactionOrdersTable::$mode = ExecutionMode::Sync;

        // Column::exportChildSheet() with non-Allow strategy falls back to redacted Delimited mode (no Rel_ColTags / Rel_SheetSecret).
        $this->assertArrayNotHasKey('Rel_ColTags', $sheets);
        $this->assertArrayNotHasKey('Rel_SheetSecret', $sheets);
        $primarySheet = reset($sheets);
        $this->assertSame('S******HA', $primarySheet[1][2] ?? null);
        $this->assertSame('••••••••LPHA', $primarySheet[1][3] ?? null);

        // Raw child SKU never leaks anywhere in workbook.
        $serialized = json_encode($sheets, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SKU-RAW-ALPHA', $serialized);
        $this->assertStringNotContainsString('CHILD-MASKED-7788', $serialized);

        // CSV reject check skips redacted Column::exportChildSheet() instead of falsely rejecting.
        GovChildRedactionOrdersTable::$csvRejectOnlyRedactedColChild = true;
        $csvRes = $this->actingAs($user)->postJson('/gov-child-redaction-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_tags'],
        ])->assertOk();
        $this->assertStringContainsString('S******HA', $csvRes->streamedContent());
        $this->assertStringNotContainsString('SKU-RAW-ALPHA', $csvRes->streamedContent());
    }

    public function test_csv_delimited_fallback_respects_omitted_and_redacted_child_sheets_and_never_bypasses_resolve_columns(): void
    {
        $customer = Customer::create(['name' => 'Csv User', 'email' => 'csv.user@secret.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-CSV-FB-1',
            'status' => 'pending',
            'notes' => 'TABLE-NOTES-EXCLUDED',
            'internal_secret' => 'CSV-TOP-SECRET-4455',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'CSV-SKU-SECRET', 'qty' => 2]);

        Route::table('/gov-csv-fallback-orders', GovCsvFallbackOrdersTable::class)->name('gov.csv.fallback');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        $res = $this->actingAs($user)->postJson('/gov-csv-fallback-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            // Explicitly exclude 'notes' and never permit 'internal_secret'.
            'columns' => ['order_number'],
        ])->assertOk();

        $this->assertSame('delimited', $res->headers->get('X-Tabula-Export-Fallback'));
        $csv = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $lines = array_values(array_filter(explode("\n", trim($csv)), static fn (string $l): bool => $l !== ''));
        $headers = str_getcsv($lines[0]);
        $row = str_getcsv($lines[1]);

        // Allowed simple sheet ('allowed_tags') and permitted redacted simple sheets ('masked_tags', 'custom_tags') are present;
        // omitted sheet, omitted attribute, disallowed parentKey sheet, and colliding existing columns ('notes', 'internal_secret') are absent.
        $this->assertSame(['Order #', 'Allowed Tags', 'Masked Tags', 'Custom Tags'], $headers);
        $this->assertSame('ORD-CSV-FB-1', $row[0] ?? null);
        $this->assertSame('CSV-SKU-SECRET', $row[1] ?? null);
        $this->assertSame('C******ET', $row[2] ?? null);
        $this->assertSame('CSV-CUSTOM:CSV-SKU-SECRET', $row[3] ?? null);

        $this->assertStringNotContainsString('TABLE-NOTES-EXCLUDED', $csv);
        $this->assertStringNotContainsString('CSV-TOP-SECRET-4455', $csv);

        // Queued CSV parity preserves identical headers and redaction.
        GovCsvFallbackOrdersTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $init = $this->actingAs($user)->postJson('/gov-csv-fallback-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
        ])->assertStatus(202);
        $this->assertSame('delimited', $init->headers->get('X-Tabula-Export-Fallback'));

        /** @var GenerateTableExportJob $job */
        $job = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$job, 'handle']);

        $statusRes = $this->actingAs($user)->getJson((string) $init->json('status_url'))->assertOk();
        $queuedCsv = ltrim($this->actingAs($user)->get((string) $statusRes->json('download_url'))->assertOk()->streamedContent(), "\xEF\xBB\xBF");
        $queuedLines = array_values(array_filter(explode("\n", trim($queuedCsv)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(['Order #', 'Allowed Tags', 'Masked Tags', 'Custom Tags'], str_getcsv($queuedLines[0]));
        $this->assertSame(['ORD-CSV-FB-1', 'CSV-SKU-SECRET', 'C******ET', 'CSV-CUSTOM:CSV-SKU-SECRET'], str_getcsv($queuedLines[1]));
        $this->assertStringNotContainsString('TABLE-NOTES-EXCLUDED', $queuedCsv);
        $this->assertStringNotContainsString('CSV-TOP-SECRET-4455', $queuedCsv);
    }

    public function test_column_export_child_sheet_composite_omit_and_all_omitted_multi_column_omit_owning_primary_column_on_sheet1_and_csv(): void
    {
        $customer = Customer::create(['name' => 'Omit User', 'email' => 'omit.user@secret.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-OMIT-CHILD-1',
            'status' => 'pending',
            'internal_secret' => 'HIDDEN-MASKED-SECRET',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'OMIT-SKU-ALPHA', 'qty' => 2]);

        Route::table('/gov-composite-child-omit', GovCompositeChildOmitTable::class)->name('gov.composite.child.omit');
        Route::table('/gov-nogov-masked-child-omit', GovNoGovMaskedChildOmitTable::class)->name('gov.nogov.masked.child.omit');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        // 1. Schema propagates sheetKey.attr => Omit and all-omitted / unpermitted multi-column omit onto owning primary columns.
        $schemaRes = $this->actingAs($user)->getJson('/gov-composite-child-omit')->assertOk();
        $schemaRes->assertJsonPath('schema.exports.governance.column_redactions.col_omit_composite', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.col_multi_all_omit', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.col_multi_closure_partial_omit', 'omit');
        $this->assertNull($schemaRes->json('schema.exports.governance.column_redactions.col_multi_subset_omit'));

        // Explicit requests selecting any omitted owning Column::exportChildSheet() column fail validation with 422.
        foreach (['col_omit_composite', 'col_multi_all_omit', 'col_multi_closure_partial_omit'] as $blockedCol) {
            $this->actingAs($user)->postJson('/gov-composite-child-omit/export', [
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => ['order_number', $blockedCol],
            ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        }

        // 2. Implicit export (XLSX Sync & Queued) omits blocked primary columns on Sheet 1 & Rel_*; keeps subset-omitted Allow column.
        $xlsxRes = $this->actingAs($user)->postJson('/gov-composite-child-omit/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertOk();

        $sheets = $this->readSheetsFromBytes($xlsxRes->streamedContent());
        $primarySheet = reset($sheets);
        $this->assertSame(['Order #', 'Subset Omit'], $primarySheet[0] ?? null);
        $this->assertSame(['ORD-OMIT-CHILD-1', 'OMIT-SKU-ALPHA'], $primarySheet[1] ?? null);
        $this->assertArrayHasKey('Rel_SubsetOmit', $sheets);
        $this->assertSame(['Order #', 'Sku'], $sheets['Rel_SubsetOmit'][0] ?? null);
        $this->assertSame(['ORD-OMIT-CHILD-1', 'OMIT-SKU-ALPHA'], $sheets['Rel_SubsetOmit'][1] ?? null);
        $this->assertArrayNotHasKey('Rel_OmitSheet', $sheets);
        $this->assertArrayNotHasKey('Rel_MultiOmit', $sheets);
        $this->assertArrayNotHasKey('Rel_ClosureOmit', $sheets);
        $this->assertArrayNotHasKey('Ref_OmitComposite', $sheets);

        $serializedXlsx = json_encode($sheets, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('RAW-CLOSURE-DATA', $serializedXlsx);
        $this->assertStringNotContainsString('HIDDEN-MASKED-SECRET', $serializedXlsx);

        // Queued XLSX parity.
        GovCompositeChildOmitTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedXlsxInit = $this->actingAs($user)->postJson('/gov-composite-child-omit/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedXlsxJob */
        $queuedXlsxJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedXlsxJob, 'handle']);

        $queuedXlsxStatus = $this->actingAs($user)->getJson((string) $queuedXlsxInit->json('status_url'))->assertOk();
        $queuedSheets = $this->readSheetsFromBytes(
            $this->actingAs($user)->get((string) $queuedXlsxStatus->json('download_url'))->assertOk()->streamedContent(),
        );
        $queuedPrimary = reset($queuedSheets);
        $this->assertSame(['Order #', 'Subset Omit'], $queuedPrimary[0] ?? null);
        $this->assertArrayNotHasKey('Rel_OmitSheet', $queuedSheets);
        $this->assertStringNotContainsString('RAW-CLOSURE-DATA', json_encode($queuedSheets, JSON_THROW_ON_ERROR));
        GovCompositeChildOmitTable::$mode = ExecutionMode::Sync;

        // 3. CSV Sync & Queued omit blocked owning columns instead of falling back to unredacted Delimited!
        $csvRes = $this->actingAs($user)->postJson('/gov-composite-child-omit/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertOk();
        $csvText = ltrim($csvRes->streamedContent(), "\xEF\xBB\xBF");
        $csvLines = array_values(array_filter(explode("\n", trim($csvText)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(['Order #', 'Subset Omit'], str_getcsv($csvLines[0]));
        $this->assertSame(['ORD-OMIT-CHILD-1', 'OMIT-SKU-ALPHA'], str_getcsv($csvLines[1]));
        $this->assertStringNotContainsString('RAW-CLOSURE-DATA', $csvText);
        $this->assertStringNotContainsString('HIDDEN-MASKED-SECRET', $csvText);

        GovCompositeChildOmitTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedCsvInit = $this->actingAs($user)->postJson('/gov-composite-child-omit/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedCsvJob */
        $queuedCsvJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedCsvJob, 'handle']);

        $queuedCsvStatus = $this->actingAs($user)->getJson((string) $queuedCsvInit->json('status_url'))->assertOk();
        $queuedCsvText = ltrim(
            $this->actingAs($user)->get((string) $queuedCsvStatus->json('download_url'))->assertOk()->streamedContent(),
            "\xEF\xBB\xBF",
        );
        $queuedCsvLines = array_values(array_filter(explode("\n", trim($queuedCsvText)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(['Order #', 'Subset Omit'], str_getcsv($queuedCsvLines[0]));
        $this->assertStringNotContainsString('RAW-CLOSURE-DATA', $queuedCsvText);
        $this->assertStringNotContainsString('HIDDEN-MASKED-SECRET', $queuedCsvText);
        GovCompositeChildOmitTable::$mode = ExecutionMode::Sync;

        // 4. Without governance: unpermitted MaskedTextCell child columns STILL omit owning Column::exportChildSheet() across XLSX, CSV, and direct planExport().
        $this->actingAs($user)->postJson('/gov-nogov-masked-child-omit/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_masked_child'],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        $noGovXlsx = $this->actingAs($user)->postJson('/gov-nogov-masked-child-omit/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertOk();
        $noGovSheets = $this->readSheetsFromBytes($noGovXlsx->streamedContent());
        $noGovPrimary = reset($noGovSheets);
        $this->assertSame(['Order #'], $noGovPrimary[0] ?? null);
        $this->assertArrayNotHasKey('Rel_MaskedChild', $noGovSheets);
        $this->assertStringNotContainsString('HIDDEN-MASKED-SECRET', json_encode($noGovSheets, JSON_THROW_ON_ERROR));

        $noGovCsv = $this->actingAs($user)->postJson('/gov-nogov-masked-child-omit/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => [],
        ])->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Masked Child', $noGovCsv);
        $this->assertStringNotContainsString('HIDDEN-MASKED-SECRET', $noGovCsv);

        $noGovTable = new GovNoGovMaskedChildOmitTable;
        $noGovReq = Request::create('/gov-nogov-masked-child-omit');
        $noGovVisibleCols = array_values(array_filter(
            $noGovTable->columns(),
            static fn (Column $c): bool => $c->isVisible($noGovReq),
        ));
        $directPlan = XlsxWorkbookPlanner::planExport(
            table: $noGovTable,
            tableConfig: TableConfig::make(),
            exportConfig: $noGovTable->export(),
            exportColumns: $noGovVisibleCols,
            request: $noGovReq,
            format: 'xlsx',
            redactionPlan: null,
        );
        $this->assertSame(['order_number'], array_column($directPlan->getPrimaryEntries(), 'key'));
        $this->assertSame([], $directPlan->getChildSheetPlans());
    }

    public function test_column_export_child_sheet_composite_partial_mask_and_closure_fall_back_to_redacted_delimited_on_sheet1_and_csv(): void
    {
        $customer = Customer::create(['name' => 'Redact User', 'email' => 'redact.user@secret.org']);
        $order = Order::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-COMP-RED-1',
            'status' => 'pending',
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'ALPHA-SECRET', 'qty' => 1]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'BETA-SECRET', 'qty' => 2]);

        Route::table('/gov-composite-child-redact', GovCompositeChildRedactTable::class)->name('gov.composite.child.redact');

        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        // 1. Schema propagates sheetKey.attr strategies ('partial_mask' & 'static' for closures).
        $schemaRes = $this->actingAs($user)->getJson('/gov-composite-child-redact')->assertOk();
        $schemaRes->assertJsonPath('schema.exports.governance.column_redactions.col_partial', 'partial_mask')
            ->assertJsonPath('schema.exports.governance.column_redactions.col_closure', 'static')
            ->assertJsonPath('schema.exports.governance.column_redactions.col_multi_redact', 'partial_mask');

        // 2. Plan freezes ruleKeys cleanly without Closures and survives serialize/unserialize.
        $table = new GovCompositeChildRedactTable;
        $req = Request::create('/gov-composite-child-redact');
        $evaluator = $this->app->make(ExportGovernanceEvaluator::class);
        $plan = $evaluator->resolveRedactionPlan(
            $table->columns(),
            [],
            $table->export()->getGovernance(),
            $req,
            $table->columns(),
        );
        /** @var ExportRedactionPlan $unserializedPlan */
        $unserializedPlan = unserialize(serialize($plan));
        $this->assertSame('partial_sheet.sku', $unserializedPlan->ruleKeyFor('col_partial'));
        $this->assertSame('closure_sheet.sku', $unserializedPlan->ruleKeyFor('col_closure'));
        $this->assertSame('multi_redact.sku', $unserializedPlan->ruleKeyFor('col_multi_redact'));

        // collectActiveChildSheets() excludes all redacted Column::exportChildSheet() columns so csvChildSheetFallback('reject') does not trigger 422.
        $this->assertSame([], ExportRunner::collectActiveChildSheets(
            $table->export(),
            $table->columns(),
            $req,
            null,
            $unserializedPlan,
            $table,
            $table->resolveConfig(),
            $table->columns(),
        ));

        // 3. XLSX Sync & Queued fall back to redacted Delimited on Sheet 1, suppressing Rel_* and Ref_*.
        $xlsxRes = $this->actingAs($user)->postJson('/gov-composite-child-redact/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_partial', 'col_closure', 'col_multi_redact'],
        ])->assertOk();

        $sheets = $this->readSheetsFromBytes($xlsxRes->streamedContent());
        $this->assertArrayNotHasKey('Rel_PartialSheet', $sheets);
        $this->assertArrayNotHasKey('Rel_ClosureSheet', $sheets);
        $this->assertArrayNotHasKey('Rel_MultiRedact', $sheets);
        $this->assertArrayNotHasKey('Ref_ColPartial', $sheets);
        $this->assertArrayNotHasKey('Ref_ColClosure', $sheets);

        $primarySheet = reset($sheets);
        $this->assertSame(
            ['ORD-COMP-RED-1', 'A******ET, B******ET', 'SHEET-CLOSURE:ALPH, SHEET-CLOSURE:BETA', 'A******ET, B******ET'],
            $primarySheet[1] ?? null,
        );
        $serialized = json_encode($sheets, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ALPHA-SECRET', $serialized);
        $this->assertStringNotContainsString('BETA-SECRET', $serialized);

        // Queued XLSX parity.
        GovCompositeChildRedactTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedXlsxInit = $this->actingAs($user)->postJson('/gov-composite-child-redact/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_partial', 'col_closure', 'col_multi_redact'],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedXlsxJob */
        $queuedXlsxJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedXlsxJob, 'handle']);

        $queuedStatus = $this->actingAs($user)->getJson((string) $queuedXlsxInit->json('status_url'))->assertOk();
        $queuedSheets = $this->readSheetsFromBytes(
            $this->actingAs($user)->get((string) $queuedStatus->json('download_url'))->assertOk()->streamedContent(),
        );
        $queuedPrimary = reset($queuedSheets);
        $this->assertSame(
            ['ORD-COMP-RED-1', 'A******ET, B******ET', 'SHEET-CLOSURE:ALPH, SHEET-CLOSURE:BETA', 'A******ET, B******ET'],
            $queuedPrimary[1] ?? null,
        );
        $this->assertStringNotContainsString('ALPHA-SECRET', json_encode($queuedSheets, JSON_THROW_ON_ERROR));
        GovCompositeChildRedactTable::$mode = ExecutionMode::Sync;

        // 4. CSV Sync & Queued succeed (no false 422 from csvChildSheetFallback('reject')) and emit identical redacted values.
        $csvText = ltrim($this->actingAs($user)->postJson('/gov-composite-child-redact/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_partial', 'col_closure', 'col_multi_redact'],
        ])->assertOk()->streamedContent(), "\xEF\xBB\xBF");
        $csvLines = array_values(array_filter(explode("\n", trim($csvText)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(
            ['ORD-COMP-RED-1', 'A******ET, B******ET', 'SHEET-CLOSURE:ALPH, SHEET-CLOSURE:BETA', 'A******ET, B******ET'],
            str_getcsv($csvLines[1]),
        );
        $this->assertStringNotContainsString('ALPHA-SECRET', $csvText);
        $this->assertStringNotContainsString('BETA-SECRET', $csvText);

        GovCompositeChildRedactTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedCsvInit = $this->actingAs($user)->postJson('/gov-composite-child-redact/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'col_partial', 'col_closure', 'col_multi_redact'],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedCsvJob */
        $queuedCsvJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedCsvJob, 'handle']);

        $queuedCsvStatus = $this->actingAs($user)->getJson((string) $queuedCsvInit->json('status_url'))->assertOk();
        $queuedCsvText = ltrim(
            $this->actingAs($user)->get((string) $queuedCsvStatus->json('download_url'))->assertOk()->streamedContent(),
            "\xEF\xBB\xBF",
        );
        $queuedCsvLines = array_values(array_filter(explode("\n", trim($queuedCsvText)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(
            ['ORD-COMP-RED-1', 'A******ET, B******ET', 'SHEET-CLOSURE:ALPH, SHEET-CLOSURE:BETA', 'A******ET, B******ET'],
            str_getcsv($queuedCsvLines[1]),
        );
        $this->assertStringNotContainsString('ALPHA-SECRET', $queuedCsvText);
        $this->assertStringNotContainsString('BETA-SECRET', $queuedCsvText);
    }

    public function test_partial_mask_redacts_every_email_across_multi_value_columns_delimited_csv_slots_and_multi_at_strings(): void
    {
        // 1. Direct ExportValueRedactor::partialMaskValue() hardening checks.
        $dummyPlan = new ExportRedactionPlan;
        $dummyCol = Column::make('emails');
        $dummyReq = Request::create('/');

        $this->assertSame(
            'a***@a***.org, b***@v***.com',
            ExportValueRedactor::apply('alice@alpha.org, bob.secret@victim.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'a***@a***.org;b***@v***.com',
            ExportValueRedactor::apply('alice@alpha.org;bob.secret@victim.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'f***@b***@v***.com',
            ExportValueRedactor::apply('foo@bar@victim.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'a***@@v***.com',
            ExportValueRedactor::apply('alice@@victim.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'a***@s***.***.***.com',
            ExportValueRedactor::apply('alice@sub.internal.victim.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'a***@a***.org, S******AL',
            ExportValueRedactor::apply('alice@alpha.org, SECRET_VAL', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'a***@a***.o***',
            ExportValueRedactor::apply('alice@alpha.org/SECRET', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );
        $this->assertSame(
            'j***@d***.com',
            ExportValueRedactor::apply('john.doe@domain.com', RedactionStrategy::PartialMask->value, null, $dummyCol, $dummyReq, $dummyPlan),
        );

        // 2. End-to-end table exports across Delimited XLSX, Slots XLSX, and CSV (Sync & Queued).
        $order = Order::create([
            'order_number' => 'ORD-MULTI-EMAIL-1',
            'status' => 'pending',
            'notes' => 'alice@alpha.org, bob.secret@victim.com; foo@bar@victim.com',
            'metadata' => ['emails' => ['alice@alpha.org', 'bob.secret@victim.com']],
        ]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'alice@alpha.org', 'qty' => 1]);
        OrderItem::create(['order_id' => $order->id, 'sku' => 'bob.secret@victim.com', 'qty' => 1]);

        Route::table('/gov-multi-email-mask', GovMultiEmailPartialMaskTable::class)->name('gov.multi.email.mask');
        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        $assertNoLeaks = function (string $payload): void {
            $this->assertStringNotContainsString('alice@alpha.org', $payload);
            $this->assertStringNotContainsString('bob.secret@victim.com', $payload);
            $this->assertStringNotContainsString('alpha.org', $payload);
            $this->assertStringNotContainsString('victim.com', $payload);
            $this->assertStringNotContainsString('bob.secret', $payload);
            $this->assertStringNotContainsString('foo@bar', $payload);
        };

        // Delimited XLSX (Sync).
        $xlsxDelimRes = $this->actingAs($user)->postJson('/gov-multi-email-mask/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'delimited',
            'columns' => ['order_number', 'tag_emails', 'select_emails', 'wildcard_emails', 'child_col_emails', 'single_str_emails'],
        ])->assertOk();

        $delimSheets = $this->readSheetsFromBytes($xlsxDelimRes->streamedContent());
        $delimPrimary = reset($delimSheets);
        $this->assertSame(
            [
                'ORD-MULTI-EMAIL-1',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com; f***@b***@v***.com',
            ],
            $delimPrimary[1] ?? null,
        );
        $assertNoLeaks(json_encode($delimSheets, JSON_THROW_ON_ERROR));

        // Slots XLSX (Sync).
        $xlsxSlotsRes = $this->actingAs($user)->postJson('/gov-multi-email-mask/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
            'columns' => ['order_number', 'tag_emails', 'select_emails'],
        ])->assertOk();

        $slotsSheets = $this->readSheetsFromBytes($xlsxSlotsRes->streamedContent());
        $slotsPrimary = reset($slotsSheets);
        $this->assertSame(
            ['ORD-MULTI-EMAIL-1', 'a***@a***.org', 'b***@v***.com', 'a***@a***.org', 'b***@v***.com', ''],
            $slotsPrimary[1] ?? null,
        );
        $assertNoLeaks(json_encode($slotsSheets, JSON_THROW_ON_ERROR));

        // CSV (Sync & Queued, including synthetic CSV child-sheet column 'synth_emails').
        $csvText = ltrim($this->actingAs($user)->postJson('/gov-multi-email-mask/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'xlsx_layout' => 'delimited',
            'columns' => ['order_number', 'tag_emails', 'select_emails', 'wildcard_emails', 'child_col_emails', 'single_str_emails'],
        ])->assertOk()->streamedContent(), "\xEF\xBB\xBF");

        $csvLines = array_values(array_filter(explode("\n", trim($csvText)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(
            ['Order #', 'Tag Emails', 'Select Emails', 'Wildcard Emails', 'Child Emails', 'String Emails', 'Synth Emails'],
            str_getcsv($csvLines[0]),
        );
        $this->assertSame(
            [
                'ORD-MULTI-EMAIL-1',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com',
                'a***@a***.org, b***@v***.com; f***@b***@v***.com',
                'a***@a***.org, b***@v***.com',
            ],
            str_getcsv($csvLines[1]),
        );
        $assertNoLeaks($csvText);

        GovMultiEmailPartialMaskTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedInit = $this->actingAs($user)->postJson('/gov-multi-email-mask/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'xlsx_layout' => 'delimited',
            'columns' => ['order_number', 'tag_emails', 'select_emails', 'wildcard_emails', 'child_col_emails', 'single_str_emails'],
        ])->assertStatus(202);

        /** @var GenerateTableExportJob $queuedJob */
        $queuedJob = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
        $this->app->call([$queuedJob, 'handle']);

        $queuedStatus = $this->actingAs($user)->getJson((string) $queuedInit->json('status_url'))->assertOk();
        $queuedCsv = ltrim(
            $this->actingAs($user)->get((string) $queuedStatus->json('download_url'))->assertOk()->streamedContent(),
            "\xEF\xBB\xBF",
        );
        $queuedLines = array_values(array_filter(explode("\n", trim($queuedCsv)), static fn (string $l): bool => $l !== ''));
        $this->assertSame(str_getcsv($csvLines[1]), str_getcsv($queuedLines[1]));
        $assertNoLeaks($queuedCsv);
    }

    /**
     * @return array<string, list<list<string>>>
     */
    private function readSheetsFromBytes(string $bytes): array
    {
        $path = sys_get_temp_dir().'/tabula_gov_xlsx_'.uniqid('', true).'.xlsx';
        file_put_contents($path, $bytes);

        try {
            $reader = new Reader;
            $reader->open($path);
            $result = [];

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $rows = [];

                    foreach ($sheet->getRowIterator() as $row) {
                        $rows[] = array_map(
                            static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                            $row->toArray(),
                        );
                    }

                    $result[$sheet->getName()] = $rows;
                }
            } finally {
                $reader->close();
            }

            return $result;
        } finally {
            @unlink($path);
        }
    }
}

final class GovSlotsOrdersTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_slots_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('status', 'Status')
                ->component(SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid'])),
            TextColumn::make('tags', 'Tags')
                ->attribute('items.*.sku')
                ->component(TagListCell::make())
                ->exportSlots(minSlots: 3, maxSlots: 5, autoExpand: true)
                ->sensitive('internal')
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('email', 'Email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::PartialMask),
            Column::make('internal_secret', 'Internal Secret')
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::Slots])
            ->lookupSheet(XlsxLookupSheet::make('tags', 'Ref_Tags', ['ALPHA-SECRET', 'BETA-SECRET']))
            ->lookupSheet(XlsxLookupSheet::make('email', 'Ref_Email', ['jane.doe@secret.org']))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('tags', RedactionStrategy::PartialMask)
                            ->column('email', RedactionStrategy::PartialMask)
                            ->column('internal_secret', RedactionStrategy::Omit),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['xlsx'])
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('tags')
                    ->slots(minSlots: 3, maxSlots: 5)
                    ->lookupOptions(['ALPHA-SECRET', 'BETA-SECRET'], 'Ref_Tags'),
            ]);
    }
}

final class GovChildSheetApprovalTable extends AbstractTable
{
    public function name(): string
    {
        return 'gov_child_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('email', 'Email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->sensitive('pii'),
            Column::make('status', 'Status')
                ->component(SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid'])),
            TextColumn::make('secret_notes', 'Secret Notes')
                ->value(static fn (Order $o): ?string => $o->internal_secret)
                ->sensitive('secret'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::ChildSheet])
            ->lookupSheet(XlsxLookupSheet::make('email', 'Ref_Email', ['john.doe@domain.com']))
            ->childSheet(
                XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
                    ->parentKey('order_number', 'Order Number')
                    ->exportQuery(static fn (Builder $q) => $q->orderBy('id'))
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU'),
                        XlsxChildColumn::make('qty', 'Qty'),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('secret_notes', 'items', 'Rel_SecretNotes')
                    ->parentKey('order_number', 'Order Number')
                    ->columns([
                        XlsxChildColumn::make('sku', 'Secret SKU'),
                    ]),
            )
            ->governance(
                ExportGovernanceConfig::make()
                    ->reason(ExportReasonConfig::make()->presets(['audit' => 'Audit']))
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->defaultForSensitive(RedactionStrategy::PartialMask)
                            ->column('secret_notes', RedactionStrategy::Omit),
                    ])
                    ->resolveRedactionProfile('analyst')
                    ->approval(
                        ExportApprovalConfig::make()
                            ->whenSensitiveColumns(true)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                            ->disallowSelfApproval(true),
                    ),
            );
    }
}

final class GovParentKeyOrdersTable extends AbstractTable
{
    public static string $scenario = 'redacted_email_parent';

    public function name(): string
    {
        return 'gov_pkey_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('email', 'Email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->visible(self::$scenario !== 'hidden_redacted_parent')
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::PartialMask),
            Column::make('internal_secret', 'Internal Secret')
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
            TextColumn::make('tags', 'Tags')
                ->attribute('items.*.sku')
                ->component(TagListCell::make())
                ->exportMatrix(
                    sheetName: 'Matrix_Tags',
                    parentKeyColumn: match (self::$scenario) {
                        'redacted_email_parent', 'hidden_redacted_parent' => 'email',
                        default => 'internal_secret',
                    },
                ),
        ];
    }

    public function export(): ?ExportConfig
    {
        $parentKey = match (self::$scenario) {
            'redacted_email_parent', 'hidden_redacted_parent' => 'email',
            default => 'internal_secret',
        };

        $config = ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Matrix)
            ->lookupSheet(XlsxLookupSheet::make('tags', 'Ref_Tags', ['SKU-PK-1', 'SKU-PK-2']))
            ->childSheet(
                XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
                    ->parentKey($parentKey)
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU'),
                        XlsxChildColumn::make('qty', 'Qty'),
                    ]),
            );

        if (self::$scenario === 'unpermitted_masked_no_governance') {
            return $config->withoutGovernance();
        }

        $profile = ExportRedactionProfile::make('analyst')
            ->label('Analyst')
            ->column('email', RedactionStrategy::PartialMask);

        if (self::$scenario === 'permitted_masked_parent') {
            $profile->maskMaskedCells();
        } else {
            $profile->column('internal_secret', RedactionStrategy::Omit);
        }

        return $config->governance(
            ExportGovernanceConfig::make()
                ->redactionProfiles([$profile])
                ->resolveRedactionProfile('analyst'),
        );
    }
}

final class GovChildRedactionOrdersTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public static bool $csvRejectOnlyRedactedColChild = false;

    public function name(): string
    {
        return 'gov_child_redaction_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('internal_secret', 'Internal Secret')
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
            TextColumn::make('col_tags', 'Column Tags')
                ->attribute('items.*.sku')
                ->exportChildSheet('col_tags', 'sku')
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('col_sheet_secret', 'Column Sheet Secret')
                ->attribute('items.*.sku')
                ->exportChildSheet(XlsxChildSheet::fromValues('sheet_secret', 'items', 'sku', 'Rel_SheetSecret')),
        ];
    }

    public function export(): ?ExportConfig
    {
        $config = ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->csvChildSheetFallback('reject')
            ->lookupSheet(XlsxLookupSheet::make('hashed_values', 'Ref_HashedValuesPrimary', ['SKU-RAW-ALPHA']))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('col_tags', RedactionStrategy::PartialMask)
                            ->column('sheet_secret', RedactionStrategy::Mask)
                            ->column('items', RedactionStrategy::StaticPlaceholder)
                            ->column('sku', RedactionStrategy::Hash)
                            ->column('items.sku', RedactionStrategy::PartialMask)
                            ->column('items.qty', RedactionStrategy::Allow)
                            ->column('items.secret_omit', RedactionStrategy::Omit)
                            ->column('sheet_redacted', RedactionStrategy::StaticPlaceholder)
                            ->column('sheet_redacted.masked_ref', RedactionStrategy::Mask)
                            ->column('sheet_redacted.custom_ref', static fn (mixed $v): string => 'CUSTOM:'.substr((string) $v, 0, 3).'***')
                            ->column('order_secret', RedactionStrategy::PartialMask)
                            ->column('all_omitted.a', RedactionStrategy::Omit)
                            ->column('hashed_values', RedactionStrategy::Hash),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );

        if (self::$csvRejectOnlyRedactedColChild) {
            return $config;
        }

        return $config
            ->childSheet(
                XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
                    ->parentKey('order_number', 'Order #')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')
                            ->lookupOptions(['SKU-RAW-ALPHA'], 'Ref_ChildSku'),
                        XlsxChildColumn::make('qty', 'Qty')
                            ->lookupOptions([1, 2, 4], 'Ref_ItemsQty'),
                        XlsxChildColumn::make('secret_omit', 'Omitted Col')
                            ->exportFormat(static fn (): string => 'SHOULD-NOT-APPEAR'),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('allowed_items', 'items', 'Rel_AllowedItems')
                    ->parentKey('order_number', 'Order #')
                    ->columns([
                        XlsxChildColumn::make('sku', 'SKU')
                            ->lookupOptions(['SKU-RAW-ALPHA'], 'Ref_AllowedSku'),
                        XlsxChildColumn::make('qty', 'Qty')
                            ->lookupOptions([1, 2, 4], 'Ref_AllowedQty'),
                        XlsxChildColumn::make('order_secret', 'Order Secret')
                            ->belongsTo(Order::class, 'internal_secret', 'order_id'),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('sheet_redacted', 'items', 'Rel_SheetRedacted')
                    ->parentKey('order_number', 'Order #')
                    ->columns([
                        XlsxChildColumn::make('qty', 'Qty')
                            ->lookupOptions([1, 2, 4], 'Ref_SheetRedactedQty'),
                        XlsxChildColumn::make('notes', 'Notes')
                            ->exportFormat(static fn (): string => 'CHILD-NOTE-RAW'),
                        XlsxChildColumn::make('masked_ref', 'Masked')
                            ->exportFormat(static fn (mixed $v, mixed $child): string => (string) $child->sku),
                        XlsxChildColumn::make('custom_ref', 'Custom')
                            ->exportFormat(static fn (mixed $v, mixed $child): string => (string) $child->sku),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('all_omitted', 'items', 'Rel_AllOmitted')
                    ->parentKey('order_number', 'Order #')
                    ->columns([
                        XlsxChildColumn::make('a', 'A'),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('masked_attr_only', 'items', 'Rel_MaskedAttrOnly')
                    ->parentKey('order_number', 'Order #')
                    ->columns([
                        XlsxChildColumn::make('internal_secret', 'Secret'),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::fromValues(
                    'hashed_values',
                    'items',
                    'sku',
                    'Rel_HashedValues',
                    XlsxLookupSheet::make('sku', 'Ref_HashedValLookup', ['SKU-RAW-ALPHA']),
                )->parentKey('order_number', 'Order #'),
            );
    }
}

final class GovCsvFallbackOrdersTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_csv_fallback_orders';
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer', 'items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('notes', 'Notes'),
            Column::make('internal_secret', 'Internal Secret')
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->csvChildSheetFallback('delimited')
            ->childSheet(XlsxChildSheet::fromValues('allowed_tags', 'items', 'sku')->label('Allowed Tags'))
            ->childSheet(XlsxChildSheet::fromValues('omitted_tags', 'items', 'sku')->label('Omitted Tags'))
            ->childSheet(XlsxChildSheet::fromValues('omitted_attr_tags', 'items', 'secret_sku')->label('Omitted Attr Tags'))
            ->childSheet(XlsxChildSheet::fromValues('bad_parent_tags', 'items', 'sku')->parentKey('internal_secret')->label('Bad Parent Tags'))
            ->childSheet(XlsxChildSheet::fromValues('internal_secret', 'items', 'sku')->label('Internal Secret'))
            ->childSheet(XlsxChildSheet::fromValues('notes', 'items', 'sku')->label('Notes'))
            ->childSheet(XlsxChildSheet::fromValues('masked_tags', 'items', 'sku')->label('Masked Tags'))
            ->childSheet(XlsxChildSheet::fromValues('custom_tags', 'items', 'sku')->label('Custom Tags'))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('omitted_tags', RedactionStrategy::Omit)
                            ->column('omitted_attr_tags.secret_sku', RedactionStrategy::Omit)
                            ->column('masked_tags', RedactionStrategy::PartialMask)
                            ->column('custom_tags.sku', static fn (mixed $v): string => 'CSV-CUSTOM:'.$v),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );
    }
}

final class GovCompositeChildOmitTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_composite_child_omit';
    }

    public function query(): Builder
    {
        return Order::query()->with(['items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('hidden_masked', 'Hidden Masked')
                ->visible(false)
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
            TextColumn::make('col_omit_composite', 'Omit Composite')
                ->attribute('items.*.sku')
                ->exportChildSheet(XlsxChildSheet::fromValues('omit_sheet', 'items', 'sku', 'Rel_OmitSheet')),
            TextColumn::make('col_multi_all_omit', 'Multi All Omit')
                ->attribute('items.*.sku')
                ->exportChildSheet(
                    XlsxChildSheet::make('multi_omit', 'items', 'Rel_MultiOmit')
                        ->parentKey('order_number', 'Order #')
                        ->columns([
                            XlsxChildColumn::make('a', 'A'),
                            XlsxChildColumn::make('hidden_masked', 'Hidden Masked'),
                        ]),
                ),
            TextColumn::make('col_multi_closure_partial_omit', 'Closure Partial Omit')
                ->value(static fn (): string => 'RAW-CLOSURE-DATA')
                ->exportChildSheet(
                    XlsxChildSheet::make('closure_omit', 'items', 'Rel_ClosureOmit')
                        ->parentKey('order_number', 'Order #')
                        ->columns([
                            XlsxChildColumn::make('sku', 'Sku'),
                            XlsxChildColumn::make('secret_col', 'Secret Col'),
                        ]),
                ),
            TextColumn::make('col_multi_subset_omit', 'Subset Omit')
                ->attribute('items.*.sku')
                ->exportChildSheet(
                    XlsxChildSheet::make('subset_omit', 'items', 'Rel_SubsetOmit')
                        ->parentKey('order_number', 'Order #')
                        ->columns([
                            XlsxChildColumn::make('sku', 'Sku'),
                            XlsxChildColumn::make('secret_col', 'Secret Col'),
                        ]),
                ),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->lookupSheet(XlsxLookupSheet::make('col_omit_composite', 'Ref_OmitComposite', ['OMIT-SKU-ALPHA']))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('omit_sheet.sku', RedactionStrategy::Omit)
                            ->column('multi_omit.a', RedactionStrategy::Omit)
                            ->column('closure_omit.secret_col', RedactionStrategy::Omit)
                            ->column('subset_omit.secret_col', RedactionStrategy::Omit),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );
    }
}

final class GovNoGovMaskedChildOmitTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_nogov_masked_child_omit';
    }

    public function query(): Builder
    {
        return Order::query()->with(['items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            Column::make('hidden_masked', 'Hidden Masked')
                ->visible(false)
                ->component(MaskedTextCell::make())
                ->sensitive('secret'),
            TextColumn::make('col_masked_child', 'Masked Child')
                ->attribute('items.*.sku')
                ->exportChildSheet(
                    XlsxChildSheet::make('masked_child', 'items', 'Rel_MaskedChild')
                        ->parentKey('order_number', 'Order #')
                        ->columns([
                            XlsxChildColumn::make('hidden_masked', 'Hidden Masked'),
                        ]),
                ),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->withoutGovernance();
    }
}

final class GovCompositeChildRedactTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_composite_child_redact';
    }

    public function query(): Builder
    {
        return Order::query()->with(['items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('col_partial', 'Col Partial')
                ->attribute('items.*.sku')
                ->exportChildSheet(XlsxChildSheet::fromValues('partial_sheet', 'items', 'sku', 'Rel_PartialSheet')),
            TextColumn::make('col_closure', 'Col Closure')
                ->attribute('items.*.sku')
                ->exportChildSheet(XlsxChildSheet::fromValues('closure_sheet', 'items', 'sku', 'Rel_ClosureSheet'))
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('col_multi_redact', 'Col Multi Redact')
                ->value(static fn (Order $o): string => $o->items->pluck('sku')->implode(', '))
                ->exportChildSheet(
                    XlsxChildSheet::make('multi_redact', 'items', 'Rel_MultiRedact')
                        ->parentKey('order_number', 'Order #')
                        ->columns([
                            XlsxChildColumn::make('sku', 'Sku'),
                            XlsxChildColumn::make('qty', 'Qty'),
                        ]),
                ),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->csvChildSheetFallback('reject')
            ->lookupSheet(XlsxLookupSheet::make('col_partial', 'Ref_ColPartial', ['ALPHA-SECRET']))
            ->lookupSheet(XlsxLookupSheet::make('col_closure', 'Ref_ColClosure', ['ALPHA-SECRET']))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('partial_sheet.sku', RedactionStrategy::PartialMask)
                            ->column('closure_sheet.sku', static fn (mixed $v): string => 'SHEET-CLOSURE:'.substr((string) $v, 0, 4))
                            ->column('multi_redact.sku', RedactionStrategy::PartialMask),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );
    }
}

final class GovMultiEmailPartialMaskTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function name(): string
    {
        return 'gov_multi_email_mask';
    }

    public function query(): Builder
    {
        return Order::query()->with(['items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('tag_emails', 'Tag Emails')
                ->attribute('items.*.sku')
                ->component(TagListCell::make())
                ->exportSlots(minSlots: 2, maxSlots: 4)
                ->exportRedaction(RedactionStrategy::PartialMask),
            Column::make('select_emails', 'Select Emails')
                ->jsonPath('metadata->emails')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->options([
                            'alice@alpha.org' => 'Alice',
                            'bob.secret@victim.com' => 'Bob',
                        ]),
                )
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('wildcard_emails', 'Wildcard Emails')
                ->attribute('items.*.sku')
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('child_col_emails', 'Child Emails')
                ->attribute('items.*.sku')
                ->exportChildSheet('child_emails', 'sku')
                ->exportRedaction(RedactionStrategy::PartialMask),
            TextColumn::make('single_str_emails', 'String Emails')
                ->value(static fn (Order $o): string => (string) $o->notes)
                ->exportRedaction(RedactionStrategy::PartialMask),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$mode)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::Slots])
            ->csvChildSheetFallback('delimited')
            ->childSheet(XlsxChildSheet::fromValues('synth_emails', 'items', 'sku')->label('Synth Emails'))
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->label('Analyst')
                            ->column('synth_emails', RedactionStrategy::PartialMask),
                    ])
                    ->resolveRedactionProfile('analyst'),
            );
    }
}
