import type { DemoFeatureGroup, DemoPageKey } from '@/types/demo'

export const DEMO_PAGE_FEATURES: Record<DemoPageKey, readonly DemoFeatureGroup[]> = {
    orders: [
        {
            category: 'Pagination, Counts & Transports',
            items: [
                {
                    name: 'Pagination Modes',
                    api: 'PaginationMode::Offset | Simple | Cursor | LoadMore',
                    description:
                        'Switch seamlessly between offset page numbers, next/prev simple links, keyset cursor pagination, and LoadMore append.',
                },
                {
                    name: 'Count Strategies',
                    api: 'CountStrategy::Exact | Estimated | Capped | Cached',
                    description:
                        'Compare exact COUNT(*) totals against fast estimated, capped (has_more), and TTL-cached query count strategies.',
                },
                {
                    name: 'Transport Adapters',
                    api: 'TransportMode::TanStackQuery | Inertia | Fetch',
                    description:
                        'Swap data transport adapters live between TanStack Query caching, Inertia partial reloads, and native Fetch.',
                },
            ],
        },
        {
            category: 'Sorting, Filtering & Search',
            items: [
                {
                    name: 'Multi-Column & Nulls Sorting',
                    api: 'multiSort(maxColumns: 3) / NullsPosition::Last',
                    description:
                        'Sort across up to 3 columns simultaneously, including relation sorting on team.name with null ordering.',
                },
                {
                    name: '7 Built-in Filter Types',
                    api: 'Select / MultiSelect / DateRange / NumberRange / Boolean / HasRelation / Trashed',
                    description:
                        'Filter orders cleanly across enum selects, date range presets, numeric bounds, VIP flags, invoice presence, and soft deletes.',
                },
                {
                    name: 'Debounced Search & Match Highlighting',
                    api: 'SearchMode::Contains | StartsWith | Exact',
                    description:
                        'Live search across order_number, customer_name, and customer_email with configurable prefix/exact mode and query match highlights.',
                },
            ],
        },
    ],

    infiniteScroll: [
        {
            category: 'Auto-Load Scroll & Multi-Column Pinning',
            items: [
                {
                    name: 'LoadMore & Auto-Load Toggle',
                    api: 'PaginationMode::LoadMore / autoLoadOnScroll()',
                    description:
                        'Append cursor batches automatically via IntersectionObserver or fall back to manual Load More button clicks.',
                },
                {
                    name: 'Fixed Scroll Viewport & Top Scrollbar',
                    api: 'maxHeight("460px") / topScrollbar(true)',
                    description:
                        'Switch bounded vertical scroll viewports and keep a synchronized horizontal top scrollbar on wide datasets.',
                },
                {
                    name: '6 Pinned Columns + Sticky Actions',
                    api: 'PinPosition::Left | Right / ColumnCustomizer',
                    description:
                        'Default left/right pinned columns with interactive L1-L3/R1-R3 customizer slots and context menu.',
                },
            ],
        },
        {
            category: 'Zero-Jump Skeletons & Deferred Props',
            items: [
                {
                    name: 'Simulated Latency & Replay Skeleton',
                    api: '?delay_ms=... / <TableSkeleton>',
                    description:
                        'Simulate 0-1500 ms cursor fetch latency for append skeletons and replay full 8x7 table skeleton transitions.',
                },
                {
                    name: 'Isolated Deferred Prop Streaming',
                    api: 'toDeferredInertiaProp() / <DataTable :initial="undefined">',
                    description:
                        'Render a smooth 6x7 <TableSkeleton> while the deferred Inertia prop streams in with isolated client storage scope.',
                },
            ],
        },
    ],

    paginatedPages: [
        {
            category: 'Offset, Simple, Cursor & Keyset Modes',
            items: [
                {
                    name: 'Dedicated Mode Switching & Deep Links',
                    api: 'paginateAsPages() / POST /demo/paginated-pages/mode',
                    description:
                        'Test Offset, Simple, Cursor, and Keyset pagination side-by-side with isolated URL state on each page.',
                },
                {
                    name: 'Selection & Multi-Sort Preservation',
                    api: 'allowRowSelection() / pinSelectedRows(true)',
                    description:
                        'Retain selected rows and sort criteria safely across forward pagination and browser back navigation.',
                },
            ],
        },
        {
            category: 'URL History & Browser Popstate Cache',
            items: [
                {
                    name: 'Replace vs Push URL History',
                    api: 'urlHistoryMode("replace" | "push")',
                    description:
                        'Compare replaceState updates against pushState entries inspected live via the browser History Trail debugger.',
                },
                {
                    name: 'Popstate Instant Cache Restoration',
                    api: 'useTable / Inertia router popstate',
                    description:
                        'Verify instant cached page restoration when pressing Browser Back/Forward across visited paginated URLs.',
                },
            ],
        },
    ],

    unpaginated: [
        {
            category: 'Zero-Pagination Data Delivery',
            items: [
                {
                    name: 'PaginationMode::None',
                    api: 'PaginationMode::None / allowUnpaginated()',
                    description:
                        'Bypass LIMIT/OFFSET SQL slicing and stream the full filtered Order dataset into a single client table payload.',
                },
                {
                    name: 'Bounded Server Safety Cap',
                    api: 'defaultMaxUnpaginatedRows()',
                    description:
                        'Protect backend memory with explicit unpaginated row caps while keeping zero pagination chrome.',
                },
            ],
        },
        {
            category: 'Client Selection, Pinning & Exports',
            items: [
                {
                    name: 'Client-Side Selection & Row Pinning',
                    api: 'allowRowSelection(true) / allowRowPinning(true)',
                    description:
                        'Select all matching records, pin priority rows to top/bottom, and jump cleanly without server round-trips.',
                },
                {
                    name: 'Export & Query Telemetry',
                    api: 'ExportConfig / TableDebugTelemetry',
                    description:
                        'Inspect SQL count/query telemetry confirming zero pagination count queries executed alongside instant CSV/XLSX exports.',
                },
            ],
        },
    ],

    details: [
        {
            category: 'Expandable Row Drawers',
            items: [
                {
                    name: 'Inline Accordion vs Slide-Over Drawer',
                    api: 'DetailPresentation::Inline | SlideOver',
                    description:
                        'Toggle detail presentation cleanly between inline expandable table rows and a slide-over inspection panel.',
                },
                {
                    name: 'Lazy vs Eager Detail Loading',
                    api: 'ExpandMode::Lazy | Eager',
                    description:
                        'Fetch order items and detail stats lazily on expand or eagerly embed detail payloads during initial table query.',
                },
            ],
        },
        {
            category: 'Sub-Tables, Modals & Drilldowns',
            items: [
                {
                    name: 'Nested Line-Items & Customer Sub-Tables',
                    api: 'RowDetail::subTable() / DetailStat',
                    description:
                        'Render full interactive child Tabula tables and summary KPI stat cards directly inside row detail drawers.',
                },
                {
                    name: 'Table Modal & Team Portal Drilldowns',
                    api: 'TableModalAction / /demo/teams/{team:slug}/orders',
                    description:
                        'Open nested tables inside modals via TableModalAction or jump via row-click into team-scoped routes.',
                },
            ],
        },
    ],

    teamOrders: [
        {
            category: 'Scoped Route & Parameterized Tables',
            items: [
                {
                    name: 'Parameterized Eloquent Scope Chain',
                    api: 'TeamScopedOrdersTable::forTeam($team)',
                    description:
                        'Automatically filter orders, exports, and actions by the bound {team:slug} route parameter.',
                },
                {
                    name: 'Sibling Team Switching',
                    api: 'Route::table("/demo/teams/{team:slug}/orders")',
                    description:
                        'Navigate directly between team portals while keeping the active Details sidebar navigation highlighted.',
                },
            ],
        },
        {
            category: 'Breadcrumbs & Inherited Order Capabilities',
            items: [
                {
                    name: 'Team Context Return Links',
                    api: 'Demo/Details Back Navigation',
                    description:
                        'Switch between sibling team sub-tables or return cleanly to the primary Row Details directory.',
                },
            ],
        },
    ],

    querying: [
        {
            category: 'Tabs, ColumnGroups & Aggregates',
            items: [
                {
                    name: 'Scoped TableTabs & Nested ColumnGroups',
                    api: 'TableTab::make() / ColumnGroup::make() (3-level)',
                    description:
                        'Switch operational Order segments via count-badged tabs across multi-level grouped header spans.',
                },
                {
                    name: 'Relational & Computed Columns',
                    api: 'CountColumn / SumColumn / ExistsColumn / ComputedColumn',
                    description:
                        'Project sub-query aggregates, SQL expressions, and dual-scope footer summaries (SummaryScope::Both).',
                },
            ],
        },
        {
            category: '11 Filter Types, Grouping & Reordering',
            items: [
                {
                    name: 'QueryBuilder, JSON Path & Cascading Filters',
                    api: 'QueryBuilderFilter / Filter::jsonPath() / CallbackFilter',
                    description:
                        'Combine nested AND/OR rule builders, searchable multi-selects, JSON metadata filters, and custom #filter-* slots.',
                },
                {
                    name: 'RowGroup, RowTone & Drag Reordering',
                    api: 'RowGroup::make("status") / rowTone() / reorderable()',
                    description:
                        'Group rows with group-level summaries, apply status tone highlights, and reorder rows persistently.',
                },
            ],
        },
    ],

    dataSources: [
        {
            category: 'Non-Eloquent Tabula Adapters',
            items: [
                {
                    name: 'CollectionDataSource Adapter',
                    api: 'CollectionDataSource::make($items)',
                    description:
                        'Drive sorting, filtering, search, and pagination directly from in-memory PHP Arrays and Laravel Collections.',
                },
                {
                    name: 'Deferred QueryBuilderDataSource',
                    api: 'QueryBuilderDataSource::make(DB::table(...))',
                    description:
                        'Run raw database query builder tables without an Eloquent model, streamed smoothly as a deferred Inertia prop.',
                },
            ],
        },
    ],

    prefill: [
        {
            category: 'Pre-Filled State & Client Drafts',
            items: [
                {
                    name: 'Initial Query, Filters & Selection Prefill',
                    api: 'TablePrefillPayload / prefill()',
                    description:
                        'Boot tables with server-injected search terms, multi-column sorts, filter presets, and pre-selected row keys.',
                },
                {
                    name: 'Staged Unsaved Draft Cell Edits',
                    api: 'draftEdits / prefill cohort locking',
                    description:
                        'Populate dirty inline cell values before user interaction so operators review and save staged batches safely.',
                },
            ],
        },
    ],

    headless: [
        {
            category: 'Pure @tabula/headless Composables',
            items: [
                {
                    name: 'Zero Styled UI Dependencies',
                    api: 'useHeadlessTable() / TablePagination',
                    description:
                        'Build custom semantic Tailwind table markup powered entirely by headless state, sorting, and filter composables.',
                },
                {
                    name: 'Custom Pagination & Transport Binding',
                    api: 'TransportMode::Fetch / @tabula/headless',
                    description:
                        'Connect standard Laravel Tabula JSON endpoints cleanly without importing pre-styled UI table components.',
                },
            ],
        },
    ],

    components: [
        {
            category: '17 Read-Only Built-in Display Cells',
            items: [
                {
                    name: 'Identity & Media Cells',
                    api: 'CodeCell / AvatarCell / StackCell / LinkCell / TagListCell',
                    description:
                        'Render copyable order codes, customer avatars, stacked dual-line details, external links, and compact tag pills.',
                },
                {
                    name: 'Metrics, Dates & Status Cells',
                    api: 'NumberCell / MoneyCell / ProgressCell / DateCell / BooleanCell / BadgeCell / EnumCell / StatusDotCell',
                    description:
                        'Format tabular numbers, multi-currency minor units, progress bars, relative timestamps, badges, enums, and status dots.',
                },
                {
                    name: '3 TruncatedTextCell Modes',
                    api: 'TruncatedTextCell (Tooltip | Popover | Modal)',
                    description:
                        'Compare inline hover tooltips, click popovers, and full-text modal disclosures on long customer notes.',
                },
            ],
        },
    ],

    inlineEditing: [
        {
            category: 'Inline Editing Primitives',
            items: [
                {
                    name: 'Typed Inline Edit Cells',
                    api: 'EditableTextCell / EditableNumberCell / EditableMoneyCell / EditableDateCell',
                    description:
                        'Edit multiline notes, dot-notation customer.company, numbers, minor-unit amounts, and dates inline with server validation.',
                },
                {
                    name: 'Interactive Toggles, Selects & Custom Cells',
                    api: 'ToggleCell / CheckboxCell / SelectCell / ActionButtonCell / QuantityStepperCell / CustomCell',
                    description:
                        'Cycle custom Vue channel pills, trigger confirmation dialogs, and undo money edits via revert_amount toast actions.',
                },
            ],
        },
        {
            category: 'Masked PII & Reveal Audit Feed',
            items: [
                {
                    name: 'Audited MaskedTextCell Reveals',
                    api: 'MaskedTextCell::revealable(auditEvent: true)',
                    description:
                        'Mask customer Tax IDs server-side by default and log authorized temporary reveals to the live reveal feed.',
                },
            ],
        },
    ],

    actions: [
        {
            category: '5 Core Action Primitives',
            items: [
                {
                    name: 'Function, Edit, Modal, Route & Frontend Actions',
                    api: 'FunctionAction / EditAction / ModalAction / RouteAction / FrontendAction',
                    description:
                        'Execute server handlers, schema-driven edit modals, named route redirects, and client browser events.',
                },
                {
                    name: 'Conditional Fields & Undoable Results',
                    api: 'ActionField::visibleWhen() / ActionResult::undoable()',
                    description:
                        'Adapt action modal forms dynamically by selected values and support instant server-backed undo tokens.',
                },
            ],
        },
        {
            category: 'Quick Create & Row Actions Chrome',
            items: [
                {
                    name: 'Quick-Create Position & Overflow Menus',
                    api: 'QuickCreateConfig (Top | Bottom | Toolbar) / rowActionsMenu()',
                    description:
                        'Switch inline quick-create placement live and toggle inline row action buttons vs compact dropdown menus.',
                },
                {
                    name: 'Soft Delete Lifecycle & Manifest Download',
                    api: 'DeleteAction / RestoreAction / ForceDeleteAction / DownloadAction',
                    description:
                        'Stream generated manifest downloads and manage soft-deleted order restoration safely.',
                },
            ],
        },
    ],

    bulkWorkflows: [
        {
            category: 'Cohort Selection & Summaries',
            items: [
                {
                    name: 'Selectable Guardrails & Cohort Locking',
                    api: 'SelectionConfig::selectableWhen() / cohort (columns | closure)',
                    description:
                        'Restrict bulk selection against incompatible cohorts, pin selected rows to top, and compare declarative vs closure cohorts.',
                },
                {
                    name: 'Cross-Page Selection Summaries',
                    api: 'selectionSummaries(Sum::make(...))',
                    description:
                        'Accumulate live selection counts and selected order revenue totals across paginated views.',
                },
            ],
        },
        {
            category: 'Queued Bulk, BulkEdit & Workflow Presets',
            items: [
                {
                    name: 'Queued Bulk Sweeps & BulkEditAction',
                    api: 'ExecutionMode::Queued / BulkEditAction / ExportSelectedAction',
                    description:
                        'Dispatch background queue jobs for large cohorts, batch-edit columns cleanly, and export selected rows.',
                },
                {
                    name: 'Built-in Workflow ActionGroup',
                    api: 'ApprovalAction / RelationAction / PipelineAction / JobAction / MailAction / NotificationAction / WebhookAction',
                    description:
                        'Trigger domain workflow integrations cleanly inside a grouped toolbar action dropdown.',
                },
            ],
        },
    ],

    viewModes: [
        {
            category: 'All 9 Interactive View Modes',
            items: [
                {
                    name: 'Core, Board & Calendar Views',
                    api: 'TableView / GridView / ListView / KanbanView / CalendarView',
                    description:
                        'Render multi-column cards with configurable grid columns, list feeds, drag-drop Kanban lanes, and month/week calendars.',
                },
                {
                    name: 'Timeline, Map, Split Inbox & Custom Vue Views',
                    api: 'TimelineView / MapView / SplitInboxView / CustomViewMode',
                    description:
                        'Explore horizontal/vertical timelines, geo markers, master-detail split inboxes, and custom Invoice Strip/Compact Ledger renderers.',
                },
            ],
        },
        {
            category: 'Charts, Presets, Plugins & Ops Controls',
            items: [
                {
                    name: '4 Live ChartSeries & FilterPresets',
                    api: 'ChartSeries / FilterPreset (3 ops queues)',
                    description:
                        'Overlay interactive Bar, Line, Donut, and KPI Sparkline charts alongside one-click operational filter chips.',
                },
                {
                    name: 'Plugins, Print, Auto-Poll & Adaptive Mobile Cards',
                    api: 'SoftDeletesPlugin / TimestampsPlugin / MobileLayout::Cards / poll(30)',
                    description:
                        'Compose reusable schema plugins with landscape print support and live 30-second auto-polling.',
                },
            ],
        },
    ],

    batchEditing: [
        {
            category: 'Transactional Batch Editing & Locks',
            items: [
                {
                    name: 'Staged Transactional Batch Saves',
                    api: 'allowBatchCellEditing(transactional: true, maxChangesPerBatch: 100)',
                    description:
                        'Stage multiple inline cell mutations across columns and commit or discard them in a single atomic transaction.',
                },
                {
                    name: 'Collaborative Soft vs Hard Edit Locks',
                    api: 'lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors)',
                    description:
                        'Switch between advisory soft warnings and strict conflict locks that prevent concurrent overwrites.',
                },
            ],
        },
        {
            category: 'Productivity & Keyboard UX',
            items: [
                {
                    name: 'Conditional Row Pinning, Context Menu & Command Palette',
                    api: 'allowRowPinning() / pinRowWhen() / contextMenu(true) / commandPalette(true)',
                    description:
                        'Auto-pin VIP/cancelled rows, right-click cells for context actions, and invoke table commands with Cmd/Ctrl+K.',
                },
            ],
        },
    ],

    savedViews: [
        {
            category: 'Views, ColumnSets & Snapshots',
            items: [
                {
                    name: 'Preset, Saved & Admin-Locked Views',
                    api: 'PresetView / allowSavedViews() / manageLockedViews()',
                    description:
                        'Switch curated PresetViews, manage personal saved views, and inspect admin-locked organizational layouts.',
                },
                {
                    name: 'ColumnSets & Versioned Schema Migration',
                    api: 'ColumnSet / schemaVersion() = 2 / migrateSavedState()',
                    description:
                        'Toggle predefined column bundles cleanly and auto-migrate legacy v1 saved column keys to v2 schemas.',
                },
            ],
        },
        {
            category: 'Persistence Drivers & URL Snapshots',
            items: [
                {
                    name: 'Preference & State Persistence Drivers',
                    api: 'preferenceDriver (database | session | client) / stateDriver (url | session | database)',
                    description:
                        'Switch server vs browser storage adapters dynamically alongside compressed ShareableSnapshots links.',
                },
            ],
        },
    ],

    linkedTables: [
        {
            category: 'Multi-Table Coordination',
            items: [
                {
                    name: 'Cross-Table Link Bus',
                    api: 'useTableLinkBus() / CustomersDashboardTable + InvoicesDashboardTable',
                    description:
                        'Click or select any customer row to automatically synchronize and filter the linked Invoices table.',
                },
                {
                    name: 'Unified Global Search Bar',
                    api: '<TableGlobalSearch>',
                    description:
                        'Dispatch synchronized search queries simultaneously across both Customers and Invoices tables.',
                },
            ],
        },
    ],

    planning: [
        {
            category: 'Hierarchical Tree-Grid View (FEAT-05)',
            items: [
                {
                    name: 'Lazy & Eager Adjacency Hierarchy (FEAT-05)',
                    api: 'TreeView::make() / lazy / eager / indented WBS rows',
                    description:
                        'Navigate parent/child WBS epics, milestones, and tasks with visual tree connectors and paginated branch loading.',
                },
                {
                    name: 'Upward Rollup Aggregations (FEAT-05)',
                    api: 'TreeRollup::sum / avgPercent / minDate / maxDate',
                    description:
                        'Automatically compute summary hours, average completion %, start/end date bounds, and budget rollups on parent epics.',
                },
                {
                    name: 'Inline Hierarchy Reparenting (FEAT-05)',
                    api: 'reparenting() / WBS reorder & parent validation',
                    description:
                        'Move child tasks between epics or promote them to root level with cycle detection and parent recalculation.',
                },
            ],
        },
        {
            category: 'Resource Planning & Interactive Gantt (FEAT-07)',
            items: [
                {
                    name: 'Interactive Timeline Bars & Dependencies (FEAT-07)',
                    api: 'GanttView::make() / dependency_arrows / baseline comparison',
                    description:
                        'Visualize scheduled vs baseline dates, FS/SS dependency lines, critical path bars, and progress fills across zoom levels.',
                },
                {
                    name: 'Drag-Reschedule, Resize & Progress Drag (FEAT-07)',
                    api: 'allowReschedule() / allowProgressDrag() / cascadeDependencies()',
                    description:
                        'Shift task timelines directly on the Gantt canvas with automatic downstream cascade updates and undo notices.',
                },
                {
                    name: 'Resource Workload Lanes & Capacity Tracking (FEAT-07)',
                    api: 'ResourceLaneConfig / daily allocation heatbars',
                    description:
                        'Switch into Resource Lanes view to spot overloaded assignees exceeding 8h/day capacity.',
                },
            ],
        },
    ],

    relationships: [
        {
            category: 'All 12 Eloquent Relationships',
            items: [
                {
                    name: 'To-One, To-Many & Polymorphic Associations',
                    api: 'BelongsTo / HasOne / HasMany / BelongsToMany / HasManyThrough / Morph*',
                    description:
                        'Query, project, filter, and sort across nested dot-notation paths for all 12 Eloquent relationship types.',
                },
                {
                    name: 'Eager Loading Zero-N+1 Enforcement',
                    api: 'Model::preventLazyLoading(true)',
                    description:
                        'Automatically compute relation eager-loads from active columns and filters without lazy-loading exceptions.',
                },
            ],
        },
        {
            category: 'Interactive Relation Sub-Tables',
            items: [
                {
                    name: 'Dedicated Notes, Labels & Nested Products Tables',
                    api: 'RelationshipsNotesTable / LabelsTable / NestedProductsTable',
                    description:
                        'Inspect morph-many Notes, pivot Labels, and nested Order Item Products through tabbed related tables.',
                },
            ],
        },
    ],

    importExport: [
        {
            category: 'CSV & XLSX Exports + FEAT-11 Multi-Select',
            items: [
                {
                    name: 'Auto vs Queued Export Execution',
                    api: 'ExportConfig::formats(["csv", "xlsx"]) / resolveExportMode()',
                    description:
                        'Switch between instant streamed downloads and queued background exports complete with XLSX LookupSheets.',
                },
                {
                    name: 'XLSX Multi-Select Layouts: Slots, ChildSheet & Matrix (FEAT-11)',
                    api: 'XlsxMultiSelectMode::Slots | ChildSheet | Matrix | CommaList',
                    description:
                        'Export one-to-many order tags cleanly into split columns, child workbook sheets, boolean matrices, or comma lists.',
                },
            ],
        },
        {
            category: 'Tenant-Scoped Import, Mapping Profiles & Ingestion (FEAT-42)',
            items: [
                {
                    name: 'Saved & Preset Import Mapping Profiles (FEAT-42)',
                    api: 'ImportMappingProfileConfig / Preset("erp_orders_csv")',
                    description:
                        'Map custom ERP CSV/XLSX headers with reusable team/personal profiles, auto-transforms, and template downloads.',
                },
                {
                    name: 'Automated Folder/Disk Ingestion Pipeline (FEAT-42)',
                    api: 'ImportIngestionConfig ("analytics_orders_erp_dropin") / tabula:run-import-ingestion',
                    description:
                        'Drop ERP spreadsheets into disk inbox folders for automated scheduled validation, archiving, and error routing.',
                },
            ],
        },
    ],

    theming: [
        {
            category: 'Design Tokens, Presets & Layout Switchers',
            items: [
                {
                    name: 'Live Theme Presets, Dark Mode & RTL Direction',
                    api: 'DEMO_THEME_PRESETS / dir="rtl" / .dark',
                    description:
                        'Preview 5 built-in theme presets, dark surface adaptation, and full bidirectional RTL logical Tailwind properties.',
                },
                {
                    name: 'Density & FilterLayout Controls',
                    api: 'TableDensity (compact | comfortable | spacious) / FilterLayout (toolbar | drawer | sidebar | popover | above)',
                    description:
                        'Switch cell density spacing and all 5 Tabula filter panel layouts with instant @theme CSS variable feedback.',
                },
            ],
        },
        {
            category: 'UI Overrides, Custom Cells & Scoped Slots',
            items: [
                {
                    name: 'UI Slots, Custom Cells & Toolbar/Header/Empty Overrides',
                    api: ':ui / :components / #toolbar-actions / #header-* / #cell-* / #empty',
                    description:
                        'Style root/row/cell classes cleanly via :ui, override cell renderers via :components, and customize scoped slots.',
                },
            ],
        },
    ],

    pluginCustomization: [
        {
            category: 'Scoped TabulaPlugin Overrides',
            items: [
                {
                    name: 'Plugin-Level Icons, Formatters & Copy',
                    api: 'TabulaPlugin / ScopedPluginThemeProvider',
                    description:
                        'Override Tabula SVG icons, currency minor-unit formatters, and localization strings cleanly inside a scoped Vue subtree.',
                },
                {
                    name: 'Zero-Cascade Subtree Isolation',
                    api: 'tabulaPluginSymbol / provide/inject',
                    description:
                        'Verify scoped plugin overrides customize only nested tables without mutating sibling showcase pages.',
                },
            ],
        },
    ],

    ejecting: [
        {
            category: 'Primitive Composition & Component Ejection',
            items: [
                {
                    name: 'Unwrapped Primitive Composition Shell',
                    api: '<TableProvider> / <TableToolbar> / <TableGrid> / <TablePagination>',
                    description:
                        'Compose bespoke table layouts directly from headless-backed @tabula primitives while retaining full transport integration.',
                },
                {
                    name: 'Vite Component Ejection CLI',
                    api: 'php artisan tabula:eject',
                    description:
                        'Copy vendor Vue components into resources/js/components/tabula/ for full source ownership and Vite alias resolution.',
                },
            ],
        },
    ],

    extending: [
        {
            category: 'Full Class Extension Blueprints',
            items: [
                {
                    name: 'Custom Table, Column & Cell Classes',
                    api: 'AbstractTable / Custom Column / CustomCell / QuantityStepperCell',
                    description:
                        'Inspect copy-ready PHP + Vue blueprints powering interactive star ratings, SLA countdowns, profit margins, and custom views.',
                },
                {
                    name: 'Custom Filters, Actions & Views',
                    api: 'Filter / BulkAction / CustomViewMode ("demo:compact-ledger")',
                    description:
                        'Author project-specific filter clauses, queued action handlers, and custom view components registered cleanly via TabulaPlugin.',
                },
            ],
        },
    ],

    security: [
        {
            category: 'Policies, Guardrails & Cryptography',
            items: [
                {
                    name: 'OrderPolicy RBAC & Persona Authorization',
                    api: 'OrderPolicy / PolicyOrdersTable::authorize()',
                    description:
                        'Verify live action/column/export permissions across Admin, Manager, Viewer, and Guest personas using the header switcher.',
                },
                {
                    name: 'HMAC Signed Row Keys & Plain Comparator',
                    api: 'SignedRowKey vs PlainRowKey (?encoder=signed | plain)',
                    description:
                        'Inspect tamper-proof HMAC-SHA256 row keys preventing ID enumeration alongside query/page TableGuardrails limits.',
                },
            ],
        },
        {
            category: 'Idempotency & Keyboard Accessibility',
            items: [
                {
                    name: 'Idempotency-Key Replay Protection',
                    api: 'POST /demo/security/idempotency-test',
                    description:
                        'Test replay-safe action submission where duplicate Idempotency-Key headers return cached responses without double-execution.',
                },
                {
                    name: 'WCAG Keyboard & Focus Navigation',
                    api: 'keyboardNavigation(true) / ARIA roles',
                    description:
                        'Navigate rows, sort headers, inline editors, and dialogs seamlessly via keyboard shortcuts.',
                },
            ],
        },
    ],

    realtimeAndHooks: [
        {
            category: 'Database Introspection & Schema AutoColumns',
            items: [
                {
                    name: 'Zero-Config AutoColumns Schema Inspection',
                    api: 'AutoColumnsOrdersTable::autoColumns()',
                    description:
                        'Automatically infer columns, types, and searchability directly from database table schema inside an embedded card variant.',
                },
            ],
        },
        {
            category: 'Hooks, Realtime & Live Observability',
            items: [
                {
                    name: 'Query, Action & Cache Lifecycle Hooks',
                    api: 'TableHooks / GET /demo/realtime-and-hooks/observability',
                    description:
                        'Stream structured Tabula query latency, row count, and action execution events alongside a simulated Echo Realtime Banner.',
                },
            ],
        },
    ],

    extensions: [
        {
            category: 'Clipboard, Row Diff & Tagged Cache',
            items: [
                {
                    name: 'Clipboard & Side-by-Side Row Diff Modal',
                    api: 'ClipboardAction / CompareRowsAction',
                    description:
                        'Copy cell/row values one-click and compare any two selected orders side-by-side inside a highlighted field diff modal.',
                },
                {
                    name: 'Tagged Query Cache & One-Click Flush',
                    api: 'CacheConfig / POST /demo/extensions/flush-cache',
                    description:
                        'Cache query payloads with automatic mutation tag invalidation or manually flush the table cache.',
                },
            ],
        },
    ],

    publicEmbed: [
        {
            category: 'Tamper-Proof Signed Iframe Embed',
            items: [
                {
                    name: 'HMAC-Signed Public Embed Endpoint',
                    api: 'URL::signedRoute("tabula.embed", ...)',
                    description:
                        'Embed read-only Tabula views externally via tamper-proof signed iframe URLs with automatic signature verification and CSP headers.',
                },
            ],
        },
    ],

    scheduledExports: [
        {
            category: 'Recurring Cron Export Registry',
            items: [
                {
                    name: 'Cron Schedule & Storage Target Preview',
                    api: 'ScheduledExport::make("daily-orders-ops")',
                    description:
                        'Inspect registered AppServiceProvider recurring exports, cron expressions, next execution timestamps, and output formats.',
                },
            ],
        },
    ],

    cliReference: [
        {
            category: 'Artisan CLI & Schema Generator (FEAT-10)',
            items: [
                {
                    name: '17 Artisan CLI Commands & Schema Generator (FEAT-10)',
                    api: 'php artisan tabula:table / tabula:types / tabula:install',
                    description:
                        'Browse all 17 Tabula Artisan commands plus live FEAT-10 database-introspected Table class generator examples.',
                },
            ],
        },
    ],

    governance: [
        {
            category: 'Export Governance & DLP (FEAT-01)',
            items: [
                {
                    name: 'Watermarked Exports & Quotas (FEAT-01)',
                    api: 'ExportGovernanceConfig / ExportAudit',
                    description:
                        'Enforce row thresholds, require business justifications on large downloads, inject user watermarks, and log DLP audit trails.',
                },
                {
                    name: 'Pending Export Approvals & Queue Metering (FEAT-01)',
                    api: 'ExportApproval / quota_events_count',
                    description:
                        'Review escalated export approval requests and inspect daily export quota consumption telemetry.',
                },
            ],
        },
        {
            category: 'Bulk Action Dry-Run (FEAT-02)',
            items: [
                {
                    name: 'Bulk-Action Dry-Run & Impact Preview (FEAT-02)',
                    api: 'BulkAction::supportsDryRun(true)',
                    description:
                        'Simulate bulk changes before execution to preview affected rows, skipped cohort guards, and side-effect totals.',
                },
            ],
        },
    ],

    approvals: [
        {
            category: 'Multi-Stage Approval Workflows (FEAT-03)',
            items: [
                {
                    name: '2-Stage Maker-Checker Approval Chain (FEAT-03)',
                    api: 'ApprovalChain / GovernanceApprovalsTable',
                    description:
                        'Track high-value order mutations through Finance and Ops review stages with SLA deadlines, decision notes, and audit logs.',
                },
            ],
        },
    ],

    audit: [
        {
            category: 'Change History, Frozen Snapshots & Break-Glass PII (FEAT-36..38)',
            items: [
                {
                    name: 'Field-Level Change History & Point-in-Time Revert (FEAT-36)',
                    api: 'ChangeHistoryConfig / RevertAction',
                    description:
                        'Inspect immutable field-level diffs with PII masking and restore historical record states cleanly in one click.',
                },
                {
                    name: 'Immutable Frozen Snapshots & Dual Sign-Off (FEAT-37)',
                    api: 'FrozenSnapshot / dual sign-off attestations',
                    description:
                        'Capture cryptographically signed monthly close snapshots locked by dual controller and auditor sign-offs.',
                },
                {
                    name: 'Break-Glass PII Reveal & Copy Auditing (FEAT-38)',
                    api: 'BreakGlassConfig / PiiRevealAudit',
                    description:
                        'Require elevated justification codes and short-lived TTLs before exposing or copying sensitive customer identifiers.',
                },
            ],
        },
    ],

    collaboration: [
        {
            category: 'Comments, @Mentions & Record Merge (FEAT-39, FEAT-43)',
            items: [
                {
                    name: 'Contextual Row/Cell Comments & @Mentions (FEAT-39)',
                    api: 'CommentsConfig / CommentsFilter / @mentions',
                    description:
                        'Collaborate inline on individual rows and cells with threaded replies, unread tracking, resolve toggles, and user @mentions.',
                },
                {
                    name: 'Two-Phase Record Merge & Deduplication (FEAT-43)',
                    api: 'MergeRecordsAction / MergeFieldStrategy',
                    description:
                        'Compare duplicate orders side-by-side, resolve field conflicts, preview child relation impact, and archive superseded rows.',
                },
            ],
        },
    ],

    automation: [
        {
            category: 'Self-Service Reports & Threshold Alerts (FEAT-04)',
            items: [
                {
                    name: 'Recurring Self-Service Scheduled Exports (FEAT-04)',
                    api: 'ScheduledReportConfig ("selfServiceSchedules")',
                    description:
                        'Let users configure recurring CSV/XLSX report deliveries directly from the table toolbar with custom team recipients.',
                },
                {
                    name: 'Metric Threshold & Delta Alerts (FEAT-04)',
                    api: 'AlertConfig / AlertMetric / tabula:evaluate-alerts',
                    description:
                        'Monitor order volume, average amount, or failure rates against absolute thresholds and period-over-period spikes.',
                },
            ],
        },
    ],

    dynamicSchema: [
        {
            category: 'Conditional Formatting, Custom Fields & Formulas (FEAT-06, FEAT-08)',
            items: [
                {
                    name: 'User-Configurable Conditional Formatting (FEAT-06)',
                    api: 'allowConditionalFormatting(true) / PresetView',
                    description:
                        'Highlight urgent rows or high-margin amounts dynamically using persistent user-managed formatting rules.',
                },
                {
                    name: 'Database Tenant Custom Fields (FEAT-08)',
                    api: 'CustomFieldsConfig / DatabaseCustomFieldProvider',
                    description:
                        'Define custom text, select, boolean, and date fields stored in JSON metadata with instant sorting, filtering, and search.',
                },
                {
                    name: 'AST-Validated Formula Columns (FEAT-08)',
                    api: 'FormulaColumnsConfig / DatabaseFormulaColumnProvider',
                    description:
                        'Compute safe mathematical and conditional expressions compiled cleanly to SQL without unsafe raw expression injection.',
                },
            ],
        },
    ],

    analytics: [
        {
            category: 'Inline Attachments & Period Comparison (FEAT-40, FEAT-41)',
            items: [
                {
                    name: 'Inline Row Document Attachments on JSON Column (FEAT-40)',
                    api: 'AttachmentConfig / AttachmentColumn',
                    description:
                        'Upload, preview, download, and manage multi-file order contracts directly inside table rows backed by private storage.',
                },
                {
                    name: 'Period-over-Period Comparison & Sparklines (FEAT-41)',
                    api: 'PeriodComparisonConfig (MoM / QoQ / YoY / Previous)',
                    description:
                        'Compare revenue and order volume against previous periods across summary cards, grouped rows, and inline sparklines.',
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
                    api: 'TableAiAssistant / AiConversationalContext',
                    description:
                        'Translate plain-English prompts into safe filters, sorts, and multi-turn refinements with schema-only LLM privacy.',
                },
                {
                    name: 'Column Visibility, Layout, Density & Row Pinning (FEAT-12, FEAT-13, FEAT-25)',
                    api: 'AiLayoutProposal / AiPinningAction',
                    description:
                        'Show, hide, reorder, pin columns, and toggle row density cleanly through natural-language table commands.',
                },
                {
                    name: 'View-Mode Navigation & Row Drill-Down Link Bus (FEAT-22, FEAT-26)',
                    api: 'AiNavigationAction / AiRowInspectAction',
                    description:
                        'Jump directly between view modes, open row detail drawers, or broadcast cross-table selection commands from AI.',
                },
            ],
        },
        {
            category: 'Actions, Edits, Quick-Create & Triage (FEAT-14, FEAT-15, FEAT-20, FEAT-21, FEAT-27)',
            items: [
                {
                    name: 'Confirmed Row & Bulk Actions + Compare Rows (FEAT-14, FEAT-21)',
                    api: 'AiActionProposal / CompareRowsAction',
                    description:
                        'Propose server-authorized single or bulk actions and side-by-side record diffs guarded by explicit user confirmation.',
                },
                {
                    name: 'Staged Inline Batch Cell Edits (FEAT-15)',
                    api: 'AiBatchEditProposal',
                    description:
                        'Stage validated multi-row inline cell edits from conversational instructions before transactional commit.',
                },
                {
                    name: 'Quick-Create Pre-Fill & Approval Queue Triage (FEAT-20, FEAT-27)',
                    api: 'AiQuickCreateProposal / AiTriageProposal',
                    description:
                        'Pre-fill quick-create forms and summarize or triage pending approval queue items via AI assistance.',
                },
            ],
        },
        {
            category: 'Formatting, Formulas, Views & Pre-Fills (FEAT-16, FEAT-17, FEAT-18, FEAT-19, FEAT-32)',
            items: [
                {
                    name: 'Conditional Formatting, Saved Views & Formula Authoring (FEAT-16, FEAT-17, FEAT-18)',
                    api: 'AiFormattingProposal / AiSavedViewProposal / AiFormulaProposal',
                    description:
                        'Author conditional highlight rules, save named views, and generate safe AST-validated formulas in plain English.',
                },
                {
                    name: 'Pre-Fill Exports, Schedules & Threshold Alerts (FEAT-19)',
                    api: 'AiScheduleProposal / AiAlertProposal',
                    description:
                        'Draft export jobs, cron report schedules, and threshold monitoring alerts cleanly from natural language.',
                },
                {
                    name: 'Dynamic Chart Composer & Schema-Only Import Assist (FEAT-09, FEAT-32)',
                    api: 'AiChartProposal / AiImportAssist (mismatched CSV)',
                    description:
                        'Suggest interactive charts and auto-map mismatched CSV headers strictly from schema headers without uploading row PII.',
                },
            ],
        },
        {
            category: 'Diagnostics, What-If, Prompt Library & Grounding (FEAT-24, FEAT-28..34, FEAT-44..47)',
            items: [
                {
                    name: 'Outlier Investigation, Diagnostics & What-If Simulation (FEAT-24, FEAT-28, FEAT-29)',
                    api: 'AiDiagnostics / AiWhatIfSimulator',
                    description:
                        'Diagnose empty result sets, spot numeric anomalies, and preview client-side what-if formula recalculations.',
                },
                {
                    name: 'Aggregates-Only Summary, Saved Prompts, RTL & Voice (FEAT-30, FEAT-31, FEAT-33, FEAT-34)',
                    api: 'AiSummaryProposal / AiPromptLibrary / Web Speech API',
                    description:
                        'Generate privacy-safe executive briefs, reuse curated prompts, adapt RTL copy, and dictate queries by voice.',
                },
                {
                    name: 'Intent Routing, Compound Proposals, Grounding & Dry-Run Preview (FEAT-44, FEAT-45, FEAT-46, FEAT-47)',
                    api: 'IntentRouter / GroundingHints / DryRunPreview',
                    description:
                        'Route lean intent schemas, batch compound commands with transient highlights, resolve unit hints, and preview AI dry-runs.',
                },
            ],
        },
    ],

    aiObservability: [
        {
            category: 'Token Metering & Guardrails (FEAT-35)',
            items: [
                {
                    name: 'Per-Tenant & Per-User Token Budgets (FEAT-35)',
                    api: 'AiBudgetConfig / AiTokenUsageSummary',
                    description:
                        'Monitor live daily token limits, tenant-wide pool consumption, request counts, and warning threshold alerts.',
                },
            ],
        },
        {
            category: 'Model Tiers, Telemetry & Golden Eval Harness (FEAT-48)',
            items: [
                {
                    name: 'Model Tier Routing, Telemetry, Feedback & Eval CLI (FEAT-48)',
                    api: 'php artisan tabula:ai-eval / model_tiers',
                    description:
                        'Inspect fast vs reasoning model tier assignments, thumbs-up/down telemetry collection, and golden evaluation benchmarks.',
                },
                {
                    name: 'Searchable AI Capability Schema Explorer',
                    api: 'TableAiSchema / partial capabilities inspector',
                    description:
                        'Search and inspect enabled AI sub-capabilities (FEAT-12 through FEAT-48) serialized on the table schema.',
                },
            ],
        },
    ],

    stressTest: [
        {
            category: '1.05M Shipments & Pagination Benchmarking',
            items: [
                {
                    name: '1.05M Shipments Benchmark Table',
                    api: 'StressShipmentsTable (cursor | simple | offset)',
                    description:
                        'Query 1.05M shipments (5.35M relational rows) on an isolated SQLite connection with zero-N+1 relation fan-out.',
                },
                {
                    name: 'Count Strategy & Page-Depth Comparison',
                    api: 'CountStrategy (capped | estimated | cached | exact)',
                    description:
                        'Compare sub-5ms cursor/capped pagination against deep offset scans with one-click P95 benchmark execution.',
                },
            ],
        },
        {
            category: 'SQL & EXPLAIN Query Plan Telemetry',
            items: [
                {
                    name: 'Live EXPLAIN QUERY PLAN Inspector',
                    api: 'POST /demo/stress-test/explain / StressExplainDrawer',
                    description:
                        'Inspect exact executed SQL bindings, waterfall phase timings, and SQLite index usage without leaving the table.',
                },
            ],
        },
    ],

    scaleWideMatrix: [
        {
            category: '50-Column Wide Projection Matrix',
            items: [
                {
                    name: '50-Column Sticky & Horizontal Scroll Matrix',
                    api: 'StressWideMatrixTable (50 columns / topScrollbar)',
                    description:
                        'Stress-test 50 relational, JSON, boolean, money, and date columns across pinned headers and virtualized horizontal scroll.',
                },
            ],
        },
    ],

    scaleChaosLab: [
        {
            category: 'Chaos, Drift & Race Simulator',
            items: [
                {
                    name: 'Cache-Tag Drift & Live Mutation Stream',
                    api: 'POST /demo/stress-test/stream-mutations / StressChaosLab',
                    description:
                        'Inject concurrent shipment inserts/mutations to observe tagged cache invalidation and pagination drift recovery.',
                },
                {
                    name: 'Concurrent Burst & Stale-Request Race Harness',
                    api: 'POST /demo/stress-test/chaos/burst / SLA Scorecard',
                    description:
                        'Fire rapid burst presets and out-of-order search requests to verify AbortController race cancellation and SLA metrics.',
                },
            ],
        },
    ],

    scaleVirtualized: [
        {
            category: '1.05M Virtualized Scroll & Large Slice Scaling',
            items: [
                {
                    name: 'Virtualized @tanstack/vue-virtual Rows',
                    api: 'StressVirtualizedShipmentsTable',
                    description:
                        'Stream massive scrollable datasets with fixed-height row virtualization keeping DOM node counts flat at 60 FPS.',
                },
                {
                    name: 'Deferred Unpaginated Slice Scaling (500-5,000 Rows)',
                    api: 'UnpaginatedStressSliceTable / toDeferredInertiaProp()',
                    description:
                        'Compare memory and client render throughput across 500, 1,000, 2,500, and 5,000 unpaginated rows via ?slice=...',
                },
            ],
        },
    ],
}
