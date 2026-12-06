# Tabula (`resurgencebird/tabulaplus`)

Backend-driven server tables for Laravel, Inertia, Vue 3, TanStack Table v9, and Tailwind CSS v4.

Define query, column, filter, search, action, export/import, and pre-fill rules once in PHP (`Tabula\AbstractTable`), register full route sets with `Route::table()`, and render rich or headless tables in Vue 3 via `@tabula` or `@tabula/headless`.

## Stack Compatibility

- **PHP:** `^8.3`
- **Laravel:** `^12.0|^13.0`
- **Inertia:** `^2.0|^3.0` (`inertiajs/inertia-laravel` & `@inertiajs/vue3`)
- **Vue:** `^3.5`
- **TanStack Table:** `@tanstack/vue-table` `^9.3` (modular v9 `tableFeatures` & `useTable`)
- **TanStack Query (optional):** `@tanstack/vue-query` `^5.108` (required for the default `tanstack-query` transport)
- **Tailwind CSS:** `v4` (`@tailwindcss/vite`)
- **XLSX Exports (optional):** `openspout/openspout` `^4.0|^5.0`

---

## Installing Directly from Codeberg

`resurgencebird/tabulaplus` is hosted at Codeberg (`https://codeberg.org/Resurgencebird/tabulaplus.git`, branch `master`).

### 1. Add the VCS repository & require `dev-master`

Using an explicit `"dev-master"` branch constraint works cleanly alongside `"minimum-stability": "stable"` and `"prefer-stable": true`:

**HTTPS (`composer.json`):**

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

**SSH alternative (`composer.json`):**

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

Then install the package:

```bash
composer require resurgencebird/tabulaplus:dev-master
```

### 2. Install frontend peer dependencies

```bash
# Default (tanstack-query transport)
npm install vue @tanstack/vue-table @tanstack/vue-query

# Or if using Inertia transport
npm install vue @tanstack/vue-table @inertiajs/vue3
```

### 3. Run the installer

```bash
php artisan tabula:install
```

Supported flags:

- `--transport=tanstack-query|inertia|fetch` — set default `TABULA_TRANSPORT`
- `--preferences=client|session|database|null` — set default `TABULA_PREFERENCE_DRIVER`
- `--patch` — automatically patch `vite.config.ts`, `tsconfig.json`, and `resources/css/app.css`
- `--migrate` — run published Tabula migrations when using `--preferences=database`
- `--force` — overwrite existing published config/migration files

### 4. Verify or wire frontend configuration manually

**`vite.config.ts`:**

```ts
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import laravel from 'laravel-vite-plugin'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.ts'], refresh: true }),
        vue(),
        tailwindcss(),
        tabula(),
    ],
})
```

**`tsconfig.json`:**

```json
{
    "compilerOptions": {
        "paths": {
            "@tabula": ["./vendor/resurgencebird/tabulaplus/resources/js/index.ts"],
            "@tabula/*": ["./vendor/resurgencebird/tabulaplus/resources/js/*"]
        }
    },
    "include": [
        "resources/js/**/*.ts",
        "resources/js/**/*.vue",
        "./vendor/resurgencebird/tabulaplus/resources/js/env.d.ts"
    ]
}
```

**`resources/css/app.css`:**

```css
@import "tailwindcss";
@import "../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css";
```

**`resources/js/app.ts`:**

```ts
import { createInertiaApp } from '@inertiajs/vue3'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { TabulaPlugin } from '@tabula'
import { createApp, h } from 'vue'

const queryClient = new QueryClient()

createInertiaApp({
    pages: './Pages',
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(VueQueryPlugin, { queryClient })
            .use(TabulaPlugin)
            .mount(el)
    },
})
```

---

## Quick Start

### 1. Define a Table Class (`app/Tables/OrdersTable.php`)

```php
<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

final class OrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('ordersTable')
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search orders...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable()->monospace(),
            TextColumn::make('customer_name', 'Customer')->sortable()->searchable(),
            BadgeColumn::make('status', 'Status')->sortable()->colors([
                'pending' => 'warning',
                'processing' => 'info',
                'completed' => 'success',
                'cancelled' => 'danger',
            ]),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->currency('USD')->inCents(),
            DateColumn::make('ordered_at', 'Ordered')->sortable()->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'pending' => 'Pending',
                'processing' => 'Processing',
                'completed' => 'Completed',
                'cancelled' => 'Cancelled',
            ]),
        ];
    }
}
```

### 2. Register the Route (`routes/web.php`)

`Route::table()` registers the Inertia page endpoint plus data, export, import, filter-options, row-details, and action endpoints. You can also attach server-side pre-fill state with `TablePrefill`:

```php
use App\Models\Order;
use App\Tables\OrdersTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\Query\TablePrefill;

Route::table('/orders', OrdersTable::class)
    ->name('orders')
    ->withPage('Orders/Index')
    ->prefill(static function (Request $request): TablePrefill {
        $pending = Order::query()
            ->where('status', 'pending')
            ->limit(2)
            ->get();

        return TablePrefill::make()
            ->withTab('pending')
            ->withFilters(['status' => 'pending'])
            ->withSort([['column' => 'amount_cents', 'direction' => 'desc']])
            ->withSelectedRows($pending);
    });
```

### 3. Render in Vue (`resources/js/Pages/Orders/Index.vue`)

```vue
<script setup lang="ts">
import { DataTable, type TableInitialPayload } from '@tabula'

interface OrderCells extends Record<string, unknown> {
    order_number: string
    customer_name: string
    status: string
    amount_cents: number
    ordered_at: string
}

const props = defineProps<{
    ordersTable: TableInitialPayload<OrderCells>
}>()
</script>

<template>
    <DataTable :initial="props.ordersTable" />
</template>
```

---

## Standalone `demo/` Showcase

A complete Laravel 13 + Inertia v3 + Vue 3 showcase application lives in [`demo/`](demo/README.md) and pulls `resurgencebird/tabulaplus` (`dev-master`) directly from Codeberg:

```bash
cd demo
composer setup
composer dev
```

See [`demo/README.md`](demo/README.md) for all 9 live `/demo/*` showcase routes and demo scripts.

---

## Verification Commands

### Package Root

```bash
# Typecheck package TypeScript & Vue files
npm run typecheck

# Run package Vitest suite
npm run test

# Run package PHPUnit suite (when root Composer dev deps are installed)
./vendor/bin/phpunit
```

### Demo Application (`demo/`)

```bash
cd demo

# Validate composer.json
composer validate --no-check-publish --no-check-lock

# Backend tests (PHPUnit) & style (Laravel Pint)
php artisan test
./vendor/bin/pint --test

# Frontend typecheck, unit/component tests, and production bundle
npm run typecheck
npm run test
npm run build
```
