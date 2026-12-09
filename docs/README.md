# Tabula Documentation

Tabula is a backend-driven table architecture for Laravel, Inertia, Vue 3, TanStack Table v9, and Tailwind CSS v4. Every schema rule, authorization check, query modifier, validation rule, and mutation handler lives in PHP under `Tabula\AbstractTable`, while the frontend renders strictly from the typed `TableInitialPayload` wire envelope.

This documentation follows a learning-graph sequence: each guide builds on earlier guides, and every fact has a single canonical home.

---

## Learning Path

Follow the guides in order when learning Tabula from scratch, or jump directly to the concept you need:

| Step | Guide | Concepts Owned |
| --- | --- | --- |
| 01 | [Installation & Setup](guide/01-installation-and-setup.md) | Codeberg VCS packaging (`dev-master`), peer dependencies, `tabula:install`, Vite plugin aliases, `tsconfig.json`, Tailwind CSS v4 `@source`/`@theme`, `TabulaPlugin`, publish tags, multi-stage Docker builds |
| 02 | [Defining Tables & Routing](guide/02-defining-tables-and-routing.md) | `AbstractTable` stateless cloning & `TableContext`, `TableConfig` (`withoutPagination()`, `virtualize()`, `maxPerPage()`, `topScrollbar()`, `maxHeight()`), `Route::table()` Mode A vs Mode B, Inertia controller hydration (`toInertiaProp` / `toDeferredInertiaProp`), lifecycle hooks, `TablePlugin` |
| 03 | [Columns & Cell Components](guide/03-columns-and-cell-components.md) | 12 `Column` classes (`withMorph`, `exportSeparator`, `exportHierarchy`, wildcard auto-eager loads, `FormulaColumn`), `ComputedColumn`, `ColumnGroup`, `ColumnSet`, `AutoColumns`, `CustomFieldsPlugin` (JSON & EAV), 25 `CellComponent` classes (`ApprovalStatusCell`, `SelectCell::multiple()` / `optionsForRow()`), `TruncatedTextCell`, `MaskedTextCell`, relation editing (`allowRelationSave`, `saveRelation`, `createIfMissing`, `saveForeignKey`, `syncRelation`, `syncNestedRelation`, `saveMorphRelation`), `ComponentInteraction`, custom cells |
| 04 | [Filtering, Searching, Sorting & Pagination](guide/04-filtering-searching-sorting-pagination.md) | 10 `Filter` classes (`ApprovalFilter`), async & cascading filters, `FilterLayout`, `FilterPreset`, structured search, multi-column sorting & `NullsPosition`, 5 `PaginationMode`s (`None` + chunked `virtualize()`), 4 `CountStrategy` modes, `TableTab`, `summarize()` |
| 05 | [Actions, Selection & Prefill](guide/05-actions-selection-and-prefill.md) | 5 action primitives, `ActionGroup::ellipsis()`, core & M5 ops presets, `ApprovalChain` & `MakerCheckerGuard`, `ApprovalSubmissionDriver` (`SubmitForApprovalAction` / `WithdrawApprovalAction`), `ApprovalPlugin`, bulk partial-failure reporting, `ClipboardAction::text()`, connection-aware transactions, `SelectionConfig`, queued bulk & drift guards, dry-run impact previews (`BulkAction::dryRun()` / `tb_dr_` drift tokens), reactive `ActionField`s + Precognition, `ActionResult::undoable()`, `quickCreate()`, `TablePrefill` |
| 06 | [Views, Drivers, Exports & Imports](guide/06-views-drivers-exports-and-imports.md) | `config/tabula.php`, `PreferenceStore`, `StateStore` & `ApprovalStore` drivers, guest safeguards, `PresetView`, Personal & Locked Team Views, `ColumnPreferences::reconcile()`, `ShareableSnapshot`, multi-table linking (`tableLinkBus`), streaming CSV/XLSX exports (with optional conditional formatting styles), `XlsxLookupSheet` dropdowns, `XlsxMultiSelectMode` (`Delimited`, `Slots`, `ChildSheet`, `Matrix`), `ExportGovernanceConfig` (DLP redaction, quotas, dual-control approvals, audit ledger), self-service `ScheduledReportConfig` & `AlertConfig`/`TableAlert`, relational tenant-scoped imports |
| 07 | [Details, View Modes & Power UX](guide/07-details-view-modes-and-power-ux.md) | `ExpandableRow` (`approvalTrail()`) & `tb_sc_` nested sub-tables, all 11 View Modes (`TreeGridView` hierarchy, rollups & reparenting, `GanttView` resource planning, chronological/date-window & `GridView::itemsPerRow()` pagination), `RowGroup`, `ChartSeries`, batch cell editing, row pinning, presence locks, Echo broadcasts, reordering, command palette, conditional formatting rules (`allowConditionalFormatting()`), v2 extensions (`publicEmbed`, `cache`, `CompareRowsAction`, `ScheduledExport`) |
| 08 | [Frontend, Transports & Theming](guide/08-frontend-transports-and-theming.md) | `TableHttpClient`, pluggable transports, `@tabula/headless` (`useServerTable`), `<DataTable>` props/slots/events (`skeletonRows`/`topScrollbar`/`maxHeight`), infinite scroll, scaled virtualization, multi-column pinning, IME guard, drag resize/reorder, `TabulaPlugin`, CSS tokens, themes, dark/RTL/mobile/print, component ejection |
| 09 | [Security, DataSources, CLI & Testing](guide/09-security-datasources-cli-and-testing.md) | Policies & WeakMap memoization, `tb1_` HMAC-SIV row keys, idempotency, `TableGuardrails`, read/write routing, observability & Pulse, `DataSource` adapters (`PaginationMode::None` & virtualized ranges), all 15 Artisan CLI commands (`tabula:generate`, `make:table --table=`, `tabula:run-alerts`, `tabula:approvals:check-sla`), PHP & Vitest testing |
| Demo | [Demo Application Guide](../demo/README.md) | Standalone Laravel 13 + Inertia v3 + Vue 3 showcase app (`composer setup && composer dev`, 18 `/demo/*` pages + `/orders`, stress seeding/benchmarks, persona switcher) |

