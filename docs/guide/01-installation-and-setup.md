# Installation & Setup

Shipping an interactive server table usually splits UI components into an npm tarball and PHP classes into Composer, forcing synchronized version bumps across two registries. Tabula distributes both PHP (`src/`) and uncompiled Vue 3 / TypeScript sources (`resources/js/`, `resources/css/`) directly inside one Composer package (`resurgencebird/tabulaplus`) with zero pre-built `dist/` artifacts.

---

## Requirements & Compatibility

- **PHP:** `^8.3`
- **Laravel:** `^12.0` or `^13.0` (`illuminate/*` ^12.0 / ^13.0)
- **Frontend:** `vue` `^3.5`, `@tanstack/vue-table` `^9.3`
- **Transport peers:** `@tanstack/vue-query` `^5.108` *(default transport)* and/or `@inertiajs/vue3` `^2.0 | ^3.0` *(required for `Route::table()->withPage()` and Inertia transport)*
- **Styling:** Tailwind CSS `v4` (`@tailwindcss/vite`)
- **Optional XLSX export & multi-sheet templates:** `openspout/openspout` `^4.0 | ^5.0`

---

## 1. Install the Composer Package from Codeberg

`resurgencebird/tabulaplus` is hosted on Codeberg (`https://codeberg.org/Resurgencebird/tabulaplus.git`) with default branch `master`. Add the VCS repository entry and require `dev-master` so Composer tracks `master` without relaxing `"minimum-stability": "stable"` across your project:

### HTTPS (`composer.json`)

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://codeberg.org/Resurgencebird/tabulaplus.git"
        }
    ],
    "require": {
        "resurgencebird/tabulaplus": "dev-master"
    },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

### SSH Alternative (`composer.json`)

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "ssh://git@codeberg.org/Resurgencebird/tabulaplus.git"
        }
    ]
}
```

Then install via Composer:

```bash
composer require resurgencebird/tabulaplus:dev-master
```

If your application does not have Inertia installed yet, also require the server-side adapter:

```bash
composer require inertiajs/inertia-laravel
```

Optional `.xlsx` spreadsheet exports and multi-sheet `.xlsx` import templates (with `Ref_*` lookup worksheets and native Excel dropdown validation) require OpenSpout:

```bash
composer require openspout/openspout
```

---

## 2. Install Frontend Peer Dependencies

Choose the peer packages matching your default transport (`tanstack-query`, `inertia`, or `fetch`). Installing `vue` before `@tanstack/vue-query` in two separate commands avoids an npm `ERESOLVE` conflict caused by `@tanstack/vue-query`'s optional Vue 2 peer `@vue/composition-api` (so `--legacy-peer-deps` is unnecessary):

```bash
# Default (tanstack-query transport + Inertia pages)
npm install vue @inertiajs/vue3 @tanstack/vue-table
npm install @tanstack/vue-query

