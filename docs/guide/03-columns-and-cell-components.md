# Columns & Cell Components

Separating formatting, SQL projection, eager loading, inline validation, and authorization into ad-hoc Vue templates makes table columns impossible to reuse cleanly or secure on the server. Tabula splits each column into a **Column** definition (SQL projection, sort/search metadata, alignment, summary hooks) and a **CellComponent** renderer (display serialization and server-verified inline interactions).

---

## The 11 Column Classes & Structural Helpers

Every subclass inherits from `Tabula\Columns\Column`:

| Class | Specialization & Key Methods |
| --- | --- |
| `Column` | Base column: `attribute()`, `jsonPath()`, `value(Closure)`, `with(relations)`, `withMorph(string $relation, array $morphMap)` *(compiles `MorphTo::morphWith(...)` eager loads)*, `select()`, `sortable()`, `nulls(NullsPosition)`, `coalesce()`, `defaultSort(dir, priority)`, `searchable()`, `description()`, `unit()`, `dynamic()`, `align()` / `alignLeft|Center|Right()`, `toggleable()`, `hiddenByDefault()`, `pinnable()`, `defaultPin(PinPosition)`, `resizable()`, `wrap(WrapMode)`, `width($w, $min, $max)`, `visible()`, `exportable()`, `exportFormat()`, `exportSeparator(string $separator = ', ')`, `exportHierarchy(string $relationPath, string $parentAttr, string $childAttr, string $pathDelimiter = ' > ')` *(auto-eager-loads the 2-level path)*, `exportMultiSelect()`, `exportSlots()`, `exportMatrix()`, `exportChildSheet()` *(see [XLSX Multi-Selection & 1:N Companion Sheets](06-views-drivers-exports-and-imports.md#macro-free-xlsx-multi-selection--1n-companion-sheets-xlsxmultiselectmode))*, `sensitive(bool|string)` & `exportRedaction(RedactionStrategy|Closure)` *(see [Export Governance & DLP](06-views-drivers-exports-and-imports.md#export-governance--data-loss-prevention-dlp))*, `summarize()`, `cellTone()`, `cellTooltip()`, `highlightWhen()`, `unindexedOk()`, `mobilePrimary()`, `mobileBadge()`, `mobileHidden()`, `priority()` |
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

### Computed Columns, JSON Paths & Grouping

- **`ComputedColumn`:** Projects raw SQL with an explicit SQL alias matching the column key (`ComputedColumn::make('net_total', 'Net Total')->selectRaw('(amount_cents - discount_cents) AS net_total')->dependsOn(['amount_cents', 'discount_cents'])->sortable()`).
- **JSON path columns:** `TextColumn::make('priority', 'Priority')->attribute('metadata')->jsonPath('priority_tier')->sortable()->searchable()` compiles portable SQL JSON extraction across SQLite, MySQL/MariaDB, and PostgreSQL (`JsonPathSql`).
- **`ColumnGroup`:** Multi-level column headers inside `columns()`: `ColumnGroup::make('billing', 'Billing', [MoneyColumn::make(...), MoneyColumn::make(...)])->alignRight()`.
- **`ColumnSet`:** Quick column switcher chips on the customizer popover via `$config->columnSets([ColumnSet::make('finance', 'Finance View', ['order_number', 'amount_cents', 'status'])])`.
- **`AutoColumns`:** Rapidly bootstrap columns from database introspection: `AutoColumns::from(Order::class)->except(['notes'])->sortable()->searchable()->override('status', EnumColumn::make('status')->enum(OrderStatus::class))->toArray()`.
- **Wildcard relation attributes:** Attributes containing `.*` (such as `items.*.sku` or `morphLabels.*.pivot.priority`) automatically extract and register their relation eager-load prefix (`ExportValueExtractor::extractWildcardEagerLoad()`) during exports and queries.

---

## All 24 Built-In Cell Components

Assign any `CellComponent` via `$column->component(...)`. Tabula ships **24 PHP classes** in `Tabula\Components\Cells` (mapping to 23 Vue components; `EnumCell` reuses `tabula:badge`):

### Display Cells (16)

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
- **`MaskedTextCell`** (`maskUsing(Closure)`, `revealable(authorize: ..., autoHideSeconds: 15, auditEvent: true)`, `revealAuthorizeMany(Closure)`, `exportUnmasked(bool|Closure)`) — unrevealed values never leave the server; authorized clicks fire `reveal` on `/set` and optionally dispatch `TableSensitiveValueRevealed`.

### Interactive & Editable Cells (8)

- **`EditableTextCell`** (`placeholder`, `multiline`, `nullable`)
- **`EditableNumberCell`** (`min`, `max`, `step`, `nullable`)
- **`EditableMoneyCell`** (`min`, `max`, `allowNegative`, `nullable`) — edits in major currency units and converts server/client via ISO-4217 minor units
- **`EditableDateCell`** (`withTime`, `minDate`, `maxDate`, `nullable`)
- **`ToggleCell`** (`onLabel`, `offLabel`)
- **`CheckboxCell`** (`label`)
- **`SelectCell`** (`options(array|Closure|BackedEnum::class)`, `optionsForRow(Closure $resolver)` *(per-row `rowProps['options']` + per-row `Rule::in()` validation)*, `multiple(bool $multiple = true)`, `maxVisibleTags(?int $max)` *(defaults to `3` when `multiple(true)` unless set explicitly; overflows open `<SelectCellOverflowModal>` with live search when > 6 options or selected items)*, `modalTitle(?string $title)`, `nullable`, `placeholder`)
- **`ActionButtonCell`** (`label`, `icon`, `variant`, `fallbackText`, `hiddenWhen`, `confirm`, `authorize`, `authorizeMany`, `transactional`, `handle`, `undo`)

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
