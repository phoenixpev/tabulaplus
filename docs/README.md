# Tabula Documentation

Tabula is a backend-driven table architecture for Laravel, Inertia, Vue 3, TanStack Table v9, and Tailwind CSS v4. Every schema rule, authorization check, query modifier, validation rule, and mutation handler lives in PHP under `Tabula\AbstractTable`, while the frontend renders strictly from the typed `TableInitialPayload` wire envelope.

This documentation follows a learning-graph sequence: each guide builds on earlier guides, and every fact has a single canonical home.

---

## Learning Path

Follow the guides in order when learning Tabula from scratch, or jump directly to the concept you need:

| Step | Guide | Concepts Owned |
| --- | --- | --- |
| 01 | [Installation & Setup](guide/01-installation-and-setup.md) | Codeberg VCS packaging (`dev-master`), peer dependencies, `tabula:install`, Vite plugin aliases, `tsconfig.json`, Tailwind CSS v4 `@source`/`@theme`, `TabulaPlugin`, publish tags, multi-stage Docker builds |
| 02 | [Defining Tables & Routing](guide/02-defining-tables-and-routing.md) | `AbstractTable` stateless cloning & `TableContext`, `TableConfig` (`withoutPagination()`, `virtualize()`, `maxPerPage()`, `topScrollbar()`, `maxHeight()`, `ai()`), `Route::table()` Mode A vs Mode B (`withoutAi()`, `/ai/*` endpoints), Inertia controller hydration (`toInertiaProp` / `toDeferredInertiaProp`), lifecycle hooks, `TablePlugin` |
| 03 | [Columns & Cell Components](guide/03-columns-and-cell-components.md) | 11 `Column` classes (`withMorph`, `exportSeparator`, `exportHierarchy`, wildcard auto-eager loads), `ComputedColumn`, `ColumnGroup`, `ColumnSet`, `AutoColumns`, 24 `CellComponent` classes (`SelectCell::multiple()` / `optionsForRow()`), `TruncatedTextCell`, `MaskedTextCell`, relation editing (`allowRelationSave`, `saveRelation`, `createIfMissing`, `saveForeignKey`, `syncRelation`, `syncNestedRelation`, `saveMorphRelation`), `ComponentInteraction`, custom cells |
| 04 | [Filtering, Searching, Sorting & Pagination](guide/04-filtering-searching-sorting-pagination.md) | 9 `Filter` classes, async & cascading filters, `FilterLayout`, `FilterPreset`, structured search, multi-column sorting & `NullsPosition`, 5 `PaginationMode`s (`None` + chunked `virtualize()`), 4 `CountStrategy` modes, `TableTab`, `summarize()` |
| 05 | [Actions, Selection & Prefill](guide/05-actions-selection-and-prefill.md) | 5 action primitives, `ActionGroup::ellipsis()`, core & M5 ops presets, `ClipboardAction::text()`, connection-aware transactions, `SelectionConfig`, queued bulk & drift guards, reactive `ActionField`s + Precognition, `ActionResult::undoable()`, `quickCreate()`, `TablePrefill` |
| 06 | [Views, Drivers, Exports & Imports](guide/06-views-drivers-exports-and-imports.md) | `config/tabula.php` (`tabula.ai.*`, `tabula.ai.token_budgets.*`), `PreferenceStore` & `StateStore` drivers, guest safeguards, `PresetView`, Personal & Locked Team Views, `ColumnPreferences::reconcile()`, `ShareableSnapshot` (`views_bar` / `ai_brief`), multi-table linking (`tableLinkBus`), streaming CSV/XLSX exports & `XlsxLookupSheet` dropdowns, relational tenant-scoped imports, optional `tabula_ai_prompt_templates` & `tabula_ai_token_usage` migrations |
| 07 | [Details, View Modes & Power UX](guide/07-details-view-modes-and-power-ux.md) | `ExpandableRow` & `tb_sc_` nested sub-tables, all 9 View Modes + chronological/date-window & `GridView::itemsPerRow()` pagination, `RowGroup`, `ChartSeries`, batch cell editing, row pinning, presence locks, Echo broadcasts, reordering, command palette, v2 extensions (`publicEmbed`, `cache`, `CompareRowsAction`, `ScheduledExport`, `TableConfig::ai()`, `AiConfig::rowDrillDown()`, `approvalTriage()`, `diagnostics()`, `chartComposer()`, copyable executive briefs, optional browser voice input, opt-in AI Prompt Library, `TableAiDriver`, `DiagnosticsAiDriver`, `GeminiAiDriver`, `AiTokenBudgetConfig`) |
| 08 | [Frontend, Transports & Theming](guide/08-frontend-transports-and-theming.md) | `TableHttpClient` (`TableHttpError.isTokenBudgetExceeded`), pluggable transports, `@tabula/headless` (`useServerTable`, `useTableAi` + `AiBudgetExceededInfo`, `useAiVoiceInput`, `aiBriefFormatter`), `<DataTable>` props/slots/events (`skeletonRows`/`topScrollbar`/`maxHeight`, `#ai-bar`, `#ai-diagnostics`, `#ai-summary`), lazy `<TableAiRowDrillDownPreview>`, `<TableAiApprovalTriagePanel>`, `<TableAiChartPreview>` & shared `<TableChartRenderer>`, infinite scroll, scaled virtualization, multi-column pinning, IME guard, drag resize/reorder, `TabulaPlugin`, CSS tokens, themes, dark/RTL/mobile/print, component ejection |
| 09 | [Security, DataSources, CLI & Testing](guide/09-security-datasources-cli-and-testing.md) | Policies & WeakMap memoization, `tb1_` HMAC-SIV row keys, idempotency, `TableGuardrails`, AI privacy, tenant isolation & proposal validation (`AiChartProposalValidator` / `AiChartComposerService`), read/write routing, observability & Pulse (`TableAiQueryExecuted`, `TableSnapshotCreated`, `TableAiBriefCopied`, `TableAiPromptLibraryChanged`, `TableAiTokenUsageRecorded`, `TableAiTokenBudgetThresholdReached`, `TableAiBudgetExceeded`), `DataSource` adapters (`PaginationMode::None` & virtualized ranges), all 12 Artisan CLI commands (`tabula:prune`), PHP (`Tabula::fakeAi()`, `Tabula::fakeAiPromptLibrary()`, `Tabula::fakeAiTokenBudgetStore()`) & Vitest testing |
| Demo | [Demo Application Guide](../demo/README.md) | Standalone Laravel 13 + Inertia v3 + Vue 3 showcase app (`composer setup && composer dev`, 18 `/demo/*` pages + `/orders`, stress seeding/benchmarks, persona switcher) |

