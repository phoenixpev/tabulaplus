<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileConfig;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportMappingProfilePreset;
use Tabula\Imports\Profiles\ImportProfileMatcher;
use Tabula\Tests\TestCase;

final class ImportProfileMatcherTest extends TestCase
{
    public function test_scores_aliases_slots_sheets_and_applies_deterministic_tie_breaking(): void
    {
        $importConfig = ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
                ImportColumn::make('amount', 'Total Amount')->required(),
                ImportColumn::make('tags', 'Tags')->slots(2),
            ])
            ->childSheet(XlsxChildSheet::make('items', 'OrderItems'));

        $profileConfig = ImportMappingProfileConfig::make()->autoApplyThreshold(0.85)->maxSuggestions(5);
        $request = Request::create('/');

        $matcher = new ImportProfileMatcher;

        $preset = ImportMappingProfilePreset::make('stripe', 'Stripe CSV')
            ->mapping([
                'order_number' => 'Order ID',
                'amount' => 'Gross',
            ])
            ->headerAliases([
                'Charge Ref' => 'order_number',
                'Total EUR' => 'amount',
            ])
            ->slotMappings(['tags' => ['Tags [1]', 'Tags [2]']])
            ->sheetMappings(['Rel_LineItems' => 'items'])
            ->matchMode(ImportMatchMode::Upsert)
            ->toData('orders');

        $personalSameScore = new ImportMappingProfileData(
            id: 'personal-1',
            tableName: 'orders',
            name: 'My Stripe Copy',
            visibility: ImportProfileVisibility::Personal,
            isDefault: false,
            mapping: [
                'order_number' => 'Charge Ref',
                'amount' => 'Total EUR',
            ],
            slotMappings: ['tags' => ['Tags [1]', 'Tags [2]']],
            sheetMappings: ['Rel_LineItems' => 'items'],
            matchMode: ImportMatchMode::Upsert,
            updatedAt: CarbonImmutable::now('UTC'),
        );

        $unrelated = ImportMappingProfilePreset::make('other', 'Other Vendor')
            ->mapping([
                'order_number' => 'VendorFoo',
                'amount' => 'VendorBar',
            ])
            ->toData('orders');

        $outcome = $matcher->rankAndAutoMatch(
            profiles: [$unrelated, $preset, $personalSameScore],
            headers: ['Charge Ref', 'Total EUR', 'Tags [1]', 'Tags [2]'],
            detectedSheetNames: ['Orders', 'Rel_LineItems'],
            importConfig: $importConfig,
            profileConfig: $profileConfig,
            request: $request,
        );

        $this->assertNotNull($outcome['auto_matched']);
        $this->assertSame('header_fingerprint', $outcome['auto_reason']);
        // Personal tie-breaks above Preset when score & isDefault match.
        $this->assertSame('personal-1', $outcome['auto_matched']->profile->id);
        $this->assertGreaterThanOrEqual(0.85, $outcome['auto_matched']->score);
        $this->assertSame([
            'order_number' => 'Charge Ref',
            'amount' => 'Total EUR',
        ], $outcome['auto_matched']->resolvedMapping);
        $this->assertSame(['tags' => ['Tags [1]', 'Tags [2]']], $outcome['auto_matched']->resolvedSlotMappings);
        $this->assertSame(['Rel_LineItems' => 'items'], $outcome['auto_matched']->resolvedSheetMappings);
        $this->assertCount(2, $outcome['suggestions']);
    }

    public function test_explicit_empty_profile_id_or_custom_mapping_disables_auto_match_and_falls_back_to_default(): void
    {
        $importConfig = ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
            ]);

        $profileConfig = ImportMappingProfileConfig::make()->autoApplyThreshold(0.85);
        $request = Request::create('/');
        $matcher = new ImportProfileMatcher;

        $defaultProfile = ImportMappingProfilePreset::make('def', 'Default Profile')
            ->isDefault(true)
            ->mapping(['order_number' => 'Custom Col'])
            ->toData('orders');

        // Explicit '' disables auto-match even with isDefault
        $disabled = $matcher->rankAndAutoMatch(
            profiles: [$defaultProfile],
            headers: ['Order #', 'Amount'],
            detectedSheetNames: [],
            importConfig: $importConfig,
            profileConfig: $profileConfig,
            request: $request,
            requestedProfileId: '',
        );

        $this->assertNull($disabled['auto_matched']);
        $this->assertNull($disabled['auto_reason']);

        // Auto mode (null) falls back to default profile when no header match meets threshold
        $fallback = $matcher->rankAndAutoMatch(
            profiles: [$defaultProfile],
            headers: ['Completely Different'],
            detectedSheetNames: [],
            importConfig: $importConfig,
            profileConfig: $profileConfig,
            request: $request,
            requestedProfileId: null,
        );

        $this->assertNotNull($fallback['auto_matched']);
        $this->assertSame('default', $fallback['auto_reason']);
        $this->assertSame('preset:def', $fallback['auto_matched']->profile->id);
    }

    public function test_caps_suggestions_at_five(): void
    {
        $importConfig = ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([ImportColumn::make('order_number', 'Order #')->required()]);

        $profiles = [];

        for ($i = 1; $i <= 8; $i++) {
            $profiles[] = ImportMappingProfilePreset::make("p{$i}", "Preset {$i}")
                ->mapping(['order_number' => 'Order Number'])
                ->toData('orders');
        }

        $outcome = (new ImportProfileMatcher)->rankAndAutoMatch(
            profiles: $profiles,
            headers: ['order-number'],
            detectedSheetNames: [],
            importConfig: $importConfig,
            profileConfig: ImportMappingProfileConfig::make()->autoApplyThreshold(0.85),
            request: Request::create('/'),
        );

        $this->assertCount(5, $outcome['suggestions']);
    }

    public function test_system_auto_match_ranks_preset_and_team_above_personal(): void
    {
        $importConfig = ImportConfig::make()
            ->upsertBy(['order_number'])
            ->columns([
                ImportColumn::make('order_number', 'Order #')->required(),
            ]);

        $matcher = new ImportProfileMatcher;
        $request = Request::create('/');

        $personalDefault = new ImportMappingProfileData(
            id: 'personal-hijack',
            tableName: 'orders',
            name: 'Personal Hijack',
            visibility: ImportProfileVisibility::Personal,
            isDefault: true,
            mapping: ['order_number' => 'Order Ref'],
            updatedAt: CarbonImmutable::now('UTC'),
        );

        $teamProfile = new ImportMappingProfileData(
            id: 'team-ops',
            tableName: 'orders',
            name: 'Team Ops',
            visibility: ImportProfileVisibility::Team,
            isDefault: false,
            mapping: ['order_number' => 'Order Ref'],
            updatedAt: CarbonImmutable::now('UTC')->subDay(),
        );

        $presetProfile = ImportMappingProfilePreset::make('vendor', 'Vendor Preset')
            ->mapping(['order_number' => 'Order Ref'])
            ->toData('orders');

        $outcome = $matcher->rankAndAutoMatch(
            profiles: [$personalDefault, $teamProfile, $presetProfile],
            headers: ['Order Ref'],
            detectedSheetNames: [],
            importConfig: $importConfig,
            profileConfig: ImportMappingProfileConfig::make()->autoApplyThreshold(0.85),
            request: $request,
            preferSharedVisibility: true,
        );

        $this->assertNotNull($outcome['auto_matched']);
        $this->assertSame('preset:vendor', $outcome['auto_matched']->profile->id);
        $this->assertSame('team-ops', $outcome['suggestions'][1]->profile->id);
        $this->assertSame('personal-hijack', $outcome['suggestions'][2]->profile->id);
    }
}
