# Tabula Demo Application

Standalone Laravel 13 + Inertia v3 + Vue 3 showcase application demonstrating `resurgencebird/tabulaplus`.

---

## Package Source (Codeberg VCS)

`demo/composer.json` pulls `resurgencebird/tabulaplus` (`dev-master`) directly from the Codeberg Git repository (`https://codeberg.org/Resurgencebird/tabulaplus.git`) via Composer's `vcs` repository type while preserving `"minimum-stability": "stable"` and `"prefer-stable": true`.

To refresh the installed package directly from Codeberg:

```bash
composer update resurgencebird/tabulaplus
```

For local multi-table styling, `demo/resources/js/app.ts` registers 6 custom cell components (`demo:quantity-stepper`, `demo:channel-pill`, `demo:order-payload-modal`, `demo:sla-countdown`, `demo:order-margin`, `demo:priority-rating`) and 2 custom view components (`demo:view-invoice-strip`, `demo:compact-ledger`) plus the demo `DataTableUiClasses` theme recipes (`DEMO_THEME_PRESETS`: `default`, `minimal`, `bordered`, `striped`, `compact-ops`) via `TabulaPlugin`. `demo/composer.json` also includes `openspout/openspout` (`^5.15`) to power multi-sheet `.xlsx` exports and `Ref_*` dropdown import templates.

---

## Local Bootstrap & Development

Run the one-command setup script (installs Composer dependencies, copies `.env.example` to `.env`, generates the app key, creates `database/database.sqlite`, runs `migrate:fresh --seed --force`, installs npm packages via `npm ci --ignore-scripts`, and builds Vite assets):

```bash
composer setup
```

Start the local development stack:

```bash
composer dev
```

Visit `http://localhost:8000` (`/` redirects to `/demo/orders`). Switch active demo authorization personas (`admin`, `manager`, `viewer`, `guest`) at any time via the top-right persona switcher (`POST /demo/persona`).

---

