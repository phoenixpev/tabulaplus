<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Actions\DryRun\DryRunMessage;
use Tabula\Actions\DryRun\DryRunResult;
use Tabula\Actions\DryRun\DryRunSkippedReason;
use Tabula\Actions\DryRun\DryRunTokenCodec;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\HeaderAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RowAction;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\InvalidDryRunTokenException;
use Tabula\Security\PolicyResolver;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class DryRunTokenCodecTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_token_roundtrip_aad_binding_tampering_rotation_and_expiry(): void
    {
        $keyOne = 'base64:'.base64_encode(random_bytes(32));
        $keyTwo = 'base64:'.base64_encode(random_bytes(32));

        CarbonImmutable::setTestNow('2026-12-08 12:00:00');

        $codec = new DryRunTokenCodec($keyOne);
        $token = $codec->encode(
            actorId: 'user:42',
            tenantScope: 'tenant:9',
            tableName: 'orders',
            routeScope: '{"team":"acme"}',
            actionKey: 'refund',
            eligibleCount: 125,
            selectionHash: 'sel_abc',
            inputHash: 'inp_def',
            stateHash: 'st_ghi',
            canExecute: true,
            isSampled: false,
            evaluationMode: 'row_scan_exact',
            ttlSeconds: 300,
        );

        $this->assertStringStartsWith('tb_dr_', $token);

        $decoded = $codec->decode(
            token: $token,
            actorId: 'user:42',
            tenantScope: 'tenant:9',
            tableName: 'orders',
            routeScope: '{"team":"acme"}',
            actionKey: 'refund',
        );

        $this->assertSame(1, $decoded['v']);
        $this->assertSame(125, $decoded['eligible_count']);
        $this->assertSame('sel_abc', $decoded['selection_hash']);
        $this->assertSame('inp_def', $decoded['input_hash']);
        $this->assertSame('st_ghi', $decoded['state_hash']);
        $this->assertTrue($decoded['can_execute']);
        $this->assertFalse($decoded['is_sampled']);
        $this->assertSame('row_scan_exact', $decoded['evaluation_mode']);
        $this->assertSame($decoded['iat'] + 300, $decoded['exp']);

        // Key rotation fallback via previousKeys.
        $rotatedCodec = new DryRunTokenCodec($keyTwo, [$keyOne]);
        $this->assertSame(125, $rotatedCodec->decode($token, 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund')['eligible_count']);

        // Cross-actor, cross-tenant, cross-table, cross-route-scope, cross-action replays fail with 403 invalid_impact_token.
        $mismatches = [
            ['user:99', 'tenant:9', 'orders', '{"team":"acme"}', 'refund'],
            ['user:42', 'tenant:10', 'orders', '{"team":"acme"}', 'refund'],
            ['user:42', 'tenant:9', 'invoices', '{"team":"acme"}', 'refund'],
            ['user:42', 'tenant:9', 'orders', '{"team":"beta"}', 'refund'],
            ['user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'archive'],
        ];

        foreach ($mismatches as [$actor, $tenant, $table, $routeScope, $action]) {
            try {
                $codec->decode($token, $actor, $tenant, $table, $routeScope, $action);
                $this->fail('Expected AAD mismatch to fail.');
            } catch (InvalidDryRunTokenException $e) {
                $this->assertSame(403, $e->httpStatus);
                $this->assertSame('invalid_impact_token', $e->errorCode);
            }
        }

        // Tampered token fails with 403 invalid_impact_token.
        $tampered = substr($token, 0, -2).(str_ends_with($token, 'AA') ? 'BB' : 'AA');

        try {
            $codec->decode($tampered, 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund');
            $this->fail('Expected tampered token to fail.');
        } catch (InvalidDryRunTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_impact_token', $e->errorCode);
        }

        // Malformed prefix fails with 403 invalid_impact_token.
        try {
            $codec->decode('tb1_wrong', 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund');
            $this->fail('Expected malformed token prefix to fail.');
        } catch (InvalidDryRunTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_impact_token', $e->errorCode);
        }

        // Expiry checked via CarbonImmutable::now('UTC')->getTimestamp().
        CarbonImmutable::setTestNow('2026-12-08 12:04:59');
        $this->assertSame(125, $codec->decode($token, 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund')['eligible_count']);

        CarbonImmutable::setTestNow('2026-12-08 12:05:00');

        try {
            $codec->decode($token, 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund');
            $this->fail('Expected expired token to fail with 409.');
        } catch (InvalidDryRunTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('preview_expired', $e->errorCode);
            $this->assertSame(125, $e->tokenPayload['eligible_count'] ?? null);
        }

        // Tampered expired token must still fail with 403 invalid_impact_token rather than 409.
        try {
            $codec->decode($tampered, 'user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'refund');
            $this->fail('Expected tampered expired token to fail with 403.');
        } catch (InvalidDryRunTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_impact_token', $e->errorCode);
        }
    }

    public function test_missing_app_key_throws_403_invalid_impact_token(): void
    {
        config()->set('app.key', '');

        $codec = new DryRunTokenCodec;

        try {
            $codec->encode('user:1', '', 'orders', '', 'refund', 1, 'a', 'b', 'c');
            $this->fail('Expected missing app key exception.');
        } catch (InvalidDryRunTokenException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_impact_token', $e->errorCode);
        }
    }

    public function test_dry_run_dtos_config_action_field_and_policy_helpers(): void
    {
        $reqField = ActionField::text('reason')->required();
        $defaultField = ActionField::number('pct')->default(50)->required();
        $condField = ActionField::text('note')->requiredWhen('reason', 'other');

        $this->assertTrue($reqField->isRequired());
        $this->assertFalse($reqField->hasDefault());
        $this->assertFalse($reqField->hasRequiredCondition());
        $this->assertTrue($defaultField->hasDefault());
        $this->assertSame(50, $defaultField->getDefault());
        $this->assertTrue($condField->hasRequiredCondition());

        // BulkAction dryRun & previewImpact chaining preserves impact regardless of order.
        $a1 = BulkAction::make('a1')
            ->previewImpact(['amount_cents' => Sum::make('Total')])
            ->dryRun(DryRunConfig::make()->requirePreview()->livePreview(true, 250)->previewLabel('Check'));

        $this->assertTrue($a1->hasDryRun());
        $this->assertTrue($a1->getDryRunConfig()?->hasImpact());
        $this->assertTrue($a1->getDryRunConfig()?->requiresPreview());

        $schemaA1 = $a1->toSchema(Request::create('/'), forBulk: true);
        $this->assertSame([
            'enabled' => true,
            'auto_preview' => true,
            'live_preview' => true,
            'live_preview_debounce_ms' => 250,
            'require_preview' => true,
            'skip_ineligible' => false,
            'preview_label' => 'Check',
        ], $schemaA1['dry_run']);

        $a2 = BulkAction::make('a2')
            ->dryRun(DryRunConfig::make()->requirePreview()->autoPreview(true))
            ->previewImpact(['amount_cents' => Sum::make('Total')])
            ->fields([$reqField])
            ->skipIneligible();

        $schemaA2 = $a2->toSchema(Request::create('/'), forBulk: true);
        $this->assertFalse($schemaA2['dry_run']['auto_preview']);
        $this->assertTrue($schemaA2['dry_run']['skip_ineligible']);

        // Hidden required field does not disable auto_preview when visibility condition is unmet by defaults.
        $hiddenReqField = ActionField::text('other_reason')->visibleWhen('mode', 'custom')->required();
        $modeField = ActionField::text('mode')->default('standard');
        $a3 = BulkAction::make('a3')
            ->dryRun(DryRunConfig::make()->autoPreview(true))
            ->fields([$modeField, $hiddenReqField]);
        $schemaA3 = $a3->toSchema(Request::create('/'), forBulk: true);
        $this->assertTrue($schemaA3['dry_run']['auto_preview']);

        // Pipe-delimited 'required|string' rule and empty-array default disable auto_preview.
        $pipeReqField = ActionField::text('pipe_req')->rules(['min:2|required']);
        $this->assertTrue($pipeReqField->hasRequiredRule());
        $a4 = BulkAction::make('a4')->dryRun()->fields([$pipeReqField]);
        $this->assertFalse($a4->toSchema(Request::create('/'), forBulk: true)['dry_run']['auto_preview']);

        $emptyArrField = ActionField::text('tags')->default([])->required();
        $a5 = BulkAction::make('a5')->dryRun(DryRunConfig::make()->autoPreview(true))->fields([$emptyArrField]);
        $this->assertFalse($a5->toSchema(Request::create('/'), forBulk: true)['dry_run']['auto_preview']);

        // When forBulk is false (e.g. DeleteAction used as RowAction), dry_run is omitted.
        $deleteRow = DeleteAction::make()->dryRun();
        $this->assertArrayNotHasKey('dry_run', $deleteRow->toSchema(Request::create('/'), forBulk: false));
        $this->assertArrayHasKey('dry_run', $deleteRow->toSchema(Request::create('/'), forBulk: true));

        // Disabling dryRun(false) removes dry_run from schema.
        $a2->dryRun(false);
        $this->assertFalse($a2->hasDryRun());
        $this->assertArrayNotHasKey('dry_run', $a2->toSchema(Request::create('/'), forBulk: true));

        // RowAction and HeaderAction do not inherit dryRun/previewImpact/skipIneligible.
        $this->assertFalse(method_exists(RowAction::class, 'dryRun'));
        $this->assertFalse(method_exists(HeaderAction::class, 'dryRun'));
        $this->assertTrue(method_exists(BulkEditAction::class, 'dryRun'));
        $this->assertTrue(method_exists(RestoreAction::class, 'dryRun'));
        $this->assertTrue(method_exists(ForceDeleteAction::class, 'dryRun'));

        // Action::hasRowScopedAuthorization()
        $tableAuth = BulkAction::make('t')->authorize(static fn (Request $r): bool => true);
        $rowAuth = BulkAction::make('r')->authorize(static fn (Request $r, Order $o): bool => true);
        $modelOnlyAuth = BulkAction::make('m')->authorize(static fn (Order $o): bool => true);
        $this->assertFalse($tableAuth->hasRowScopedAuthorization());
        $this->assertTrue($rowAuth->hasRowScopedAuthorization());
        $this->assertTrue($modelOnlyAuth->hasRowScopedAuthorization());

        // PolicyResolver::hasRowScopedActionPolicy()
        Gate::policy(Order::class, DryRunUnitOrderPolicy::class);
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };
        $config = $table->resolveConfig();
        $req = Request::create('/');
        $this->assertTrue(PolicyResolver::hasRowScopedActionPolicy(DeleteAction::make(), $table, $config, $req));
        $this->assertFalse(PolicyResolver::hasRowScopedActionPolicy(BulkAction::make('no_ability'), $table, $config, $req));
        $this->assertFalse(PolicyResolver::hasRowScopedActionPolicy(DeleteAction::make()->authorize(true), $table, $config, $req));

        // DTO serialization check
        $col = MoneyColumn::make('amount_cents')->currencyColumn('currency');
        $impact = DryRunImpact::fromSummarizer('amount_cents', Sum::make('Total')->groupByCurrency(), [], column: $col)->tone('warning');
        $impactArr = $impact->toArray();
        $this->assertSame('amount_cents.sum', $impactArr['key']);
        $this->assertSame('money', $impactArr['format']);
        $this->assertTrue($impactArr['in_cents']);
        $this->assertInstanceOf(\stdClass::class, $impactArr['value']);

        $result = new DryRunResult(
            action: 'refund',
            eligibleCount: 2,
            skippedCount: 1,
            totalMatchedCount: 3,
            evaluatedCount: 3,
            isSampled: false,
            evaluationMode: 'row_scan_exact',
            willQueue: false,
            canExecute: true,
            skippedReasons: [DryRunSkippedReason::make('ineligible', 'Not paid', 1)],
            impacts: [DryRunImpact::number('rows', 'Rows', 2)],
            warnings: [DryRunMessage::warning('w1', 'Heads up')],
            blockers: [],
            impactToken: 'tb_dr_test',
            expiresAt: '2026-12-08T12:05:00+00:00',
            stateHash: 'abc',
        );
        $arr = $result->toArray();
        $this->assertTrue($arr['ok']);
        $this->assertSame('refund', $arr['action']);
        $this->assertSame('Not paid', $arr['skipped_reasons'][0]['label']);
        $this->assertSame('Heads up', $arr['warnings'][0]['message']);
    }
}

final class DryRunUnitOrderPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function delete(mixed $user, Order $order): bool
    {
        return $order->status !== 'locked';
    }
}