# Inertia-only or Fetch-only transport (without TanStack Query)
npm install vue @inertiajs/vue3 @tanstack/vue-table
```

If you are starting from a brand-new Laravel app without Vue, the Inertia Vite plugin, or TypeScript configured yet, install the build and typecheck devDependencies as well:

```bash
# Brand-new Laravel app without Vue, Inertia Vite plugin, or TypeScript configured yet
npm install -D @vitejs/plugin-vue @inertiajs/vite typescript vue-tsc
```

Tabula renders inline Lucide-compatible SVG icons and native `Intl` date/number formatters with zero external icon or date-library npm dependencies.

---

## 3. Run `php artisan tabula:install`

Run the interactive installer (or pass non-interactive CI flags):

```bash
php artisan tabula:install --patch
```

Available flags:

| Flag | Values / Behavior |
| --- | --- |
| `--transport=` | `tanstack-query` (default), `inertia`, `fetch` |
| `--preferences=` | `client` (default), `session`, `database`, `null` |
| `--patch` | Automatically patches `vite.config.ts`, `tsconfig.json`, and `resources/css/app.css` when present |
| `--migrate` | Runs published Tabula migrations immediately when `--preferences=database` is selected |
| `--force` | Overwrites existing published config or migration files |

---

## 4. Vite Plugin, TypeScript & Tailwind CSS v4 Wiring

If you omit `--patch` (or customize project paths), configure these four files directly.

### Vite Plugin (`vite.config.ts`)

`vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs` reads `composer.json` (`config.vendor-dir`, falling back to `vendor`), maps every `@tabula` subpath alias, checks whether `@tanstack/vue-query` exists in `node_modules`, and exposes `virtual:tabula-env` so tree-shaking drops TanStack Query imports when unused.

```ts
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import inertia from '@inertiajs/vite'
import tailwindcss from '@tailwindcss/vite'
import laravel from 'laravel-vite-plugin'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
        }),
        vue(),
        inertia(),
        tailwindcss(),
        tabula(),
    ],
})
```

> `inertia()` from `@inertiajs/vite` is required when `resources/js/app.ts` uses Inertia v3 (`createInertiaApp({ pages: './Pages', ... })`) so `vite build` bundles `resources/js/Pages/**/*.vue` into `public/build/manifest.json`. Inertia v2 apps use `resolvePageComponent` instead of `@inertiajs/vite`.

Plugin options (`TabulaVitePluginOptions` from `vite-plugin.d.mts`):

| Option | Type | Default / Behavior |
| --- | --- | --- |
| `vendorDir` | `string` | Overrides Composer's `vendor` path (otherwise auto-detected from `composer.json`) |
| `ejectedDir` | `string` | Local override directory (`resources/js/vendor/tabula/components`) checked before package `@tabula/components/*` files |
| `hasTanStackQuery` | `boolean` | Overrides build-time `node_modules/@tanstack/vue-query` detection |

Registered Vite aliases:

- `@tabula` → `resources/js/index.ts`
- `@tabula/headless` → `resources/js/headless.ts`
- `@tabula/testing` → `resources/js/testing.ts`
- `@tabula/transports/tanstack-query`, `@tabula/transports/inertia`, `@tabula/transports/fetch`
- `@tabula/components` (resolved with ejected-file override lookup before package fallback)
- `virtual:tabula-env` (`{ hasTanStackQuery: boolean }`)

### TypeScript (`tsconfig.json`)

Map `@tabula` and include Tabula's `env.d.ts` ambient module declaration so `npx vue-tsc --noEmit` passes with 0 errors across CSS imports (`import '../css/app.css'`), `@tanstack/vue-query`, and `resources/js/types/tabula.d.ts` generated by `tabula:types`:

```json
{
    "compilerOptions": {
        "target": "ES2022",
        "module": "ESNext",
        "moduleResolution": "bundler",
        "lib": ["ES2022", "DOM", "DOM.Iterable"],
        "types": ["vite/client"],
        "strict": true,
        "exactOptionalPropertyTypes": true,
        "skipLibCheck": true,
        "noEmit": true,
        "paths": {
            "@tabula": ["./vendor/resurgencebird/tabulaplus/resources/js/index.ts"],
            "@tabula/*": ["./vendor/resurgencebird/tabulaplus/resources/js/*"]
        }
    },
    "include": [
        "resources/js/**/*.ts",
        "resources/js/**/*.d.ts",
        "resources/js/**/*.vue",
        "./vendor/resurgencebird/tabulaplus/resources/js/env.d.ts"
    ]
}
```

### Tailwind CSS v4 (`resources/css/app.css`)

Import Tailwind v4 followed by Tabula's stylesheet (`tabula.css`), which registers Tailwind `@source` globs for Tabula's `.vue` templates, defines `--color-tabula-*` and `--radius-tabula` tokens inside `@theme`, wires `@variant dark`, styles `[data-tabula-theme="minimal"]`, and applies `@media print` rules:

```css
@import "tailwindcss";
@import "../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css";
```

### App Entrypoint (`resources/js/app.ts`)

```ts
import '../css/app.css'
import { createInertiaApp } from '@inertiajs/vue3'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { TabulaPlugin } from '@tabula'
import { createApp, h } from 'vue'

const queryClient = new QueryClient()