## Showcase Routes

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/orders` | Orders Directory | Classic standalone `OrderController` (`OrderTableQuery` + `useOrdersTable`) baseline rendered on `Orders/Index` |
| `/demo/orders` | Core Orders | `OrdersTable` — Pagination modes (`offset`, `simple`, `cursor`, `load_more`), count strategies (`exact`, `estimated`, `capped`, `cached`), transports (`tanstack-query`, `inertia`, `fetch`), page history (`replace`, `push`), `search_mode`, `density`, `theme`, `auto_load_on_scroll`, and `multi_default_sort` |
| `/demo/components` | Cell Components | `ComponentsCatalogTable` — All 24 built-in cell components, `TruncatedTextCell` (`Hover`/`Popover`/`Modal` `'i'` button), related `customer.company` inline edit, custom `QuantityStepperCell` & `ChannelPillCell`, and `MaskedTextCell` reveal audit logs |
| `/demo/actions` | Actions & Bulk | `ActionsShowcaseTable` — All 5 action primitives, `ActionGroup::ellipsis()`, `SelectionConfig` cohort matching (`status` + `currency`) + `pinSelectedRows`, `ActionResult::undoable()`, Laravel Precognition, and inline `quickCreate()` |
| `/demo/views-and-io` | Views & I/O | `ViewsAndIoOrdersTable`, `CustomersDashboardTable`, `InvoicesDashboardTable` — Preset, personal, and locked team views, `ColumnSet`s, `ShareableSnapshot`s, switchable `FilterLayout`s, theme/dark/RTL toggles, `tableLinkBus` + `TableGlobalSearch`, CSV/XLSX export with `Ref_*` lookup sheets, and tenant-scoped CSV/XLSX import |
| `/demo/details-and-querying` | Details & Sub-Tables | `DetailsAndQueryingTable`, `OrderLineItemsTable`, `OrderAuditLogsTable` — Inline & slide-over `ExpandableRow` drawers, `tb_sc_` sub-table scope chains, `QueryBuilderFilter`, structured search, `RowGroup`s, `ColumnGroup`s, and drag-reorder |
| `/demo/teams/{team:slug}/orders` | Team-Scoped Orders | `TeamScopedOrdersTable` — Immutable `TableContext::route('team')` binding across pagination, filters, and exports |
| `/demo/view-modes` | View Modes & UX | `ViewModesShowcaseTable`, `ProductsCollectionTable`, `ProductsQueryBuilderTable` — All 9 view modes, chronological & date-window `CalendarView`/`TimelineView`, `GridView::itemsPerRow()`, `ChartSeries`, batch cell editing, row pinning, presence locking, `Cmd/Ctrl+K` palette, `CollectionDataSource`, and `QueryBuilderDataSource` |
| `/demo/extensions` | Extensions (v2) | `ExtensionsShowcaseTable` — Clipboard TSV/Markdown/JSON copy, signed read-only `publicEmbed()`, taggable `TableResponseCache` + `POST /demo/extensions/flush-cache`, `ScheduledExport` previews, and `CompareRowsAction` |
| `/demo/headless` | Headless Markup | `HeadlessOrdersTable` — Custom Tailwind CSS v4 table powered exclusively by `@tabula/headless` (`useServerTable()`, `formatMoney()`, `formatDate()`, `formatNumber()`) |
| `/demo/prefill` | Pre-Filled Tables | `PrefillShowcaseTable` — Switchable `TablePrefill` presets (`all`, `query`, `rows`, `selection`, `drafts`) covering query state, in-memory `withRows()` (0 SQL), pre-selected cohorts, quick-create values, and staged draft edits |
| `/demo/paginated-pages` | Paginated Pages | `PaginatedPagesOrdersTable` — Standalone browser history pages (`paginateAsPages(true)` / `urlHistoryMode('push' \| 'replace')`) across `inertia` and `tanstack-query` transports with pinned selection |
| `/demo/extending` | Extending Classes | `ExtendingShowcaseTable` — Custom `AbstractTable`, columns (`SlaDeadlineColumn`, `OrderMarginColumn`), cells (`QuantityStepperCell`, `PriorityRatingCell`), filter (`SlaHealthFilter`), actions (`EscalateOrderAction`, `BulkReassignTeamAction`), and custom view (`CompactLedgerView`) |
| `/demo/relationships` | Relationships | `RelationshipsOrdersTable`, `RelationshipsNotesTable`, `RelationshipsLabelsTable`, `RelationshipsNestedProductsTable`, `RelationshipsXlsxModesTable` — Multi-table relationship editing (`BelongsTo`, `HasOne`, `MorphOne`, `MorphTo`, `BelongsToMany`, `MorphedByMany`, nested categories), `withMorph()`, `exportHierarchy()`, multi-select `SelectCell` overflow modals, `Ref_*` XLSX lookup worksheets, and `FEAT-11` `XlsxMultiSelectMode` (`Slots`, `ChildSheet`, `Matrix`, `Delimited`) with `freezeHeaderRow()` & `autoFilter()` |
| `/demo/enterprise` | Enterprise & Policy | `PolicyOrdersTable`, `AutoColumnsOrdersTable` — Policy permission matrix (`OrderPolicy`), `AutoColumns::from()`, `TableGuardrails`, lifecycle hook telemetry, `IdempotencyStore` replay tester (`POST /demo/enterprise/idempotency-test`), observability event feed, all 15 Artisan CLI commands, and `FEAT-10` `tabula:generate` / `make:table --table=` previews |
| `/demo/theming` | Components & Theming | `ThemingShowcaseTable` — Live design tokens, `TabulaPlugin`, `DEMO_THEME_PRESETS`, dual prefixed tables (`theming` & `composed`), custom cell/view slots, and step-by-step component ejection & diff commands |
| `/demo/stress-test` | 1M+ Stress Test | `StressShipmentsTable`, `StressWideMatrixTable`, `StressVirtualizedShipmentsTable` — Isolated `'stress'` SQLite DB (`1,050,000` shipments / `5.35M+` relational rows), FTS5 search, 50-column pinned matrix, chunked virtualization (`virtualize(true, 200, 60)`), live `EXPLAIN` plan telemetry, cursor vs offset drift check, and chaos burst benchmarks |
| `/demo/infinite-scroll` | Infinite Scroll & Pinning | `InfiniteScrollOrdersTable` — `PaginationMode::LoadMore` + `autoLoadOnScroll(true)`, configurable `?delay_ms=...` latency, deferred `<TableSkeleton>`, `topScrollbar(true)`, `maxHeight('460px')`, and multi-column start/end sticky pinning |
| `/demo/unpaginated` | All Rows (No Pagination) | `UnpaginatedOrdersTable`, `UnpaginatedStressSliceTable` — `withoutPagination()` (`PaginationMode::None`) with zero `LIMIT`/`OFFSET`, `topScrollbar(true)`, `maxHeight()`, and switchable `?slice=500\|1000\|2500\|5000` stress scaling |
| `/demo/ai-assistant` | AI Assistant | `AiAssistantShowcaseTable` — Complete AI suite (`FEAT-09` & `FEAT-12`–`FEAT-35`): NL query & multi-turn refinement, column visibility/layout & row pinning, confirmed row/bulk actions, staged batch edits, conditional formatting, saved views, formula authoring, export/schedule/alert & quick-create pre-fills, compare rows, view navigation, outlier investigation, row drill-down + link bus, approval triage, diagnostics, what-if simulation, copyable briefs, saved prompt library, chart composer, multi-language RTL (`ar`), voice input, and per-tenant/user token budgets |
| `/demo/governance` | Governance & Approvals | `GovernanceOrdersTable`, `GovernanceApprovalsTable` — `FEAT-01` `ExportConfig::governance()` (DLP redaction profiles, required reason presets, actor/tenant quotas, 25-row approval workflow & `tabula_export_audits`), `FEAT-02` `BulkAction::dryRun()` live impact previews with `impact_token`, and `FEAT-03` 2-stage `ApprovalChain` (`manager_review` → `finance_director`) with maker-checker `preventSelfApproval()` |
| `/demo/automation-and-schema` | Automation & Schema | `AutomationAndSchemaOrdersTable` — `FEAT-04` self-service `ScheduledReportConfig` & `AlertConfig` (`rowCount`, `sum`, `avg`, delta conditions, `tabula_alert_runs`), `FEAT-06` `allowConditionalFormatting(true)` live rule builder, and `FEAT-08` `DatabaseCustomFieldProvider` JSON custom fields + AST/SQL `DatabaseFormulaColumnProvider` formulas |
| `/demo/planning` | TreeGrid & Gantt | `PlanningWbsTable` — `FEAT-05` `TreeGridView` lazy adjacency hierarchy with `TreeRollup` sum/avg aggregates and drag-to-reparent + 30s undo, plus `FEAT-07` `GanttView` with milestones, `depends_on` arrows, 40h/week team capacity overload thresholds, drag reschedule/resize/reassign, and `day`/`week`/`month`/`quarter` zoom |

---

## Stress Dataset Seeding & Benchmark CLI

To populate the isolated `'stress'` SQLite connection used by `/demo/stress-test` (all 10 relational stress tables, indexes, SQLite FTS5 virtual table/triggers, and `ANALYZE` statistics):

```bash
cd demo

