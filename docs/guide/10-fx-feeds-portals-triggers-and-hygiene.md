# FX, Feeds, Partner Portals, Triggers & Hygiene

This guide documents five opt-in business capabilities added alongside the core table lifecycle: multi-currency FX normalization, live read-only data feeds, scoped interactive partner portals, row-trigger automations, and proactive duplicate detection with data-hygiene rules. It closes with an operational quick reference covering migrations, publish tags, CLI commands, and upgrade notes.

> **Other new capabilities live in their canonical guides:**
> - [Multi-Level Row Grouping, `PivotView`, Click-to-Cross-Filter Charts & Spreadsheet UX](07-details-view-modes-and-power-ux.md)
> - [Branded PDF Export Driver (`PdfExportDriver`) & Enterprise Delivery Channels (`slack`, `teams`, `webhook`, `storage_drop`)](06-views-drivers-exports-and-imports.md#branded-pdf-report-export-driver-pdfexportdriver)
> - [External API & Analytical Warehouse `DataSource`s (`HttpApiDataSource`, `WarehouseHttpDataSource`) & `OutboundUrlGuard`](09-security-datasources-cli-and-testing.md#external-api--analytical-warehouse-datasources)

---

## 1. Multi-Currency FX Normalization (`TableConfig::fx()`)

Opt into multi-currency reporting on any table with `MoneyColumn` / `MoneyCell` values via `$config->fx(...)` and a configured `FxRateProvider` (`tabula.fx.driver`, default `'null'`):

```php
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Fx\FxConfig;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->fx(
        FxConfig::make()
            ->reportingCurrency('USD')
            ->allowedCurrencies(['USD', 'EUR', 'GBP', 'JPY'])
            ->allowNative(true)
            ->allowUserToggle(true)
            ->rateMode(FxRateMode::TransactionDate)           // Spot | TransactionDate
            ->dateColumn('ordered_at')                        // Required for TransactionDate
            ->fallbackBehavior(FxFallbackBehavior::OmitUnconvertible) // OmitUnconvertible | KeepNative | Fail
            ->showNativeSubtitle(true)
            ->allowInEmbeds(false),                           // Default false
    );
}
```

### Providers, Caching & Exact Decimal Math

- **Built-in & custom providers (`FxManager`):** Supports `'null'` (`NullFxRateProvider`), `'static'` (`StaticFxRateProvider` accepting flat/nested spot & dated rate maps under `tabula.fx.drivers.static.*`, with optional inverse & triangulation support), class-string providers, or custom extensions via `Tabula::extendFxRateProvider('ecb', fn ($app, $cfg) => new EcbFxRateProvider($cfg))` implementing `Tabula\Contracts\FxRateProvider` (`rate()` and batched `rates()`).
- **Automatic cache decoration (`CacheFxRateProvider`):** Unless `tabula.fx.cache.enabled` is `false`, `FxManager` automatically wraps non-null providers in `CacheFxRateProvider` (`ttl_seconds: 3600`, `stale_while_error: true`, `stale_ttl_seconds: 86400`, optional `vary_by_tenant: false` resolving through `Tabula::resolveTenantUsing()`). When an upstream provider throws, stale quotes are returned marked stale (`isStale = true`) rather than breaking table reads.
- **Exact decimal arithmetic (`FxDecimalMath` & `Iso4217`):** Uses `ext-bcmath` (listed in `composer.json` `suggest`) when loaded and falls back to an exact pure-PHP arbitrary-precision decimal engine producing identical half-up (away-from-zero) rounded results. Minor-unit conversions read ISO-4217 exponents from `Tabula\Support\Iso4217::exponent()`, including zero-decimal currencies such as `JPY`, `KRW`, `VND`, and **`UYI: 0`**, 3-decimal currencies (`BHD`, `IQD`, `JOD`, `KWD`, `LYD`, `OMR`, `TND`), and 4-decimal currencies (`CLF`, `UYW`), defaulting to `2`.

### `Spot` vs `TransactionDate` & SQL/Chunked Thresholds

| Mode (`FxRateMode`) | Rate Lookup Granularity | Execution Path & Limits |
| --- | --- | --- |
| `FxRateMode::Spot` | One quote per distinct source currency (`tabula.fx.max_distinct_currencies`, default `200`) | Compiles converted SQL `CASE` expressions directly into summaries, group subtotals, charts, and pivots |
| `FxRateMode::TransactionDate` | One quote per `(currency, date)` pair using `dateColumn()` (`tabula.fx.max_distinct_rate_pairs`, default `500`) | Compiles SQL `CASE` up to `tabula.fx.sql_case_pair_threshold` (**`100`** pairs). Above **`100`** pairs (up to **`500`** distinct pairs), automatically falls back to bounded chunked PHP accumulation (`FxSqlCompiler::accumulateChunked()`, `1000`-row chunks) capped at `tabula.fx.max_in_memory_rows` (**`50,000`** rows) |

> [!NOTE]
> **`schema.fx.active_currency` & `schema_hash`:** `TablePayloadSerializer::buildSchema()` embeds `schema.fx.active_currency` directly inside `$schema` before computing `schema_hash = sha256(json_encode($schema))`, and keys its per-request schema cache by the active currency. Switching currencies via `?currency=EUR` or `<TableCurrencyControl>` therefore rotates `schema_hash` on that response — custom API consumers should treat the updated `schema_hash` as expected rather than an unexpected schema mismatch.

- **Testing (`Tabula::fakeFx()`):** Stub deterministic rates in PHPUnit without touching cache or external APIs:

```php
use Tabula\Tabula;

Tabula::fakeFx(['EUR:USD' => '1.10', 'GBP:USD' => '1.25'], baseCurrency: 'USD');
// ... run table assertions ...
Tabula::clearFakeFx();
```

---

## 2. Live Read-Only Data Feeds (`TableConfig::feeds()`)

Expose revocable, expiring `.ics`, `.csv`, and `.json` subscription URLs for calendar apps (Google Calendar, Apple Calendar, Outlook) and BI tools via `$config->feeds(...)`:

```php
use Illuminate\Http\Request;
use Tabula\Feeds\FeedConfig;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->feeds(
        FeedConfig::make(['ics', 'csv', 'json'])
            ->defaultTtlDays(90)
            ->maxTtlDays(365)
            ->maxRows(1000)                 // Clamped to tabula.feeds.hard_max_rows (5000)
            ->maxFeedsPerUser(10)
            ->cacheTtlSeconds(300)
            ->allowedColumns(['order_number', 'status', 'due_at', 'amount_cents'])
            ->calendar(
                startColumn: 'due_at',
                titleColumn: 'order_number',
                allDay: true,
            )                               // Or omit to auto-discover from CalendarView / GanttView (calendarFromViews: true)
            ->authorizeCreate(fn (Request $req) => $req->user()?->can('export', Order::class) ?? false),
    );
}
```

- **Stateless tokens & endpoints:** Authenticated users manage subscriptions via `GET/POST {uri}/feeds` and `DELETE {uri}/feeds/{feedId}` (`TableFeedController`, `<TableExportModal>` Feeds tab, `useTableFeeds`). Creation returns a raw `tb_fd_` token (48 hex chars) and `feed_url` (plus `webcal_url` for `.ics`) **once**, persisting only its SHA-256 `token_hash` and 14-char `token_prefix`. Public reads hit `GET {uri}/feeds/{feedToken}.{format}` (`.ics`, `.csv`, or `.json`, with optional `?shape=flat` for flat JSON rows), stripping session/auth/CSRF middleware listed in `tabula.feeds.excluded_middleware`.
- **Canonical `ETag` & `HTTP 304`:** `FeedService` hashes canonical output — stripping volatile `DTSTAMP:` lines in `.ics` and `generated_at` in `.json` — to emit weak ETags (`W/"..."`), validates RFC 9110 `If-None-Match` headers, and responds with `304 Not Modified` when data is unchanged while still recording access stats and dispatching `TableFeedAccessed`.
- **DLP, redaction & owner deactivation:** Feeds freeze the creator's validated filters/search/sort/tab state, automatically strip `MaskedTextCell` and sensitive columns (unless governed by a non-`allow`/non-`omit` `ExportRedactionProfile`), enforce `tabula.automations.owner_active_resolver` on every fetch (`403 feed_owner_inactive` if deactivated), return `410` (`feed_revoked` / `feed_expired`) after revocation or expiry, and send `X-Content-Type-Options: nosniff`, `X-Robots-Tag: noindex, nofollow`, and `Referrer-Policy: no-referrer`.
- **Store drivers (`FeedTokenManager`):** Defaults to `'cache'` (`TABULA_FEEDS_DRIVER=cache`, zero migrations). Also supports `'database'`, `'array'` (`Tabula::fakeFeeds()`), `'null'`, and custom drivers via `Tabula::extendFeedTokenStore()`. For durable production persistence, switch to `TABULA_FEEDS_DRIVER=database` and publish `tabula-feeds-migrations` (`create_tabula_data_feeds_table.php.stub` → `tabula_data_feeds`).

---

## 3. Scoped Interactive Partner Portals (`TableConfig::partnerPortal()`)

Partner portals let external vendors, suppliers, or clients view and update a strictly scoped slice of a table — with inline editing, permitted actions, comments, attachments, and exports — without creating host user accounts.

> **Strict separation from read-only `publicEmbed()`:** `TableConfig::publicEmbed()` stays strictly read-only. Partner portals use separate `/portal/{portalToken}/*` routes (`TablePortalController`), dedicated `PartnerPortalGuard` authentication, and `TablePortalShell`. On every portal request, `PartnerPortalGuard` clears the host user resolver (`$request->setUserResolver(static fn () => null)`) immediately so a logged-in host session can never bleed into portal authorization, actor IDs, or row keys.

```php
use App\Tables\PurchaseOrdersTable;
use Illuminate\Support\Facades\Route;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\TableConfig;

// 1. Declare the table's maximum permission ceiling
public function configure(TableConfig $config): void
{
    $config->partnerPortal(
        PartnerPortalConfig::make()
            ->scopeColumn('vendor_id')
            ->allowedColumns(['po_number', 'item_name', 'status', 'eta_date'])
            ->allowedEditableColumns(['eta_date']) // Intersected with allowedColumns()
            ->allowedActions(['confirm_shipment'])
            ->allowBulkActions(false)
            ->allowAttachments(view: true, upload: true, delete: false)
            ->allowComments(view: true, create: true)
            ->allowExports(true, ['csv'])
            ->requireOtpByDefault(false) // Default false; set true or use forceOtp(true) to mandate email OTP
            ->defaultTtlDays(14)
            ->sessionTtlMinutes(60)
            ->exposeScopeSummaryUsing(fn (array $scope) => "Vendor #{$scope['vendor_id']}"),
    );
}

// 2. Optionally attach an Inertia portal shell page on Route::table()
Route::table('/purchase-orders', PurchaseOrdersTable::class)
    ->middleware(['auth'])
    ->withPage('PurchaseOrders/Index')
    ->withPortalPage('Portals/PurchaseOrdersPortal'); // Renders <TablePortalShell>

// 3. Mint a revocable grant (each grant can only narrow — never exceed — the config ceiling)
['grant' => $grant, 'url' => $portalUrl] = PurchaseOrdersTable::createPartnerPortal(
    scopeValues: ['vendor_id' => $vendor->id],
    label: 'Acme Logistics Q2 POs',
    recipientEmail: 'ops@acmelogistics.example',
    allowedEditableColumns: ['eta_date'],
    requireOtp: true,
    ttlDays: 14,
);
```

### Authentication, CSRF, `GET`/`HEAD` & Mutation Ceilings

- **Grant management authorization (`PolicyResolver::authorizePartnerPortalManage()`):** Host management routes (`GET/POST {uri}/portals`, `DELETE {uri}/portals/{portalId}` via `TablePortalAdminController`) are always blocked inside portal requests, check `PartnerPortalConfig::authorizeManage()`, and when `$config->usePolicy()` is enabled check the `'managePartnerPortals'` Policy/Gate ability (falling back to schema-level `'update'`).
- **Sessions, OTP & `X-Tabula-Portal-Csrf`:** Grants use opaque `tb_pt_*` tokens (stored as SHA-256 `token_hash`). When OTP is required (`requireOtpByDefault(true)`, `forceOtp(true)`, or per-grant `require_otp: true`), visitors request a 6-digit HMAC-hashed code (`POST .../otp/request`, default `tabula.partner_portals.otp_mail_class` or custom `Tabula::sendPortalOtpUsing(...)`) and verify it (`POST .../otp/verify`) before a session is issued. Active sessions store a `tb_ps_*` HttpOnly cookie (`tabula_portal_session`, SHA-256 hashed server-side). Every non-`GET`/`HEAD`/`OPTIONS` portal request must include `X-Tabula-Portal-Csrf`, an HMAC token bound to `(sessionId, grantId, sessionTokenHash)` — verified by `PartnerPortalGuard` and sent automatically by `createDefaultHttpClient({ portalCsrfToken })` instead of host `X-XSRF-TOKEN` cookies.
- **`GET` vs `HEAD` semantics:** A `HEAD` request to `{uri}/portal/{portalToken}` returns `200` with security headers without issuing a session cookie or incrementing `use_count` (`max_uses`), preventing link-preview scanners from consuming single-use grants. `GET` on a non-OTP grant issues the session and consumes a use.
- **Hardened mutation bounds:**
  - `select_all_matching` is always rejected (`403 portal_action_forbidden`).
  - Allowed bulk actions (`allowBulkActions(true)`) execute **synchronously only** (never dispatching `RunBulkActionJob`), with every explicit `tb1_` row key verified against the grant's scope before running.
  - `MergeRecordsAction`, `ArtisanAction`, `undo`, and `ai_action_token` are permanently blocked inside portals.
- **Store drivers (`PartnerPortalManager`):** Defaults to `'cache'` (`TABULA_PARTNER_PORTALS_DRIVER=cache`, zero migrations). Supports `'database'`, `'array'` (`Tabula::fakePartnerPortals()`), `'null'`, and custom drivers via `Tabula::extendPartnerPortalStore()`. For durable production storage, set `TABULA_PARTNER_PORTALS_DRIVER=database` and publish `tabula-partner-portals-migrations` (`create_tabula_partner_portals_table.php.stub` → `tabula_partner_portals` and `tabula_partner_portal_sessions`).

---

## 4. Row-Trigger Automations (`AbstractTable::rowTriggers()`)

Declare code-defined post-commit mutation triggers and scheduled SLA-elapsed sweeps on Eloquent tables by overriding `AbstractTable::rowTriggers(): ?RowTriggerConfig`:

```php
use Tabula\Automations\RowTriggers\RowTrigger;
use Tabula\Automations\RowTriggers\RowTriggerAction;
use Tabula\Automations\RowTriggers\RowTriggerConfig;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RowTriggerEvent;

public function rowTriggers(): ?RowTriggerConfig
{
    return RowTriggerConfig::make()
        ->executionMode(ExecutionMode::Queued) // Queued (default) | Sync
        ->maxDepth(3)                          // Clamped to tabula.row_triggers.hard_max_depth (5)
        ->defaultCooldownMinutes(30)
        ->triggers([
            RowTrigger::make('escalate_high_value', 'Escalate High-Value Orders')
                ->on([RowTriggerEvent::Created, RowTriggerEvent::FieldChanged])
                ->watchColumns(['amount_cents', 'status'])
                ->when(['logic' => 'and', 'conditions' => [
                    ['column' => 'amount_cents', 'operator' => 'gte', 'value' => 100000],
                    ['column' => 'status', 'operator' => 'eq', 'value' => 'pending'],
                ]])
                ->deduplicateOncePerTransition(true)
                ->actions([
                    RowTriggerAction::assignColumn('priority', 'urgent'),
                    RowTriggerAction::escalateApproval('high_value_approval', 'Auto-escalated above $1,000'),
                    RowTriggerAction::deliver('slack', ['finance_ops'], title: 'High-value order pending'),
                ]),

            RowTrigger::make('overdue_sla', 'Unassigned > 4h SLA')
                ->on(RowTriggerEvent::SlaElapsed)
                ->olderThanHours(4, timestampColumn: 'created_at')
                ->queryScope(fn ($query) => $query->where('status', 'pending'))
                ->maxScanRows(1000)            // Clamped to tabula.row_triggers.sla_hard_max_scan_rows (5000)
                ->cooldownMinutes(240)
                ->actions([
                    RowTriggerAction::runAction('flag_overdue'),
                    RowTriggerAction::deliver('teams', ['ops_channel'], title: 'SLA breached'),
                ]),
        ]);
}
```

### Execution, Dry-Run & Safety Rails

- **Events & actions:** `RowTriggerEvent` supports `Created`, `Updated`, `FieldChanged`, and `SlaElapsed` (import writes are skipped unless `fireOnImport(true)` is set). `RowTriggerAction` supports `assignColumn($column, $value)`, `runAction($actionKey, $input)`, `escalateApproval($chainKey, $note)`, and `deliver($channel, $recipients, $title, $message)` across `mail`, `notification`, and any enabled [`RowTriggerDeliveryChannel`](06-views-drivers-exports-and-imports.md#first-party-enterprise-delivery-channels-slack-teams-webhook-storage_drop) (`slack`, `teams`, `webhook`, `storage_drop`).
- **Post-commit dispatch & `test_row_trigger` dry-run:** Mutation triggers register inside `DB::afterCommit()` via `RowTriggerEngine` so rolled-back transactions never fire automations. Test a trigger against any row without side effects via `POST {uri}/set` (`operation: 'test_row_trigger'`, gated by `PolicyResolver::authorizeRowTriggers()` and throttled by `tabula.automations.test_throttle_per_minute`, default `5`).
- **Recursion & cycle guard (`RowTriggerRecursionGuard`):** Octane-safe (`WeakMap<Request, ...>`, flushed automatically on `RequestTerminated`), caps trigger chain depth at `maxDepth` (default `3`, hard cap `5`) and tracks visited `(tableClass, rowId, triggerKey)` chains across both sync and queued `ExecuteRowTriggerJob` executions.
- **Atomic cooldown deduplication:** When `cooldownMinutes()` or `deduplicateOncePerTransition()` is active, `RowTriggerEngine` computes a `dedup_hash`, acquires a distributed `Cache::lock` (`tabula:row_triggers:dedup_lock:...`), and skips duplicate runs (`outcome = 'skipped_cooldown'`) atomically across concurrent workers.
- **Circuit-breaker auto-pause:** Tracks consecutive failures per trigger and tenant; reaching `tabula.row_triggers.max_consecutive_failures` (default `5`) pauses the trigger, dispatches `RowTriggerAutoPaused`, and logs subsequent evaluations as `skipped_paused`.
- **`ExecuteRowTriggerJob::$before` redaction:** Before serializing `$before` onto queued `ExecuteRowTriggerJob` payloads, `RowTriggerEngine` strips sensitive, `MaskedTextCell`, hidden, and default-excluded attributes; `ExecuteRowTriggerJob::__debugInfo()` also masks `$before` as `'[REDACTED]'` in logs and crash dumps.
- **Multi-tenant SLA sweeps (`tabula:run-triggers`):** Schedule `php artisan tabula:run-triggers` (`--table=`, `--trigger=`, `--tenant=`, `--dry-run`, `--force`, `--sync`, `--now=`) every minute. The command acquires per-table/per-tenant minute-bucket overlap locks (`--force` bypasses) and iterates tenants from `tabula.queue.tenant_list_resolver`, invoking `tabula.queue.tenancy_initializer` before and `tabula.queue.tenancy_finalizer` in `finally`.
- **Store drivers (`RowTriggerManager`):** Defaults to `'cache'` (`TABULA_ROW_TRIGGERS_STORE=cache`). Supports `'database'`, `'array'` (`Tabula::fakeRowTriggers()`), `'null'`, and custom stores via `Tabula::extendRowTriggerStore()`. For durable run history and circuit-breaker state in production, set `TABULA_ROW_TRIGGERS_STORE=database` and publish `tabula-triggers-migrations` (`create_tabula_trigger_runs_table.php.stub` → `tabula_trigger_runs`).

---

## 5. Proactive Duplicate Detection & Data-Hygiene Rules

Surface record quality issues and potential duplicate clusters directly inside `<DataTable>` (`<TableHygieneDrawer>` and `<TableDuplicateClustersPanel>`) by overriding `AbstractTable::dataHygiene()` and/or `AbstractTable::duplicateDetection()`:

```php
use Tabula\Enums\DuplicateBlockingStrategy;
use Tabula\Enums\DuplicateNormalizer;
use Tabula\Enums\FuzzyAlgorithm;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DataHygieneConfig;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Hygiene\DuplicateMatchRule;
use Tabula\Hygiene\HygieneRule;

public function dataHygiene(): ?DataHygieneConfig
{
    return DataHygieneConfig::make()
        ->showRowBadges(true)
        ->maxScanRows(2000) // Clamped to tabula.hygiene.hard_max_scan_rows (10000)
        ->rules([
            HygieneRule::missingRequired('missing_email', 'email')->fixInlineEdit('email'),
            HygieneRule::staleStatus('stale_draft', 'status', ['draft'], olderThanHours: 72)->fixAction('archive'),
            HygieneRule::invalidFormat('bad_phone', 'phone', 'e164_phone')->severity(HygieneSeverity::Warning),
            HygieneRule::outlierRange('negative_amount', 'amount_cents', min: 0),
            HygieneRule::brokenRelation('orphan_customer', 'customer_id', 'customer'),
            HygieneRule::custom('weekend_rush', fn ($row) => $row->is_rush && $row->amount_cents < 500 ? 'Low-value rush order' : false),
        ]);
}

public function duplicateDetection(): ?DuplicateDetectionConfig
{
    return DuplicateDetectionConfig::make()
        ->minScore(0.85)
        ->maxClusters(50)
        ->maxClusterSize(6) // Bounded [2, MergeRecordsAction::MAX_ALLOWED_ROWS (6)]
        ->previewColumns(['company_name', 'email', 'phone'])
        ->mergeAction('merge_customers') // Opens MergeRecordsAction modal for the cluster
        ->rules([
            DuplicateMatchRule::exact('same_email', 'email', DuplicateNormalizer::EmailCanonical, weight: 1.0),
            DuplicateMatchRule::fuzzy(
                key: 'similar_company',
                column: 'company_name',
                algorithm: FuzzyAlgorithm::JaroWinkler,        // JaroWinkler | DiceBigram | Trigram
                threshold: 0.88,
                blocking: DuplicateBlockingStrategy::Prefix3,  // Prefix3 | FirstToken | Soundex | EmailDomain | PhoneLast4 | TrigramIndex
                weight: 0.85,
            ),
        ]);
}
```

### Algorithms, Privacy & Isolation

- **Built-in hygiene rules (`HygieneRule` & `HygieneScanner`):** Supports all 6 `HygieneRuleType` variants (`missingRequired`, `staleStatus`, `invalidFormat`, `outlierRange`, `brokenRelation`, `custom`). `invalidFormat()` ships 7 built-in formats (`email`, `url`, `e164_phone`, `uuid`, `iso_date`, `iso_currency`, `postal_code`) plus ReDoS-checked custom PCRE regex (`<= 256` chars, rejecting nested repeating quantifiers). `brokenRelation()` evaluates in `O(1)` batched queries with zero N+1 overhead. Page-row badges (`evaluatePageRows()`) run strictly on the visible page without full-table scans.
- **`O(N·W)` blocking + `O(E)` cluster assembly (`DuplicateDetector` & `StringSimilarity`):** Pure-PHP `StringSimilarity` normalizes values (`Raw`, `LowerTrim`, `Alphanumeric`, `EmailCanonical`, `PhoneDigits`, `Domain`) and scores pairs without external packages. Exact rules bucket rows in linear time; fuzzy rules group candidates using blocking keys and a bounded Sorted Neighborhood window (`max_block_size: 50`, `sorted_neighborhood_window: 20`) for `O(N·W)` comparisons inside `TableGuardrails::runWithTimeout()` (`max_execution_ms: 3000`). Matching edges assemble into connected components in `O(E)` via union-find and split oversized components into chunks strictly within `[2, maxClusterSize]` with zero orphan singletons.
- **Zero-leak sensitive protection & row-level count isolation:**
  - `DuplicateDetector` permanently rejects fuzzy rules targeting `MaskedTextCell` columns (`InvalidArgumentException`) and rejects exact rules on `MaskedTextCell` columns unless explicitly opted in with `allowHashedMasked: true` (matching hashes without exposing plaintext). `HygieneScanner::resolveSensitiveTargets()` blocks sensitive/masked/derived-formula columns from leaking raw values into issue messages or cluster previews.
  - When row-level authorization (`usePolicy()` / `authorizeMany()`) is enabled on the table, `TableHygieneController` filters stored issues and clusters against live authorized rows and recomputes summary counts from visible items only, preventing unauthorized records from leaking via counts.
- **CLI & store drivers (`HygieneManager`):** Trigger scans via `POST {uri}/hygiene/scan` (auto sync `<= 1000` rows or queued `ScanTableHygieneJob`) or `php artisan tabula:scan-hygiene` (`--table=`, `--tenant=`, `--scope=all|issues|duplicates`, `--sync`). Defaults to `'cache'` (`TABULA_HYGIENE_STORE=cache`). Supports `'database'`, `'array'` (`Tabula::fakeHygiene()`), `'null'`, and custom stores via `Tabula::extendHygieneStore()`. For durable production persistence, set `TABULA_HYGIENE_STORE=database` and publish `tabula-hygiene-migrations` (`create_tabula_hygiene_issues_table.php.stub` + `create_tabula_duplicate_clusters_table.php.stub` → `tabula_hygiene_issues`, `tabula_duplicate_clusters`).

---

## Operational Quick Reference & Upgrade Notes

### New Optional Migrations (5 Stubs / 6 Tables) & Publish Tags (4)

| Feature | Publish Tag | Migration Stub(s) | Table(s) | Config Switch for Database Store |
| --- | --- | --- | --- | --- |
| Live Data Feeds | `tabula-feeds-migrations` | `create_tabula_data_feeds_table.php.stub` | `tabula_data_feeds` | `TABULA_FEEDS_DRIVER=database` (`tabula.feeds.driver`) |
| Partner Portals | `tabula-partner-portals-migrations` | `create_tabula_partner_portals_table.php.stub` | `tabula_partner_portals`, `tabula_partner_portal_sessions` | `TABULA_PARTNER_PORTALS_DRIVER=database` (`tabula.partner_portals.driver`) |
| Row Triggers | `tabula-triggers-migrations` | `create_tabula_trigger_runs_table.php.stub` | `tabula_trigger_runs` | `TABULA_ROW_TRIGGERS_STORE=database` (`tabula.row_triggers.store`) |
| Data Hygiene & Duplicates | `tabula-hygiene-migrations` | `create_tabula_hygiene_issues_table.php.stub`, `create_tabula_duplicate_clusters_table.php.stub` | `tabula_hygiene_issues`, `tabula_duplicate_clusters` | `TABULA_HYGIENE_STORE=database` (`tabula.hygiene.store`) |

```bash
php artisan vendor:publish --tag=tabula-feeds-migrations
php artisan vendor:publish --tag=tabula-partner-portals-migrations
php artisan vendor:publish --tag=tabula-triggers-migrations
php artisan vendor:publish --tag=tabula-hygiene-migrations
php artisan migrate
```

> [!WARNING]
> **Default `'cache'` store persistence warning:** Live feeds, partner portals, row triggers, and data hygiene default to `'cache'` stores so you can evaluate them with zero migrations. Cache stores are volatile: Redis eviction policies (`allkeys-lru`), `php artisan cache:clear`, or non-shared file/array caches across load-balanced nodes will silently drop active feed tokens, partner portal grants/sessions, trigger circuit-breaker/cooldown state, and scan results. In production, switch these stores to `'database'` and publish the migrations above.

### New Artisan Commands (19 Total) & `tabula:prune --dry-run`

Tabula now registers **19 Artisan commands** (full table in [09 · Artisan CLI Reference](09-security-datasources-cli-and-testing.md#artisan-cli-reference)), including two new automation commands:

| Command | Purpose |
| --- | --- |
| `php artisan tabula:run-triggers` | Evaluates `RowTriggerEvent::SlaElapsed` triggers (`--table=`, `--trigger=`, `--tenant=`, `--dry-run`, `--force`, `--sync`, `--now=`) |
| `php artisan tabula:scan-hygiene` | Scans tables for data-hygiene issues and duplicate clusters (`--table=`, `--tenant=`, `--scope=all\|issues\|duplicates`, `--sync`) |

- **`tabula:prune --dry-run` on cache-backed stores:** `--dry-run` counts expired/aged rows across database tables for feeds, partner portals, row-trigger runs, and hygiene records (skipping legacy prune targets in dry-run mode). When feeds or partner portals use a non-database store such as `'cache'`, `--dry-run` skips counting those cache entries, prints a warning naming the skipped store(s), and reports database-table counts only.

### Upgrade & Deployment Notes

- **`tabula.security.strict_batch_cell_editing_gate` (default `false`):** Set `TABULA_STRICT_BATCH_CELL_EDITING_GATE=true` in new deployments to require every table accepting `batch_component_interaction` to explicitly call `$config->allowBatchCellEditing(true)` or `$config->allowSpreadsheetEditing(true)`. The default remains `false` for backwards compatibility with existing tables that accept batch edits without setting the flag (see [07 · Batch Cell Editing](07-details-view-modes-and-power-ux.md#batch-cell-editing-allowbatchcellediting)).
- **Unified multi-tenancy (`Tabula::resolveTenantUsing()`):** Register one tenant callback in `AppServiceProvider::boot()` via `Tabula::resolveTenantUsing(fn (?Request $req) => $req?->user()?->current_team_id)` (or an invokable class-string). `FxManager` (when `tabula.fx.cache.vary_by_tenant = true`), `FeedTokenManager`, `PartnerPortalManager`, `RowTriggerManager`, `HygieneManager`, `AiTokenBudgetEnforcer`, and `OwnerAuthorizationGuard` all fall back to this unified resolver automatically unless a feature's `drivers.database.scope_resolver` overrides it. For scheduled CLI sweeps (`tabula:run-triggers`, `tabula:scan-hygiene`), also configure `tabula.queue.tenant_list_resolver`, `tabula.queue.tenancy_initializer`, and `tabula.queue.tenancy_finalizer`.
- **Branded PDF rolling deploys & frozen snapshots:** `GenerateTableExportJob` adds `$pdfPaper` and `$pdfOrientation` as trailing nullable constructor parameters for zero-downtime rolling deploys, and `tabula.exports.drivers.pdf.driver` now defaults to `PdfExportDriver::class` (causing `FrozenSnapshotExporter` to render real PDFs via `pure_php` instead of `html_print` unless `tabula.exports.drivers.pdf.driver` is set to `null`; see [06 · Branded PDF Report Export Driver](06-views-drivers-exports-and-imports.md#branded-pdf-report-export-driver-pdfexportdriver)).
- **Demo application (`demo/`):** `demo/composer.json` pins `resurgencebird/tabulaplus: ^0.1.0` from GitHub VCS, so interactive demo pages for these 9 features are deferred until the next tagged package release.

---

**Back to:** [Documentation Home](../README.md) · [Root README](../../README.md)
