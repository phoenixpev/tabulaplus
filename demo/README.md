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

Visit `http://localhost:8000` (`/` redirects to `/demo/orders`; the classic `/orders` baseline is linked from the sidebar footer). Switch active demo authorization personas (`admin`, `manager`, `viewer`, `guest`) at any time via the top-right persona switcher (`POST /demo/persona`).

---

## Showcase Routes

The sidebar lists **43 focused pages in 7 collapsible groups** (built by `HandleInertiaRequests::resolveDemoNav()`; the active group auto-expands). Two more pages sit outside the group list: the parameterized team page (reached from `/demo/details`) and the classic `/orders` baseline (linked from the sidebar footer as **Orders Directory**). That makes 45 pages in total.

### Core & Querying

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/orders` | Core Orders & Pagination | `OrdersTable`: pagination modes, count strategies, transports (`tanstack-query`, `inertia`, `fetch`), sorting & search |
| `/demo/infinite-scroll` | Infinite Scroll & Skeletons | `InfiniteScrollOrdersTable`: `PaginationMode::LoadMore` + `autoLoadOnScroll(true)`, deferred `<TableSkeleton>`, `?delay_ms=` latency, sticky pinning |
| `/demo/paginated-pages` | Paginated Pages & History | `PaginatedPagesOrdersTable`: `paginateAsPages(true)` browser-history pages, `urlHistoryMode('push' \| 'replace')`, pinned selection |
| `/demo/unpaginated` | Unpaginated (All Rows) | `UnpaginatedOrdersTable`: `withoutPagination()` (`PaginationMode::None`) with no `LIMIT`/`OFFSET` |
| `/demo/details` | Row Details & Sub-Tables | `DetailsAndQueryingTable` + `OrderLineItemsTable` / `OrderAuditLogsTable`: inline & slide-over `ExpandableRow` drawers, sub-tables, modal trails |
| `/demo/teams/{team:slug}/orders` | Team-Scoped Orders *(not in sidebar; highlights Row Details)* | `TeamScopedOrdersTable`: immutable `TableContext::route('team')` binding across pagination, filters & exports |
| `/demo/querying` | Querying, Aggregates & Grouping | `QueryingShowcaseTable`: tabs, nested `ColumnGroup`s, summaries, all filter types incl. `QueryBuilderFilter`, `RowGroup`, drag-reorder |
| `/demo/data-sources` | Non-Eloquent DataSources | `ProductsCollectionTable` (`CollectionDataSource`) & deferred `ProductsQueryBuilderTable` (`QueryBuilderDataSource`) |
| `/demo/prefill` | Pre-Filled Tables | `PrefillShowcaseTable`: `TablePrefill` presets (`all`, `query`, `rows`, `selection`, `drafts`) |
| `/demo/headless` | Headless (@tabula/headless) | `HeadlessOrdersTable`: custom Tailwind markup on `useServerTable()` + format helpers |

### Cells, Actions & Views

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/components` | Cell Components (Display) | `ComponentsCatalogTable`: built-in read-only display cells (incl. `TruncatedTextCell` hover/popover/modal) |
| `/demo/inline-editing` | Inline Editing & Masked PII | `InlineEditingCatalogTable`: editable cells, custom `QuantityStepperCell` & `ChannelPillCell`, `confirm()`/`undo()`, `MaskedTextCell` reveal audit log |
| `/demo/actions` | Row Actions & Quick Create | `ActionsShowcaseTable`: 5 action primitives, Precognition edit forms, `ActionResult::undoable()`, `quickCreate()` |
| `/demo/bulk-workflows` | Bulk Cohorts & Workflows | `BulkWorkflowsShowcaseTable`: `SelectionConfig` cohorts + `pinSelectedRows`, queued bulk actions, `BulkEditAction`, workflow `ActionGroup` |
| `/demo/view-modes` | View Modes & Charts | `ViewModesShowcaseTable`: 9 view modes, `ChartSeries`, `filterPresets()`, `SoftDeletesPlugin` / `TimestampsPlugin` |
| `/demo/batch-editing` | Batch Editing & Locks | `BatchEditingOrdersTable`: transactional batch cell editing, `lockOnEdit()`, row pinning, context menu & command palette |
| `/demo/saved-views` | Saved Views & Snapshots | `ViewsAndIoOrdersTable`: `ColumnSet`s, preset/personal/locked views, preference & state drivers, `ShareableSnapshot`s |
| `/demo/linked-tables` | Multi-Table Linked Dashboard | `CustomersDashboardTable` + `InvoicesDashboardTable`: coordinated filtering via `tableLinkBus` (the only stacked multi-table page) |
| `/demo/planning` | TreeGrid & Gantt Planning | `PlanningWbsTable`: `TreeGridView` rollups & drag-to-reparent, `GanttView` dependencies, capacity & zoom |

### Relationships, Import & Export

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/relationships` | Eloquent Relationships | `RelationshipsOrdersTable` + `RelationshipsNotesTable` / `RelationshipsLabelsTable` / `RelationshipsNestedProductsTable`: relationship editing, `withMorph()`, nested dot-notation |
| `/demo/import-export` | CSV & XLSX Import / Export | `ImportExportOrdersTable` + `RelationshipsXlsxModesTable`: CSV/XLSX export with `Ref_*` lookup sheets, multi-select XLSX modes, team-scoped import, mapping profiles & ingestion pipeline |

### Theming, Plugins & Extending

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/theming` | CSS Tokens & Layout Presets | `ThemingShowcaseTable`: live design tokens, theme/dark/RTL/density & `FilterLayout` switcher (the only page with these controls) |
| `/demo/plugin-customization` | Plugin Customization | `ThemingShowcaseTable` (`plugin` prefix): `TabulaPlugin` overrides, slots & custom renderers |
| `/demo/ejecting` | Composing & Ejecting | `ThemingShowcaseTable` (`composed` prefix): primitive composition, `vendor:publish --tag=tabula-components` & `tabula:diff-components` |
| `/demo/extending` | Extending Classes | `ExtendingShowcaseTable`: custom table, column, cell, filter, action & view (`CompactLedgerView`) blueprints |

