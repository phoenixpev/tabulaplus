# Columns & Cell Components

Separating formatting, SQL projection, eager loading, inline validation, and authorization into ad-hoc Vue templates makes table columns impossible to reuse cleanly or secure on the server. Tabula splits each column into a **Column** definition (SQL projection, sort/search metadata, alignment, summary hooks) and a **CellComponent** renderer (display serialization and server-verified inline interactions).

---

## The 13 Column Classes & Structural Helpers

Every subclass inherits from `Tabula\Columns\Column`:

| Class | Specialization & Key Methods |
| --- | --- |
| `Column` | Base column: `attribute()`, `jsonPath()`, `value(Closure)`, `with(relations)`, `withMorph(string $relation, array $morphMap)` *(compiles `MorphTo::morphWith(...)` eager loads)*, `select()`, `sortable()`, `nulls(NullsPosition)`, `coalesce()`, `defaultSort(dir, priority)`, `searchable()`, `description()`, `unit()`, `dynamic()`, `align()` / `alignLeft|Center|Right()`, `toggleable()`, `hiddenByDefault()`, `pinnable()`, `defaultPin(PinPosition)`, `resizable()`, `wrap(WrapMode)`, `width($w, $min, $max)`, `visible()`, `exportable()`, `exportFormat()`, `exportSeparator(string $separator = ', ')`, `exportHierarchy(string $relationPath, string $parentAttr, string $childAttr, string $pathDelimiter = ' > ')` *(auto-eager-loads the 2-level path)*, `exportMultiSelect()`, `exportSlots()`, `exportMatrix()`, `exportChildSheet()` *(see [XLSX Multi-Selection & 1:N Companion Sheets](06-views-drivers-exports-and-imports.md#macro-free-xlsx-multi-selection--1n-companion-sheets-xlsxmultiselectmode))*, `sensitive(bool|string)` & `exportRedaction(RedactionStrategy|Closure)` *(see [Export Governance & DLP](06-views-drivers-exports-and-imports.md#export-governance--data-loss-prevention-dlp))*, `summarize()`, `comparable()`, `cellTone()`, `cellTooltip()`, `highlightWhen()`, `unindexedOk()`, `mobilePrimary()`, `mobileBadge()`, `mobileHidden()`, `priority()` |
| `TextColumn` | `monospace()`, `copyable()`, `emptyText()` |
| `NumberColumn` | `decimals()`, `prefix()`, `suffix()`, `locale()` |
| `MoneyColumn` | `currency('USD')`, `currencyColumn('currency')`, `inCents(true)` |
| `DateColumn` | `format('date' \| 'datetime' \| 'relative' \| ...)`, `timezone()`, `tooltipFormat()`, `highlightWhenPast()`, `highlightWhenFuture()`, `highlightWhenToday()`, `highlightWhenWithinDays()` |
| `BooleanColumn` | `trueLabel()`, `falseLabel()` |
| `BadgeColumn` | `colors(['paid' => 'success'])`, `labels([...])`, `defaultTone('neutral')` |
| `EnumColumn` | `enum(MyEnum::class)` *(auto-attaches `EnumCell` and pulls enum labels/options)* |
| `CountColumn` | `relation('items', ?Closure $constraint)` — compiles `withCount()` subquery alias (`items_count`), sortable |
| `SumColumn` | `relation('items', 'amount_cents', ?Closure $constraint)`, `money(currency, inCents, currencyColumn)` — compiles `withSum()`, sortable |
| `ExistsColumn` | `relation('notes', ?Closure $constraint)` — compiles `withExists()`, sortable |
| `FormulaColumn` | `expression(string)`, `formatNumber()`, `formatMoney()`, `formatText()`, `formatBoolean()`, `formatDate()`, `compileToSql()` — safe zero-`eval` formula column evaluated over visible non-masked columns with opt-in parameterized SQL compilation |
| `AttachmentColumn` | `jsonColumn()`, `relation()`, `spatieMediaLibrary()`, `arrayProvider()`, `disk()`, `directory()`, `maxFiles()`, `maxFileSizeKb()`, `acceptedMimes()`, `allowUpload()`, `allowDelete()`, `allowDownload()`, `allowPreview()`, `allowPublicEmbedPreview()`, `signedUrlTtlSeconds()`, `scanner()`, `blockUnscanned()`, `showThumbnails()` — opt-in document/attachment column (`sortable=false`, `searchable=false`) |

### Computed Columns, JSON Paths & Grouping

- **`ComputedColumn`:** Projects raw SQL with an explicit SQL alias matching the column key (`ComputedColumn::make('net_total', 'Net Total')->selectRaw('(amount_cents - discount_cents) AS net_total')->dependsOn(['amount_cents', 'discount_cents'])->sortable()`).
- **JSON path columns:** `TextColumn::make('priority', 'Priority')->attribute('metadata')->jsonPath('priority_tier')->sortable()->searchable()` compiles portable SQL JSON extraction across SQLite, MySQL/MariaDB, and PostgreSQL (`JsonPathSql`).
- **`ColumnGroup`:** Multi-level column headers inside `columns()`: `ColumnGroup::make('billing', 'Billing', [MoneyColumn::make(...), MoneyColumn::make(...)])->alignRight()`.
- **`ColumnSet`:** Quick column switcher chips on the customizer popover via `$config->columnSets([ColumnSet::make('finance', 'Finance View', ['order_number', 'amount_cents', 'status'])])`.
- **`AutoColumns`:** Rapidly bootstrap columns from database introspection: `AutoColumns::from(Order::class)->except(['notes'])->sortable()->searchable()->override('status', EnumColumn::make('status')->enum(OrderStatus::class))->toArray()`.
- **Wildcard relation attributes:** Attributes containing `.*` (such as `items.*.sku` or `morphLabels.*.pivot.priority`) automatically extract and register their relation eager-load prefix (`ExportValueExtractor::extractWildcardEagerLoad()`) during exports and queries.

---

## Tenant Custom Fields & Safe Formula Columns

Both custom fields and formula columns are **strictly opt-in**: tables that do not register `CustomFieldsPlugin`, `TableConfig::customFields()`, `FormulaColumn`, or `TableConfig::formulaColumns()` incur zero runtime queries and emit identical schema JSON (`capabilities.formula_columns_manage` and `schema.formulas` are omitted), while `<TableFormulaBuilderModal>` is code-split via `defineAsyncComponent()` (`0 KB` base bundle impact when unused).

### Tenant Custom Fields (`CustomFieldsPlugin` & `TableConfig::customFields()`)

Implement `Tabula\Contracts\CustomFieldProvider` or publish the optional migration tag `tabula-custom-fields-migrations` to use `DatabaseCustomFieldProvider`:

```php
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->customFields(
        provider: DatabaseCustomFieldProvider::class,
        configure: static fn (CustomFieldsConfig $cf) => $cf
            ->keyPrefix('cf_')
            ->allowedJsonColumns(['metadata'])
            ->allowedEavRelations(['customFieldValues'])
            ->columnGroup('Custom Attributes')
            ->authorizeEdit(fn (Request $req, Model $row): bool => $req->user()?->can('update', $row) ?? false),
    );
}
```

- **7 field types (`CustomFieldType`):** `text`, `number`, `money` (`currency`, `minorUnits`), `boolean`, `date`, `select`, and `multiselect` automatically map to Tabula columns, cells (`Editable*Cell` / `ToggleCell` / `SelectCell` / `TagListCell`), filters (`CallbackFilter`, `NumberRangeFilter`, `BooleanFilter`, `DateRangeFilter`, `SelectFilter`, `MultiSelectFilter` with driver-aware JSON/EAV array containment), search targets, CSV/XLSX exports, and optional `ImportColumn` mappings.
- **2 storage backends (`CustomFieldStorage`):**
  - `CustomFieldStorage::json('metadata', 'po_number')` routes through `JsonPathSql` for sorting, filtering, searching, inline saves, and imports.
  - `CustomFieldStorage::eav('customFieldValues')` eager-loads the `HasMany`/`MorphMany` relation once per page (O(1) per-row `WeakMap` lookup map — zero N+1), sorts via parameterized correlated subqueries, saves via transactional `updateOrCreate()`, and persists imports after parent row saves.
- **Security & cache isolation:** Static table columns never get overwritten, JSON columns and EAV relations must be allowlisted, DB-supplied `validation_rules` are filtered through `CustomFieldRuleSanitizer` (stripping `exists:*`/`unique:*`/`regex:*`/callable rules unless `trustedRules: true`), fields cap deterministically at `tabula.custom_fields.max_fields_per_table` (`50`), and provider fingerprints feed into `TablePayloadSerializer` (`schema_hash`) and `TableResponseCache`.

### Safe Formula Columns (`FormulaColumn` & `TableConfig::formulaColumns()`)

Declare formulas directly in `columns()` (zero database tables required), or enable tenant/user-created formulas via `TableConfig::formulaColumns()`:

```php
use Tabula\Columns\FormulaColumn;
use Tabula\Formulas\DatabaseFormulaColumnProvider;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Summaries\Sum;

public function columns(): array
{
    return [
        FormulaColumn::make('net_profit', 'Net Profit')
            ->expression('COALESCE(revenue, 0) - COALESCE(cost, 0)')
            ->formatMoney(currency: 'USD')
            ->compileToSql()
            ->sortable()
            ->summarize(Sum::make('total_profit', 'Total Profit')),
    ];
}

public function configure(TableConfig $config): void
{
    $config->formulaColumns(static fn (FormulaColumnsConfig $fc) => $fc
        ->provider(DatabaseFormulaColumnProvider::class)
        ->authorizeManage(fn (Request $req): bool => $req->user()?->hasRole('admin') ?? false)
        ->allowSqlCompilation(true)
        ->excludeColumns(['internal_cost'])
        ->maxColumns(10));
}
```

- **Zero-`eval` AST engine:** `FormulaLexer` + recursive-descent `FormulaParser` + `FormulaEvaluator` evaluate expressions strictly in memory across all `DataSource`s and exports using closed operators (`+`, `-`, `*`, `/`, `%`, `=`, `!=`, `<`, `<=`, `>`, `>=`, `AND`, `OR`, `NOT`, `??`) and 10 allowlisted functions (`IF`, `COALESCE`, `ROUND`, `ABS`, `MIN`, `MAX`, `DAYS_BETWEEN`, `CONCAT`, `LOWER`, `UPPER`). Division/modulo by zero evaluates safely to `null`.
- **Anti-DoS & anti-exfiltration guardrails:** Enforces configurable length (`1024`), AST depth (`12`), node count (`64`), and string length (`4096`) caps (`config/tabula.php`). Visible non-`MaskedTextCell`, non-hidden, non-excluded columns are resolved fail-closed per request (`FormulaReferenceResolver`). Optional `compileToSql()` uses `FormulaSqlCompiler` with bound SQL parameters (`?`) and driver-portable `NULLIF` division.
- **Precognition UI management:** Authorized tables expose `capabilities.formula_columns_manage` and `schema.formulas` (automatically stripped by embed snapshots) and support `validate_formula`, `save_formula_column`, `update_formula_column`, and `delete_formula_column` on `POST {uri}/set`.

---

## All 26 Built-In Cell Components

Assign any `CellComponent` via `$column->component(...)`. Tabula ships **26 PHP classes** in `Tabula\Components\Cells` (mapping to 25 Vue components; `EnumCell` reuses `tabula:badge`):

### Display Cells (17)

- **`TextCell`** (`monospace`, `copyable`, `emptyText`)
- **`TruncatedTextCell`** (`maxLength`, `tooltip`, `expandable`, `showFullTextIn(FullTextDisplay::Hover|Popover|Modal)`, `infoButton(true)`, `modalTitle(...)`)
- **`StackCell`** (`subtitle(string|Closure)`, `subtitleMonospace()`, `truncate()`)
- **`AvatarCell`** (`image(string|Closure)`, `initials(Closure)`, `size('sm'|'md'|'lg')`, `shape('circle'|'rounded')`, `alt()`)
- **`CodeCell`** (`mask(bool|int $visibleTailChars)`, `prefix()`, `suffix()`)
- **`LinkCell`** (`url(string|Closure)`, `inertia()`, `external()`)
- **`NumberCell`** (`decimals`, `prefix`, `suffix`, `locale`)
- **`MoneyCell`** (`currency`, `currencyColumn`, `inCents`) — ISO-4217 aware exponent formatting (`JPY` 0 decimals, `BHD`/`KWD` 3 decimals, `USD`/`EUR` 2 decimals)
- **`ProgressCell`** (`min`, `max`, `showValue`, `asPercentage`, `thresholds([80 => 'success', 40 => 'warning', 0 => 'danger'])`)
- **`DateCell`** (`format`, `timezone`, `tooltipFormat`)
- **`BooleanCell`** (`trueLabel`, `falseLabel`)
- **`BadgeCell`** (`colors`, `labels`, `defaultTone`)
- **`EnumCell`** (`enum(BackedEnum::class)`)
- **`StatusDotCell`** (`colors`, `labels`, `defaultTone`, `pulse(array|Closure)`)
- **`TagListCell`** (`maxVisible`, `separator`, `labelAttribute`, `valueAttribute`, `colors`)
- **`MaskedTextCell`** (`maskUsing(Closure)`, `revealable(authorize: ..., autoHideSeconds: 15, auditEvent: true)`, `revealAuthorizeMany(Closure)`, `exportUnmasked(bool|Closure)`, `breakGlassReveal(Closure|BreakGlassRevealConfig)`) — unrevealed values never leave the server; legacy `revealable()` clicks fire `reveal` on `/set`, whereas opt-in `breakGlassReveal()` suppresses `/set` `reveal` and routes through the break-glass justification, TTL, quota, and audit pipeline (`POST {uri}/reveal`).
- **`ApprovalStatusCell`** (`make(?ApprovalChain $chain)`, `chain()`, `showSlaBadge()`, `showQuorumCount()`, `compact()`) — renders multi-stage approval status, quorum progress, SLA countdown/overdue badge, and external reference link (`tabula:approval-status`; see [Multi-Stage Approvals](05-actions-selection-and-prefill.md#multi-stage-approvals-maker-checker--submission-drivers)).

### Interactive, Editable & Media Cells (9)

- **`EditableTextCell`** (`placeholder`, `multiline`, `nullable`)
- **`EditableNumberCell`** (`min`, `max`, `step`, `nullable`)
- **`EditableMoneyCell`** (`min`, `max`, `allowNegative`, `nullable`) — edits in major currency units and converts server/client via ISO-4217 minor units
- **`EditableDateCell`** (`withTime`, `minDate`, `maxDate`, `nullable`)
- **`ToggleCell`** (`onLabel`, `offLabel`)
- **`CheckboxCell`** (`label`)
- **`SelectCell`** (`options(array|Closure|BackedEnum::class)`, `optionsForRow(Closure $resolver)` *(per-row `rowProps['options']` + per-row `Rule::in()` validation)*, `multiple(bool $multiple = true)`, `maxVisibleTags(?int $max)` *(defaults to `3` when `multiple(true)` unless set explicitly; overflows open `<SelectCellOverflowModal>` with live search when > 6 options or selected items)*, `modalTitle(?string $title)`, `nullable`, `placeholder`)
- **`ActionButtonCell`** (`label`, `icon`, `variant`, `fallbackText`, `hiddenWhen`, `confirm`, `authorize`, `authorizeMany`, `transactional`, `handle`, `undo`)
- **`AttachmentCell`** (`tabula:attachment`) — opt-in multi-file preview strip, slide-over drawer preview (`image`, `pdf`, `video`, `audio`, `text`, card metadata), and drag-and-drop row/cell uploads; supports pluggable `AttachmentProvider` drivers (`JsonColumnAttachmentProvider` with zero migrations, `RelationAttachmentProvider` with `getRelationEagerLoads()`, zero-hard-dependency `SpatieMediaLibraryAttachmentProvider`, and `ArrayAttachmentProvider`) and `AttachmentScanner` drivers (`NullAttachmentScanner`, `ClosureAttachmentScanner`, `ClamAvSocketAttachmentScanner`, `ArrayFakeAttachmentScanner`). Uploads, deletes, and streaming honor `authorizeView()`, `authorizeDownload()`, `authorizeUpload()`, `authorizeDelete()`, `RowLockManager`, `IdempotencyStore`, and `AttachmentColumn::allowConditionalFormatting()` throws `InvalidArgumentException` (`isConditionallyFormattable() === false`). CSV/XLSX exports emit safe comma-separated filenames only (zero server disk paths or signed URLs). See [Attachment Security & Scanning](09-security-datasources-cli-and-testing.md#attachment-security-malware-scanning--signed-proxy-urls).

All `InteractsWithModelAttribute` cells support `rules()`, `messages()` (alias `validationMessages()`), `validationAttributes()`, `authorize()`, `authorizeMany()`, `confirm()`, `saveUsing()`, `transactional()`, and `undo(string $name, Closure $handler)`. Tabula uses plain-English default validation messages and automatically passes the column label as `:attribute` unless overridden.

---

## Inline & Related-Model Editing

When you attach an editable component without `saveUsing()`, Tabula validates inputs on the server, updates the column attribute with optimistic `_version` protection, or—if the column points at a related model—updates the relation only when explicitly permitted:

```php
use App\Models\Order;
use Illuminate\Http\Request;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\FullTextDisplay;

TextColumn::make('contract_terms', 'Terms')
    ->component(
        TruncatedTextCell::make()
            ->maxLength(32)
            ->infoButton(true)
            ->showFullTextIn(FullTextDisplay::Modal)
            ->modalTitle('Contract Terms'),
    ),

TextColumn::make('customer_company', 'Customer Company')
    ->attribute('customer.company')
    ->with(['customer'])
    ->component(
        EditableTextCell::make()
            ->allowRelationSave() // or ->saveRelation('customer', 'company')
            ->authorize(fn (Request $req, Order $order): bool => $req->user()?->can('update', $order) === true)
            ->rules(['required', 'string', 'max:120'])
            ->messages([
                'required' => 'Please enter a customer company.',
                'max' => 'Keep it under :max characters.',
            ])
            ->validationAttributes(['value' => 'Company'])
            ->undo('restore_company', function (array $payload): void {
                // optional undo logic
            }),
    ),
```

Security rule: editable dot-notation columns (`customer.company`)—as well as aggregate/computed columns or `value()` closure columns lacking `saveUsing()`—throw `Tabula\Exceptions\InvalidEditableColumnException` at validation time unless `allowRelationSave()`, an explicit relation-save helper, or `saveUsing()` is explicitly declared. Note that `Column::value()` closures are permitted when both `allowRelationSave()` and an explicit relation target (`saveRelation()`, `saveForeignKey()`, `syncRelation()`, `syncNestedRelation()`, or `saveMorphRelation()`) are configured (`Column::assertValidEditableConfiguration()`). `Column::isSafeRelationMethod()` validates safe `Relation` methods (rejecting attribute mutators, `Model`/`SoftDeletes`/`Concerns\*` methods, static/non-public methods, or methods with required parameters), while `EditableRelationSaver` and `Column::resolveRelatedModel()` enforce runtime safety, optional policy delegation (`update`), and multi-relation persistence:

- **`allowRelationSave()` / `saveRelation(?string $relation = null, ?string $attribute = null)`:** Edits `BelongsTo`, `HasOne`, or `MorphOne` dot-notation targets or explicitly mapped `(relation, attribute)` targets across `Column::value()` display formatting.
- **`createIfMissing(array|Closure $defaults = [])`:** Auto-creates a missing `HasOne` or `MorphOne` record on inline edit with optional static attributes or `fn ($value, Request $request, Model $parent): array`.
- **`saveForeignKey(string $foreignKeyOrRelation, ?string $lookupColumn = null, ?Closure $scope = null)`:** Reassigns `BelongsTo` (or nullable FK columns) by relation lookup column or raw key, optionally scoped to the current tenant via `$scope`.
- **`syncRelation(string $relation, ?string $lookupColumn = null, bool $detach = true, ?Closure $scope = null)`:** Syncs `BelongsToMany` / `MorphToMany` / `MorphedByMany` relations (typically paired with `SelectCell::multiple()`).
- **`syncNestedRelation(string $relationPath, ?string $parentLookup = null, ?string $childLookup = null, string $pathDelimiter = ' > ', bool $detach = true, ?Closure $scope = null, bool $detachChildren = true)`:** Syncs 2-level parent/child relations using `'Parent > Child'` tokens.
- **`saveMorphRelation(string $relation, array $morphMap, string $delimiter = ':', ?string $lookupColumn = null, ?Closure $scope = null)`:** Associates/dissociates `MorphTo` targets using `{alias}:{lookup}` values validated strictly against an explicit `$morphMap`.

---

## The 9-Step Component Interaction Pipeline

Every single-cell interaction (`POST {uri}/set` with `operation: 'component_interaction'`) passes through this fixed order in `TableSetController`:

1. **Table Authorization & Schema Resolution:** Resolves `$table` via `TableRouteRegistry::resolveAuthorizedTable()` (HTTP `403` on failure) and validates contract headers.
2. **Idempotency Lock:** Acquires an atomic `IdempotencyStore` lock when an `Idempotency-Key` header is sent (skipped for `Precognition: true`).
3. **Component & Interaction Lookup:** Resolves the visible column (or `RowComponent` / view-mode action) and named `ComponentInteraction` (`404` if hidden or unknown).
4. **Row Key Decode & Scoped Model Load:** Decodes the `tb1_` HMAC-SIV row key and reloads the model strictly through `$table->query()` (`403`/`404` if tampered or out of tenant scope).
5. **Interaction Authorization & Row Lock Check:** Evaluates `authorize()` / `authorizeMany()` / model policy (`403` **before** `_version` checks so unauthorized callers cannot probe row versions) and checks active presence locks (`RowLockManager`, HTTP `409` with `code: 'row_locked'`).
6. **Optimistic Version Check:** When `$config->getVersionColumn()` is active and `version` is sent, compares `_version`; mismatches return HTTP `409` with `code: 'version_conflict'` and the fresh `row`.
7. **Payload Validation & Precognition Gate:** Runs `ComponentInteraction::validatePayload()`; if `Precognition: true` header is set, returns HTTP `204` (`Precognition-Success: true`) without executing mutations.
8. **Transactional Execution:** Runs `ComponentInteraction::execute()` inside `DB::transaction()` (when `isTransactional() === true`) and marks the fresh-write session flag (`markFreshWriteSession`) to bypass read replicas on the next read.
9. **Events, Undo Token & Wire Response:** Dispatches `TableSensitiveValueRevealed` (for audited `MaskedTextCell` reveals) and `TableComponentInteracted`, issues any short-lived undo token via `UndoTokenStore`, re-serializes `'row'` if refreshed, and returns JSON.

> For multi-cell batch staging (`batch_component_interaction`), authorization runs across **every** targeted row before **any** `_version` check or mutation executes.

---

## Break-Glass PII Unmasking (`MaskedTextCell::breakGlassReveal`)

When plain masked secrets require mandatory operator justification, automatic re-masking timers, step-up authentication, per-user rate limits, and a fail-closed audit trail, configure `->breakGlassReveal(...)` with `Tabula\Security\BreakGlass\BreakGlassRevealConfig`:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Security\BreakGlass\BreakGlassReasonCode;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;

TextColumn::make('ssn', 'Tax / SSN')
    ->component(
        MaskedTextCell::make()
            ->maskUsing(static fn (string $raw): string => '•••-••-'.substr($raw, -4))
            ->breakGlassReveal(
                static fn (BreakGlassRevealConfig $bg): BreakGlassRevealConfig => $bg
                    ->authorize(static fn (Request $request, Order $row): bool => $request->user()?->can('viewPii', $row) === true)
                    ->authorizeMany(static fn (Request $request, Collection $rows): array => $rows->mapWithKeys(
                        static fn (Order $row): array => [$row->getKey() => $request->user()?->can('viewPii', $row) === true]
                    )->all())
                    ->ttlSeconds(30)
                    ->reasonCodes([
                        BreakGlassReasonCode::make('support_ticket', 'Support ticket', requiresNote: true),
                        'fraud_review' => ['label' => 'Fraud review', 'requires_note' => true],
                    ])
                    ->allowCopy(allow: true, auditCopy: true)
                    ->requireRecentAuth(require: true, maxAgeSeconds: 900, reauthUrl: '/confirm-password')
                    ->rateLimit(maxReveals: 20, decaySeconds: 3600, scope: 'user_table')
                    ->blurOnWindowLoseFocus()
                    ->remaskOnPrint(),
            ),
    );
```

- **Double opt-in & fail-closed default:** Enabling `breakGlassReveal()` without an explicit `authorize()`/`authorizeMany()` callback or `$config->usePolicy(...)` with a `revealMaskedValue` Policy/Gate rule fails closed (`false`) at both schema serialization and runtime.
- **Legacy `/set` bypass prevention:** Whenever `breakGlassReveal()` is active on a `MaskedTextCell`, legacy `revealable()` and `copyable()` props are forced `false`, `interactions()` returns `[]`, and `POST {uri}/set` `reveal` rejects requests (`404`).
- **Fluent `BreakGlassRevealConfig` helpers:** `authorize()`, `authorizeMany()`, `policyAbility()` *(default `'revealMaskedValue'`)*, `ttlSeconds()` *(clamped to `1..tabula.security.break_glass.max_ttl_seconds`)*, `reasonRequired()`, `reasonMinLength()`, `reasonMaxLength()`, `reasonCodes()`, `allowCustomNote()`, `allowCopy()`, `auditCopy()`, `requireRecentAuth()`, `stepUpMaxAgeSeconds()`, `reauthUrl()`, `confirmedAtResolver()`, `rateLimit()`, `withoutRateLimit()`, `exemptFromRateLimit()`, `blurOnWindowLoseFocus()`, `remaskOnPrint()`, `auditStore()`, `failClosedOnAuditFailure()`, and `maskDeniedAsNotFound()`.
- **HTTP pipeline, audit stores, quotas & client RAM hygiene:** See [Security: Break-Glass PII Unmasking](09-security-datasources-cli-and-testing.md#break-glass-pii-unmasking-audit-trail--rate-limiting) and [Frontend Architecture & Break-Glass Modal](08-frontend-transports-and-theming.md).

---

## Building Custom Cells (`CustomCell` & `make:table-component`)

Scaffold a PHP component + Vue component (optionally wired for server `invoke()`) in one command:

```bash
php artisan make:table-component QuantityStepper --vue --interactive
```

Define named interactions in PHP and return `ComponentInteractionResult` (`updated($row)`, `refreshTable()`, `none()`, `message()`, `status('success'|'info'|'warning')`, `meta()`, `undoable()`):

```php
use App\Models\Order;
use Illuminate\Http\Request;
use Tabula\Components\CellComponent;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;

final class QuantityStepperCell extends CellComponent
{
    public function component(): string
    {
        return 'app:quantity-stepper';
    }

    public function interactions(): array
    {
        return [
            ComponentInteraction::make('set_quantity')
                ->authorize(fn (Request $req, Order $order): bool => $req->user()?->can('update', $order) === true)
                ->rules(['required', 'integer', 'min:1', 'max:999'])
                ->handle(function (Order $order, array $payload): ComponentInteractionResult {
                    $order->forceFill(['items_count' => (int) $payload['value']])->save();

                    return ComponentInteractionResult::updated($order->fresh())
                        ->message('Quantity updated.');
                }),
        ];
    }
}
```

Register custom Vue cells globally via `TabulaPlugin` (`components: { 'app:quantity-stepper': QuantityStepperCellVue }`) or per `<DataTable :components="..." />`. If you do not want a dedicated subclass, use `CustomCell::for('app:quantity-stepper')->props([...])->interaction(...)`.

---

**Next:** [04 · Filtering, Searching, Sorting & Pagination](04-filtering-searching-sorting-pagination.md) · [Batch Cell Editing & Locks](07-details-view-modes-and-power-ux.md#batch-cell-editing-offline-queue--presence-locks)
