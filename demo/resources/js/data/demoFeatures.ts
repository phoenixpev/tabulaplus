import type { DemoFeatureGroup, DemoPageKey } from '@/types/demo'

export const DEMO_PAGE_FEATURES: Record<DemoPageKey, readonly DemoFeatureGroup[]> = {
    orders: [
        {
            category: 'Pagination, Counts & Transports',
            items: [
                {
                    name: 'Pagination Modes (incl. LoadMore)',
                    api: 'PaginationMode::Offset | Simple | Cursor | LoadMore',
                    description:
                        'Switch between Offset, Simple, Cursor, and LoadMore append-in-place pagination; cursor/load-more modes disable sorting on customer_name, items_count, and is_priority.',
                },
                {
                    name: 'Auto-Scroll Load, Cursor Totals & Page Clamping',
                    api: 'autoLoadOnScroll() / includeCursorTotal(true) / clampOutOfRangePage(true)',
                    description:
                        'Toggle automatic scroll loading for LoadMore, inspect exact cursor totals, and clamp out-of-range ?page=999 requests to the final page.',
                },
                {
                    name: 'Count Strategies',
                    api: 'CountStrategy::Exact | Estimated | Capped | Cached',
                    description:
                        'Compare Exact, Estimated, Capped (cap: 100), and Cached (cacheTtl: 60s) row count strategies live.',
                },
                {
                    name: 'Live Transport & History Switching',
                    api: 'TransportMode::TanStackQuery | Inertia | Fetch / paginateAsPages()',
                    description:
                        'Swap between TanStack Query caching, Inertia partial reloads, and native Fetch requests alongside URL replace vs push history steps.',
                },
            ],
        },
        {
            category: 'Sorting, Search Modes & Display Controls',
            items: [
                {
                    name: 'Search Modes & Match Highlighting',
                    api: 'SearchMode::Contains | StartsWith | Exact / highlightSearch(true)',
                    description:
                        'Switch live between Contains, Starts With, and Exact search matching across order_number, customer_name, and customer_email with live match highlighting.',
                },
                {
                    name: 'Server Density & Theme Controls',
                    api: 'defaultDensity(Compact | Comfortable | Spacious) / theme(\'default\' | \'minimal\')',
                    description:
                        'Persist server-side default density and theme overrides via /demo/orders/showcase without resetting pagination preferences.',
                },
                {
                    name: 'Conditional 2-Column Default Sort & Multi-Sort',
                    api: 'defaultSort(\'desc\', 1) + defaultSort(\'asc\', 2) / allowMultiSort(true, maxColumns: 3)',
                    description:
                        'Toggle between single-column ordered_at desc sorting and 2-column priority defaultSort (status desc, ordered_at asc), or Shift+Click up to 3 columns.',
                },
                {
                    name: 'Relation Sort, Portable NULLS LAST & JSON Sort',
                    api: 'SortByRelation::belongsTo(\'customer\', \'name\') / NullsPosition::Last',
                    description:
                        'Sort customer_name via belongsTo relation, keep unshipped NULLs consistently last on shipped_at, and sort VIP JSON priority across dialects.',
                },
            ],
        },
        {
            category: 'Core Filters & Column Controls',
            items: [
                {
                    name: 'Pinned Order #, FX Unit & Suffix Counts',
                    api: 'defaultPin(PinPosition::Left) / unit(\'FX\') / CountColumn::decimals(0)->suffix(\' pcs\')',
                    description:
                        'Keep Order # pinned left, label Amount with FX unit metadata, and format relation item counts with integer precision and pcs suffixes.',
                },
                {
                    name: 'Past-Due Date Highlighting',
                    api: 'DateColumn::highlightWhenPast(\'warning\')',
                    description:
                        'Highlight shipped_at cells whose timestamp is in the past with warning tone and contextual tooltip.',
                },
                {
                    name: 'Select, Multi-Select & JSON Boolean Filters',
                    api: 'SelectFilter / MultiSelectFilter / BooleanFilter',
                    description:
                        'Filter orders by status, combine multiple categories, or filter VIP vs non-VIP orders against JSON metadata->priority_tier.',
                },
                {
                    name: 'Date, Number Range, Trashed & Relation Filters',
                    api: 'DateRangeFilter / NumberRangeFilter / TrashedFilter / HasRelationFilter',
                    description:
                        'Apply ordered_at presets, scaled dollar amount ranges, soft-deleted records, and invoice relation count filters.',
                },
                {
                    name: 'Column Resize, Reorder & Slots',
                    api: 'allowColumnResizing() / allowColumnOrdering()',
                    description:
                        'Drag column edges to resize, drag headers to reorder, and inspect custom #cell-status and #cell-customer_name slots.',
                },
            ],
        },
    ],

    components: [
        {
            category: 'Display & Rich Formatting Cells',
            items: [
                {
                    name: 'Masked & Prefixed Code, Rounded Avatar & Identity Cells',
                    api: 'CodeCell::prefix(\'ID-\')->mask(4) / AvatarCell::shape(\'rounded\') / StackCell / TextCell',
                    description:
                        'Copy ID-prefixed tail-masked order codes and inspect rounded customer avatars, StackCell subtitles, and TextCell regions.',
                },
                {
                    name: 'TruncatedTextCell 3 Info Modes',
                    api: 'TruncatedTextCell / FullTextDisplay::Hover | Popover | Modal',
                    description:
                        'Click or hover the info trigger on Notes (Hover), Shipping (Popover), and Terms (Modal) to view full text.',
                },
                {
                    name: 'External Link, Progress & Status Dot',
                    api: 'LinkCell::external(true) / ProgressCell::thresholds() / StatusDotCell::pulse()',
                    description:
                        'Open external team links cleanly, check thresholded fulfillment bars, and watch pulsing dots on Processing rows.',
                },
                {
                    name: 'Numbers, Multi-Currency Money, Dates & Booleans',
                    api: 'NumberCell::prefix(\'#\') / MoneyCell::inCents() / DateCell / BooleanCell',
                    description:
                        'Render #-prefixed sequence numbers, multi-currency amounts, formatted datetimes, and Yes/No dispatch labels.',
                },
                {
                    name: 'Badges, Enums & Comma-Separated Tag Lists',
                    api: 'BadgeCell / EnumCell / TagListCell::separator(\',\')->maxVisible(2)',
                    description:
                        'Display warehouse badges, category enums, and overflow-capped color tag pills including comma-separated string fallbacks.',
                },
            ],
        },
        {
            category: 'Inline Editing & Interactive Cells',
            items: [
                {
                    name: 'Multiline Text & Custom Validation Messages',
                    api: 'EditableTextCell::multiline(true) / allowRelationSave()->messages()',
                    description:
                        'Edit multiline customer names or related Customer Company (customer.company) values with plain-English custom validation messages.',
                },
                {
                    name: 'Stepped Numbers, Bounded Dates & Confirm + Undo Money',
                    api: 'EditableNumberCell::step(5)->messages() / EditableMoneyCell::confirm()->undo() / EditableDateCell::minDate()->maxDate()',
                    description:
                        'Increment Edit Qty by 5 with custom validation, constrain Edit Shipped between 2020 and 2035, and confirm + revert Edit Amount inline.',
                },
                {
                    name: 'Toggle, Checkbox & Inline Select',
                    api: 'ToggleCell / CheckboxCell / SelectCell',
                    description:
                        'Flip VIP priority switches, toggle Express? checkboxes, and change order status inline via colored select pills.',
                },
                {
                    name: 'Conditional Action Button',
                    api: 'ActionButtonCell::hiddenWhen()',
                    description:
                        'Click Complete on pending or processing orders to mark them completed; finished rows show Done instead.',
                },
            ],
        },
        {
            category: 'Auditing, Custom Cells & Personas',
            items: [
                {
                    name: 'Audited Sensitive Value Reveal',
                    api: 'MaskedTextCell::revealable(auditEvent: true)',
                    description:
                        'Unmask Customer Tax ID for 15 seconds (Admin/Manager) and click Reload Feed below to inspect TableSensitiveValueRevealed logs.',
                },
                {
                    name: 'Interactive Custom Consumer Cells',
                    api: 'QuantityStepperCell / CustomCell::interaction(\'cycle_channel\')',
                    description:
                        'Adjust quantities with demo:quantity-stepper and click Channel (demo:channel-pill) as Admin or Manager to cycle web, api, sales, and partner.',
                },
                {
                    name: 'Persona Gating & Filtering',
                    api: 'authorize($canMutate) / SelectFilter / SearchConfig',
                    description:
                        'Switch between Viewer/Guest (read-only) and Admin/Manager (editable), search fields, or filter by status and category.',
                },
            ],
        },
    ],

    actions: [
        {
            category: '5 Core Action Primitives & Queued Execution',
            items: [
                {
                    name: 'Function Actions & Unconditional Queued Bulk',
                    api: 'FunctionAction / ExecutionMode::Auto | Queued',
                    description:
                        'Run Flag Tier on any row, Expedite Cohort (auto-queues above 25 rows), or Queue Audit Sweep running unconditionally on ExecutionMode::Queued.',
                },
                {
                    name: 'Route, Frontend, Modal & Download Actions',
                    api: 'RouteAction / FrontendAction / ModalAction / TableModalAction / DownloadAction',
                    description:
                        'Navigate to Team Portals, copy order numbers, inspect lazy JSON payloads or OrderAuditLogsTable modals, and stream CSV/TXT downloads.',
                },
                {
                    name: 'Labeled Workflow ActionGroup Presets',
                    api: 'ActionGroup::make(\'workflow\', \'Workflow\', [...])',
                    description:
                        'Run ApprovalAction (approve/reject with reason & audit), RelationAction::sync() (tags), and PipelineAction (multi-step fulfillment with eligibleWhen & ActionConfirm).',
                },
                {
                    name: 'Async Jobs, Mail, Notifications & Signed Webhooks',
                    api: 'JobAction / MailAction / NotificationAction / WebhookAction',
                    description:
                        'Dispatch DemoAuditOrderJob, send DemoOrderSummaryMail, trigger DemoOrderNotice alerts, or dispatch HMAC-signed outbound webhooks (Admin only).',
                },
            ],
        },
        {
            category: 'CRUD, Quick Create & Undo',
            items: [
                {
                    name: 'Create Modal with Date, Checkbox & Mapped Options',
                    api: 'CreateAction / ActionField::date() | checkbox() | optionsMap() / visibleWhen()',
                    description:
                        'Open New Order to test conditional Courier Tracking #, scheduled ship dates, VIP priority checkboxes, and fulfillment-mapped Service Tier options.',
                },
                {
                    name: 'Switchable Quick-Create Row & Empty State Action',
                    api: 'QuickCreatePosition::Top | Bottom / QuickCreateField::date() | textarea() / EmptyState::action()',
                    description:
                        'Toggle Quick Create between Bottom and Top with date/textarea fields, or create a sample order directly from EmptyState::action().',
                },
                {
                    name: 'Edit, Duplicate, Toggle & Row Actions Menu',
                    api: 'EditAction / DuplicateAction / ToggleAction / rowActionsMenu()',
                    description:
                        'Edit orders in a modal, clone records, toggle shipped_at timestamps, or switch between inline + ellipsis and unified rowActionsMenu layout.',
                },
                {
                    name: 'Soft Deletes & Timed Undo',
                    api: 'DeleteAction / RestoreAction / ForceDeleteAction / undoable()',
                    description:
                        'Revert Flag Tier, Expedite Cohort, or Delete via 30s–60s undo banners, or restore/force-delete via the Lifecycle filter.',
                },
            ],
        },
        {
            category: 'Selection Cohorts & Drawers',
            items: [
                {
                    name: 'Columns vs Closure Cohort Matching & Pinning',
                    api: 'SelectionConfig::matchSelectedBy() / pinSelectedRows(true)',
                    description:
                        'Switch between column matching ([status, currency]) and closure cohort matching (currency + tier band) with automatic top-pinned selections.',
                },
                {
                    name: 'Currency-Grouped Totals & Bulk Ops',
                    api: 'Sum::groupByCurrency() / BulkEditAction / ExportSelectedAction',
                    description:
                        'Review currency-grouped amount totals in the bulk bar, run Bulk Edit, or export selected rows as CSV.',
                },
                {
                    name: 'Ellipsis Menu & Slide-Over Drawer',
                    api: 'ActionGroup::ellipsis(\'more\') / ExpandableRow',
                    description:
                        'Open secondary actions in the ⋯ menu or click Open Drawer to lazy-load the slide-over order summary.',
                },
            ],
        },
    ],

    viewsAndIo: [
        {
            category: 'ColumnSets, Views, Migrations & Drivers',
            items: [
                {
                    name: 'ColumnSets & PresetView Modifiers',
                    api: 'columnSets() / PresetView::visibleColumns() | columnOrder() | widths()',
                    description:
                        'Switch between Operations, Finance, and Fulfillment ColumnSets or apply PresetViews specifying visible columns, column ordering, and pixel widths.',
                },
                {
                    name: 'Default View & Schema v2 State Migration',
                    api: 'defaultView() / schemaVersion(2) / migrateSavedState()',
                    description:
                        'Switch the default initial view live and automatically migrate legacy v1 column aliases (order_no, customer, total_cents) to v2 schemas.',
                },
                {
                    name: 'Switchable Preference & State Drivers',
                    api: 'preferenceDriver(\'database\' | \'session\' | \'client\') / stateDriver(\'url\' | \'session\' | \'database\')',
                    description:
                        'Switch live where saved views/preferences and active table query state persist, alongside locked Admin views and 30-day Shareable Snapshots.',
                },
            ],
        },
        {
            category: 'Layouts, Themes & Surface UX',
            items: [
                {
                    name: '4 Switchable Filter Layouts',
                    api: 'FilterLayout::Toolbar | Popover | HeaderRow | Sidebar',
                    description:
                        'Switch between Toolbar, Popover, Header Row, and Sidebar filter layouts live above the orders table.',
                },
                {
                    name: '5 Themes, Dark Mode & RTL',
                    api: 'DEMO_THEME_PRESETS / dir="rtl"',
                    description:
                        'Toggle Default, Minimal, Bordered, Striped, and Compact Ops themes alongside Dark Mode and RTL direction.',
                },
                {
                    name: 'Column Drag Reorder & Resize',
                    api: 'allowColumnOrdering() / allowColumnResizing()',
                    description:
                        'Drag any column header to reorder or drag column edge grips (double-click to auto-fit) to resize widths.',
                },
            ],
        },
        {
            category: 'Live CSV/XLSX Export & Lookup-Enabled Import',
            items: [
                {
                    name: 'Live CSV & XLSX Export with Lookup Sheets',
                    api: 'ExportConfig::formats([\'csv\', \'xlsx\'])->mode(Auto | Queued) / XlsxLookupSheet',
                    description:
                        'Export CSV or OpenSpout XLSX workbooks with Ref_Customers and Ref_Currencies sheets, metadata headers, watermarks, and Auto vs Queued toggle.',
                },
                {
                    name: 'XLSX & CSV Import with Lookups & Unique Rule',
                    api: 'ImportConfig::formats([\'csv\', \'xlsx\'])->includeRelationLookups(true) / ImportColumn::unique()',
                    description:
                        'Download XLSX templates with Ref_Teams and Ref_Customers lookup sheets, preview rows with encoding/delimiter detection, and upsert safely.',
                },
            ],
        },
        {
            category: 'Multi-Table Linked Dashboard',
            items: [
                {
                    name: 'Namespaced URL Prefixes',
                    api: 'urlParamPrefix(\'orders\' | \'customers\' | \'invoices\')',
                    description:
                        'Sort, filter, and paginate Orders, Customers, and Invoices independently without URL parameter collisions.',
                },
                {
                    name: 'Federated Global Search & Master-Detail Linking',
                    api: '<TableGlobalSearch> / useTableLinkBus() / linked_from / SelectFilter::asyncOptions()',
                    description:
                        'Search customers and invoices together or select a customer row to dynamically filter the linked Invoices table.',
                },
            ],
        },
    ],

    detailsAndQuerying: [
        {
            category: 'Detail Views, Tabs & Scoped Sub-Tables',
            items: [
                {
                    name: 'Presentation, Expand Mode & Tabbed Row Details',
                    api: 'ExpandableRow / DetailPresentation::Inline | SlideOver / ExpandMode::Lazy | Eager / RowDetail::tabs()',
                    description:
                        'Toggle Inline vs Slide-Over presentation and Lazy vs Eager detail loading across Overview, Line Items, and Audit Notes tabs.',
                },
                {
                    name: 'Scoped Line Items Sub-Table & Modal Actions',
                    api: 'RowDetail::subTable(\'items\', OrderLineItemsTable::class) / DetailPresentation::Modal',
                    description:
                        'Edit line item quantities via tb_sc_* scope tokens or open OrderAuditLogsTable and JSON snapshots in DetailPresentation::Modal.',
                },
                {
                    name: 'Custom Query/Column/Sort Tab & Team Portals',
                    api: 'TableTab::withCounts(true) / TableTab::query()->columns()->sort() / rowUrl()',
                    description:
                        'Switch between status count tabs and the High Value tab with custom query/columns/sort, or navigate to Team-Scoped Portals.',
                },
            ],
        },
        {
            category: 'Advanced Filters & Structured Search',
            items: [
                {
                    name: 'Callback, JSON Path & Query-Backed Filters',
                    api: 'CallbackFilter / Filter::jsonPath() / SelectFilter::optionsFromQuery()',
                    description:
                        'Filter by minimum line items via CallbackFilter, metadata->channel via JSON path, or distinct DB currencies via optionsFromQuery().',
                },
                {
                    name: 'All 8 DatePresets, Bounded Numbers & Constrained Relations',
                    api: 'DateRangeFilter::whereDate(true) / NumberRangeFilter::min(0)->max(50000)->step(5) / HasRelationFilter::constraint()',
                    description:
                        'Apply Today, Yesterday, LastMonth, ThisQuarter, and more DatePresets, step-5 number bounds, searchable MultiSelectFilter, and constrained Tags relation filters.',
                },
                {
                    name: 'Cascading Filters & Visual Rule Builder',
                    api: 'SelectFilter::dependsOn(\'team_id\') / QueryBuilderFilter::maxDepth(2)->maxRules(10)',
                    description:
                        'Select a Team to unlock async Customer options or compose nested AND/OR rules across SQL and JSON priority_tier fields.',
                },
                {
                    name: 'Structured Search with Clickable Chips',
                    api: 'SearchConfig::structured(true)',
                    description:
                        'Click status:completed, -status:cancelled, or amount_cents:>=50000 chips above the table to execute structured search queries instantly.',
                },
            ],
        },
        {
            category: 'Columns, Summaries, Grouping & Reorder',
            items: [
                {
                    name: 'Multi-Level ColumnGroups & Both-Scope Summaries',
                    api: 'ColumnGroup / Count / Sum / Average / Min / Max / CustomSummary::scope(SummaryScope::Both)',
                    description:
                        'Inspect nested headers alongside Count, currency-grouped Sum, Average, Min, Max, and CustomSummary VIP Share % for both page and filtered totals.',
                },
                {
                    name: 'Computed & Relational Aggregate Columns',
                    api: 'ComputedColumn::selectRaw() / CountColumn / SumColumn / ExistsColumn',
                    description:
                        'View SQL-computed Avg / Item, Line Items count, Invoiced Total sum, and Invoiced? boolean indicator columns.',
                },
                {
                    name: 'Default Grouping Toggle & Drag-Reorder',
                    api: 'RowGroup::default(true) / DateBucket::Month / reorderable(\'sort_order\')',
                    description:
                        'Toggle ?grouped=1 default grouping by Status, group by Category/Priority/Order Month, or drag rows to reorder as Admin or Manager.',
                },
                {
                    name: 'Tones, Highlights & Empty State',
                    api: 'rowTone() / cellTone() / cellTooltip() / highlightWhen() / EmptyState',
                    description:
                        'Observe status row/cell tones, high-value highlights (>= $2,500), shipping tooltips, and custom filtered empty states.',
                },
            ],
        },
    ],

    viewModes: [
        {
            category: '9 Switchable View Modes',
            items: [
                {
                    name: 'Table, List, SplitInbox & Grid Row Pagination',
                    api: 'GridView::itemsPerRow(2|3|4|5)->rowsPerPageOptions([2,3,4,6])->defaultRowsPerPage(3)',
                    description:
                        'Switch between Table, List, SplitInbox, and Grid with an items-per-row selector (2–5) guaranteeing full rows and zero orphan cards in meta.grid_pagination.',
                },
                {
                    name: 'Swimlane Kanban & Interactive Calendar',
                    api: 'KanbanView::swimlaneBy(\'category\')->perColumnLimit(8) / CalendarView::onReschedule()',
                    description:
                        'Inspect Kanban columns grouped into Category swimlanes (limit 8/column) with subtotals, or reschedule orders in Calendar view.',
                },
                {
                    name: 'Timeline Orientation, Clustered Map & Custom Strip',
                    api: 'TimelineView::orientation() / MapView::cluster(true)->filterByViewport(true) / CustomViewMode',
                    description:
                        'Toggle Horizontal vs Vertical Timeline orientation, browse clustered viewport-filtered Map markers, or switch to demo:view-invoice-strip.',
                },
            ],
        },
        {
            category: 'Charts, Batch Edits & Operational UX',
            items: [
                {
                    name: '4 Collapsible Aggregate Charts (incl. Line & Area)',
                    api: 'ChartType::Donut | Bar | Line | Area / groupByDate() / Aggregate::Avg',
                    description:
                        'Inspect Donut status counts, Bar category revenue, Monthly Avg Order Value Line chart, and Weekly Order Volume Area chart.',
                },
                {
                    name: 'Batch Editing & Soft vs Hard Edit Locking',
                    api: 'allowBatchCellEditing(transactional: true) / lockOnEdit(blockOtherEditors: true | false)',
                    description:
                        'Stage atomic batch cell edits and toggle between soft advisory locks and hard blockOtherEditors locking.',
                },
                {
                    name: 'Top/Bottom Row Pinning, Mobile Cards & Command UX',
                    api: 'pinRowWhen(\'top\' | \'bottom\') / MobileLayout::Cards | Auto / contextMenu() / commandPalette()',
                    description:
                        'Pin VIP orders top and Cancelled orders bottom, toggle forced MobileLayout::Cards, right-click rows, or press Cmd/Ctrl+K.',
                },
                {
                    name: 'Presets, Print, Polling & Plugins',
                    api: 'FilterPreset / printable() / poll(30) / SoftDeletesPlugin / TimestampsPlugin',
                    description:
                        'Toggle VIP Tier / Unshipped / High Value chips, trigger Print layout, observe 30s polling, and view plugin columns.',
                },
            ],
        },
        {
            category: 'Row Actions & Alternative DataSources',
            items: [
                {
                    name: 'Ops Row Actions',
                    api: 'TransitionAction / ClipboardAction / FilterByRowAction / PrintRowAction',
                    description:
                        'Advance statuses via transitions, copy order refs, filter More Like This, or open packing-slip print URLs.',
                },
                {
                    name: 'In-Memory CollectionDataSource',
                    api: 'ProductsCollectionTable',
                    description:
                        'Query the embedded CollectionDataSource products table (urlParamPrefix: pcol) using in-memory sort, search, and filters.',
                },
                {
                    name: 'Deferred QueryBuilderDataSource',
                    api: 'ProductsQueryBuilderTable / <TableSkeleton>',
                    description:
                        'Inspect raw DB::table(\'products\') queries hydrated via toDeferredInertiaProp() with a <TableSkeleton> loading fallback.',
                },
            ],
        },
    ],

    extensions: [
        {
            category: 'Clipboard & Side-by-Side Diff',
            items: [
                {
                    name: 'Multi-Format Clipboard Copy',
                    api: 'allowClipboardCopy(true)',
                    description:
                        'Copy visible or selected order rows directly to your clipboard as TSV, Markdown, or JSON.',
                },
                {
                    name: 'Row Comparison Modal',
                    api: 'CompareRowsAction::minRows(2)->maxRows(4)',
                    description:
                        'Select 2 to 4 orders and click Compare Selected to inspect fields side by side in a diff modal.',
                },
            ],
        },
        {
            category: 'Public Embeds & Sensitive Data',
            items: [
                {
                    name: 'Signed Read-Only Public Embed',
                    api: 'publicEmbed(enabled: true, defaultTtlMinutes: 60, stripSensitiveColumns: true)',
                    description:
                        'Preview the signed iframe feed and JSON URL below with actions, mutations, and sensitive tax_id columns stripped.',
                },
                {
                    name: 'Audited Reveal & Inline Note Edit',
                    api: 'MaskedTextCell::revealable(auditEvent: true) / EditableTextCell / FunctionAction(\'touch_note\')',
                    description:
                        'As Admin or Manager, reveal Customer Tax ID for 15s, edit Notes inline, or run Flag Audited Note.',
                },
            ],
        },
        {
            category: 'Caching & Scheduled Exports',
            items: [
                {
                    name: 'Taggable Per-User Response Cache',
                    api: 'cache(ttlSeconds: 60, tags: [\'orders\', \'demo-extensions\'], varyByUser: true)',
                    description:
                        'Server payloads cache for 60s per user; click Flush Table Cache below (/demo/extensions/flush-cache) to invalidate tags.',
                },
                {
                    name: 'Scheduled Exports Registry',
                    api: 'ScheduledExport',
                    description:
                        'Inspect registered daily-orders-ops and weekly-completed-orders cron schedules and next run times below.',
                },
            ],
        },
    ],

    headless: [
        {
            category: 'Headless Composable & Transport',
            items: [
                {
                    name: 'Pure Composable State',
                    api: 'useServerTable()',
                    description:
                        'Drive rows, pagination metadata, sorting, and filters with zero pre-built UI components using @tabula/headless only.',
                },
                {
                    name: 'Fetch Transport & Single-Column Sort',
                    api: 'TransportMode::Fetch / allowMultiSort(false)',
                    description:
                        'Click sortable column headers to toggle single-column sorting with semantic aria-sort attributes over Fetch.',
                },
                {
                    name: 'Fetching & Error Retry',
                    api: 'isFetching / isPlaceholderData / isError / retry()',
                    description:
                        'Watch the live Fetching… status badge, dimmed placeholder rows during loads, and the error alert with Retry.',
                },
            ],
        },
        {
            category: 'Bespoke Tailwind UI & Formatters',
            items: [
                {
                    name: 'Debounced Search & Reset',
                    api: 'searchInput / setSearch() / resetAll()',
                    description:
                        'Search orders with a 250ms debounce, clear with automatic input focus restoration, or click Reset all.',
                },
                {
                    name: 'Custom Status Pills & Category Select',
                    api: 'setFilter(\'status\' | \'category\')',
                    description:
                        'Filter orders via custom Tailwind status pill buttons (aria-pressed) and the native Category select control.',
                },
                {
                    name: 'Headless Formatters & Meta Slots',
                    api: 'formatMoney() / formatDate() / formatNumber()',
                    description:
                        'Format multi-currency cents, UTC timestamps, counts, and row.meta customer emails in bespoke markup.',
                },
                {
                    name: 'Offset Pagination Controls',
                    api: 'meta / previousPage() / nextPage()',
                    description:
                        'Step across pages using custom Previous/Next buttons and live Page X of Y range indicators.',
                },
            ],
        },
    ],

    prefill: [
        {
            category: 'Route Prefill & Hydration Inspector',
            items: [
                {
                    name: '5 Switchable Prefill Presets',
                    api: 'Route::table()->prefill(TablePrefill)',
                    description:
                        'Switch between All Combined, Query State Only, Pre-Loaded Rows (0 SQL), Pre-Selected Cohort, and Quick-Create + Draft Edits.',
                },
                {
                    name: 'Live Hydration Snapshot',
                    api: 'dynamic.prefill / debug.query_count',
                    description:
                        'Inspect rows_prefilled, SQL query_count, selected keys, quick-create keys, and draft edit counts hydrated on mount.',
                },
            ],
        },
        {
            category: 'Query State & Zero-SQL Rows',
            items: [
                {
                    name: 'Pre-Filled Tab, Search, Filters & Sort',
                    api: 'withTab() / withFilters() / withSearch() / withSort()',
                    description:
                        'Switch to Query State Only to hydrate an active tab, status/category filters, ORD-2026 search, and multi-column sort.',
                },
                {
                    name: 'Zero-SQL Pre-Loaded Rows',
                    api: 'withRows()',
                    description:
                        'Select Pre-Loaded Rows (0 SQL) to hydrate 5 in-memory Order models on mount with query_count = 0.',
                },
            ],
        },
        {
            category: 'Pre-Selected Cohorts, Quick Create & Drafts',
            items: [
                {
                    name: 'Pre-Selected Cohort & Bulk Bar',
                    api: 'withSelectedRows() / matchSelectedBy([\'status\']) / Sum::groupByCurrency()',
                    description:
                        'Hydrate 2 pending USD rows pre-selected on mount so the bulk action bar and currency totals appear immediately.',
                },
                {
                    name: 'Pre-Populated Quick Create',
                    api: 'withQuickCreateValues() / QuickCreateConfig',
                    description:
                        'Inspect the bottom Quick-Create row already populated with customer, email, status, category, amount, and VIP defaults.',
                },
                {
                    name: 'Staged Batch Draft Edits',
                    api: 'withDraftEdits() / allowBatchCellEditing(true)',
                    description:
                        'Start with 2 dirty batch edits staged on Notes (EditableTextCell) and Priority (ToggleCell) ready to save or discard.',
                },
            ],
        },
    ],

    extending: [
        {
            category: 'Base Table & Custom Columns',
            items: [
                {
                    name: 'Shared Base Table',
                    api: 'AbstractDemoOrderTable extends AbstractTable',
                    description:
                        'Share TableGuardrails, pagination/transport defaults, authorization helpers, and orderIdentityColumns() across domain tables.',
                },
                {
                    name: 'Custom Domain Column',
                    api: 'SlaDeadlineColumn extends Column',
                    description:
                        'Encapsulate SLA targetDays(3), warnWithinHours(24), and NullsPosition::Last sorting in a domain Column subclass.',
                },
                {
                    name: 'Extended MoneyColumn',
                    api: 'OrderMarginColumn extends MoneyColumn',
                    description:
                        'Extend MoneyColumn to forward marginPercent(28.0) and highlightAboveCents(50000) to a custom cell.',
                },
            ],
        },
        {
            category: 'Custom Display & Interactive Cells',
            items: [
                {
                    name: 'Computed SLA Display Cell',
                    api: 'SlaCountdownCell::rowProps()',
                    description:
                        'Render live On Track, Due Soon, SLA Breached, and Shipped countdown badges via demo:sla-countdown.',
                },
                {
                    name: 'Margin Display Cell',
                    api: 'OrderMarginCell',
                    description:
                        'Display formatted order totals alongside computed gross margin badges via demo:order-margin.',
                },
                {
                    name: 'Interactive Star Rating Cell',
                    api: 'PriorityRatingCell::interactions()',
                    description:
                        'Click 1–5 stars (demo:priority-rating) as Admin or Manager to persist JSON metadata->priority_rating updates.',
                },
                {
                    name: 'Interactive Quantity Stepper',
                    api: 'QuantityStepperCell extends NumberCell',
                    description:
                        'Increment or decrement items_count inline (demo:quantity-stepper) with server-enforced min/max bounds and persona checks.',
                },
            ],
        },
        {
            category: 'Custom Filter, Actions & View Mode',
            items: [
                {
                    name: 'Custom SelectFilter',
                    api: 'SlaHealthFilter::apply()',
                    description:
                        'Filter orders by on_track, due_soon, breached, or shipped using custom SQL date predicates.',
                },
                {
                    name: 'Custom Row & Bulk Actions',
                    api: 'EscalateOrderAction / BulkReassignTeamAction',
                    description:
                        'Escalate individual rows with a required reason or bulk-reassign selected orders to another team.',
                },
                {
                    name: 'Custom View Mode & Blueprints',
                    api: 'CompactLedgerView / TabulaPlugin',
                    description:
                        'Switch to Compact Ledger (demo:compact-ledger) to highlight breached SLAs and copy PHP/Vue blueprint snippets below.',
                },
            ],
        },
    ],

    paginatedPages: [
        {
            category: 'Separate-Page History & Transports',
            items: [
                {
                    name: 'Push vs Replace URL History',
                    api: 'paginateAsPages(true) / urlHistoryMode(\'push\' | \'replace\')',
                    description:
                        'Toggle whether pagination steps push standalone browser history entries or replace the current URL.',
                },
                {
                    name: 'Inertia & TanStack Query Transports',
                    api: 'TransportMode::Inertia | TanStackQuery',
                    description:
                        'Switch live between Inertia visits and TanStack Query fetches while keeping separate-page history behavior.',
                },
                {
                    name: 'Bookmarkable URLs & Browser Back/Forward',
                    api: '?page=1..4 / popstate',
                    description:
                        'Jump directly to ?page=1..4, watch the dynamic document <title> update per page, or test browser Back/Forward.',
                },
            ],
        },
        {
            category: 'Inspector, Pinning & Table Querying',
            items: [
                {
                    name: 'Visited History Trail',
                    api: 'historyTrail',
                    description:
                        'Watch the inspector trail log initial, push, replace, and popstate transitions as you paginate.',
                },
                {
                    name: 'Cross-Page Pinned & Selected Rows',
                    api: 'allowRowPinning(true) / pinSelectedRows(true)',
                    description:
                        'Select or pin rows on Page 1 and navigate across pages or Back/Forward while keeping pinned rows visible.',
                },
                {
                    name: 'Search, Status Filter & Sorting',
                    api: 'SearchConfig / SelectFilter / sortable()',
                    description:
                        'Search orders, filter by status, sort columns, and inspect custom #cell-status, #cell-customer_name, and #pagination slots.',
                },
            ],
        },
    ],

    teamOrders: [
        {
            category: 'Route-Bound Scoping & Navigation',
            items: [
                {
                    name: 'Immutable Route Context Binding',
                    api: 'TableContext::route(\'team\')',
                    description:
                        'Automatically scope initial loads, refreshes, sorting, and searches to the bound {team} route model.',
                },
                {
                    name: 'Team Portal Switcher',
                    api: 'allTeams / :key="props.team.slug"',
                    description:
                        'Switch between teams in the portal bar to remount the table cleanly with the new route team scope.',
                },
                {
                    name: 'Back Navigation',
                    api: 'Link href="/demo/details-and-querying"',
                    description:
                        'Return directly to the Details & Sub-Tables showcase via the Inertia back link in the header.',
                },
            ],
        },
        {
            category: 'Scoped Search, Columns & Filters',
            items: [
                {
                    name: 'Team-Scoped Search',
                    api: 'SearchConfig',
                    description:
                        'Search across order_number, customer_name, and customer_email strictly within the active team.',
                },
                {
                    name: 'Formatted Order Columns',
                    api: 'CodeCell / EnumCell / MoneyColumn / DateColumn',
                    description:
                        'Inspect copyable order numbers, colored status/category enums, multi-currency totals, and default ordered_at desc sorting.',
                },
                {
                    name: 'Status, Category & Currency Filters',
                    api: 'SelectFilter',
                    description:
                        'Narrow team orders by status, category, or currency (USD, EUR, JPY, KWD).',
                },
            ],
        },
    ],

    relationships: [
        {
            category: 'Core & Through Relationships (HasOne, BelongsTo, HasMany, Through)',
            items: [
                {
                    name: 'HasOne with Auto-Create',
                    api: 'shipmentProfile · allowRelationSave()->createIfMissing()',
                    description:
                        'Edit tracking_code, estimated_delivery_at, and signature_required inline, creating missing ShipmentProfile records automatically.',
                },
                {
                    name: 'BelongsTo & Foreign Key Switcher',
                    api: 'customer / team · saveForeignKey() / saveRelation()',
                    description:
                        'Update related customer.company and customer.email (with custom validation messages) or switch Order team assignments inline.',
                },
                {
                    name: 'HasMany Line Items & Sub-Table',
                    api: 'items · saveUsing() / items.*.sku / ExpandableRow',
                    description:
                        'Adjust primary OrderItem quantity, quick-add items by product SKU, view wildcard item_skus pills, and expand OrderLineItemsTable.',
                },
                {
                    name: 'BelongsToMany & Pivot Role',
                    api: 'tags · syncRelation(\'tags\') / tags.*.pivot.role',
                    description:
                        'Sync Order tags via multi-select, update order_tag.role pivot values inline, and display wildcard pivot role badges.',
                },
                {
                    name: 'HasOneThrough via Customer',
                    api: 'accountManager · allowRelationSave() / saveRelation()',
                    description:
                        'Edit AccountManager name, region, and is_vip_handler flag inline through the intermediate Customer model.',
                },
                {
                    name: 'HasManyThrough Products',
                    api: 'products · saveUsing() / products.*.sku',
                    description:
                        'Update primary through-product name and unit price in cents inline while rendering wildcard product_skus pills.',
                },
            ],
        },
        {
            category: 'Polymorphic & Hierarchical Relationships (Morph*, Nested)',
            items: [
                {
                    name: 'MorphOne with Auto-Create',
                    api: 'primaryAttachment · allowRelationSave()->createIfMissing()',
                    description:
                        'Edit OrderAttachment label, url, and is_public inline, creating missing polymorphic attachments on demand.',
                },
                {
                    name: 'MorphMany Comments',
                    api: 'comments · saveUsing() / comments.*.body',
                    description:
                        'Edit the latest OrderComment body, append new polymorphic comments inline, and display all_comments badges.',
                },
                {
                    name: 'MorphToMany & Pivot Priority',
                    api: 'morphLabels · syncRelation(\'morphLabels\') / morphLabels.*.pivot.priority',
                    description:
                        'Sync polymorphic CatalogLabel tags, edit catalog_labelables.priority inline, and inspect wildcard pivot priorities.',
                },
                {
                    name: 'MorphTo & Nested withMorph',
                    api: 'notable · saveMorphRelation() / withMorph(\'notable\', ...)',
                    description:
                        'Switch OrderNote targets across Order and Customer (or clear to null), edit summaries, and edit notable.customer.company safely.',
                },
                {
                    name: 'MorphedByMany Inverse Poly',
                    api: 'labeledOrders · syncRelation(\'labeledOrders\') / CountColumn',
                    description:
                        'Sync attached Orders on CatalogLabel, update inverse pivot priority inline, and inspect labeled_orders_count and order_numbers.',
                },
                {
                    name: 'Nested Categories -> Subcategories',
                    api: 'SelectCell::optionsForRow() / maxVisibleTags(2) / modalTitle() · subcategories',
                    description:
                        'Scope Category > Subcategory options per row via optionsForRow() from each product\'s assigned categories, sync per-product subcategories cleanly (supporting individual/full unset & orphan pruning), and open the maxVisibleTags(2) View All modal.',
                },
            ],
        },
        {
            category: 'CSV & Multi-Sheet XLSX Export + Round-Trip Import',
            items: [
                {
                    name: 'Multi-Sheet XLSX Exports & Lookups',
                    api: 'ExportConfig::includeRelationLookups(true) / XlsxLookupSheet',
                    description:
                        'Export CSV or multi-sheet XLSX workbooks containing minimal Ref_* lookup sheets and native OOXML <dataValidations> dropdowns.',
                },
                {
                    name: 'Round-Trip Relation Import & Templates',
                    api: 'ImportConfig / ImportColumn::belongsTo | morphTo | morphedByMany | nestedRelation()',
                    description:
                        'Download ?format=xlsx import templates with Ref_* dropdowns, dry-run Sheet 1 preview, and upsert all relationship kinds cleanly.',
                },
                {
                    name: 'XLSX Multi-Select Layouts: Slots, ChildSheet & Matrix (FEAT-11)',
                    api: 'XlsxMultiSelectMode::Slots | ChildSheet | Matrix / XlsxChildSheet / XlsxLookupSheet',
                    description:
                        'Switch between Slots (Order Tags [1..5]), ChildSheet (Rel_OrderItems & Rel_OrderTags), Matrix (Matrix_Tags), and Delimited layouts with freezeHeaderRow(), autoFilter(), and round-trip import.',
                },
            ],
        },
    ],

    enterprise: [
        {
            category: 'Policy, Guardrails & Row Keys',
            items: [
                {
                    name: 'Laravel Policy Authorization',
                    api: 'OrderPolicy / $config->usePolicy(OrderPolicy::class)',
                    description:
                        'Drive table, Create/Edit/Delete/Restore/ForceDelete actions, ToggleCell, exports, and imports directly from OrderPolicy across Admin, Manager, Viewer, and Guest roles.',
                },
                {
                    name: 'TableGuardrails & Rate Limiting',
                    api: 'TableGuardrails::maxExecutionMs(5000)->maxFilterCount(12)->maxSearchTerms(6)->throttle(\'120,1\')',
                    description:
                        'Bound SQL timeouts, reject >12 filters or >6 search terms with 422 validation errors, and rate-limit table endpoints.',
                },
                {
                    name: 'Encrypted vs Plain Row Keys',
                    api: 'rowKeyEncoder(\'encrypted\' | \'plain\')',
                    description:
                        'Toggle between opaque tb1_ HMAC-SIV encrypted row keys and plain numeric database IDs via ?encoder=plain.',
                },
                {
                    name: 'Lifecycle Hooks & Telemetry',
                    api: 'beforeQuery() / afterPaginate() / authorizeMany() / transformRow()',
                    description:
                        'Inspect live per-request hook execution order, page totals, batch policy counts, and row meta annotations.',
                },
                {
                    name: 'Keyboard Grid Navigation & Palette',
                    api: 'keyboardNavigation(true) / commandPalette(true)',
                    description:
                        'Navigate rows with j/k/Arrows, toggle selection with Space/x, open details with Enter, focus search with /, or press Cmd/Ctrl+K.',
                },
            ],
        },
        {
            category: 'AutoColumns, Embedded Variant & Realtime',
            items: [
                {
                    name: 'Model Schema AutoColumns',
                    api: 'AutoColumns::from(Order::class)->except([...])->sortable([...])->searchable([...])',
                    description:
                        'Auto-generate 12 Order columns via schema introspection with explicit exclusions, sortable fields, and compact density.',
                },
                {
                    name: 'Restricted Route Surface',
                    api: 'Route::table()->withoutExports()->withoutImports()',
                    description:
                        'Strip export and import endpoints from AutoColumnsOrdersTable at route registration time.',
                },
                {
                    name: 'Embedded Variant & Scoped Slots',
                    api: '<DataTable variant="embedded"> / #toolbar-actions / #header-order_number / #empty',
                    description:
                        'Render borderless embedded tables inside host cards while customizing toolbar actions, column headers, and empty states.',
                },
                {
                    name: 'Realtime Echo Banner',
                    api: 'listen(\'orders.demo\', [\'OrderUpdated\'], BroadcastMode::Banner) / TableRealtimeBanner',
                    description:
                        'Simulate an OrderUpdated Echo broadcast to reveal the non-destructive TableRealtimeBanner refresh prompt.',
                },
            ],
        },
        {
            category: 'Idempotency, Observability & Architecture',
            items: [
                {
                    name: 'Idempotency-Key Deduplication',
                    api: 'IdempotencyStore / Idempotent-Replayed: true',
                    description:
                        'Replay identical POST payloads safely with Idempotent-Replayed: true and reject changed payloads on the same key with HTTP 422 idempotency_key_reused.',
                },
                {
                    name: 'Live Observability Event Feed',
                    api: 'TableQueryExecuted / TableActionExecuted / TableComponentInteracted',
                    description:
                        'Capture query timing, action mutations, and cell interaction events in a bounded live feed as you interact.',
                },
                {
                    name: '17 Artisan CLI Commands & Schema Generator (FEAT-10)',
                    api: 'tabula:generate / make:table --table= / tabula:run-import-ingestion / tabula:ai-eval',
                    description:
                        'Reference all 17 setup, database-to-table generation (tabula:generate, make:table --table=), contract export, diagnostics, alerts, approval SLA checks, import ingestion, AI evaluation, and maintenance commands.',
                },
                {
                    name: 'ScoutDataSource, Read-Replica & TabulaPlugin',
                    api: 'ScoutDataSource::make() / connection() / TabulaPlugin',
                    description:
                        'Browse production blueprints for Laravel Scout hydration, read-replica routing with X-Tabula-Fresh, and global TabulaPlugin setup.',
                },
            ],
        },
    ],

    theming: [
        {
            category: 'CSS Design Tokens, Dark Mode & Theme Presets',
            items: [
                {
                    name: '8 Live CSS Custom Properties & 5 Presets',
                    api: '--color-tabula-* / --radius-tabula',
                    description:
                        'Tune surface, subtle surface, border, text, muted, accent, danger, and radius tokens interactively or switch between 5 presets with a live copyable @theme CSS snippet.',
                },
                {
                    name: 'Dark Mode Token Overrides',
                    api: '.dark / @custom-variant dark',
                    description:
                        'Toggle .dark class and dark-surface CSS custom properties on the Theme Lab preview container without affecting surrounding page chrome.',
                },
                {
                    name: 'Server Themes, Presets & :ui Overrides',
                    api: 'DEMO_THEME_PRESETS / DataTableUiClasses (:ui)',
                    description:
                        'Switch between default, minimal, bordered, striped, and compact-ops themes and layer custom :ui slot class overrides live.',
                },
            ],
        },
        {
            category: 'Scoped Slots, Cell Composition & Local Registry',
            items: [
                {
                    name: 'Typed Scoped Slots',
                    api: '#toolbar-actions / #header-amount_cents / #cell-order_number / #empty',
                    description:
                        'Customize toolbar actions, column headers, individual cells with row.meta metadata, and empty-state rendering using typed DataTable scoped slots.',
                },
                {
                    name: 'Composite Cell Over Built-in Cells',
                    api: 'BrandedOrderCell (BadgeCell + StatusDotCell + MoneyCell)',
                    description:
                        'Import and compose Tabula built-in cells directly from @tabula inside custom Tailwind markup instead of rebuilding formatting from scratch.',
                },
                {
                    name: 'Local :components Cell Registration',
                    api: '<DataTable :components="{ \'tabula:status-dot\': BrandedOrderCell }">',
                    description:
                        'Override built-in or custom component keys on a single DataTable instance without altering global TabulaPlugin registration.',
                },
            ],
        },
        {
            category: 'TabulaPlugin Customization, Primitives & Ejection',
            items: [
                {
                    name: 'Scoped TabulaPlugin Provider',
                    api: 'TABULA_INJECTION_KEY (icons, formatters.money, t)',
                    description:
                        'Override UI icons, money formatting, and translated i18n strings inside ScopedPluginThemeProvider without mutating global plugin state.',
                },
                {
                    name: 'Assembling Exported @tabula Primitives',
                    api: 'useServerTable + TableToolbar + TableFilters + TableGrid + TablePagination',
                    description:
                        'Compose a custom table shell with KPI header strip, quick-status pills, collapsible filter sidebar, TableSkeleton, TableErrorBanner, and live state inspector.',
                },
                {
                    name: 'Component Ejection & Upgrade Diffing',
                    api: 'vendor:publish --tag=tabula-components / tabula:diff-components --stat',
                    description:
                        'Publish styled package components to resources/js/vendor/tabula/components, resolve overrides via Vite ejectedDir, and audit upstream diffs before upgrades.',
                },
            ],
        },
    ],

    stressTest: [
        {
            category: 'Dedicated SQLite Stress Connection & Adversarial Seeder',
            items: [
                {
                    name: 'Isolated Stress Connection & 14 B-Tree Indexes',
                    api: 'connection(\'stress\') / WAL / busy_timeout=15000',
                    description:
                        'Isolates 1.05M+ primary shipments in demo/database/stress.sqlite locally and :memory: under PHPUnit across 10 relational tables without touching the root app database.',
                },
                {
                    name: 'Base-10 Digit-CTE Batch & Skew Seeder',
                    api: 'php artisan demo:seed-stress --rows=1050000 --adversarial --skew',
                    description:
                        'Cross-joins depth-10 recursive digit CTEs in chunked transactions, rebuilds 14 composite/NOCASE indexes, runs ANALYZE, and seeds 12 SHP-ADV-* adversarial rows.',
                },
                {
                    name: '50-Column Wide Matrix via Deferred Inertia',
                    api: 'StressWideMatrixTable / Inertia::defer() / 2L+2R Pinning',
                    description:
                        'Hydrates 50 relational, JSON, and computed columns asynchronously with an 8×8 <TableSkeleton> fallback, L1/L2 + R1/R2 default pins, topScrollbar(true), and maxHeight(520px).',
                },
                {
                    name: 'All-Rows Virtualized Table with Quick Jump & Live Window Telemetry',
                    api: 'StressVirtualizedShipmentsTable / virtualize(true, chunkSize: 200, rowHeight: 60) / scrollToRow() / remeasure() / virtualWindow / virtualChunkStats',
                    description:
                        'Scrolls all 1.05M shipments in one unpaginated 600px viewport using chunked range_offset/range_limit loads and variable-height scaled windowing with remeasure(), Top/25%/Middle/90%/Last/row-number jumps, and a live strip of window range, chunk cache stats, and rendered <tr> count.',
                },
            ],
        },
        {
            category: '1-Click Torture Presets, Cursor Modes & Guardrails',
            items: [
                {
                    name: '1-Click Torture Presets Strip',
                    api: 'Tuned Scale | Deep Offset (40k / 68.6k) | 5-Relation Fan-Out | Adversarial Edge Rows',
                    description:
                        'Switches pagination/count modes, jumps directly to deep offset pages 40,000 / 68,600, filters 5 relations, or reveals all 12 SHP-ADV-* fixtures including soft-deleted rows.',
                },
                {
                    name: 'O(log N) Cursor Keyset & Runtime Count Strategies',
                    api: 'PaginationMode::Cursor | Simple | Offset · CountStrategy::Capped | Estimated | Cached | Exact',
                    description:
                        'Compares sub-10ms keyset cursor pagination and capped/estimated/cached counts against full-table exact COUNT(*) scans and deep OFFSET skips live.',
                },
                {
                    name: 'Indexed Prefix Search & Guardrails',
                    api: 'SearchMode::StartsWith / TableGuardrails::maxFilterCount(8)->maxSearchTerms(4)',
                    description:
                        'Uses stress_shipments_ref_nocase_idx for SHP-* prefix searches (escaping !, %, _) while enforcing 5s execution ceilings and filter/search limits.',
                },
            ],
        },
        {
            category: 'Telemetry HUD, Waterfall & EXPLAIN QUERY PLAN Inspector',
            items: [
                {
                    name: 'Live Server Waterfall & Browser Pulse HUD',
                    api: 'StressTelemetryHud / Validate → Query → Count → Hydrate → Serialize',
                    description:
                        'Tracks proportional request stage waterfalls, SQL durations, PHP peak RAM MB, DOM node count, live RAF FPS, and PerformanceObserver CLS.',
                },
                {
                    name: 'SQL & EXPLAIN QUERY PLAN Inspector Drawer',
                    api: 'POST /demo/stress-test/explain / StressExplainDrawer',
                    description:
                        'Profiles active table state with COVERING_INDEX / INDEX_SEEK / TEMP_BTREE / FULL_SCAN badges, SQL bindings, and full SQLite EXPLAIN QUERY PLAN lines.',
                },
            ],
        },
        {
            category: 'Chaos, Drift, Burst Percentiles & SLA Scorecard',
            items: [
                {
                    name: 'Slow vs. Tuned Race & Offset Drift Visualizer',
                    api: 'POST /demo/stress-test/stream-mutations / Step Page 1 → Page 2 Drift Check',
                    description:
                        'Races Offset + Exact against Cursor + Capped in parallel and inserts top SHP-DRIFT-* rows to prove Offset repeats rows while Cursor maintains 0 duplicates.',
                },
                {
                    name: 'Concurrent Burst Percentiles, Stale-Request Race & SLA Export',
                    api: 'POST /demo/stress-test/chaos/burst (p50..p99) / POST /demo/stress-test/benchmark',
                    description:
                        'Runs 3–12 burst iterations for p50/p90/p95/p99 SLAs, fires 5 AbortController race calls (4 aborted / 1 applied), executes 5-workload benchmarks, and exports Markdown/JSON scorecards.',
                },
            ],
        },
    ],

    infiniteScroll: [
        {
            category: 'Infinite Scroll & Zero-Jump Skeletons',
            items: [
                {
                    name: 'Auto-Load Cursor Infinite Scroll',
                    api: 'PaginationMode::LoadMore / autoLoadOnScroll(true)',
                    description:
                        'Appends cursor pages seamlessly via an IntersectionObserver sentinel inside the scrollable table viewport, with manual Load more fallback and 15/25/50 page sizes.',
                },
                {
                    name: 'Zero-Jump Inline & Append Skeletons',
                    api: 'data-tabula-cell-skeleton / data-tabula-load-more-skeleton',
                    description:
                        'Maintains exact row heights during sort/filter refetches with inline cell skeletons and renders 4 pinned-aware skeleton rows at the bottom while appending cursor pages.',
                },
                {
                    name: 'Deferred Inertia <TableSkeleton> Hydration',
                    api: 'toDeferredInertiaProp() / <DataTable :initial="undefined" :skeleton-rows="6" :skeleton-columns="7">',
                    description:
                        'Streams Section 2 asynchronously via Inertia::defer() (inf_def prefix) with an automatic <TableSkeleton> to hydrated <DataTable> handoff, plus a 1.2s Replay Initial Skeleton button.',
                },
            ],
        },
        {
            category: 'Multi-Column Pinning & Scroll Chrome',
            items: [
                {
                    name: 'Multi-Column Left & Right Pinning',
                    api: 'allowColumnPinning(true) / defaultPin(PinPosition::Left | Right)',
                    description:
                        'Pins order_number (L1) and customer_name (L2) on the left and amount_cents (R1) and status (R2) on the right alongside sticky row actions; pin any of the 14 columns via Columns (L3/R3).',
                },
                {
                    name: 'Synchronized Top Horizontal Scrollbar',
                    api: 'topScrollbar(true) / :top-scrollbar',
                    description:
                        'Mirrors horizontal scroll position directly beneath <thead> across 14 wide columns (~2120px total width) and toggles live without reloading.',
                },
                {
                    name: 'Live Container Max-Height Switching',
                    api: "maxHeight('460px') / :max-height=\"'360px' | '460px' | '600px' | null\"",
                    description:
                        'Switch between height-bounded sticky-header scroll containers and unbounded (null) document scrolling live.',
                },
            ],
        },
        {
            category: 'Filters, Row Actions & Latency Simulator',
            items: [
                {
                    name: 'Status, Category Filters & Auto Search',
                    api: 'SelectFilter / SearchConfig::auto()',
                    description:
                        'Filter across status and category or search order # and customer names over TanStack Query while preserving pinned columns and container bounds.',
                },
                {
                    name: 'Sticky Row Actions & Context Menu',
                    api: 'ClipboardAction / FilterByRowAction / contextMenu(true)',
                    description:
                        'Copy order numbers, run More Like This to filter matching status + category rows, or right-click any row for the context menu.',
                },
                {
                    name: 'Simulated Fetch Latency (?delay_ms)',
                    api: 'httpClient / ?delay_ms=0|400|1200',
                    description:
                        'Append safe server-clamped ?delay_ms (0–1500 ms, bypassed in PHPUnit) to GET fetches so inline refetch and append skeletons can be inspected clearly.',
                },
            ],
        },
    ],

    unpaginated: [
        {
            category: 'PaginationMode::None & Zero LIMIT/OFFSET',
            items: [
                {
                    name: 'Full-Result Unpaginated Querying',
                    api: 'TableConfig::withoutPagination() / PaginationMode::None',
                    description:
                        'Executes matching queries without LIMIT, OFFSET, or COUNT(*) overhead, returning all active rows with meta.mode = "none" and meta.has_more = false.',
                },
                {
                    name: 'Clean Unpaginated Footer Summary',
                    api: 'TablePagination / "Showing all N results"',
                    description:
                        'Displays "Showing all N results" (or "0 results" when empty) while omitting per-page <select> dropdowns and Previous/Next/First/Last navigation buttons.',
                },
                {
                    name: 'Select All Loaded Rows Without Cohort Banner',
                    api: 'allowRowSelection(true, allowSelectAllMatching: false) / SelectionConfig::allowSelectAllMatching(false)',
                    description:
                        'Enables selecting rows across the entire loaded dataset while suppressing the redundant "Select all matching" banner.',
                },
            ],
        },
        {
            category: 'Scroll Chrome, Multi-Pinning & Inline Mutations',
            items: [
                {
                    name: 'Top Horizontal Scrollbar & Live Container Height',
                    api: "topScrollbar(true) / maxHeight('540px') / :max-height=\"'540px' | '720px' | null\"",
                    description:
                        'Toggles the synchronized top horizontal scrollbar and switches between 540px, 720px, and Unbounded (null) sticky scroll bounds live.',
                },
                {
                    name: '12 Pinnable Columns (2 Left + 1 Right Default)',
                    api: 'allowColumnPinning(true) / defaultPin(PinPosition::Left | Right)',
                    description:
                        'Pins order_number and customer_name on the left and status on the right by default while supporting visibility, ordering, resizing, and 3-column multi-sort.',
                },
                {
                    name: 'Inline Edits, Filters & Row Actions',
                    api: 'SelectCell / ToggleCell / SelectFilter / BooleanFilter / ClipboardAction / FilterByRowAction',
                    description:
                        'Updates status and VIP priority inline (Admin/Manager) under Model::preventLazyLoading(true), filters via SearchConfig::auto(), and triggers Copy Ref / More Like This.',
                },
            ],
        },
        {
            category: 'Deferred Slice Scaling & Telemetry',
            items: [
                {
                    name: 'Primary-Key Bounded Stress Slice Table',
                    api: "UnpaginatedStressSliceTable / Inertia::defer() / where('id', '<=', $slice)",
                    description:
                        'Streams UnpaginatedStressSliceTable asynchronously via toDeferredInertiaProp() with a 10×7 <TableSkeleton> fallback and graceful 0-row degradation.',
                },
                {
                    name: 'Whitelisted ?slice=500|1000|2500|5000 Selector',
                    api: 'UnpaginatedStressSliceTable::resolveSlice() / httpClient',
                    description:
                        'Tests browser scaling from 500 to 5,000 unpaginated rows in a single response while safely whitelisting slice bounds server-side.',
                },
                {
                    name: 'Live DOM Node Count & SQL Duration Metrics',
                    api: "TableConfig::debug(true) / document.querySelectorAll('*').length",
                    description:
                        'Tracks live Loaded Rows coverage, pagination mode ("none"), DOM node count, and server SQL duration_ms across every fetch.',
                },
            ],
        },
    ],

    aiAssistant: [
        {
            category: 'NL Query, Navigation & Layout (FEAT-09, FEAT-12, FEAT-13, FEAT-22, FEAT-25, FEAT-26)',
            items: [
                {
                    name: 'Ask AI Natural-Language Query & Multi-Turn Refinement (FEAT-09, FEAT-23)',
                    api: "AiConfig::driver('gemini')->query(true)->multiTurn(true, 5)",
                    description:
                        'Convert plain-English prompts into server-validated filters, sorts, search, and row grouping with 5-turn conversation refinement, confidence score, and undo.',
                },
                {
                    name: 'Column Visibility, Layout, Density & Row Pinning (FEAT-12, FEAT-13, FEAT-25)',
                    api: 'columnVisibility(true) / columnLayout(true) / pinRows(true, 10)',
                    description:
                        'Let AI show/hide columns, reorder or pin columns left/right, adjust density or wrap modes, and pin up to 10 matching rows.',
                },
                {
                    name: 'View-Mode Navigation & Row Drill-Down Link Bus (FEAT-22, FEAT-26)',
                    api: 'viewNavigation(true) / rowDrillDown(true) / rowDrillDownLinkBus(true)',
                    description:
                        'Switch between Table, Grid, Kanban, Calendar, and Gantt windows via AI or jump straight into row detail tabs, line-item sub-tables, and linked tables.',
                },
                {
                    name: 'Cmd/Ctrl+K Command Palette AI & PII Stripping',
                    api: 'TableConfig::commandPalette(true) / MaskedTextCell / AiSchemaSanitizer',
                    description:
                        'Run Ask AI directly from Cmd/Ctrl+K while excluding masked customer.tax_id values from AI schemas, summaries, and charts.',
                },
            ],
        },
        {
            category: 'Actions, Edits, Quick-Create & Triage (FEAT-14, FEAT-15, FEAT-20, FEAT-21, FEAT-27)',
            items: [
                {
                    name: 'Confirmed Row & Bulk Actions + Compare Rows (FEAT-14, FEAT-21)',
                    api: 'actions(true) / bulkActions(true) / compareRows(true)',
                    description:
                        'Propose mark_processing or bulk_flag_priority actions with dry-run affected-item previews and human confirmation, or compare 2–4 rows side by side.',
                },
                {
                    name: 'Staged Inline Batch Cell Edits (FEAT-15)',
                    api: 'batchEdits(true, 100, false) / allowBatchCellEditing(true)',
                    description:
                        'Stage validated inline note or quantity edits across matching or selected rows in reviewable draft batches before committing.',
                },
                {
                    name: 'Quick-Create Pre-Fill & Approval Queue Triage (FEAT-20, FEAT-27)',
                    api: 'quickCreate(true) / approvalTriage(true, ApprovalChain)',
                    description:
                        'Parse unstructured order snippets into validated Quick-Create fields or triage overdue Stage 1/Stage 2 approval items.',
                },
            ],
        },
        {
            category: 'Formatting, Formulas, Views & Pre-Fills (FEAT-16, FEAT-17, FEAT-18, FEAT-19, FEAT-32)',
            items: [
                {
                    name: 'Conditional Formatting, Saved Views & Formula Authoring (FEAT-16, FEAT-17, FEAT-18)',
                    api: 'conditionalFormatting(true) / savedViews(true) / formulaColumns(true)',
                    description:
                        'Author conditional formatting rules, compose reusable saved views, and validate AST/SQL formula columns from plain-English descriptions.',
                },
                {
                    name: 'Pre-Fill Exports, Schedules & Threshold Alerts (FEAT-19)',
                    api: 'exportPrefill(true) / schedulePrefill(true) / alertPrefill(true)',
                    description:
                        'Pre-populate Export, Self-Service Scheduled Report, and Threshold Alert modals directly from natural-language intent.',
                },
                {
                    name: 'Dynamic Chart Composer & Schema-Only Import Assist (FEAT-09, FEAT-32)',
                    api: 'chartComposer(true) / importAssist(true) / allowRowSample(false)',
                    description:
                        'Compose dynamic Donut/Bar/Line/Area charts on demand and map mismatched CSV/XLSX headers without sending raw cell values.',
                },
            ],
        },
        {
            category: 'Diagnostics, What-If, Prompt Library, Voice & Metering (FEAT-24, FEAT-28..35)',
            items: [
                {
                    name: 'Outlier Investigation, Diagnostics & What-If Simulation (FEAT-24, FEAT-28, FEAT-29)',
                    api: 'outlierInvestigation(true) / diagnostics(true) / whatIfSimulation(true)',
                    description:
                        'Detect anomalous order totals, diagnose missing or disabled rows/actions, and simulate deterministic discount or volume impact scenarios.',
                },
                {
                    name: 'Aggregates-Only Summary & Copyable Brief (FEAT-09, FEAT-30)',
                    api: 'summarize(true) / copyableBrief(true) / shareableSnapshots(true)',
                    description:
                        'Generate aggregates-only executive summaries and copy formatted Markdown/HTML briefs paired with optional shareable snapshots.',
                },
                {
                    name: 'Saved Prompt Library, Multi-Language RTL & Voice Input (FEAT-31, FEAT-33, FEAT-34)',
                    api: 'promptLibrary(true) / multiLanguage(true, match_prompt) / voiceInput(true)',
                    description:
                        'Run parameterized team/personal prompt templates, receive localized replies across en/es/fr/de/ar/pt-BR with RTL support, and dictate prompts via voice.',
                },
                {
                    name: 'Per-Tenant & Per-User Token Budgets (FEAT-35)',
                    api: 'AiTokenBudgetConfig::make(true)->userDaily(250000)->tenantDaily(1000000)',
                    description:
                        'Track daily/monthly weighted token consumption per actor and tenant in tabula_ai_token_usage with 80% warning thresholds.',
                },
            ],
        },
        {
            category: 'Intent Routing, Grounding, Dry-Run & Eval Harness (FEAT-44..48)',
            items: [
                {
                    name: 'Intent-Routed Two-Stage Schemas (FEAT-44)',
                    api: 'intentRouting(true, maxCapabilities: 2) / twoStageSchemas(true)',
                    description:
                        'Route Ask AI prompts to compact two-stage capability schemas without bloating every turn with all extensions.',
                },
                {
                    name: 'Compound Proposals & Transient Highlights (FEAT-45)',
                    api: 'compoundProposals(true) / transientHighlights(true)',
                    description:
                        'Execute multi-intent proposals and apply non-persistent transient row/cell highlights cleanly in one turn.',
                },
                {
                    name: 'Unit Grounding, Value Hints & Clarification Chips (FEAT-46)',
                    api: 'unitGrounding(true) / valueHints(true) / clarificationChips(true, 0.6)',
                    description:
                        'Ground currency/scale multipliers, sample distinct low-cardinality column values, and offer clarification chips below 0.6 confidence.',
                },
                {
                    name: 'Pre-Execution AI Dry-Run Preview (FEAT-47)',
                    api: 'dryRunPreview(true, maxScanRows: 5000)',
                    description:
                        'Preview bounded matching row counts and sample targets before applying proposed AI queries, actions, or batch edits.',
                },
                {
                    name: 'Model Tier Routing, Telemetry, Feedback & Eval CLI (FEAT-48)',
                    api: 'modelTier() / ai_feedback / php artisan tabula:ai-eval',
                    description:
                        'Assign routing, fast, and reasoning model tiers per capability, capture thumbs up/down feedback, and run golden evaluation suites.',
                },
            ],
        },
    ],

    governance: [
        {
            category: 'Export Governance & DLP (FEAT-01)',
            items: [
                {
                    name: 'DLP Redaction Profiles & Column Protection',
                    api: 'ExportRedactionProfile / RedactionStrategy::Mask | Omit | Allow',
                    description:
                        'Apply Standard Masked (masks customer_email, omits customer.tax_id) or Admin Privileged Unmasked profiles automatically per actor.',
                },
                {
                    name: 'Required Export Reasons & Metadata Audit Headers',
                    api: 'ExportReasonConfig::presets()->requireNoteWhenPreset()->includeInMetadataHeader(true)',
                    description:
                        'Enforce justification presets (compliance_audit requires detailed note) and embed Reason, Redaction Profile, and Export Fingerprint in exports.',
                },
                {
                    name: 'Per-Actor / Per-Tenant Quotas & Export Approvals',
                    api: 'ExportQuotaConfig / ExportApprovalConfig::rowThreshold(25)->disallowSelfApproval(true)',
                    description:
                        'Enforce hourly/daily row and job limits, queue exports >= 25 rows into pending_approval, record tabula_export_audits, and enforce separation of duties.',
                },
            ],
        },
        {
            category: 'Bulk Dry-Run & Multi-Stage Approvals (FEAT-02, FEAT-03)',
            items: [
                {
                    name: 'Bulk-Action Dry-Run & Impact Preview (FEAT-02)',
                    api: 'BulkAction::dryRun(DryRunConfig::make()->skipWhen()->warnWhen()->blockWhen()->requirePreview(true))',
                    description:
                        'Preview affected order counts, monetary volume, skipped cancelled rows, and >=15% rebate warnings with signed impact_token commit protection.',
                },
                {
                    name: '2-Stage Maker-Checker Approval Chain (FEAT-03)',
                    api: 'ApprovalChain::make()->stages([manager_review, finance_director])->preventSelfApproval()',
                    description:
                        'Route orders through Stage 1 (Manager/Admin) and Stage 2 (Admin Finance Director) with SLA deadlines and maker-checker self-approval blocking.',
                },
                {
                    name: 'Submit, Withdraw & Review Actions',
                    api: 'ApprovalPlugin / SubmitForApprovalAction / WithdrawApprovalAction',
                    description:
                        'Submit Processing/Cancelled orders for approval, withdraw back to Processing, or review pending requests directly from the Approval Queue tab.',
                },
            ],
        },
    ],

    automationAndSchema: [
        {
            category: 'Self-Service Reports & Threshold Alerts (FEAT-04)',
            items: [
                {
                    name: 'Self-Service Scheduled Exports',
                    api: 'ExportConfig::selfServiceSchedules(ScheduledReportConfig::make()->allowRunNow(true))',
                    description:
                        'Create, pause/resume, edit, delete, and Run Now recurring CSV/XLSX reports scoped to allowed recipient domains (tabula.test).',
                },
                {
                    name: 'Threshold & Delta Table Alerts',
                    api: 'AbstractTable::alerts() / AlertConfig::metrics([rowCount, sum, avg])->allowDeltaConditions(true)',
                    description:
                        'Monitor order count, revenue sum, and average order size with dry-run Test Alert checks, cooldowns, recovery notices, and tabula_alert_runs history.',
                },
            ],
        },
        {
            category: 'Conditional Formatting, Custom Fields & Formulas (FEAT-06, FEAT-08)',
            items: [
                {
                    name: 'User-Configurable Conditional Formatting (FEAT-06)',
                    api: 'TableConfig::allowConditionalFormatting(true) / ConditionalFormattingRule',
                    description:
                        'Combine starter PresetView rules (VIP > $2,500, Cancelled line-through) with live user-authored row and cell formatting rules.',
                },
                {
                    name: 'Database Tenant Custom Fields (FEAT-08)',
                    api: 'DatabaseCustomFieldProvider / CustomFieldsConfig::allowedJsonColumns([metadata])',
                    description:
                        'Expose seeded JSON custom fields (po_reference, risk_tier, vip_priority) with search, filtering, exports, and persona-gated inline editing.',
                },
                {
                    name: 'AST-Validated Formula Columns (FEAT-08)',
                    api: 'DatabaseFormulaColumnProvider / FormulaColumnsConfig::allowSqlCompilation(true)',
                    description:
                        'Inspect SQL-sortable computed formulas (avg_item_value, priority_score) and validate, create, update, or delete custom expressions live.',
                },
            ],
        },
    ],

    planning: [
        {
            category: 'Hierarchical Tree-Grid View (FEAT-05)',
            items: [
                {
                    name: 'Lazy Adjacency Tree & Subtree Expansion',
                    api: 'TreeGridView::make()->parentColumn(parent_id)->lazy(25)->defaultExpandedDepth(1)',
                    description:
                        'Render multi-level WBS initiatives, workstreams, and tasks with on-demand /demo/planning/tree/{rowKey}/children subtree loading.',
                },
                {
                    name: 'Parent Rollup Aggregates',
                    api: 'TreeRollup::make(Aggregate::Sum | Aggregate::Avg)',
                    description:
                        'Roll up child budget_cents, estimated_hours, and actual_hours sums plus average progress_percent onto parent initiatives and workstreams.',
                },
                {
                    name: 'Transactional Drag-to-Reparent & Undo',
                    api: 'TreeGridView::reparentable()->allowUndo(true, 30)',
                    description:
                        'Drag tasks across workstreams (Manager/Admin) with transactional persistence and a 30-second undo banner.',
                },
            ],
        },
        {
            category: 'Resource Planning & Interactive Gantt (FEAT-07)',
            items: [
                {
                    name: 'Timeline Bars, Milestones & Dependencies',
                    api: 'GanttView::make()->milestoneWhen()->dependsOnColumn(depends_on_id)',
                    description:
                        'Visualize task start/end bars, progress fills, milestone diamonds (WBS-4.2.M), and dependency arrows across initiatives.',
                },
                {
                    name: 'Resource Capacity Lanes & Overload Warnings',
                    api: 'resourceColumn(team_id, team.name)->resourceCapacity(40.0, week)->overloadThresholds(0.85, 1.0)',
                    description:
                        'Group tasks by Resource Team lanes and highlight capacity warning (85%) and overload (100%) thresholds against 40h/week limits.',
                },
                {
                    name: 'Reschedule, Resize, Reassign & Zoom Windows',
                    api: 'onReschedule() / onResize() / onReassign() / allowedPeriods([day, week, month, quarter])',
                    description:
                        'Drag bars to reschedule, drag edges to resize, drag across team lanes to reassign (Manager/Admin), and switch Day/Week/Month/Quarter zoom.',
                },
            ],
        },
    ],

    auditAndCollaboration: [
        {
            category: 'Change History, Frozen Snapshots & Break-Glass PII (FEAT-36, FEAT-37, FEAT-38)',
            items: [
                {
                    name: 'Field-Level Change History & Point-in-Time Revert (FEAT-36)',
                    api: 'ChangeHistoryConfig::allowFieldRevert()->allowVersionRestore()->requireRevertReason(true, 5)',
                    description:
                        'Inspect per-field audit diffs in row detail drawers with sensitive tax_id redaction for non-admins and reason-required field revert/version restore.',
                },
                {
                    name: 'Immutable Frozen Snapshots & Dual Sign-Off (FEAT-37)',
                    api: 'FrozenSnapshotConfig::requirePeriodLabel()->signOffRoles([manager, admin])->allowLiveDiff(true)',
                    description:
                        'Capture signed point-in-time table snapshots with redacted masked columns, attestation sign-offs, live diff inspection, and CSV/XLSX export.',
                },
                {
                    name: 'Break-Glass PII Reveal & Copy Auditing (FEAT-38)',
                    api: 'MaskedTextCell::breakGlassReveal(ttlSeconds: 30, reasonRequired: true, allowCopy: true)',
                    description:
                        'Require Manager/Admin justification (min 10 chars) and rate limits to reveal or copy customer.tax_id with 30s auto-relock and database audit logging.',
                },
            ],
        },
        {
            category: 'Row/Cell Comments, @Mentions & Record Merge (FEAT-39, FEAT-43)',
            items: [
                {
                    name: 'Contextual Row/Cell Comments & @Mentions (FEAT-39)',
                    api: 'CommentsConfig::allowCellComments()->mentions()->trackUnread() / CommentsFilter',
                    description:
                        'Post threaded comments on rows or cells, @mention team members, resolve threads, track unread counts, and filter by unresolved or mentioned-me.',
                },
                {
                    name: 'Two-Phase Record Merge & Deduplication (FEAT-43)',
                    api: 'MergeRecordsAction::minRows(2)->maxRows(4)->impactRelations()->dangerConfirm(MERGE)',
                    description:
                        'Select 2–4 duplicate orders to choose a master record, resolve field strategies (Max, ConcatUnique, custom input), preview relation impacts, and soft-delete duplicates.',
                },
            ],
        },
    ],

    analyticsAndIngestion: [
        {
            category: 'Inline Attachments & Period Comparison (FEAT-40, FEAT-41)',
            items: [
                {
                    name: 'Inline Row Document Attachments on JSON Column (FEAT-40)',
                    api: 'AttachmentColumn::jsonColumn(documents)->allowUpload()->allowPreview()->showThumbnails(true)',
                    description:
                        'Upload, preview, download, and delete up to 10 PDF/image/CSV files per order directly inside the Documents cell stored in JSON.',
                },
                {
                    name: 'Period-over-Period Comparison & Sparklines (FEAT-41)',
                    api: 'PeriodComparisonConfig::allowedModes([PreviousPeriod, MoM, QoQ, YoY, Custom])->sparklineBuckets(7)',
                    description:
                        'Compare current period metrics against previous, MoM, QoQ, YoY, or custom date windows with summary delta badges, 7-bucket sparklines, and group subtotals.',
                },
            ],
        },
        {
            category: 'Saved Import Mapping Profiles & Automated Ingestion (FEAT-42)',
            items: [
                {
                    name: 'Saved & Preset Import Mapping Profiles (FEAT-42)',
                    api: 'ImportMappingProfileConfig::allowPersonal()->allowTeamSharing()->autoApplyThreshold(0.85)',
                    description:
                        'Auto-match or manage personal and team-shared CSV/XLSX mapping profiles including the ERP Orders Standard CSV preset with trim/uppercase transforms.',
                },
                {
                    name: 'Automated Folder/Disk Ingestion Pipeline (FEAT-42)',
                    api: 'ImportIngestionConfig::prefixes()->deduplicateByChecksum() / tabula:run-import-ingestion',
                    description:
                        'Poll inbox prefixes on disk with checksum deduplication, move processed/failed files cleanly, and run dry-run checks via php artisan tabula:run-import-ingestion.',
                },
            ],
        },
    ],
}
