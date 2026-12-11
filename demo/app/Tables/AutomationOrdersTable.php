<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Models\Team;
use Illuminate\Http\Request;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;

/**
 * Showcases FEAT-04 (Self-Service Scheduled Reports & Threshold Alerts).
 */
final class AutomationOrdersTable extends AbstractDemoOrderTable
{
    public const string TABLE_NAME = 'automation_orders';

    public function name(): string
    {
        return self::TABLE_NAME;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('automationTable')
            ->routeNamePrefix('demo.automation')
            ->urlParamPrefix('auto')
            ->allowGuestMutations(false);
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
