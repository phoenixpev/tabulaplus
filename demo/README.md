# Tabula Demo Application

Standalone Laravel 13 + Inertia v3 + Vue 3 showcase application demonstrating `resurgencebird/tabulaplus`.

---

## Package Source (Codeberg VCS)

`demo/composer.json` pulls `resurgencebird/tabulaplus` (`dev-master`) directly from the Codeberg Git repository (`https://codeberg.org/Resurgencebird/tabulaplus.git`) via Composer's `vcs` repository type while preserving `"minimum-stability": "stable"` and `"prefer-stable": true`.

To refresh the installed package directly from Codeberg:

```bash
composer update resurgencebird/tabulaplus
```

For local multi-table styling, `demo/resources/js/app.ts` registers custom cell and view components (`demo:quantity-stepper`, `demo:channel-pill`, `demo:order-payload-modal`, `demo:view-invoice-strip`) plus the demo `DataTableUiClasses` theme recipes (`DEMO_THEME_PRESETS`: `default`, `minimal`, `bordered`, `striped`, `compact-ops`) via `TabulaPlugin`.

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
| `/orders` | Orders Directory | `OrdersTable` rendered via `OrderController` using `toInertiaProp()` |
| `/demo/orders` | Core Orders | `OrdersTable` — Pagination modes (`offset`, `simple`, `cursor`), count strategies (`exact`, `estimated`, `capped`, `cached`), transports (`tanstack-query`, `inertia`, `fetch`), and page history (`replace`, `push`) |
| `/demo/components` | Cell Components | `ComponentsCatalogTable` — All 24 built-in cell components, `TruncatedTextCell` (`Hover`/`Popover`/`Modal` `'i'` button), related `customer.company` inline edit, custom `QuantityStepperCell` & `ChannelPillCell`, and `MaskedTextCell` reveal audit logs |
| `/demo/actions` | Actions & Bulk | `ActionsShowcaseTable` — All 5 action primitives, `ActionGroup::ellipsis()`, `SelectionConfig` cohort matching (`status` + `currency`) + `pinSelectedRows`, `ActionResult::undoable()`, Laravel Precognition, and inline `quickCreate()` |
| `/demo/views-and-io` | Views & I/O | `ViewsAndIoOrdersTable`, `CustomersDashboardTable`, `InvoicesDashboardTable` — Preset, personal, and locked team views, `ColumnSet`s, `ShareableSnapshot`s, switchable `FilterLayout`s, theme/dark/RTL toggles, `tableLinkBus` + `TableGlobalSearch`, CSV export, and tenant-scoped CSV import |
| `/demo/details-and-querying` | Details & Sub-Tables | `DetailsAndQueryingTable`, `OrderLineItemsTable`, `OrderAuditLogsTable` — Inline & slide-over `ExpandableRow` drawers, `tb_sc_` sub-table scope chains, `QueryBuilderFilter`, structured search, `RowGroup`s, `ColumnGroup`s, and drag-reorder |
| `/demo/teams/{team:slug}/orders` | Team-Scoped Orders | `TeamScopedOrdersTable` — Immutable `TableContext::route('team')` binding across pagination, filters, and exports |
| `/demo/view-modes` | View Modes & UX | `ViewModesShowcaseTable`, `ProductsCollectionTable`, `ProductsQueryBuilderTable` — All 9 view modes, chronological & date-window `CalendarView`/`TimelineView`, `ChartSeries`, batch cell editing, row pinning, presence locking, `Cmd/Ctrl+K` palette, `CollectionDataSource`, and `QueryBuilderDataSource` |
| `/demo/extensions` | Extensions (v2) | `ExtensionsShowcaseTable` — Clipboard TSV/Markdown/JSON copy, signed read-only `publicEmbed()`, taggable `TableResponseCache` + `POST /demo/extensions/flush-cache`, `ScheduledExport` previews, and `CompareRowsAction` |
| `/demo/headless` | Headless Markup | `HeadlessOrdersTable` — Custom Tailwind CSS v4 table powered exclusively by `@tabula/headless` (`useServerTable()`, `formatMoney()`, `formatDate()`, `formatNumber()`) |
| `/demo/prefill` | Pre-Filled Tables | `PrefillShowcaseTable` — Switchable `TablePrefill` presets (`all`, `query`, `rows`, `selection`, `drafts`) covering query state, in-memory `withRows()` (0 SQL), pre-selected cohorts, quick-create values, and staged draft edits |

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
