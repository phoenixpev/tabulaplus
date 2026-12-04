# Orders Directory — Laravel 13 + Inertia v3 + Vue 3 + TanStack Table v9 & Query v5

A server-backed **Orders Directory** demo built with Laravel 13, Inertia v3, Vue 3, TypeScript, Tailwind CSS v4, TanStack Table v9 (`@tanstack/vue-table`), and TanStack Query v5 (`@tanstack/vue-query`), backed by SQLite.

## Stack

- **Backend:** PHP `^8.3`, Laravel Framework `^13.17`, Inertia Laravel `^3.0`, SQLite
- **Frontend:** Vue `^3.5`, TypeScript `^6.0`, Inertia Vue 3 `^3.11`, Tailwind CSS `^4.3`
- **Data & Table:** `@tanstack/vue-table` `^9.3`, `@tanstack/vue-query` `^5.108`
- **Tooling & Tests:** Vite `^8.4`, Vitest `^5.1`, Vue Test Utils, `vue-tsc`, PHPUnit `^12.5`, Laravel Pint

## Architecture Overview

1. **Initial SSR / Inertia Render (`GET /`)**
   - `OrderController::index` validates query params via `OrderIndexRequest`, runs `OrderTableQuery::execute()`, and renders `Orders/Index` with `initialData` and `filterOptions`.
   - `useOrdersTable` seeds the exact initial `ordersQueryKey(initialSnapshot.query)` into the TanStack Query cache (`queryClient.setQueryData`) so first paint needs no duplicate client request.

2. **Interactive Updates (`GET /api/orders`)**
   - `useOrdersTable` configures `@tanstack/vue-table` v9 in manual mode (`manualPagination`, `manualSorting`, `manualFiltering`, `enableMultiSort: false`, `enableSortingRemoval: false`).
   - User interactions (debounced `250ms` search, status/category filters, column sorting, pagination, rows-per-page) update `queryState`, sync non-default parameters to the browser URL via `window.history.replaceState`, and trigger `useQuery` against `GET /api/orders` with `placeholderData: keepPreviousData` and `staleTime: 30_000`.

3. **Shared Query & Validation Layer**
   - `OrderIndexRequest` normalizes empty strings, trims `search`, and validates `status`, `category`, `sort`, `direction`, `page`, and `per_page`.
   - `OrderTableQuery` applies case-insensitive `LIKE` search across `order_number`, `customer_name`, and `customer_email`, enum filtering, allowlisted sorting with deterministic `id` tie-breaking, and pagination.

## Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
npm install
```

Run the development servers:

```bash
php artisan serve
npm run dev
```

Or build production assets:

```bash
npm run build
```

## API Reference

### `GET /api/orders`

Query parameters:

| Parameter | Type | Default | Allowed values |
| --- | --- | --- | --- |
| `page` | integer | `1` | `>= 1` |
| `per_page` | integer | `10` | `10`, `25`, `50` |
| `sort` | string | `ordered_at` | `order_number`, `customer_name`, `category`, `status`, `items_count`, `amount_cents`, `ordered_at` |
| `direction` | string | `desc` | `asc`, `desc` |
| `search` | string | `""` | Max 100 chars (matches `order_number`, `customer_name`, `customer_email`) |
| `status` | string | `""` | `pending`, `processing`, `completed`, `cancelled` |
| `category` | string | `""` | `electronics`, `software`, `furniture`, `services` |

Response payload shape:

```json
{
  "data": [
    {
      "id": 1,
      "order_number": "ORD-2026-0001",
      "customer_name": "Alice Mercer",
      "customer_email": "alice.mercer@northwind.io",
      "category": "electronics",
      "status": "pending",
      "items_count": 1,
      "amount_cents": 24500,
      "ordered_at": "2026-12-04T18:00:00+00:00"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 10,
    "total": 60,
    "last_page": 6,
    "from": 1,
    "to": 10
  },
  "query": {
    "page": 1,
    "per_page": 10,
    "sort": "ordered_at",
    "direction": "desc",
    "search": "",
    "status": "",
    "category": ""
  }
}
```

`OrderSeeder` seeds 60 deterministic orders spanning all statuses and categories.

## Verification & Checks

```bash
# Backend tests (PHPUnit)
php artisan test

# PHP code style (Laravel Pint)
./vendor/bin/pint --test

# Frontend typecheck (vue-tsc)
npm run typecheck

# Frontend unit & component tests (Vitest)
npm run test

# Production asset bundle (Vite)
npm run build
```