---

## Topic Index (One Home Per Fact)

- **Quick Starts (6 visual recipes):** [Root README](../README.md#visual-examples--minimal-snippets)
- **Configuration File (`config/tabula.php`):** [Configuration Reference](guide/06-views-drivers-exports-and-imports.md#configuration-reference-configtabulaphp)
- **HTTP Endpoints & Middleware:** [Routing & Endpoints](guide/02-defining-tables-and-routing.md#routing-with-routetable)
- **7-Tier Read State Precedence:** [Request Validation & State Precedence](guide/05-actions-selection-and-prefill.md#read-state-precedence)
- **9-Step Component Interaction Pipeline:** [Security & Interaction Pipeline](guide/03-columns-and-cell-components.md#the-9-step-component-interaction-pipeline)
- **Eloquent Relationship Editing & XLSX Lookups:** [Inline & Related-Model Editing](guide/03-columns-and-cell-components.md#inline--related-model-editing) · [XLSX Lookup Sheets & Dropdowns](guide/06-views-drivers-exports-and-imports.md#multi-sheet-xlsx-lookup-sheets--dropdown-validation-xlsxlookupsheet)
- **Chunked Row Virtualization & Unpaginated Tables:** [Pagination Modes & Virtualization](guide/04-filtering-searching-sorting-pagination.md#pagination-modes-virtualization--count-strategies) · [Frontend Scaled Virtualization & Infinite Scroll](guide/08-frontend-transports-and-theming.md#infinite-scroll-scaled-virtualization-multi-pinning--ime-guard)
- **Migrations & Database Tables:** [Database Migrations](guide/06-views-drivers-exports-and-imports.md#database-driver-migrations)
- **Schema-Constrained AI Assistant (`TableConfig::ai()`):** [AI Assistant Configuration & Capabilities](guide/07-details-view-modes-and-power-ux.md#schema-constrained-ai-assistant-tableconfigai) · [AI Privacy, Proposal Validation & `Tabula::fakeAi()`](guide/09-security-datasources-cli-and-testing.md#ai-assistant-privacy--proposal-validation)
- **All 12 Artisan Commands:** [Artisan CLI Reference](guide/09-security-datasources-cli-and-testing.md#artisan-cli-reference)
