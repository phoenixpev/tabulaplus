import type { DemoFeatureGroup, DemoPageKey } from '@/types/demo'

export const DEMO_PAGE_FEATURES: Record<DemoPageKey, readonly DemoFeatureGroup[]> = {
    orders: [
        {
            category: 'Pagination, Counts & Transports',
            items: [
                {
                    name: 'Pagination Modes',
                    api: 'PaginationMode::Offset | Simple | Cursor',
                    description:
                        'Switch between Offset, Simple, and Cursor pagination; cursor mode disables sorting on items_count and is_priority.',
                },
                {
                    name: 'Count Strategies',
                    api: 'CountStrategy::Exact | Estimated | Capped | Cached',
                    description:
                        'Compare Exact, Estimated, Capped (cap: 100), and Cached (cacheTtl: 60s) row count strategies live.',
                },
                {
                    name: 'Live Transport Switching',
                    api: 'TransportMode::TanStackQuery | Inertia | Fetch',
                    description:
                        'Swap between TanStack Query caching, Inertia partial reloads, and native Fetch requests above the table.',
                },
                {
                    name: 'Page History Mode',
                    api: 'paginateAsPages()',
                    description:
                        'Toggle URL replace vs push history entries so page changes can become standalone browser history steps.',
                },
            ],
        },
        {
            category: 'Sorting & Search',
            items: [
                {
                    name: 'Multi-Column Sorting',
                    api: 'allowMultiSort(true, maxColumns: 3)',
                    description:
                        'Hold Shift and click up to 3 column headers to compose multi-column sort clauses.',
                },
                {
                    name: 'Portable NULLS LAST',
                    api: 'NullsPosition::Last / coalesce()',
                    description:
                        'Sort shipped_at in either direction while keeping unshipped (NULL) orders consistently at the bottom.',
                },
                {
                    name: 'Dialect-Aware JSON Priority Sort',
                    api: 'BooleanColumn::sortable()',
                    description:
                        'Sort the Priority column backed by metadata->priority_tier across SQLite, MySQL, and PostgreSQL dialects.',
                },
                {
                    name: 'Search & Match Highlighting',
                    api: 'SearchConfig / highlightSearch(true)',
                    description:
                        'Search across order_number, customer_name, and customer_email with live match highlighting in cells.',
                },
            ],
        },
        {
            category: 'Core Filters & Column Controls',
            items: [
                {
                    name: 'Select & Multi-Select Filters',
                    api: 'SelectFilter / MultiSelectFilter',
                    description:
                        'Filter orders by a single status or combine multiple category values simultaneously.',
                },
                {
                    name: 'JSON Priority Boolean Filter',
                    api: 'BooleanFilter',
                    description:
                        'Filter VIP vs non-VIP orders directly against the JSON metadata->priority_tier field.',
                },
                {
                    name: 'Date & Number Range Filters',
                    api: 'DateRangeFilter / NumberRangeFilter::multiplier(100)',
                    description:
                        'Apply Last 7 Days, Last 30 Days, This Month, or YTD presets on ordered_at, or filter dollar amounts scaled to cents.',
                },
                {
                    name: 'Soft-Delete & Relation Filters',
                    api: 'TrashedFilter / HasRelationFilter::allowCount(true)',
                    description:
                        'Include soft-deleted orders or filter by whether related invoices exist and their count.',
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
                    name: 'Copyable Code & Identity Cells',
                    api: 'CodeCell::copyable() / AvatarCell / StackCell / TextCell',
                    description:
                        'Copy order numbers with one click and inspect AvatarCell images, StackCell email subtitles, and TextCell regions.',
                },
                {
                    name: 'TruncatedTextCell 3 Info Modes',
                    api: 'TruncatedTextCell / FullTextDisplay::Hover | Popover | Modal',
                    description:
                        'Click or hover the info trigger on Notes (Hover), Shipping (Popover), and Terms (Modal) to view full text.',
                },
                {
                    name: 'Link, Progress & Status Dot',
                    api: 'LinkCell::inertia(true) / ProgressCell::thresholds() / StatusDotCell::pulse()',
                    description:
                        'Open Team Portals via Inertia links, check thresholded fulfillment bars, and watch pulsing dots on Processing rows.',
                },
                {
                    name: 'Numbers, Multi-Currency Money, Dates & Booleans',
                    api: 'NumberCell::prefix(\'#\') / MoneyCell::inCents() / DateCell / BooleanCell',
                    description:
                        'Render #-prefixed sequence numbers, multi-currency amounts, formatted datetimes, and Yes/No dispatch labels.',
                },
                {
                    name: 'Badges, Enums & Tag Lists',
                    api: 'BadgeCell / EnumCell / TagListCell::maxVisible(2)',
                    description:
                        'Display warehouse badges, category enums, and overflow-capped color tag pills.',
                },
            ],
        },
        {
            category: 'Inline Editing & Interactive Cells',
            items: [
                {
                    name: 'Inline Editable Text & Related Model Save',
                    api: 'EditableTextCell::allowRelationSave()',
                    description:
                        'Click Edit Name or Customer Company (customer.company) to edit the order or its related Customer record inline.',
                },
                {
                    name: 'Numeric, Money & Date Editors',
                    api: 'EditableNumberCell / EditableMoneyCell / EditableDateCell::withTime()',
                    description:
                        'Update item quantities (1–999), currency-aware money amounts, and nullable shipped_at timestamps inline.',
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
                    name: 'Custom Consumer Cells',
                    api: 'QuantityStepperCell / CustomCell::for(\'demo:channel-pill\')',
                    description:
                        'Adjust quantities with the custom demo:quantity-stepper cell and view custom demo:channel-pill badges.',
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
            category: '5 Core Action Primitives',
            items: [
                {
                    name: 'Function Actions & Auto Queueing',
                    api: 'FunctionAction / ExecutionMode::Auto',
                    description:
                        'Run Flag Tier on any row or select rows for Expedite Cohort (auto-queues above queueThreshold: 25).',
                },
                {
                    name: 'Route Navigation Action',
                    api: 'RouteAction::dispatch(RouteDispatch::Inertia)',
                    description:
                        'Open a row ⋯ ellipsis menu and choose Team Portal to navigate to that order\'s team page via Inertia.',
                },
                {
                    name: 'Frontend Event & Clipboard Actions',
                    api: 'FrontendAction',
                    description:
                        'Click Selection Guide in the header to log an event above the table, or run Copy Order # from the ⋯ menu.',
                },
                {
                    name: 'Custom & Sub-Table Modals',
                    api: 'ModalAction / TableModalAction',
                    description:
                        'Inspect JSON payloads in demo:order-payload-modal (lazyProps) or open OrderAuditLogsTable in a modal.',
                },
                {
                    name: 'Streamed Downloads',
                    api: 'DownloadAction',
                    description:
                        'Stream orders-manifest.csv from the header toolbar or download per-row .txt receipts from the ⋯ menu.',
                },
            ],
        },
        {
            category: 'CRUD, Quick Create & Undo',
            items: [
                {
                    name: 'Create Modal with Conditional Fields',
                    api: 'CreateAction / visibleWhen() / requiredWhen()',
                    description:
                        'Open New Order and switch Fulfillment Type to watch Courier Tracking # and Dispatch Notes appear conditionally.',
                },
                {
                    name: 'Bottom Quick-Create Row',
                    api: 'QuickCreateConfig / QuickCreatePosition::Bottom',
                    description:
                        'Click Quick add order at the bottom of the table to create a new order inline without leaving the grid.',
                },
                {
                    name: 'Edit, Duplicate & Toggle Shipped',
                    api: 'EditAction / DuplicateAction::beforeSave() / ToggleAction::asTimestamp()',
                    description:
                        'Edit fields in a modal, clone orders with generated numbers, or toggle shipped_at timestamps.',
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
                    name: 'Cohort Selection & Auto-Pinning',
                    api: 'SelectionConfig::matchSelectedBy([\'status\', \'currency\']) / pinSelectedRows(true)',
                    description:
                        'Select a row to enforce same-status + same-currency matching and auto-pin selected rows; cancelled/refunded rows stay disabled.',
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
            category: 'ColumnSets, Views & Snapshots',
            items: [
                {
                    name: 'ColumnSets',
                    api: 'columnSets()',
                    description:
                        'Switch column presets between Operations, Finance, and Fulfillment directly in the toolbar.',
                },
                {
                    name: 'Grouped Preset Views',
                    api: 'presetViews()',
                    description:
                        'Jump between Active Pipeline (pinned default), High-Value USD, and Unshipped Backlog views.',
                },
                {
                    name: 'Personal, Shared & Locked Views',
                    api: 'allowSavedViews() / preferenceDriver(\'database\') / manageLockedViews()',
                    description:
                        'Save personal or shared views to SQLite; switch to Admin to create or toggle locked team views.',
                },
                {
                    name: 'Shareable Snapshots',
                    api: 'shareableSnapshots(enabled: true, ttlDays: 30)',
                    description:
                        'Generate a 30-day shareable URL snapshot capturing the current view, filters, and sort state.',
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
            category: 'Export & Tenant-Scoped Import',
            items: [
                {
                    name: 'Watermarked CSV Export',
                    api: 'ExportConfig::withMetadataHeader() / watermark()',
                    description:
                        'Export filtered orders to CSV stamped with metadata headers and an actor/role/timestamp watermark.',
                },
                {
                    name: 'Tenant-Scoped CSV Import Wizard',
                    api: 'ImportConfig::fillScope() / upsertBy([\'order_number\'])',
                    description:
                        'As Admin or Manager, upload a CSV with encoding/delimiter auto-detection, example template download, and team-scoped upsert.',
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
                    name: 'Federated Global Search',
                    api: '<TableGlobalSearch>',
                    description:
                        'Search across both customers and invoices simultaneously from the shared global search input below.',
                },
                {
                    name: 'Master-Detail TableLinkBus',
                    api: 'useTableLinkBus() / linked_from / SelectFilter::asyncOptions()',
                    description:
                        'Select a customer row in the directory to dynamically filter the linked Invoices table or search customers asynchronously.',
                },
            ],
        },
    ],

    detailsAndQuerying: [
        {
            category: 'Detail Views & Scoped Sub-Tables',
            items: [
                {
                    name: 'Switchable Detail Presentation',
                    api: 'ExpandableRow / DetailPresentation::Inline | SlideOver',
                    description:
                        'Toggle between Inline Expandable Row (multiple rows open) and Slide-Over Drawer with stats and inline detail actions.',
                },
                {
                    name: 'Scoped Line Items Sub-Table',
                    api: 'RowDetail::subTable(\'items\', OrderLineItemsTable::class)',
                    description:
                        'Expand any order to load OrderLineItemsTable via tb_sc_* scope tokens and edit line item quantities (1–99) inline.',
                },
                {
                    name: 'Modal Audit Trail & Team Portals',
                    api: 'TableModalAction / rowUrl()',
                    description:
                        'Launch OrderAuditLogsTable in a modal from a row action or click a row to navigate to its Team Portal.',
                },
            ],
        },
        {
            category: 'Tabs, Cascading Filters & Rule Builder',
            items: [
                {
                    name: 'Status Tabs with Counts',
                    api: 'TableTab::withCounts(true)',
                    description:
                        'Switch between All Orders, Pending, Processing, Completed, and Cancelled tabs with live count badges.',
                },
                {
                    name: 'Cascading Dependent Filter',
                    api: 'SelectFilter::dependsOn(\'team_id\')',
                    description:
                        'Choose a Team to unlock and filter the searchable async Customer dropdown; changing Team clears Customer automatically.',
                },
                {
                    name: 'Visual QueryBuilderFilter',
                    api: 'QueryBuilderFilter::maxDepth(2)->maxRules(10)',
                    description:
                        'Compose nested AND/OR rule groups across text, enum, number, date, and JSON priority_tier fields.',
                },
                {
                    name: 'Structured Search & Relation Filters',
                    api: 'SearchConfig::structured(true) / HasRelationFilter',
                    description:
                        'Enter structured tokens like status:completed @vip in search, or filter orders by Tags and Invoices relation counts.',
                },
            ],
        },
        {
            category: 'Columns, Grouping & Reorder',
            items: [
                {
                    name: 'Multi-Level ColumnGroups & Summaries',
                    api: 'ColumnGroup / Count / Sum::groupByCurrency()',
                    description:
                        'Inspect nested Order & Routing -> Customer & Team headers alongside footer order counts and currency-grouped totals.',
                },
                {
                    name: 'Computed & Relational Aggregate Columns',
                    api: 'ComputedColumn::selectRaw() / CountColumn / SumColumn / ExistsColumn',
                    description:
                        'View SQL-computed Avg / Item, Line Items count, Invoiced Total sum, and Invoiced? boolean indicator columns.',
                },
                {
                    name: 'Row Grouping & Drag-Reorder',
                    api: 'groupByOptions() / DateBucket::Month / reorderable(\'sort_order\')',
                    description:
                        'Group rows by Status, Category, Priority Tier, or Order Month, or drag rows to reorder as Admin or Manager.',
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
                    name: 'Table, List, SplitInbox & Grid',
                    api: 'TableView / ListView / SplitInboxView / GridView',
                    description:
                        'Switch between classic Table, List rows, master-detail Split Inbox, and cover-image Grid cards.',
                },
                {
                    name: 'Interactive Kanban & Calendar',
                    api: 'KanbanView::onMove() / CalendarView::onReschedule()',
                    description:
                        'Drag Kanban cards across status columns with revenue subtotals or reschedule orders in Calendar view (Admin/Manager).',
                },
                {
                    name: 'Timeline, Map & Custom Invoice Strip',
                    api: 'TimelineView / MapView / CustomViewMode',
                    description:
                        'Inspect day-bucketed timelines, customer geo coordinates on Map view, or the custom demo:view-invoice-strip ribbon.',
                },
            ],
        },
        {
            category: 'Charts, Batch Edits & Operational UX',
            items: [
                {
                    name: 'Collapsible Aggregate Charts',
                    api: 'ChartSeries / ChartType::Donut | Bar',
                    description:
                        'Open the chart panel for Orders by Status (Donut count) and Revenue by Category (Bar money sum in USD).',
                },
                {
                    name: 'Transactional Batch Edit & Edit Locking',
                    api: 'allowBatchCellEditing(transactional: true) / lockOnEdit(ttlSeconds: 60)',
                    description:
                        'Stage multiple inline cell edits with 60s optimistic edit locks and commit all changes atomically.',
                },
                {
                    name: 'Row Pinning, Context Menu & Command Palette',
                    api: 'pinRowWhen() / contextMenu(true) / commandPalette(true)',
                    description:
                        'See VIP orders pinned at the top, right-click any row for actions, or press Cmd/Ctrl+K for the command palette.',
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
                    name: '12 Artisan CLI Commands',
                    api: 'tabula:types / tabula:doctor / tabula:inspect / tabula:schema / tabula:fixtures',
                    description:
                        'Reference all 12 package setup, scaffolding, contract export, diagnostics, and maintenance commands.',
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
}