# Seed 1,050,000 shipments idempotently (default --chunk=100000; pass --fresh to wipe/recreate, --skew for 80% skewed distribution)
php artisan demo:seed-stress --rows=1050000 --adversarial --fresh

# Rebuild secondary indexes, FTS5 table/triggers, and sqlite_stat1 without re-seeding
php artisan demo:seed-stress --rows=1050000 --ensure-indexes

# Run the 9-scenario CLI SLA & EXPLAIN query-plan gate (--format=table|json|markdown, --export-rows=2000)
php artisan demo:stress-benchmark --iterations=3 --format=table --fail-on-sla
php artisan demo:stress-benchmark --iterations=3 --format=json --fail-on-sla
php artisan demo:stress-benchmark --iterations=1 --format=markdown --export-rows=2000
```

`demo:stress-benchmark` verifies SQLite `EXPLAIN QUERY PLAN` badges (`COVERING_INDEX`, `INDEX_SEEK`, `TEMP_BTREE`, `FULL_SCAN`), latency percentiles (`p50`, `p90`, `p95`, `p99`), query counts, and memory (`peak_ram_mb`, `ram_delta_mb`) across **9 scenarios**:

| Scenario Key | Workload | SLA Gate |
| --- | --- | --- |
| `cursor_page_1` | Cursor Page 1 (25 rows + 7 relations) | `p95 <= 120ms`, `INDEX_SEEK` / `COVERING_INDEX` |
| `cursor_deep_seek` | Cursor Page 2 keyset seek | `p95 <= 120ms`, `INDEX_SEEK` / `COVERING_INDEX` |
| `prefix_search` | Prefix search (`SHP-0999`) | `p95 <= 100ms`, primary query indexed, no `FULL_SCAN` |
| `multi_relation_fanout` | Combined status, priority, tag & risk filters | `p95 <= 150ms`, no `FULL_SCAN` |
| `sort_dispatched_desc` | Nullable `dispatched_at DESC` cursor sort | `p95 <= 120ms`, `INDEX_SEEK` / `COVERING_INDEX` |
| `sort_reference_asc` | Case-insensitive `reference_code ASC` sort | `p95 <= 120ms`, `INDEX_SEEK` / `COVERING_INDEX` |
| `offset_capped_vs_exact` | Offset `Capped` (50k) vs `Exact` comparison | Combined `p95 <= 500ms`, no `FULL_SCAN` |
| `wide_50_col_matrix` | 50-column matrix Page 1 (`StressWideMatrixTable`) | `p95 <= 180ms`, `primary_plan` `INDEX_SEEK` / `COVERING_INDEX` |
| `streaming_csv_export_ram` | Chunked 500-row cursor CSV stream (`--export-rows=2000`) | `p95 <= 5000ms` & `peak_ram_mb < 128 MB` |

GitHub Actions enforces these benchmarks automatically in `.github/workflows/stress-benchmark.yml` (seeding `100,000` rows on `pull_request` and `1,050,000` rows on pushes to `master`, nightly schedules, and manual `workflow_dispatch` runs).

---

## Verification Commands

Run inside `demo/`:

```bash
# Validate demo/composer.json
composer validate --no-check-publish --no-check-lock

# Backend test suite & code style
php artisan test
./vendor/bin/pint --test

# Frontend typecheck, Vitest suite, and Vite production build
npm run typecheck
npm run test
npm run build
```
