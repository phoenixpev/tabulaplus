export interface BlueprintSnippet {
    id: string
    language: 'PHP' | 'Vue' | 'TypeScript'
    path: string
    title: string
    code: string
}

export interface BlueprintTab {
    key: 'base-table' | 'columns' | 'cells' | 'filter' | 'actions' | 'views'
    label: string
    summary: string
    snippets: readonly BlueprintSnippet[]
}

export const BLUEPRINT_TABS: readonly BlueprintTab[] = [
    {
        key: 'base-table',
        label: 'Base AbstractTable',
        summary:
            'Share query scoping, pagination/transport guardrails, authorization helpers, and common identity columns across domain tables by subclassing Tabula\\AbstractTable.',
        snippets: [
            {
                id: 'abstract-demo-order-table',
                language: 'PHP',
                path: 'app/Tables/AbstractDemoOrderTable.php',
                title: 'Shared base AbstractTable',
                code: `abstract class AbstractDemoOrderTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team']);
    }

    protected function configureBase(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->perPageOptions([10, 25, 50])
            ->allowMultiSort(true, maxColumns: 3)
            ->allowGuestMutations();
    }

    protected function canMutate(Request $request): bool
    {
        return $request->user()?->role?->canMutate() === true;
    }

    protected function orderIdentityColumns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->component(CodeCell::make()->copyable(true)),
            TextColumn::make('customer_name', 'Customer')->sortable()->searchable(),
            TextColumn::make('team_name', 'Team')->attribute('team.name')->with(['team']),
            BadgeColumn::make('status', 'Status')->sortable()->component(EnumCell::make()->enum(OrderStatus::class)),
        ];
    }
}`,
            },
            {
                id: 'extending-showcase-table',
                language: 'PHP',
                path: 'app/Tables/ExtendingShowcaseTable.php',
                title: 'Concrete table composing custom extensions',
                code: `final class ExtendingShowcaseTable extends AbstractDemoOrderTable
{
    public function columns(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

        return [
            ...$this->orderIdentityColumns(),
            SlaDeadlineColumn::make('sla_deadline', 'SLA Status')->targetDays(3)->warnWithinHours(24),
            OrderMarginColumn::make('amount_cents', 'Amount & Margin')->marginPercent(28.0)->highlightAboveCents(50000),
            NumberColumn::make('items_count', 'Qty Stepper')->component(QuantityStepperCell::make()->authorize($canMutate)),
            NumberColumn::make('priority_rating', 'Priority Rating')
                ->jsonPath('metadata->priority_rating')
                ->component(PriorityRatingCell::make()->maxStars(5)->authorize($canMutate)),
        ];
    }
}`,
            },
        ],
    },
    {
        key: 'columns',
        label: 'Custom Columns',
        summary:
            'Subclass Tabula\\Columns\\Column or built-in columns like MoneyColumn to encapsulate domain defaults, fluent configuration, and custom cell wiring.',
        snippets: [
            {
                id: 'sla-deadline-column',
                language: 'PHP',
                path: 'app/Tables/Columns/SlaDeadlineColumn.php',
                title: 'Domain Column extending Tabula\\Columns\\Column',
                code: `final class SlaDeadlineColumn extends Column
{
    protected function setUp(): void
    {
        $this->attribute = 'ordered_at';
        $this->component = SlaCountdownCell::make();
        $this->sortable = true;
        $this->nulls = NullsPosition::Last;
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Nowrap;
        $this->targetDays(3);
        $this->warnWithinHours(24);
    }

    public function targetDays(int $days = 3): static
    {
        $clamped = max(1, $days);
        if ($this->component instanceof SlaCountdownCell) {
            $this->component->targetDays($clamped);
        }
        return $this;
    }
}`,
            },
            {
                id: 'order-margin-column',
                language: 'PHP',
                path: 'app/Tables/Columns/OrderMarginColumn.php',
                title: 'Extended MoneyColumn forwarding margin thresholds',
                code: `final class OrderMarginColumn extends MoneyColumn
{
    protected function setUp(): void
    {
        $this->component = OrderMarginCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
        $this->inCents(true);
        $this->currencyColumn('currency');
        $this->sortable(true);
    }

    public function marginPercent(float $percent = 28.0): static
    {
        if ($this->component instanceof OrderMarginCell) {
            $this->component->marginPercent($percent);
        }
        return $this;
    }
}`,
            },
        ],
    },
    {
        key: 'cells',
        label: 'Display & Interactive Cells',
        summary:
            'Compute per-row display metadata in PHP CellComponent::rowProps() and define validated, authorized mutations via CellComponent::interactions() invoked with props.invoke() in Vue.',
        snippets: [
            {
                id: 'sla-countdown-cell-php',
                language: 'PHP',
                path: 'app/Tables/Components/SlaCountdownCell.php',
                title: 'Display CellComponent computing per-row SLA status',
                code: `final class SlaCountdownCell extends CellComponent
{
    public function component(): string
    {
        return 'demo:sla-countdown';
    }

    public function schemaProps(Request $request): array
    {
        return ['target_days' => $this->targetDays, 'warn_within_hours' => $this->warnWithinHours];
    }

    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        return $this->resolveForRow($row); // ['state' => ..., 'label' => ..., 'detail' => ...]
    }
}`,
            },
            {
                id: 'priority-rating-cell-php',
                language: 'PHP',
                path: 'app/Tables/Components/PriorityRatingCell.php',
                title: 'Interactive CellComponent using CellComponent::interactions()',
                code: `final class PriorityRatingCell extends CellComponent
{
    public function component(): string
    {
        return 'demo:priority-rating';
    }

    public function interactions(): array
    {
        return [
            ComponentInteraction::make('rate')
                ->authorize($this->authorize)
                ->rules(['rating' => ['required', 'integer', 'min:1', "max:{$this->maxStars}"]])
                ->transactional(true)
                ->handle(function (mixed $row, array $payload): ComponentInteractionResult {
                    $rating = (int) $payload['rating'];
                    $metadata = is_array($row->metadata) ? $row->metadata : [];
                    $metadata['priority_rating'] = $rating;
                    $row->forceFill(['metadata' => $metadata])->save();

                    return ComponentInteractionResult::updated($row->fresh(['customer', 'team']))
                        ->meta(['rating' => $rating]);
                }),
        ];
    }
}`,
            },
            {
                id: 'priority-rating-cell-vue',
                language: 'Vue',
                path: 'resources/js/components/tabula/PriorityRatingCell.vue',
                title: 'Vue cell calling props.invoke() with CellComponentProps',
                code: `const props = defineProps<CellComponentProps<number | null, PriorityRatingComponentProps>>()
const canRate = computed(() => props.allowedInteractions.includes('rate'))

async function submitRating(rating: number): Promise<void> {
    if (props.isBusy || !canRate.value) return
    await props.invoke('rate', { rating })
}`,
            },
        ],
    },
    {
        key: 'filter',
        label: 'Custom Filter',
        summary:
            'Extend Tabula\\Filters\\SelectFilter to provide reusable domain filter options while keeping timestamp and status SQL encapsulated inside apply().',
        snippets: [
            {
                id: 'sla-health-filter',
                language: 'PHP',
                path: 'app/Tables/Filters/SlaHealthFilter.php',
                title: 'Reusable SelectFilter subclass',
                code: `final class SlaHealthFilter extends SelectFilter
{
    protected function setUp(): void
    {
        $this->options([
            'breached' => 'SLA Breached',
            'due_soon' => 'Due Soon',
            'on_track' => 'On Track',
            'shipped' => 'Shipped',
        ]);
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        $now = CarbonImmutable::parse($context->state->now ?: 'now', 'UTC');
        $breachCutoff = $now->subDays($this->targetDays);
        $warnCutoff = $breachCutoff->addHours($this->warnWithinHours);
        // Translates 'shipped', 'breached', 'due_soon', and 'on_track' cleanly for SQLite/MySQL/Postgres
    }
}`,
            },
        ],
    },
    {
        key: 'actions',
        label: 'Row & Bulk Actions',
        summary:
            'Encapsulate reusable RowAction and BulkAction workflows using ActionField::textarea(), ActionField::select(), authorization callbacks, AuditLog writes, and ActionResult.',
        snippets: [
            {
                id: 'escalate-order-action',
                language: 'PHP',
                path: 'app/Tables/Actions/EscalateOrderAction.php',
                title: 'Reusable RowAction with modal textarea and audit log',
                code: `final class EscalateOrderAction extends RowAction
{
    public static function make(string $key = 'escalate_order', ?string $label = 'Escalate Order'): static
    {
        return new self($key, $label);
    }

    protected function setUp(): void
    {
        $this
            ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
            ->fields([
                ActionField::textarea('reason', 'Escalation Reason')
                    ->required()
                    ->rules(['required', 'string', 'min:3', 'max:500']),
            ])
            ->handle(static function (Order $order, array $input, Request $request): ActionResult {
                // Sets metadata['priority_rating'] = 5 & writes AuditLog('order.escalated')
                return ActionResult::success("Escalated {$order->order_number} to 5-star priority.")
                    ->refreshRow($order->fresh(['customer', 'team']));
            });
    }
}`,
            },
            {
                id: 'bulk-reassign-team-action',
                language: 'PHP',
                path: 'app/Tables/Actions/BulkReassignTeamAction.php',
                title: 'Reusable BulkAction with dynamic team select',
                code: `final class BulkReassignTeamAction extends BulkAction
{
    public static function make(string $key = 'bulk_reassign_team', ?string $label = 'Reassign Team'): static
    {
        return new self($key, $label);
    }

    protected function setUp(): void
    {
        $this
            ->authorize(static fn (Request $request): bool => $request->user()?->role?->canMutate() === true)
            ->fields([
                ActionField::select('team_id', 'Target Team', static fn (): array => Team::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->required()
                    ->rules(['required', 'exists:teams,id']),
            ])
            ->handle(static function (Collection $rows, array $input): ActionResult {
                return ActionResult::success('Reassigned selected orders.')->clearSelection()->refreshTable();
            });
    }
}`,
            },
        ],
    },
    {
        key: 'views',
        label: 'View Mode & Plugin',
        summary:
            'Extend Tabula\\Views\\Modes\\TableViewMode to expose view configuration via schemaProps(), render with ViewModeComponentProps in Vue, and register everything once via TabulaPlugin.',
        snippets: [
            {
                id: 'compact-ledger-view-php',
                language: 'PHP',
                path: 'app/Tables/Views/CompactLedgerView.php',
                title: 'Custom TableViewMode subclass',
                code: `final class CompactLedgerView extends TableViewMode
{
    public function key(): string { return 'compact-ledger'; }
    public function label(): string { return 'Compact Ledger'; }
    public function component(): string { return 'demo:compact-ledger'; }

    public function schemaProps(Request $request): array
    {
        return [
            'highlight_breached' => $this->highlightBreached,
            'show_margin' => $this->showMargin,
        ];
    }
}`,
            },
            {
                id: 'compact-ledger-view-vue',
                language: 'Vue',
                path: 'resources/js/components/tabula/CompactLedgerView.vue',
                title: 'Vue view mode consuming ViewModeComponentProps',
                code: `const props = defineProps<ViewModeComponentProps<Record<string, unknown>, CompactLedgerViewProps>>()
const highlightBreached = computed(() => props.viewProps.highlight_breached !== false)
const showMargin = computed(() => props.viewProps.show_margin !== false)`,
            },
            {
                id: 'tabula-plugin-registration',
                language: 'TypeScript',
                path: 'resources/js/app.ts',
                title: 'Registering custom cells & view modes in TabulaPlugin',
                code: `app.use(TabulaPlugin, {
    components: {
        'demo:sla-countdown': SlaCountdownCell,
        'demo:order-margin': OrderMarginCell,
        'demo:priority-rating': PriorityRatingCell,
    },
    views: {
        'demo:compact-ledger': CompactLedgerView,
    },
})`,
            },
        ],
    },
]
