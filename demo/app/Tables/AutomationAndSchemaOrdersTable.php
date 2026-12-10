<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Team;
use Illuminate\Http\Request;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\TableConfig;
use Tabula\Views\PresetView;

/**
 * Showcases FEAT-04 (Self-Service Scheduled Reports & Threshold Alerts),
 * FEAT-06 (User-Configurable Conditional Formatting), and
 * FEAT-08 (Tenant Custom Fields & Safe User-Defined Formula Columns).
 */
final class AutomationAndSchemaOrdersTable extends AbstractDemoOrderTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'automation_schema_orders';
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        $config
            ->inertiaPropName('automationAndSchemaTable')
            ->routeNamePrefix('demo.automation_and_schema')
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

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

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
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->authorize(static fn (Request $request): bool => $request->user() !== null)
                    ->allowTeamRecipients(true)
                    ->allowedRecipientDomains(['tabula.test'])
                    ->allowRunNow(true)
                    ->channels(['mail', 'notification']),
            );
    }

    public function alerts(): ?AlertConfig
    {
        return AlertConfig::make()
            ->authorize(static fn (Request $request): bool => $request->user() !== null)
            ->allowTeamRecipients(true)
            ->allowedRecipientDomains(['tabula.test'])
            ->metrics([
                AlertMetric::rowCount('Active Orders Count'),
                AlertMetric::sum('amount_cents', 'Total Order Volume')->format('money', 'USD', 100),
                AlertMetric::avg('amount_cents', 'Average Order Size')->format('money', 'USD', 100),
            ])
            ->channels(['mail', 'notification'])
            ->allowDeltaConditions(true)
            ->allowRecoveryNotification(true);
    }
}
