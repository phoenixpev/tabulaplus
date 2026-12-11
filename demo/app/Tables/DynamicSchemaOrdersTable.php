<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Team;
use Illuminate\Http\Request;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\TableConfig;
use Tabula\Views\PresetView;

/**
 * Showcases FEAT-06 (Conditional Formatting) and FEAT-08 (Tenant Custom Fields & Formula Columns).
 */
final class DynamicSchemaOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'dynamic_schema_orders';

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $canMutate = fn (Request $request): bool => $this->canMutate($request);

        $config
            ->inertiaPropName('dynamicSchemaTable')
            ->routeNamePrefix('demo.dynamic-schema')
            ->urlParamPrefix('dyn_schema')
            ->allowGuestMutations(false)
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowSavedViews(true, allowShared: true)
            ->allowConditionalFormatting(true)
            ->customFields(DatabaseCustomFieldProvider::class, static function (CustomFieldsConfig $customFields) use ($canMutate): void {
                $customFields
                    ->allowedJsonColumns(['metadata'])
                    ->requireTenantScope(false)
                    ->includeInSearch(true)
                    ->includeInExports(true)
                    ->authorizeEdit($canMutate);
            })
            ->formulaColumns(static function (FormulaColumnsConfig $formulas) use ($canMutate): void {
                $formulas
                    ->provider(DatabaseFormulaColumnProvider::class)
                    ->requireTenantScope(false)
                    ->allowSqlCompilation(true)
                    ->authorizeManage($canMutate);
            });
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),

            EnumColumn::make('category', 'Category')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            TextColumn::make('currency', 'Currency')
                ->sortable(),

            $this->orderAmountColumn(),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            $this->orderOrderedAtColumn()->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            ...$this->orderStatusCategoryFilters(),

            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('priority_alerts', 'VIP & Exception Watchlist')
                ->formattingRules([
                    ConditionalFormattingRule::row('high_value_order', 'High Value Order (> $2,500)')
                        ->when('amount_cents', '>=', 250000)
                        ->tone('success')
                        ->emphasis('tinted')
                        ->indicator('badge', 'sparkles', 'VIP'),
                    ConditionalFormattingRule::cell('cancelled_order_status', 'Cancelled Status Flag', 'status')
                        ->when('status', '=', OrderStatus::Cancelled->value)
                        ->tone('danger')
                        ->textDecoration('line_through'),
                ])
                ->pinned()
                ->default(),
        ];
    }

    public function export(): ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->authorize(static fn (Request $request): bool => $request->user() !== null)
            ->allowColumnSelection(true)
            ->allowScopeSelection(true)
            ->filename('dynamic-schema-orders');
    }
}