### Enterprise, Governance & Audit

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/security` | Policies, Guardrails & Security | `PolicyOrdersTable`: `OrderPolicy` permissions, `TableGuardrails`, idempotency replay (`POST /demo/security/idempotency-test`) |
| `/demo/realtime-and-hooks` | AutoColumns, Hooks & Realtime | `AutoColumnsOrdersTable`: `AutoColumns::from()` schema introspection, lifecycle hook telemetry, observability feed |
| `/demo/extensions` | Clipboard, Row Diff & Cache | `ExtensionsShowcaseTable`: clipboard copy, `CompareRowsAction`, taggable response cache (`POST /demo/extensions/flush-cache`) |
| `/demo/public-embed` | Signed Public Embed | Signed read-only `publicEmbed()` iframe for `ExtensionsShowcaseTable` |
| `/demo/scheduled-exports` | Scheduled Exports | `ScheduledExport` registry & next-run previews (`ImportExportOrdersTable`, `ExtensionsShowcaseTable`) |
| `/demo/cli-reference` | Artisan CLI & Generators | All 17 Artisan commands and generator previews (no table) |
| `/demo/governance` | Export Governance & Dry-Run | `GovernanceOrdersTable`: DLP redaction, reason presets, quotas, export audits, `BulkAction::dryRun()` previews |
| `/demo/approvals` | Multi-Stage Approvals | `GovernanceApprovalsTable`: 2-stage `ApprovalChain` with `preventSelfApproval()` |
| `/demo/audit` | Audit, Snapshots & Break-Glass | `AuditAndCollaborationOrdersTable`: `changeHistory()`, `frozenSnapshots()`, `MaskedTextCell::breakGlassReveal()` |
| `/demo/collaboration` | Comments, Mentions & Merge | `CollaborationOrdersTable`: cell/row `comments()` with `@mentions`, `CommentsFilter`, `MergeRecordsAction` |

### Automation, Analytics & AI

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/automation` | Schedules & Threshold Alerts | `AutomationOrdersTable`: self-service `ScheduledReportConfig` & `AlertConfig` threshold/delta alerts |
| `/demo/dynamic-schema` | Custom Fields & Formulas | `DynamicSchemaOrdersTable`: database custom fields, formula columns, conditional formatting rules |
| `/demo/analytics` | Attachments & Period Analytics | `AnalyticsAndIngestionOrdersTable`: row `attachments()` upload/preview/delete, `periodComparison()`, rollups & sparklines |
| `/demo/ai-assistant` | AI Assistant | `AiAssistantShowcaseTable`: schema-constrained NL query, refinements & AI command palette |
| `/demo/ai-observability` | AI Budgets & Capabilities | Token budgets, model-tier routing, `tabula:ai-eval` telemetry & capability schema (no table) |

### Scale & Stress Lab

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/demo/stress-test` | 1.05M Shipments & Plans | `StressShipmentsTable`: isolated `'stress'` SQLite DB, FTS5 search, cursor telemetry, live `EXPLAIN` plans |
| `/demo/scale/wide-matrix` | 50-Column Wide Matrix | `StressWideMatrixTable`: 50-column pinned projection & horizontal scroll |
| `/demo/scale/chaos-lab` | Chaos, Drift & Race Lab | Live mutation stream, cache-tag drift & chaos burst simulator (no table) |
| `/demo/scale/virtualized` | Virtualized & High-Volume | `StressVirtualizedShipmentsTable` (`virtualize(true, 200, 60)`) + deferred `UnpaginatedStressSliceTable` (`?slice=500\|1000\|2500\|5000`) |

### Baseline

| Route | Title | Table Class(es) & Highlights |
| --- | --- | --- |
| `/orders` | Orders Directory *(sidebar footer)* | Classic standalone `OrderController` (`OrderTableQuery` + `useOrdersTable`) rendered on `Orders/Index` |

### Legacy redirects

Six old combined slugs now redirect (`302`) to their new primary pages:

| Old route | Redirects to |
| --- | --- |
| `/demo/enterprise` | `/demo/security` |
| `/demo/views-and-io` | `/demo/saved-views` |
| `/demo/details-and-querying` | `/demo/details` |
| `/demo/audit-and-collaboration` | `/demo/audit` |
| `/demo/automation-and-schema` | `/demo/automation` |
| `/demo/analytics-and-ingestion` | `/demo/analytics` |

The legacy helper endpoints `POST /demo/enterprise/idempotency-test` and `GET /demo/enterprise/observability` still work alongside `POST /demo/security/idempotency-test` and `GET /demo/realtime-and-hooks/observability`.

---

## Stress Dataset Seeding & Benchmark CLI

The Scale & Stress Lab pages (`/demo/stress-test`, `/demo/scale/wide-matrix`, `/demo/scale/virtualized`) read from an isolated `'stress'` SQLite connection. To populate it (all 10 relational stress tables, indexes, SQLite FTS5 virtual table/triggers, and `ANALYZE` statistics):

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
| `wide_50_col_matrix` | 50-column matrix Page 1 (`StressWideMatrixTable`, shown on `/demo/scale/wide-matrix`) | `p95 <= 180ms`, `primary_plan` `INDEX_SEEK` / `COVERING_INDEX` |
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