createInertiaApp({
    pages: './Pages',
    setup({ el, App, props, plugin }) {
        if (!el) return
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(VueQueryPlugin, { queryClient })
            .use(TabulaPlugin)
            .mount(el)
    },
})
```

Inertia v3 types `el` as `HTMLElement | null` under TypeScript `strict: true`, so guarding with `if (!el) return` ensures `vue-tsc --noEmit` passes cleanly.

For icon, formatter, custom component, theme, Map, Echo, or translator plugin options, see [Frontend, Transports & Theming](08-frontend-transports-and-theming.md#global-plugin-configuration-tabulaplugin).

---

## 5. Publishable Tags

Publish individual asset groups with `php artisan vendor:publish --tag=<tag>`:

| Tag | Source | Destination |
| --- | --- | --- |
| `tabula-config` | `config/tabula.php` | `config/tabula.php` |
| `tabula-migrations` | 4 `.php.stub` migrations | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_*.php` |
| `tabula-governance-migrations` | 3 `.php.stub` export governance migrations | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_export_*.php` |
| `tabula-automations-migrations` | 3 optional `.php.stub` migrations (scheduled reports & alerts) | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_*.php` |
| `tabula-custom-fields-migrations` | 2 optional `.php.stub` migrations | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_{custom_fields,formula_columns}_table.php` |
| `tabula-approvals-migrations` | 2 optional `.php.stub` migrations (`tabula_approval_requests` & `tabula_approval_steps`) | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_approval_*.php` |
| `tabula-ai-prompt-library-migrations` | Optional `create_tabula_ai_prompt_templates_table.php.stub` *(for `database` prompt library driver only)* | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_ai_prompt_templates_table.php` |
| `tabula-ai-token-budgets-migration` | `create_tabula_ai_token_usage_table.php.stub` *(optional; only when using the `'database'` token budget store)* | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_ai_token_usage_table.php` |
| `tabula-change-history-migrations` | Optional `create_tabula_change_history_table.php.stub` *(only when using the `'database'` change history driver)* | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_change_history_table.php` |
| `tabula-import-profiles-migrations` | `create_tabula_import_mapping_profiles_table.php.stub` *(optional; only when using the `'database'` import mapping profile store)* | `database/migrations/YYYY_MM_DD_HHMMSS_create_tabula_import_mapping_profiles_table.php` |
| `tabula-components` | `resources/js/components` | `resources/js/vendor/tabula/components` |
| `tabula-lang` | `lang/` | `lang/vendor/tabula` |
| `tabula-stubs` | `stubs/` | `stubs/tabula` |

The 4 core, 3 optional export governance, 3 optional automation, 2 optional custom-field / formula-column, 2 optional multi-stage approval, 2 optional AI (prompt library and token budget rollup), 1 optional change-history (`tabula_change_history`), and 1 optional import mapping profile (`tabula_import_mapping_profiles`) database migration schemas are documented in [Database Driver Migrations](06-views-drivers-exports-and-imports.md#database-driver-migrations).

---

## 6. Multi-Stage Docker Builds

Because Vite compiles Vue and TypeScript files directly out of `vendor/resurgencebird/tabulaplus/resources/`, the Node build stage must have Composer dependencies already installed (specifically `vendor/resurgencebird/tabulaplus/resources/`) before running `npm run build`:

```dockerfile
# Stage 1: Install Composer packages (includes Tabula PHP + Vue/TS sources)
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist

# Stage 2: Build Vite assets with vendor/resurgencebird/tabulaplus present
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json composer.json ./
COPY resources ./resources
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# Stage 3: Final PHP runtime image
FROM php:8.4-fpm-alpine AS app
WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
COPY . .
```

<details>
<summary>Custom vendor directory in Docker or monorepos</summary>

If your `composer.json` sets `"config": { "vendor-dir": "custom/vendor" }`, pass matching `tabula({ vendorDir: 'custom/vendor' })` (or let `vite-plugin.mjs` auto-read `composer.json`) and adjust the `@import` path in `resources/css/app.css` and `tsconfig.json` `paths` to point at `custom/vendor/resurgencebird/tabulaplus/resources/...`.

</details>

---

**Next:** [02 · Defining Tables & Routing](02-defining-tables-and-routing.md) · [Configuration Reference](06-views-drivers-exports-and-imports.md#configuration-reference-configtabulaphp)
