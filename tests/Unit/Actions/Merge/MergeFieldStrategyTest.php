<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Actions\Merge;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\Merge\MergeConflict;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeFieldStrategy;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\TestCase;

final class MergeFieldStrategyTest extends TestCase
{
    public function test_merge_field_strategies_resolve_expected_defaults(): void
    {
        $request = Request::create('/');
        $master = new Customer([
            'name' => 'Acme Corp',
            'email' => 'billing@acme.test',
            'notes' => "First note\n---\nShared note",
            'tags' => ['vip', 'enterprise'],
            'credit_limit' => 15000,
            'score' => '42.5',
            'last_contact_at' => CarbonImmutable::parse('2026-01-10T10:00:00Z'),
        ]);
        $dupA = new Customer([
            'name' => 'Acme LLC',
            'email' => 'ap@acme.test',
            'notes' => "  Shared note  \n---\nDup A note",
            'tags' => ['enterprise', 'emea'],
            'credit_limit' => 50000,
            'score' => '99.1',
            'last_contact_at' => '2026-03-01T12:30:00Z',
        ]);
        $dupB = new Customer([
            'name' => 'Acme Inc',
            'email' => null,
            'notes' => '',
            'tags' => ['apac', 'vip'],
            'credit_limit' => null,
            'score' => 12,
            'last_contact_at' => CarbonImmutable::parse('2025-11-05T08:00:00Z'),
        ]);

        $duplicates = new EloquentCollection([$dupA, $dupB]);

        // Pick defaults to Master (first entry)
        $pick = MergeField::make('name')->strategy(MergeFieldStrategy::Pick);
        $this->assertSame('Acme Corp', $pick->resolveDefaultValue($master, $duplicates, ['m' => 'Acme Corp', 'a' => 'Acme LLC', 'b' => 'Acme Inc'], $request));

        // ConcatUnique string with custom separator: trimmed, deduplicated exact case-sensitive, master first
        $concatStr = MergeField::make('notes')
            ->strategy(MergeFieldStrategy::ConcatUnique)
            ->separator("\n---\n");
        $this->assertSame(
            "First note\n---\nShared note\n---\nDup A note",
            $concatStr->resolveDefaultValue($master, $duplicates, [], $request),
        );

        // ConcatUnique array: flattens and preserves first-seen order
        $concatArr = MergeField::make('tags')->strategy(MergeFieldStrategy::ConcatUnique);
        $this->assertSame(
            ['vip', 'enterprise', 'emea', 'apac'],
            $concatArr->resolveDefaultValue($master, $duplicates, [], $request),
        );

        // Max numeric
        $maxNum = MergeField::make('credit_limit')->strategy(MergeFieldStrategy::Max);
        $this->assertSame(50000, $maxNum->resolveDefaultValue($master, $duplicates, [], $request));

        // Min numeric
        $minNum = MergeField::make('score')->strategy(MergeFieldStrategy::Min);
        $this->assertSame(12, $minNum->resolveDefaultValue($master, $duplicates, [], $request));

        // Max & Min dates across DateTimeInterface + ISO strings
        $maxDate = MergeField::make('last_contact_at')->strategy(MergeFieldStrategy::Max);
        $this->assertSame('2026-03-01T12:30:00Z', $maxDate->resolveDefaultValue($master, $duplicates, [], $request));

        $minDate = MergeField::make('last_contact_at')->strategy(MergeFieldStrategy::Min);
        $minResolved = $minDate->resolveDefaultValue($master, $duplicates, [], $request);
        $this->assertInstanceOf(CarbonImmutable::class, $minResolved);
        $this->assertSame('2025-11-05T08:00:00+00:00', $minResolved->toIso8601String());

        // Custom resolver
        $custom = MergeField::make('email')->resolveUsing(
            static fn (Customer $m, EloquentCollection $dups, array $byRow): string => strtoupper((string) ($byRow['a'] ?? '')),
        );
        $this->assertSame(MergeFieldStrategy::Custom, $custom->getStrategy());
        $this->assertSame('AP@ACME.TEST', $custom->resolveDefaultValue($master, $duplicates, ['m' => 'billing@acme.test', 'a' => 'ap@acme.test'], $request));

        // ConcatUnique nullable=false returns empty string instead of null when all inputs empty
        $nonNull = MergeField::make('notes')->strategy('concat_unique')->nullable(false);
        $this->assertSame('', $nonNull->resolveDefaultValue(new Customer(['notes' => null]), new EloquentCollection([new Customer(['notes' => ''])]), [], $request));
    }

