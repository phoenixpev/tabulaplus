# Tabula Demo Application

Standalone Laravel 13 + Inertia v3 + Vue 3 showcase application demonstrating `resurgencebird/tabulaplus`.

## Package Source (Codeberg VCS)

`demo/composer.json` pulls `resurgencebird/tabulaplus` (`dev-master`) directly from the Codeberg Git repository (`https://codeberg.org/Resurgencebird/tabulaplus.git`) via Composer's `vcs` repository type while preserving `"minimum-stability": "stable"` and `"prefer-stable": true`.

To refresh the installed package directly from Codeberg:

```bash
composer update resurgencebird/tabulaplus
```

## Local Bootstrap & Development

Run the one-command setup script (installs Composer dependencies, copies `.env.example` to `.env`, generates the app key, creates `database/database.sqlite`, runs `migrate:fresh --seed --force`, installs npm packages via `npm ci --ignore-scripts`, and builds Vite assets):

```bash
composer setup
```

Start the local development stack:

```bash
composer dev
```

Visit `http://localhost:8000` (`/` redirects to `/demo/orders`). You can also switch active demo authorization personas (`admin`, `manager`, `viewer`, `guest`) via the header switcher (`POST /demo/persona`).

## Showcase Routes

| Route | Title | Highlights |
| --- | --- | --- |
| `/demo/orders` | Core Orders | Query engine, pagination modes (`offset`, `simple`, `cursor`), count strategies (`exact`, `estimated`, `capped`, `cached`), and transports (`tanstack-query`, `inertia`, `fetch`) |
| `/demo/components` | Cell Components | 24 built-in cell components, custom components (`demo:quantity-stepper`, `demo:channel-pill`), and masked-text reveal audit logs |
| `/demo/actions` | Actions & Bulk | Header/row/bulk action primitives, cohort matching rules, undo, and Laravel Precognition validation |
| `/demo/views-and-io` | Views & I/O | Saved & shared views, multi-table dashboard (`CustomersDashboardTable`, `InvoicesDashboardTable`), and CSV/XLSX import & export |
| `/demo/details-and-querying` | Details & Sub-Tables | Row detail slide-over drawers, scope chains, aggregates, plus route-scoped team orders at `/demo/teams/{team:slug}/orders` |
| `/demo/view-modes` | View Modes & UX | List, grid, split inbox, Kanban, calendar, timeline, map, batch inline editing, and query builder |
| `/demo/extensions` | Extensions (v2) | Signed public embeds, response caching (`POST /demo/extensions/flush-cache`), scheduled export previews, and component diff tooling |
| `/demo/headless` | Headless Markup | Custom UI built directly on `@tabula/headless` (`useServerTable`) |
| `/demo/prefill` | Pre-Filled Tables | `TablePrefill` presets (`all`, `query`, `rows`, `selection`, `drafts`) covering query state, in-memory `withRows()` (0 SQL), pre-selected cohorts, quick-create values, and staged draft edits |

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