---

## Topic Index (One Home Per Fact)

- **Quick Starts (6 visual recipes):** [Root README](../README.md#visual-examples--minimal-snippets)
- **Configuration File (`config/tabula.php`):** [Configuration Reference](guide/06-views-drivers-exports-and-imports.md#configuration-reference-configtabulaphp)
- **HTTP Endpoints & Middleware:** [Routing & Endpoints](guide/02-defining-tables-and-routing.md#routing-with-routetable)
- **7-Tier Read State Precedence:** [Request Validation & State Precedence](guide/05-actions-selection-and-prefill.md#read-state-precedence)
- **Tenant Custom Fields & Safe Formula Columns:** [Tenant Custom Fields & Safe Formula Columns](guide/03-columns-and-cell-components.md#tenant-custom-fields--safe-formula-columns)
- **9-Step Component Interaction Pipeline:** [Security & Interaction Pipeline](guide/03-columns-and-cell-components.md#the-9-step-component-interaction-pipeline)
- **Eloquent Relationship Editing & XLSX Lookups:** [Inline & Related-Model Editing](guide/03-columns-and-cell-components.md#inline--related-model-editing) · [XLSX Lookup Sheets & Multi-Select Round-Trips](guide/06-views-drivers-exports-and-imports.md#multi-sheet-xlsx-lookup-sheets--dropdown-validation-xlsxlookupsheet)
- **Chunked Row Virtualization & Unpaginated Tables:** [Pagination Modes & Virtualization](guide/04-filtering-searching-sorting-pagination.md#pagination-modes-virtualization--count-strategies) · [Frontend Scaled Virtualization & Infinite Scroll](guide/08-frontend-transports-and-theming.md#infinite-scroll-scaled-virtualization-multi-pinning--ime-guard)
- **Migrations & Database Tables:** [Database Migrations](guide/06-views-drivers-exports-and-imports.md#database-driver-migrations)
- **Export Governance & DLP:** [Export Governance & Data-Loss Prevention (DLP)](guide/06-views-drivers-exports-and-imports.md#export-governance--data-loss-prevention-dlp)
- **Self-Service Scheduled Reports & Threshold Alerts:** [Self-Service Scheduled Reports](guide/06-views-drivers-exports-and-imports.md#self-service-scheduled-reports-scheduledreportconfig) · [Threshold & Delta Alerts](guide/06-views-drivers-exports-and-imports.md#threshold--delta-alerts-alertconfig--tablealert)
- **Conditional Formatting Rules:** [User-Configurable Conditional Formatting Rules](guide/07-details-view-modes-and-power-ux.md#user-configurable-conditional-formatting-rules)
- **Multi-Stage Approvals & Maker-Checker:** [Multi-Stage Approvals, Maker-Checker & Submission Drivers](guide/05-actions-selection-and-prefill.md#multi-stage-approvals-maker-checker--submission-drivers) · [Approval Store Drivers & Migrations](guide/06-views-drivers-exports-and-imports.md#approvalstore-drivers--migrations)
- **All 15 Artisan Commands:** [Artisan CLI Reference](guide/09-security-datasources-cli-and-testing.md#artisan-cli-reference)