    public function test_merge_field_rejects_prototype_pollution_keys_and_handles_flexible_authorize(): void
    {
        foreach (['__proto__', 'constructor', 'prototype', ''] as $badKey) {
            try {
                MergeField::make($badKey);
                $this->fail("Expected InvalidArgumentException for name [{$badKey}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        MergeField::make('email')->column('__proto__');
    }

    public function test_merge_field_authorize_supports_single_or_two_arg_signatures(): void
    {
        $request = Request::create('/');
        $allowedRow = new Customer(['country' => 'US']);
        $deniedRow = new Customer(['country' => 'CA']);

        $byModelOnly = MergeField::make('ssn')->authorize(
            static fn (Customer $row): bool => $row->country === 'US',
        );
        $this->assertTrue($byModelOnly->isAuthorizedFor($request, $allowedRow));
        $this->assertFalse($byModelOnly->isAuthorizedFor($request, $deniedRow));

        $byRequestFirst = MergeField::make('tax_id')->authorize(
            static fn (Request $req, Customer $row): bool => $row->country === 'US',
        );
        $this->assertTrue($byRequestFirst->isAuthorizedFor($request, $allowedRow));
        $this->assertFalse($byRequestFirst->isAuthorizedFor($request, $deniedRow));
    }

    public function test_merge_records_action_clamping_immutability_guards_and_schema(): void
    {
        $chain = ApprovalChain::make('merge_approval')->stages([
            ApprovalStage::make('legal')->label('Legal'),
        ]);

        $action = MergeRecordsAction::make('merge_customers', 'Merge Customers')
            ->minRows(1)
            ->maxRows(99)
            ->previewTtl(5)
            ->highlightDifferencesOnly()
            ->duplicateDisposition(DuplicateDisposition::Archive)
            ->dangerConfirm(" MERGE\x00NOW ", 'Confirm Merge', 'Type phrase')
            ->requireApproval($chain);

        $this->assertSame(2, $action->getMinRows());
        $this->assertSame(6, $action->getMaxRows());
        $this->assertSame(6, $action->getMaxRecords());
        $this->assertSame(30, $action->getPreviewTtlSeconds());
        $this->assertTrue($action->isTransactional());
        $this->assertFalse($action->allowsPartialFailures());

        // Setting minRows above current maxRows pulls maxRows + maxRecords up cleanly
        $pulled = MergeRecordsAction::make()->maxRows(3)->minRows(5);
        $this->assertSame(5, $pulled->getMinRows());
        $this->assertSame(5, $pulled->getMaxRows());
        $this->assertSame(5, $pulled->getMaxRecords());

        // dryRun(false) is a safe no-op
        $this->assertSame($action, $action->dryRun(false));

        $schema = $action->toSchema(Request::create('/'), forBulk: true);
        $this->assertSame('git-merge', $schema['icon']);
        $this->assertSame('modal', $schema['type']);
        $this->assertSame('tabula:merge-records', $schema['modal']['component']);
        $this->assertSame('2xl', $schema['modal']['drawer_width']);
        $this->assertSame(2, $schema['min_rows']);
        $this->assertSame(6, $schema['max_rows']);
        $this->assertSame(6, $schema['max_records']);
        $this->assertSame([
            'min_rows' => 2,
            'max_rows' => 6,
            'differences_only_default' => true,
            'disposition' => 'archive',
            'has_danger_confirm' => true,
            'danger_confirm_phrase' => 'MERGENOW',
            'danger_confirm_title' => 'Confirm Merge',
            'danger_confirm_message' => 'Type phrase',
            'has_approval_gate' => true,
        ], $schema['merge_config']);

        foreach ([
            static fn () => $action->transactional(false),
            static fn () => $action->allowPartialFailures(true),
            static fn () => $action->dryRun(true),
        ] as $illegalCall) {
            try {
                $illegalCall();
                $this->fail('Expected LogicException.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_merge_conflict_sanitization_and_relation_impact_validation(): void
    {
        $longMessage = str_repeat('x', 520)."\x00\n\t";
        $conflict = MergeConflict::blocker("bad\x01_code", $longMessage, 'notes', ['tb_1', 'tb_2']);
        $arr = $conflict->toArray();

        $this->assertSame('bad_code', $arr['code']);
        $this->assertSame('blocker', $arr['severity']);
        $this->assertSame(500, mb_strlen($arr['message']));
        $this->assertSame('notes', $arr['field']);
        $this->assertSame(['tb_1', 'tb_2'], $arr['row_keys']);

        $impact = MergeRelationImpact::make('segments', 'Segments')->onPivotConflict('fail');
        $this->assertSame('fail', $impact->getPivotConflictMode());

        $this->expectException(InvalidArgumentException::class);
        MergeRelationImpact::make('segments')->onPivotConflict('overwrite');
    }
}
