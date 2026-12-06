<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\ExpandableRow;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExpandMode;
use Tabula\Support\EditableRelationSaver;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class EditableCellRelationsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::create('rel_customers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('country')->default('US');
            $table->timestamps();
        });

        Schema::create('rel_customer_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_customer_id')->unique()->constrained('rel_customers')->cascadeOnDelete();
            $table->string('bio')->nullable();
            $table->string('tier')->default('standard');
            $table->timestamps();
        });

        Schema::create('rel_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_customer_id')->nullable()->constrained('rel_customers')->nullOnDelete();
            $table->string('order_number')->unique();
            $table->string('status')->default('pending');
            $table->json('flags')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_order_profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_order_id')->unique()->constrained('rel_orders')->cascadeOnDelete();
            $table->string('note')->nullable();
            $table->string('tier')->default('standard');
            $table->timestamps();
        });

        Schema::create('rel_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_order_id')->nullable()->constrained('rel_orders')->cascadeOnDelete();
            $table->string('sku');
            $table->integer('qty')->default(1);
            $table->timestamps();
        });

        Schema::create('rel_shipments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->string('tracking');
            $table->timestamps();
        });

        Schema::create('rel_carriers', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rel_shipment_id')->constrained('rel_shipments')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('rel_order_tag', static function (Blueprint $table): void {
            $table->foreignId('rel_order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->foreignId('rel_tag_id')->constrained('rel_tags')->cascadeOnDelete();
        });

        Schema::create('rel_attachments', static function (Blueprint $table): void {
            $table->id();
            $table->string('attachable_type');
            $table->unsignedBigInteger('attachable_id');
            $table->string('label');
            $table->string('disk')->default('local');
            $table->timestamps();
        });

        Schema::create('rel_comments', static function (Blueprint $table): void {
            $table->id();
            $table->string('commentable_type');
            $table->unsignedBigInteger('commentable_id');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('rel_labels', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_labelables', static function (Blueprint $table): void {
            $table->foreignId('rel_label_id')->constrained('rel_labels')->cascadeOnDelete();
            $table->string('labelable_type');
            $table->unsignedBigInteger('labelable_id');
        });

        Schema::create('rel_activity_logs', static function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('summary');
            $table->timestamps();
        });
    }

    public function test_belongs_to_attribute_edit_and_save_foreign_key_variants_and_policies(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelCustomer::class, RelCustomerPolicy::class);

        $acme = RelCustomer::create(['name' => 'Acme', 'code' => 'ACME', 'country' => 'US']);
        $beta = RelCustomer::create(['name' => 'Beta', 'code' => 'BETA', 'country' => 'CA']);
        $blocked = RelCustomer::create(['name' => 'Blocked Cust', 'code' => 'BLOCKED', 'country' => 'US']);

        $order = RelOrder::create([
            'rel_customer_id' => $acme->id,
            'order_number' => 'REL-BT-1',
            'status' => 'pending',
        ]);

        Route::table('/rel-editable/belongs-to', RelBelongsToTable::class)->name('rel.belongs_to');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $list = $this->getJson('/rel-editable/belongs-to')->assertOk()->json('data');
        $row = $list[0];
        $this->assertSame('Acme', $row['cells']['customer_name']);
        $this->assertSame($acme->id, $row['cells']['customer_rel_id']);
        $this->assertSame('ACME', $row['cells']['customer_rel_code']);
        $this->assertSame($acme->id, $row['cells']['customer_raw_fk']);

        // 1. Dot-relation attribute edit on BelongsTo
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Acme Updated'],
        ])->assertOk()->assertJsonPath('row.cells.customer_name', 'Acme Updated');
        $this->assertSame('Acme Updated', $acme->fresh()->name);

        // 2. saveForeignKey('customer') switches BelongsTo via PK
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_rel_id',
            'interaction' => 'update',
            'payload' => ['value' => (string) $beta->id],
        ])->assertOk()
            ->assertJsonPath('row.cells.customer_rel_id', $beta->id)
            ->assertJsonPath('row.cells.customer_name', 'Beta');
        $this->assertSame($beta->id, $order->fresh()->rel_customer_id);

        // 3. saveForeignKey('customer', lookupColumn: 'code', scope: ...) enforces scope & switches via lookup column
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_rel_code',
            'interaction' => 'update',
            'payload' => ['value' => 'ACME'],
        ])->assertOk()
            ->assertJsonPath('row.cells.customer_rel_code', 'ACME')
            ->assertJsonPath('row.cells.customer_name', 'Acme Updated');
        $this->assertSame($acme->id, $order->fresh()->rel_customer_id);

        // Out-of-scope lookup (country != US) fails with friendly 422
        $scopeRes = $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_rel_code',
            'interaction' => 'update',
            'payload' => ['value' => 'BETA'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->assertSame('The selected option could not be found.', $scopeRes->json('errors.value.0'));

        // Registered 'view' policy denial returns 403 and does not mutate FK
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_rel_code',
            'interaction' => 'update',
            'payload' => ['value' => 'BLOCKED'],
        ])->assertStatus(403);
        $this->assertSame($acme->id, $order->fresh()->rel_customer_id);

        // 4. Dissociate null on nullable saveForeignKey('customer')
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_rel_id',
            'interaction' => 'update',
            'payload' => ['value' => null],
        ])->assertOk()
            ->assertJsonPath('row.cells.customer_rel_id', null)
            ->assertJsonPath('row.cells.customer_name', null);
        $this->assertNull($order->fresh()->rel_customer_id);

        // 5. Raw FK column saveForeignKey('rel_customer_id') saves and reloads dot-relation
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'customer_raw_fk',
            'interaction' => 'update',
            'payload' => ['value' => (string) $beta->id],
        ])->assertOk()
            ->assertJsonPath('row.cells.customer_raw_fk', $beta->id)
            ->assertJsonPath('row.cells.customer_name', 'Beta');
        $this->assertSame($beta->id, $order->fresh()->rel_customer_id);

        // 6. Misconfigured saveForeignKey on non-BelongsTo (HasOne) or createIfMissing on BelongsTo rejects with friendly 422
        $nonBtRes = $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'invalid_fk_has_one',
            'interaction' => 'update',
            'payload' => ['value' => (string) $acme->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->assertSame('This field cannot be edited directly here.', $nonBtRes->json('errors.value.0'));

        // Nullify customer to verify BelongsTo rejects createIfMissing() with friendly 422
        $order->update(['rel_customer_id' => null]);
        $createBtRes = $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'create_missing_belongs_to',
            'interaction' => 'update',
            'payload' => ['value' => 'New Cust'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->assertSame('This field cannot be edited directly here.', $createBtRes->json('errors.value.0'));
    }

    public function test_has_one_existing_edit_create_if_missing_array_closure_fk_enforcement_and_create_policy(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelOrderProfile::class, RelOrderProfilePolicy::class);

        $existingOrder = RelOrder::create(['order_number' => 'REL-HO-EXIST', 'status' => 'pending']);
        RelOrderProfile::create(['rel_order_id' => $existingOrder->id, 'note' => 'Initial note', 'tier' => 'gold']);

        $missingOrder = RelOrder::create(['order_number' => 'REL-HO-MISS', 'status' => 'pending']);
        $missingClosureOrder = RelOrder::create(['order_number' => 'REL-HO-CLOSURE', 'status' => 'pending']);

        Route::table('/rel-editable/has-one', RelHasOneTable::class)->name('rel.has_one');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $creatorDisabled = new GenericUser(['id' => 2, 'role' => 'editor_no_create']);

        // 1. Existing profile shows 'update' even for editor_no_create; missing profiles omit 'update' when create() is denied
        $deniedList = $this->actingAs($creatorDisabled)->getJson('/rel-editable/has-one')->assertOk()->json('data');
        $deniedExistingRow = collect($deniedList)->firstWhere('cells.order_number', 'REL-HO-EXIST');
        $deniedMissingRow = collect($deniedList)->firstWhere('cells.order_number', 'REL-HO-MISS');

        $this->assertContains('update', $deniedExistingRow['_interactions']['profile_note'] ?? []);
        $this->assertNotContains('update', $deniedMissingRow['_interactions']['profile_note'] ?? []);
        // Without createIfMissing, 'update' stays visible (will hit 409 then 422)
        $this->assertContains('update', $deniedMissingRow['_interactions']['profile_strict_note'] ?? []);

        // Denied 'create' policy returns 403 BEFORE 409 version check on createIfMissing column
        $this->actingAs($creatorDisabled)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $deniedMissingRow['_key'],
            'column' => 'profile_note',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Blocked Create'],
        ])->assertStatus(403);
        $this->assertNull($missingOrder->fresh()->profile);

        // Missing HasOne WITHOUT createIfMissing preserves 409-before-422 ordering
        $this->actingAs($creatorDisabled)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $deniedMissingRow['_key'],
            'column' => 'profile_strict_note',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Should Hit 409'],
        ])->assertStatus(409);

        $this->actingAs($creatorDisabled)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $deniedMissingRow['_key'],
            'column' => 'profile_strict_note',
            'interaction' => 'update',
            'version' => $deniedMissingRow['_version'],
            'payload' => ['value' => 'Should Hit 422'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');

        // 2. Editor with 'create' permission auto-creates missing HasOne with array defaults and enforces parent FK LAST
        $editorList = $this->actingAs($editor)->getJson('/rel-editable/has-one')->assertOk()->json('data');
        $editorExistingRow = collect($editorList)->firstWhere('cells.order_number', 'REL-HO-EXIST');
        $editorMissingRow = collect($editorList)->firstWhere('cells.order_number', 'REL-HO-MISS');
        $editorClosureRow = collect($editorList)->firstWhere('cells.order_number', 'REL-HO-CLOSURE');

        $this->assertContains('update', $editorMissingRow['_interactions']['profile_note'] ?? []);

        // Existing update succeeds
        $this->actingAs($editor)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorExistingRow['_key'],
            'column' => 'profile_note',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated note'],
        ])->assertOk()->assertJsonPath('row.cells.profile_note', 'Updated note');

        // Missing create with array defaults attempting to spoof rel_order_id still binds to real parent order
        $this->actingAs($editor)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorMissingRow['_key'],
            'column' => 'profile_note',
            'interaction' => 'update',
            'payload' => ['value' => 'Auto created note'],
        ])->assertOk()->assertJsonPath('row.cells.profile_note', 'Auto created note');

        $createdProfile = RelOrderProfile::query()->where('rel_order_id', $missingOrder->id)->first();
        $this->assertNotNull($createdProfile);
        $this->assertSame('Auto created note', $createdProfile->note);
        $this->assertSame('silver', $createdProfile->tier);

        // Missing create with Closure defaults receiving ($value, $request, $row)
        $this->actingAs($editor)->postJson('/rel-editable/has-one/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorClosureRow['_key'],
            'column' => 'profile_closure_note',
            'interaction' => 'update',
            'payload' => ['value' => 'VIP note'],
        ])->assertOk()->assertJsonPath('row.cells.profile_closure_note', 'VIP note');

        $closureProfile = RelOrderProfile::query()->where('rel_order_id', $missingClosureOrder->id)->first();
        $this->assertNotNull($closureProfile);
        $this->assertSame('closure:REL-HO-CLOSURE:VIP note', $closureProfile->tier);
    }

    public function test_has_many_rejects_inline_dot_edit_with_friendly_422_and_supports_save_using_and_expandable_subtable(): void
    {
        $order = RelOrder::create(['order_number' => 'REL-HM-1', 'status' => 'pending']);
        $item = RelOrderItem::create(['rel_order_id' => $order->id, 'sku' => 'SKU-A', 'qty' => 2]);

        Route::table('/rel-editable/has-many', RelHasManyTable::class)->name('rel.has_many');

        $listRes = $this->getJson('/rel-editable/has-many')->assertOk();
        $row = $listRes->json('data.0');
        $rowKey = (string) $row['_key'];

        // 1. Direct HasMany dot-relation edit fails with friendly 422 and zero internal class/relation leaks
        $res = $this->postJson('/rel-editable/has-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'items_sku',
            'interaction' => 'update',
            'payload' => ['value' => 'HACK'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);

        $msg = (string) $res->json('errors.value.0');
        $this->assertSame('Multiple linked items cannot be edited inline in a single cell.', $msg);
        $this->assertStringNotContainsString('lineEntries', $msg);
        $this->assertStringNotContainsString('RelOrderItem', $msg);
        $this->assertStringNotContainsString('sku', strtolower($msg));

        // Even with createIfMissing() on a HasMany column, collection error is returned
        $this->postJson('/rel-editable/has-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'items_sku_create',
            'interaction' => 'update',
            'payload' => ['value' => 'HACK'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'Multiple linked items cannot be edited inline in a single cell.');

        // 2. Explicit saveUsing() on HasMany works
        $this->postJson('/rel-editable/has-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'first_item_sku',
            'interaction' => 'update',
            'payload' => ['value' => 'SKU-B'],
        ])->assertOk()->assertJsonPath('row.cells.first_item_sku', 'SKU-B');
        $this->assertSame('SKU-B', $item->fresh()->sku);

        // 3. ExpandableRow subTable pattern works for editing HasMany children cleanly
        $details = $this->getJson("/rel-editable/has-many/row/{$rowKey}/details")->assertOk();
        $subGet = (string) $details->json('sub_tables.items.endpoints.get');
        $subSet = (string) $details->json('sub_tables.items.endpoints.set');
        $subData = $this->getJson($subGet)->assertOk()->json('data');
        $this->assertCount(1, $subData);

        $this->postJson($subSet, [
            'operation' => 'component_interaction',
            'row_key' => $subData[0]['_key'],
            'column' => 'qty',
            'interaction' => 'update',
            'payload' => ['value' => 9],
        ])->assertOk()->assertJsonPath('row.cells.qty', 9);
        $this->assertSame(9, $item->fresh()->qty);
    }

    public function test_belongs_to_many_multi_select_sync_detach_lookup_scope_policy_and_batch(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelTag::class, RelTagPolicy::class);

        $php = RelTag::create(['name' => 'PHP', 'slug' => 'php', 'is_active' => true]);
        $vue = RelTag::create(['name' => 'Vue', 'slug' => 'vue', 'is_active' => true]);
        $archived = RelTag::create(['name' => 'Archived', 'slug' => 'archived', 'is_active' => false]);
        $restricted = RelTag::create(['name' => 'Secret', 'slug' => 'secret', 'is_active' => true]);

        $order1 = RelOrder::create(['order_number' => 'REL-BTM-1', 'status' => 'pending', 'flags' => ['fast']]);
        $order1->tags()->sync([$php->id]);
        $order2 = RelOrder::create(['order_number' => 'REL-BTM-2', 'status' => 'pending', 'flags' => []]);

        Route::table('/rel-editable/belongs-to-many', RelBelongsToManyTable::class)->name('rel.belongs_to_many');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $getRes = $this->getJson('/rel-editable/belongs-to-many')->assertOk();
        $tagsCol = collect($getRes->json('schema.columns'))->firstWhere('key', 'tags');
        $this->assertTrue($tagsCol['component']['props']['multiple']);

        $row1 = collect($getRes->json('data'))->firstWhere('cells.order_number', 'REL-BTM-1');
        $row2 = collect($getRes->json('data'))->firstWhere('cells.order_number', 'REL-BTM-2');

        $this->assertSame([(string) $php->id], $row1['cells']['tags']);
        $this->assertSame([], $row2['cells']['tags']);
        $this->assertSame(['php'], $row1['cells']['tags_by_slug']);
        $this->assertSame(['fast'], $row1['cells']['flags']);

        // 0. SelectCell::multiple() works directly on a JSON array column too
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'flags',
            'interaction' => 'update',
            'payload' => ['value' => ['fast', 'insured']],
        ])->assertOk()->assertJsonPath('row.cells.flags', ['fast', 'insured']);
        $this->assertSame(['fast', 'insured'], $order1->fresh()->flags);

        // 1. Sync update replaces tags and reloads response
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'tags',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $vue->id]],
        ])->assertOk()->assertJsonPath('row.cells.tags', [(string) $vue->id]);
        $this->assertSame([$vue->id], $order1->fresh()->tags()->pluck('rel_tags.id')->all());

        // 2. Empty array [] detaches all tags when detach: true
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'tags',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertOk()->assertJsonPath('row.cells.tags', []);
        $this->assertSame([], $order1->fresh()->tags()->pluck('rel_tags.id')->all());

        // 3. detach: false runs syncWithoutDetaching
        $order1->tags()->sync([$php->id]);
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'tags_attach_only',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $vue->id]],
        ])->assertOk();
        $this->assertEqualsCanonicalizing([$php->id, $vue->id], $order1->fresh()->tags()->pluck('rel_tags.id')->all());

        // 4. lookupColumn + $scope works for valid active tag, rejects inactive tag with friendly 422
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row2['_key'],
            'column' => 'tags_by_slug',
            'interaction' => 'update',
            'payload' => ['value' => ['php', 'vue']],
        ])->assertOk()->assertJsonPath('row.cells.tags_by_slug', ['php', 'vue']);

        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row2['_key'],
            'column' => 'tags_by_slug',
            'interaction' => 'update',
            'payload' => ['value' => ['archived']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'The selected option could not be found.');

        // 5. Invalid option outside Rule::in fails validation at Step 7
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row2['_key'],
            'column' => 'tags',
            'interaction' => 'update',
            'payload' => ['value' => ['999999']],
        ])->assertStatus(422)->assertJsonValidationErrors(['value.0']);

        // 6. Registered 'view' policy denial returns 403 and rolls back pivot changes
        $beforeIds = $order2->fresh()->tags()->pluck('rel_tags.id')->all();
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row2['_key'],
            'column' => 'tags',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $php->id, (string) $restricted->id]],
        ])->assertStatus(403);
        $this->assertSame($beforeIds, $order2->fresh()->tags()->pluck('rel_tags.id')->all());

        // 7. Batch component interaction commits multiple rows atomically and reloads updated_rows
        $batchRes = $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row1['_key'],
                    'column' => 'tags',
                    'interaction' => 'update',
                    'payload' => ['value' => [(string) $php->id]],
                ],
                [
                    'row_key' => $row2['_key'],
                    'column' => 'tags',
                    'interaction' => 'update',
                    'payload' => ['value' => [(string) $vue->id]],
                ],
            ],
        ])->assertOk();
        $batchRes->assertJsonPath('count', 2)
            ->assertJsonPath('updated_rows.0.cells.tags', [(string) $php->id])
            ->assertJsonPath('updated_rows.1.cells.tags', [(string) $vue->id]);

        // 8. Custom list rules on SelectCell::multiple() preserve value.* and replace 'present'
        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'tags_required_min',
            'interaction' => 'update',
            'payload' => ['value' => []],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);

        $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $row1['_key'],
            'column' => 'tags_required_min',
            'interaction' => 'update',
            'payload' => ['value' => ['not-allowed']],
        ])->assertStatus(422)->assertJsonValidationErrors(['value.0']);
    }

    public function test_has_one_through_and_has_many_through(): void
    {
        $customer = RelCustomer::create(['name' => 'Through Cust', 'code' => 'THRU']);
        $orderWithCarrier = RelOrder::create(['rel_customer_id' => $customer->id, 'order_number' => 'REL-THRU-1', 'status' => 'pending']);
        $shipment = RelShipment::create(['rel_order_id' => $orderWithCarrier->id, 'tracking' => 'TRK-1']);
        $carrier = RelCarrier::create(['rel_shipment_id' => $shipment->id, 'name' => 'FastShip']);

        $orderWithoutCarrier = RelOrder::create(['rel_customer_id' => $customer->id, 'order_number' => 'REL-THRU-2', 'status' => 'pending']);
        RelOrderItem::create(['rel_order_id' => $orderWithCarrier->id, 'sku' => 'THRU-SKU', 'qty' => 1]);

        Route::table('/rel-editable/has-one-through', RelHasOneThroughTable::class)->name('rel.has_one_through');
        Route::table('/rel-editable/has-many-through', RelHasManyThroughTable::class)->name('rel.has_many_through');

        $orderRows = $this->getJson('/rel-editable/has-one-through')->assertOk()->json('data');
        $withRow = collect($orderRows)->firstWhere('cells.order_number', 'REL-THRU-1');
        $withoutRow = collect($orderRows)->firstWhere('cells.order_number', 'REL-THRU-2');

        // HasOneThrough existing edit succeeds
        $this->postJson('/rel-editable/has-one-through/set', [
            'operation' => 'component_interaction',
            'row_key' => $withRow['_key'],
            'column' => 'carrier_name',
            'interaction' => 'update',
            'payload' => ['value' => 'ExpressShip'],
        ])->assertOk()->assertJsonPath('row.cells.carrier_name', 'ExpressShip');
        $this->assertSame('ExpressShip', $carrier->fresh()->name);

        // HasOneThrough missing rejects with friendly 422 even when createIfMissing() is configured
        $this->postJson('/rel-editable/has-one-through/set', [
            'operation' => 'component_interaction',
            'row_key' => $withoutRow['_key'],
            'column' => 'carrier_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Blocked'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');

        $this->postJson('/rel-editable/has-one-through/set', [
            'operation' => 'component_interaction',
            'row_key' => $withoutRow['_key'],
            'column' => 'carrier_name_create',
            'interaction' => 'update',
            'payload' => ['value' => 'Blocked'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'This field cannot be edited directly here.');

        // HasManyThrough rejects with friendly 422 collection error
        $custRow = $this->getJson('/rel-editable/has-many-through')->assertOk()->json('data.0');
        $this->postJson('/rel-editable/has-many-through/set', [
            'operation' => 'component_interaction',
            'row_key' => $custRow['_key'],
            'column' => 'order_items_sku',
            'interaction' => 'update',
            'payload' => ['value' => 'Nope'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'Multiple linked items cannot be edited inline in a single cell.');
    }

    public function test_morph_to_path_validation_dot_attribute_edit_and_save_morph_relation(): void
    {
        // 1. Column::isValidRelationPath() handles unloaded MorphTo, populated MorphTo, morphMap aliases, and unsafe segments
        $blankLog = new RelActivityLog;
        $this->assertTrue(Column::isValidRelationPath($blankLog, 'subject'));
        $this->assertTrue(Column::isValidRelationPath($blankLog, 'subject.customer'));
        $this->assertFalse(Column::isValidRelationPath($blankLog, 'subject.delete'));
        $this->assertFalse(Column::isValidRelationPath($blankLog, 'subject.restore'));
        $this->assertFalse(Column::isValidRelationPath($blankLog, 'subject.bad-segment'));

        $populatedLog = new RelActivityLog(['subject_type' => RelOrder::class]);
        $this->assertTrue(Column::isValidRelationPath($populatedLog, 'subject.customer'));
        $this->assertFalse(Column::isValidRelationPath($populatedLog, 'subject.nonexistent'));

        $invalidClassLog = new RelActivityLog(['subject_type' => stdClass::class]);
        $this->assertFalse(Column::isValidRelationPath($invalidClassLog, 'subject.customer'));

        // 2. Eager validation on saveMorphRelation() throws InvalidArgumentException for invalid config
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('', ['order' => RelOrder::class]));
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('subject', ['order' => RelOrder::class], delimiter: ''));
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('subject', []));
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('subject', ['' => RelOrder::class]));
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('subject', ['bad' => stdClass::class]));
        $this->expectInvalidMorphConfig(static fn () => SelectCell::make()->saveMorphRelation('subject', ['abs' => RelAbstractModel::class]));

        // 3. HTTP end-to-end MorphTo tests
        Gate::policy(RelActivityLog::class, RelActivityLogPolicy::class);
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelCustomer::class, RelCustomerPolicy::class);

        $customer = RelCustomer::create(['name' => 'Morph Cust', 'code' => 'MORPH-C', 'country' => 'US']);
        $blockedCustomer = RelCustomer::create(['name' => 'Blocked Cust', 'code' => 'MORPH-BLK', 'country' => 'US']);
        $order = RelOrder::create(['rel_customer_id' => $customer->id, 'order_number' => 'REL-MT-1', 'status' => 'pending']);

        $log = RelActivityLog::create([
            'subject_type' => RelOrder::class,
            'subject_id' => $order->id,
            'summary' => 'Order created',
        ]);

        Route::table('/rel-editable/morph-to-nested', RelMorphToNestedTable::class)->name('rel.morph_to_nested');
        Route::table('/rel-editable/morph-to', RelMorphToTable::class)->name('rel.morph_to');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        // Edit existing nested attribute through MorphTo (subject.customer.name)
        $nestedList = $this->getJson('/rel-editable/morph-to-nested')->assertOk()->json('data');
        $nestedRow = $nestedList[0];
        $this->assertSame('Morph Cust', $nestedRow['cells']['subject_customer_name']);

        $this->postJson('/rel-editable/morph-to-nested/set', [
            'operation' => 'component_interaction',
            'row_key' => $nestedRow['_key'],
            'column' => 'subject_customer_name',
            'interaction' => 'update',
            'payload' => ['value' => 'Morph Cust Renamed'],
        ])->assertOk()->assertJsonPath('row.cells.subject_customer_name', 'Morph Cust Renamed');
        $this->assertSame('Morph Cust Renamed', $customer->fresh()->name);

        $list = $this->getJson('/rel-editable/morph-to')->assertOk()->json('data');
        $row = $list[0];
        $this->assertSame("order:{$order->id}", $row['cells']['subject_target']);
        $this->assertSame('order:REL-MT-1', $row['cells']['subject_target_code']);

        // Switch MorphTo target from RelOrder to RelCustomer via allowlisted morphMap
        $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target',
            'interaction' => 'update',
            'payload' => ['value' => "customer:{$customer->id}"],
        ])->assertOk()->assertJsonPath('row.cells.subject_target', "customer:{$customer->id}");
        $this->assertSame(RelCustomer::class, $log->fresh()->subject_type);
        $this->assertSame($customer->id, $log->fresh()->subject_id);

        // Switch via custom lookupColumn + $scope
        $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target_code',
            'interaction' => 'update',
            'payload' => ['value' => 'order:REL-MT-1'],
        ])->assertOk()->assertJsonPath('row.cells.subject_target_code', 'order:REL-MT-1');
        $this->assertSame(RelOrder::class, $log->fresh()->subject_type);

        // Unallowlisted class/alias rejected with friendly 422 without instantiating arbitrary class
        $unlistedRes = $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target_unrestricted_rules',
            'interaction' => 'update',
            'payload' => ['value' => 'stdClass:1'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->assertSame('Please choose one of the available options.', $unlistedRes->json('errors.value.0'));

        // Missing target record returns friendly 422
        $missingRes = $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target_unrestricted_rules',
            'interaction' => 'update',
            'payload' => ['value' => 'order:999999'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->assertSame('The selected option could not be found.', $missingRes->json('errors.value.0'));

        // Registered 'view' policy denial returns 403 and preserves existing target
        $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target',
            'interaction' => 'update',
            'payload' => ['value' => "customer:{$blockedCustomer->id}"],
        ])->assertStatus(403);
        $this->assertSame(RelOrder::class, $log->fresh()->subject_type);

        // Nullable dissociates MorphTo
        $this->postJson('/rel-editable/morph-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'subject_target',
            'interaction' => 'update',
            'payload' => ['value' => null],
        ])->assertOk()->assertJsonPath('row.cells.subject_target', null);
        $this->assertNull($log->fresh()->subject_type);
        $this->assertNull($log->fresh()->subject_id);

        // MorphMap compatibility: Relation::morphMap(['orders_morph' => RelOrder::class]) serializes cleanly
        $previousMorphMap = Relation::morphMap();

        try {
            Relation::morphMap(['orders_morph' => RelOrder::class]);
            $log->refresh()->update(['subject_type' => 'orders_morph', 'subject_id' => $order->id]);
            $mappedList = $this->getJson('/rel-editable/morph-to')->assertOk()->json('data');
            $this->assertSame("order:{$order->id}", $mappedList[0]['cells']['subject_target']);
        } finally {
            Relation::morphMap($previousMorphMap, merge: false);
        }
    }

    public function test_morph_one_morph_many_morph_to_many_morphed_by_many_and_nested_chains(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelAttachment::class, RelAttachmentPolicy::class);
        Gate::policy(RelLabel::class, RelLabelPolicy::class);

        $orderWithAttachment = RelOrder::create(['order_number' => 'REL-MO-1', 'status' => 'pending']);
        RelAttachment::create([
            'attachable_type' => RelOrder::class,
            'attachable_id' => $orderWithAttachment->id,
            'label' => 'Receipt.pdf',
            'disk' => 's3',
        ]);
        RelComment::create([
            'commentable_type' => RelOrder::class,
            'commentable_id' => $orderWithAttachment->id,
            'body' => 'First comment',
        ]);

        $orderMissingAttachment = RelOrder::create(['order_number' => 'REL-MO-2', 'status' => 'pending']);

        $urgentLabel = RelLabel::create(['name' => 'Urgent']);
        $vipLabel = RelLabel::create(['name' => 'VIP']);
        $secretLabel = RelLabel::create(['name' => 'Blocked Label']);
        $orderWithAttachment->labels()->sync([$urgentLabel->id]);

        Route::table('/rel-editable/morph-all', RelMorphAllTable::class)->name('rel.morph_all');
        Route::table('/rel-editable/morphed-by-many', RelMorphedByManyTable::class)->name('rel.morphed_by_many');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $noCreateUser = new GenericUser(['id' => 2, 'role' => 'editor_no_create']);

        // 1. MorphOne 'create' policy 403-before-409 and omitted from _interactions
        $deniedList = $this->actingAs($noCreateUser)->getJson('/rel-editable/morph-all')->assertOk()->json('data');
        $deniedMissing = collect($deniedList)->firstWhere('cells.order_number', 'REL-MO-2');
        $this->assertNotContains('update', $deniedMissing['_interactions']['attachment_label'] ?? []);

        $this->actingAs($noCreateUser)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $deniedMissing['_key'],
            'column' => 'attachment_label',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Blocked.pdf'],
        ])->assertStatus(403);

        // 2. MorphOne existing edit & createIfMissing enforces morph_type / morph_id LAST
        $list = $this->actingAs($editor)->getJson('/rel-editable/morph-all')->assertOk()->json('data');
        $rowExist = collect($list)->firstWhere('cells.order_number', 'REL-MO-1');
        $rowMissing = collect($list)->firstWhere('cells.order_number', 'REL-MO-2');

        $this->actingAs($editor)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowExist['_key'],
            'column' => 'attachment_label',
            'interaction' => 'update',
            'payload' => ['value' => 'UpdatedReceipt.pdf'],
        ])->assertOk()->assertJsonPath('row.cells.attachment_label', 'UpdatedReceipt.pdf');

        $this->actingAs($editor)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowMissing['_key'],
            'column' => 'attachment_label',
            'interaction' => 'update',
            'payload' => ['value' => 'CreatedInvoice.pdf'],
        ])->assertOk()->assertJsonPath('row.cells.attachment_label', 'CreatedInvoice.pdf');

        $createdAttachment = RelAttachment::query()
            ->where('attachable_type', RelOrder::class)
            ->where('attachable_id', $orderMissingAttachment->id)
            ->first();
        $this->assertNotNull($createdAttachment);
        $this->assertSame('CreatedInvoice.pdf', $createdAttachment->label);
        $this->assertSame('archive', $createdAttachment->disk);

        // 3. MorphMany rejects inline edit with friendly 422
        $this->actingAs($editor)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowExist['_key'],
            'column' => 'comments_body',
            'interaction' => 'update',
            'payload' => ['value' => 'Nope'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'Multiple linked items cannot be edited inline in a single cell.');

        // 4. MorphToMany syncs and enforces registered 'view' policy
        $this->assertSame([(string) $urgentLabel->id], $rowExist['cells']['labels']);
        $this->actingAs($editor)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowExist['_key'],
            'column' => 'labels',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $urgentLabel->id, (string) $vipLabel->id]],
        ])->assertOk()->assertJsonPath('row.cells.labels', [(string) $urgentLabel->id, (string) $vipLabel->id]);

        $this->actingAs($editor)->postJson('/rel-editable/morph-all/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowExist['_key'],
            'column' => 'labels',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $secretLabel->id]],
        ])->assertStatus(403);

        // 5. MorphedByMany syncs inverse polymorphic relation cleanly
        $labelRows = $this->actingAs($editor)->getJson('/rel-editable/morphed-by-many')->assertOk()->json('data');
        $vipRow = collect($labelRows)->firstWhere('cells.name', 'VIP');
        $this->assertSame([(string) $orderWithAttachment->id], $vipRow['cells']['orders']);

        $this->actingAs($editor)->postJson('/rel-editable/morphed-by-many/set', [
            'operation' => 'component_interaction',
            'row_key' => $vipRow['_key'],
            'column' => 'orders',
            'interaction' => 'update',
            'payload' => ['value' => [(string) $orderWithAttachment->id, (string) $orderMissingAttachment->id]],
        ])->assertOk()->assertJsonPath('row.cells.orders', [(string) $orderWithAttachment->id, (string) $orderMissingAttachment->id]);

        // 6. Nested chains: item.order.customer.profile with createIfMissing() & missing intermediate -> 422
        $customer = RelCustomer::create(['name' => 'Chain Cust', 'code' => 'CHAIN']);
        $orderForChain = RelOrder::create(['rel_customer_id' => $customer->id, 'order_number' => 'REL-CHAIN-1', 'status' => 'pending']);
        $itemWithCust = RelOrderItem::create(['rel_order_id' => $orderForChain->id, 'sku' => 'CHAIN-1', 'qty' => 1]);
        $orphanOrder = RelOrder::create(['rel_customer_id' => null, 'order_number' => 'REL-CHAIN-ORPHAN', 'status' => 'pending']);
        $itemMissingIntermediate = RelOrderItem::create(['rel_order_id' => $orphanOrder->id, 'sku' => 'CHAIN-2', 'qty' => 1]);

        Route::table('/rel-editable/nested-chain', RelNestedChainItemsTable::class)->name('rel.nested_chain');

        $chainRows = $this->actingAs($editor)->getJson('/rel-editable/nested-chain')->assertOk()->json('data');
        $chainValidRow = collect($chainRows)->firstWhere('cells.sku', 'CHAIN-1');
        $chainBrokenRow = collect($chainRows)->firstWhere('cells.sku', 'CHAIN-2');

        // Missing terminal profile on existing order.customer auto-creates RelCustomerProfile
        $this->actingAs($editor)->postJson('/rel-editable/nested-chain/set', [
            'operation' => 'component_interaction',
            'row_key' => $chainValidRow['_key'],
            'column' => 'customer_bio',
            'interaction' => 'update',
            'payload' => ['value' => 'Enterprise bio'],
        ])->assertOk()->assertJsonPath('row.cells.customer_bio', 'Enterprise bio');
        $this->assertSame('Enterprise bio', $customer->fresh()->profile->bio);

        // Missing intermediate customer on item.order.customer.profile returns friendly 422 related_record_missing
        $this->actingAs($editor)->postJson('/rel-editable/nested-chain/set', [
            'operation' => 'component_interaction',
            'row_key' => $chainBrokenRow['_key'],
            'column' => 'customer_bio',
            'interaction' => 'update',
            'payload' => ['value' => 'Cannot create'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');
    }

    public function test_batch_component_interaction_create_if_missing_has_one_morph_one_and_shared_parent_without_duplicate_inserts(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelOrderProfile::class, RelOrderProfilePolicy::class);
        Gate::policy(RelAttachment::class, RelAttachmentPolicy::class);

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        // 1. Two createIfMissing() attributes on the same missing HasOne row in one transactional batch
        $missingHasOneOrder = RelOrder::create(['order_number' => 'REL-BATCH-HO', 'status' => 'pending']);
        Route::table('/rel-editable/has-one', RelHasOneTable::class)->name('rel.has_one');

        $hoRow = collect($this->getJson('/rel-editable/has-one')->assertOk()->json('data'))
            ->firstWhere('cells.order_number', 'REL-BATCH-HO');

        $hoBatch = $this->postJson('/rel-editable/has-one/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $hoRow['_key'],
                    'column' => 'profile_note',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Batch note'],
                ],
                [
                    'row_key' => $hoRow['_key'],
                    'column' => 'profile_tier',
                    'interaction' => 'update',
                    'payload' => ['value' => 'platinum'],
                ],
            ],
        ])->assertOk();

        $hoBatch->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.profile_note', 'Batch note')
            ->assertJsonPath('updated_rows.0.cells.profile_tier', 'platinum');

        $hoProfiles = RelOrderProfile::query()->where('rel_order_id', $missingHasOneOrder->id)->get();
        $this->assertCount(1, $hoProfiles);
        $this->assertSame('Batch note', $hoProfiles[0]->note);
        $this->assertSame('platinum', $hoProfiles[0]->tier);

        // 2. Two createIfMissing() attributes on the same missing MorphOne row in one transactional batch
        $missingMorphOrder = RelOrder::create(['order_number' => 'REL-BATCH-MO', 'status' => 'pending']);
        Route::table('/rel-editable/morph-all', RelMorphAllTable::class)->name('rel.morph_all');

        $moRow = collect($this->getJson('/rel-editable/morph-all')->assertOk()->json('data'))
            ->firstWhere('cells.order_number', 'REL-BATCH-MO');

        $moBatch = $this->postJson('/rel-editable/morph-all/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $moRow['_key'],
                    'column' => 'attachment_label',
                    'interaction' => 'update',
                    'payload' => ['value' => 'BatchReceipt.pdf'],
                ],
                [
                    'row_key' => $moRow['_key'],
                    'column' => 'attachment_disk',
                    'interaction' => 'update',
                    'payload' => ['value' => 'r2'],
                ],
            ],
        ])->assertOk();

        $moBatch->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.attachment_label', 'BatchReceipt.pdf')
            ->assertJsonPath('updated_rows.0.cells.attachment_disk', 'r2');

        $moAttachments = RelAttachment::query()
            ->where('attachable_type', RelOrder::class)
            ->where('attachable_id', $missingMorphOrder->id)
            ->get();
        $this->assertCount(1, $moAttachments);
        $this->assertSame('BatchReceipt.pdf', $moAttachments[0]->label);
        $this->assertSame('r2', $moAttachments[0]->disk);

        // 3. Direct saveRelatedAttribute() race simulation at transactionLevel() === 0:
        // stale null relation on $order locks parent, finds existing DB profile, updates instead of inserting duplicate
        $raceOrder = RelOrder::create(['order_number' => 'REL-RACE-1', 'status' => 'pending']);
        $raceProfile = RelOrderProfile::create(['rel_order_id' => $raceOrder->id, 'note' => 'Concurrent note', 'tier' => 'gold']);
        $raceOrder->setRelation('profile', null);

        $this->assertSame(0, $raceOrder->getConnection()->transactionLevel());

        EditableRelationSaver::saveRelatedAttribute(
            row: $raceOrder,
            relationPath: 'profile',
            attribute: 'tier',
            value: 'platinum',
            request: Request::create('/rel-editable/has-one/set', 'POST'),
            config: null,
            explicitAuthorize: true,
            createIfMissing: true,
        );

        $this->assertSame(1, RelOrderProfile::query()->where('rel_order_id', $raceOrder->id)->count());
        $this->assertSame('Concurrent note', $raceProfile->fresh()->note);
        $this->assertSame('platinum', $raceProfile->fresh()->tier);
        $this->assertSame($raceProfile->id, $raceOrder->getRelation('profile')->id);

        // 4. Direct saveRelatedAttribute() when parent row no longer exists in DB fails cleanly with related_record_missing
        $ghostOrder = new RelOrder(['id' => 999999]);
        $ghostOrder->exists = true;

        try {
            EditableRelationSaver::saveRelatedAttribute(
                row: $ghostOrder,
                relationPath: 'profile',
                attribute: 'note',
                value: 'Orphan',
                request: Request::create('/rel-editable/has-one/set', 'POST'),
                config: null,
                explicitAuthorize: true,
                createIfMissing: true,
            );
            $this->fail('Expected ValidationException when locked parent is missing.');
        } catch (ValidationException $e) {
            $this->assertSame('There is no linked record to update yet.', $e->errors()['value'][0] ?? null);
        }

        // 5. Two different child rows sharing one missing parent HasOne (order.customer.profile) in a transactional batch
        $sharedCustomer = RelCustomer::create(['name' => 'Shared Cust', 'code' => 'SHARED-TX']);
        $sharedOrder = RelOrder::create(['rel_customer_id' => $sharedCustomer->id, 'order_number' => 'REL-SHARED-1', 'status' => 'pending']);
        RelOrderItem::create(['rel_order_id' => $sharedOrder->id, 'sku' => 'SHARED-A', 'qty' => 1]);
        RelOrderItem::create(['rel_order_id' => $sharedOrder->id, 'sku' => 'SHARED-B', 'qty' => 2]);

        Route::table('/rel-editable/nested-chain', RelNestedChainItemsTable::class)->name('rel.nested_chain');
        $chainRows = $this->getJson('/rel-editable/nested-chain')->assertOk()->json('data');
        $rowA = collect($chainRows)->firstWhere('cells.sku', 'SHARED-A');
        $rowB = collect($chainRows)->firstWhere('cells.sku', 'SHARED-B');

        $sharedTxBatch = $this->postJson('/rel-editable/nested-chain/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $rowA['_key'],
                    'column' => 'customer_bio',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Shared Bio'],
                ],
                [
                    'row_key' => $rowB['_key'],
                    'column' => 'customer_tier',
                    'interaction' => 'update',
                    'payload' => ['value' => 'diamond'],
                ],
            ],
        ])->assertOk();

        $sharedTxBatch->assertJsonPath('count', 2)
            ->assertJsonPath('updated_rows.0.cells.customer_bio', 'Shared Bio')
            ->assertJsonPath('updated_rows.0.cells.customer_tier', 'diamond')
            ->assertJsonPath('updated_rows.1.cells.customer_bio', 'Shared Bio')
            ->assertJsonPath('updated_rows.1.cells.customer_tier', 'diamond');

        $sharedProfiles = RelCustomerProfile::query()->where('rel_customer_id', $sharedCustomer->id)->get();
        $this->assertCount(1, $sharedProfiles);
        $this->assertSame('Shared Bio', $sharedProfiles[0]->bio);
        $this->assertSame('diamond', $sharedProfiles[0]->tier);

        // 4. Partial-batch mode (transactional: false) on both same-row and shared-parent missing HasOne
        $partialCustomer = RelCustomer::create(['name' => 'Partial Cust', 'code' => 'SHARED-PARTIAL']);
        $partialOrder = RelOrder::create(['rel_customer_id' => $partialCustomer->id, 'order_number' => 'REL-PARTIAL-1', 'status' => 'pending']);
        RelOrderItem::create(['rel_order_id' => $partialOrder->id, 'sku' => 'PARTIAL-A', 'qty' => 1]);
        RelOrderItem::create(['rel_order_id' => $partialOrder->id, 'sku' => 'PARTIAL-B', 'qty' => 2]);

        Route::table('/rel-editable/nested-chain-partial', RelNestedChainPartialItemsTable::class)->name('rel.nested_chain_partial');
        $partialRows = $this->getJson('/rel-editable/nested-chain-partial')->assertOk()->json('data');
        $partialRowA = collect($partialRows)->firstWhere('cells.sku', 'PARTIAL-A');
        $partialRowB = collect($partialRows)->firstWhere('cells.sku', 'PARTIAL-B');

        $partialSharedBatch = $this->postJson('/rel-editable/nested-chain-partial/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $partialRowA['_key'],
                    'column' => 'customer_bio',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Partial Bio'],
                ],
                [
                    'row_key' => $partialRowB['_key'],
                    'column' => 'customer_tier',
                    'interaction' => 'update',
                    'payload' => ['value' => 'silver'],
                ],
            ],
        ])->assertOk();

        $partialSharedBatch->assertJsonPath('ok', true)
            ->assertJsonPath('count', 2)
            ->assertJsonPath('updated_rows.0.cells.customer_bio', 'Partial Bio')
            ->assertJsonPath('updated_rows.0.cells.customer_tier', 'silver')
            ->assertJsonPath('updated_rows.1.cells.customer_bio', 'Partial Bio')
            ->assertJsonPath('updated_rows.1.cells.customer_tier', 'silver');

        $partialProfiles = RelCustomerProfile::query()->where('rel_customer_id', $partialCustomer->id)->get();
        $this->assertCount(1, $partialProfiles);
        $this->assertSame('Partial Bio', $partialProfiles[0]->bio);
        $this->assertSame('silver', $partialProfiles[0]->tier);

        // Same-row partial-batch mode updating two createIfMissing() attributes on one missing HasOne row
        $partialHasOneOrder = RelOrder::create(['order_number' => 'REL-PARTIAL-HO', 'status' => 'pending']);
        Route::table('/rel-editable/has-one-partial', RelHasOnePartialTable::class)->name('rel.has_one_partial');
        $partialHoRow = collect($this->getJson('/rel-editable/has-one-partial')->assertOk()->json('data'))
            ->firstWhere('cells.order_number', 'REL-PARTIAL-HO');

        $partialSameRowBatch = $this->postJson('/rel-editable/has-one-partial/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $partialHoRow['_key'],
                    'column' => 'profile_note',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Partial Note'],
                ],
                [
                    'row_key' => $partialHoRow['_key'],
                    'column' => 'profile_tier',
                    'interaction' => 'update',
                    'payload' => ['value' => 'bronze'],
                ],
            ],
        ])->assertOk();

        $partialSameRowBatch->assertJsonPath('ok', true)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.profile_note', 'Partial Note')
            ->assertJsonPath('updated_rows.0.cells.profile_tier', 'bronze');

        $partialHoProfiles = RelOrderProfile::query()->where('rel_order_id', $partialHasOneOrder->id)->get();
        $this->assertCount(1, $partialHoProfiles);
        $this->assertSame('Partial Note', $partialHoProfiles[0]->note);
        $this->assertSame('bronze', $partialHoProfiles[0]->tier);
    }

    public function test_with_default_has_one_and_intermediate_are_treated_as_missing(): void
    {
        Gate::policy(RelOrderWithDefaultProfile::class, RelOrderWithDefaultPolicy::class);
        Gate::policy(RelOrderProfile::class, RelOrderProfilePolicy::class);

        $order = RelOrderWithDefaultProfile::create(['order_number' => 'REL-DEF-1', 'status' => 'pending']);

        // Direct Column::resolveRelatedModel() treats unsaved withDefault() model as missing
        $loadedWithDefault = RelOrderWithDefaultProfile::query()->with(['profile'])->findOrFail($order->id);
        $this->assertNull(Column::resolveRelatedModel($loadedWithDefault, 'profile', throwOnInvalid: false));

        try {
            Column::resolveRelatedModel($loadedWithDefault, 'profile', throwOnInvalid: true);
            $this->fail('Expected ValidationException for unsaved withDefault() model.');
        } catch (ValidationException $e) {
            $this->assertSame('There is no linked record to update yet.', $e->errors()['value'][0] ?? null);
        }

        Route::table('/rel-editable/has-one-with-default', RelHasOneWithDefaultTable::class)->name('rel.has_one_with_default');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $creatorDisabled = new GenericUser(['id' => 2, 'role' => 'editor_no_create']);

        // 1. Unsaved withDefault() evaluates 'create' policy in schema & denies 403 before 409
        $deniedList = $this->actingAs($creatorDisabled)->getJson('/rel-editable/has-one-with-default')->assertOk()->json('data');
        $deniedRow = collect($deniedList)->firstWhere('cells.order_number', 'REL-DEF-1');
        $this->assertNotContains('update', $deniedRow['_interactions']['profile_note'] ?? []);
        $this->assertContains('update', $deniedRow['_interactions']['profile_strict_note'] ?? []);

        $this->actingAs($creatorDisabled)->postJson('/rel-editable/has-one-with-default/set', [
            'operation' => 'component_interaction',
            'row_key' => $deniedRow['_key'],
            'column' => 'profile_note',
            'interaction' => 'update',
            'version' => 'stale-version',
            'payload' => ['value' => 'Should 403'],
        ])->assertStatus(403);
        $this->assertSame(0, RelOrderProfile::query()->where('rel_order_id', $order->id)->count());

        // 2. Without createIfMissing(), unsaved withDefault() rejects with 422 related_record_missing
        $editorList = $this->actingAs($editor)->getJson('/rel-editable/has-one-with-default')->assertOk()->json('data');
        $editorRow = collect($editorList)->firstWhere('cells.order_number', 'REL-DEF-1');
        $this->assertContains('update', $editorRow['_interactions']['profile_note'] ?? []);

        $this->actingAs($editor)->postJson('/rel-editable/has-one-with-default/set', [
            'operation' => 'component_interaction',
            'row_key' => $editorRow['_key'],
            'column' => 'profile_strict_note',
            'interaction' => 'update',
            'payload' => ['value' => 'Strict Reject'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');
        $this->assertSame(0, RelOrderProfile::query()->where('rel_order_id', $order->id)->count());

        // 3. With createIfMissing(), batch updates insert exactly one row cleanly
        $this->actingAs($editor)->postJson('/rel-editable/has-one-with-default/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $editorRow['_key'],
                    'column' => 'profile_note',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Real persisted note'],
                ],
                [
                    'row_key' => $editorRow['_key'],
                    'column' => 'profile_tier',
                    'interaction' => 'update',
                    'payload' => ['value' => 'gold'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.profile_note', 'Real persisted note')
            ->assertJsonPath('updated_rows.0.cells.profile_tier', 'gold');

        $profiles = RelOrderProfile::query()->where('rel_order_id', $order->id)->get();
        $this->assertCount(1, $profiles);
        $this->assertSame('Real persisted note', $profiles[0]->note);
        $this->assertSame('gold', $profiles[0]->tier);

        // 4. Intermediate withDefault() BelongsTo is also treated as missing (422 related_record_missing)
        $orphanItem = RelOrderItemWithDefaultOrder::create(['rel_order_id' => null, 'sku' => 'DEF-ORPHAN', 'qty' => 1]);
        Route::table('/rel-editable/intermediate-with-default', RelIntermediateWithDefaultTable::class)->name('rel.intermediate_with_default');

        $orphanRow = $this->actingAs($editor)->getJson('/rel-editable/intermediate-with-default')->assertOk()->json('data.0');
        $this->actingAs($editor)->postJson('/rel-editable/intermediate-with-default/set', [
            'operation' => 'component_interaction',
            'row_key' => $orphanRow['_key'],
            'column' => 'order_profile_note',
            'interaction' => 'update',
            'payload' => ['value' => 'Should fail'],
        ])->assertStatus(422)
            ->assertJsonPath('errors.value.0', 'There is no linked record to update yet.');
        $this->assertSame(0, RelOrderProfile::query()->count() - 1);
        $this->assertNull($orphanItem->fresh()->rel_order_id);
    }

    public function test_save_foreign_key_fails_closed_with_scope_or_lookup_and_clears_relations_for_batch_dot_edits(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelCustomer::class, RelCustomerPolicy::class);

        $acme = RelCustomer::create(['name' => 'Acme', 'code' => 'ACME', 'country' => 'US']);
        $beta = RelCustomer::create(['name' => 'Beta', 'code' => 'BETA', 'country' => 'CA']);
        $order = RelOrder::create([
            'rel_customer_id' => $acme->id,
            'order_number' => 'REL-FK-GUARD',
            'status' => 'pending',
        ]);

        Route::table('/rel-editable/belongs-to', RelBelongsToTable::class)->name('rel.belongs_to');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $row = $this->getJson('/rel-editable/belongs-to')->assertOk()->json('data.0');

        // 1. Raw FK with scope or lookupColumn fails closed with 422 relation_not_editable without mutating DB
        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'raw_fk_with_scope',
            'interaction' => 'update',
            'payload' => ['value' => (string) $beta->id],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'This field cannot be edited directly here.');
        $this->assertSame($acme->id, $order->fresh()->rel_customer_id);

        $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'component_interaction',
            'row_key' => $row['_key'],
            'column' => 'raw_fk_with_lookup',
            'interaction' => 'update',
            'payload' => ['value' => 'BETA'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['value'])
            ->assertJsonPath('errors.value.0', 'This field cannot be edited directly here.');
        $this->assertSame($acme->id, $order->fresh()->rel_customer_id);

        // 2. Raw FK fallback in a batch followed by dot-relation edit updates the NEW customer, not stale cached customer
        $batch = $this->postJson('/rel-editable/belongs-to/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row['_key'],
                    'column' => 'customer_raw_fk_plain',
                    'interaction' => 'update',
                    'payload' => ['value' => (string) $beta->id],
                ],
                [
                    'row_key' => $row['_key'],
                    'column' => 'customer_name',
                    'interaction' => 'update',
                    'payload' => ['value' => 'Beta Renamed In Batch'],
                ],
            ],
        ])->assertOk();

        $batch->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.customer_raw_fk_plain', $beta->id)
            ->assertJsonPath('updated_rows.0.cells.customer_name', 'Beta Renamed In Batch');

        $this->assertSame($beta->id, $order->fresh()->rel_customer_id);
        $this->assertSame('Acme', $acme->fresh()->name);
        $this->assertSame('Beta Renamed In Batch', $beta->fresh()->name);

        // 3. Direct EditableRelationSaver::saveForeignKey() raw fallback clears cached relations on model
        $loadedOrder = RelOrder::query()->with(['customer'])->findOrFail($order->id);
        $this->assertTrue($loadedOrder->relationLoaded('customer'));

        EditableRelationSaver::saveForeignKey(
            row: $loadedOrder,
            foreignKeyOrRelation: 'rel_customer_id',
            lookupColumn: null,
            scope: null,
            value: $acme->id,
            request: Request::create('/rel-editable/belongs-to/set', 'POST'),
            config: null,
            explicitAuthorize: true,
        );

        $this->assertFalse($loadedOrder->relationLoaded('customer'));
        $this->assertSame($acme->id, $loadedOrder->customer->id);
    }

    public function test_sync_many_to_many_in_batch_preserves_pivot_state_and_clears_relation_cache(): void
    {
        Gate::policy(RelOrder::class, RelOrderPolicy::class);
        Gate::policy(RelTag::class, RelTagPolicy::class);

        $php = RelTag::create(['name' => 'PHP', 'slug' => 'php', 'is_active' => true]);
        $vue = RelTag::create(['name' => 'Vue', 'slug' => 'vue', 'is_active' => true]);
        $order = RelOrder::create(['order_number' => 'REL-BTM-BATCH', 'status' => 'pending', 'flags' => ['fast']]);
        $order->tags()->sync([$php->id]);

        Route::table('/rel-editable/belongs-to-many', RelBelongsToManyTable::class)->name('rel.belongs_to_many');

        $editor = new GenericUser(['id' => 1, 'role' => 'editor']);
        $this->actingAs($editor);

        $row = $this->getJson('/rel-editable/belongs-to-many')->assertOk()->json('data.0');

        // 1. Batch syncManyToMany followed by another edit on the same row preserves synced pivot state
        $batch1 = $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row['_key'],
                    'column' => 'tags',
                    'interaction' => 'update',
                    'payload' => ['value' => [(string) $vue->id]],
                ],
                [
                    'row_key' => $row['_key'],
                    'column' => 'flags',
                    'interaction' => 'update',
                    'payload' => ['value' => ['fast', 'insured']],
                ],
            ],
        ])->assertOk();

        $batch1->assertJsonPath('count', 1)
            ->assertJsonPath('updated_rows.0.cells.tags', [(string) $vue->id])
            ->assertJsonPath('updated_rows.0.cells.flags', ['fast', 'insured']);
        $this->assertSame([$vue->id], $order->fresh()->tags()->pluck('rel_tags.id')->all());

        // 2. Batch sync followed by syncWithoutDetaching on the same row preserves both without stale cache
        $batch2 = $this->postJson('/rel-editable/belongs-to-many/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $row['_key'],
                    'column' => 'tags',
                    'interaction' => 'update',
                    'payload' => ['value' => [(string) $vue->id]],
                ],
                [
                    'row_key' => $row['_key'],
                    'column' => 'tags_attach_only',
                    'interaction' => 'update',
                    'payload' => ['value' => [(string) $php->id]],
                ],
            ],
        ])->assertOk();

        $batch2->assertJsonPath('count', 1);
        $this->assertEqualsCanonicalizing(
            [(string) $vue->id, (string) $php->id],
            $batch2->json('updated_rows.0.cells.tags'),
        );
        $this->assertEqualsCanonicalizing(
            [$vue->id, $php->id],
            $order->fresh()->tags()->pluck('rel_tags.id')->all(),
        );

        // 3. Direct syncManyToMany unsets cached relation on regular sync and empty detach
        $loadedOrder = RelOrder::query()->with(['tags'])->findOrFail($order->id);
        $this->assertTrue($loadedOrder->relationLoaded('tags'));

        EditableRelationSaver::syncManyToMany(
            row: $loadedOrder,
            relation: 'tags',
            lookupColumn: null,
            detach: true,
            scope: null,
            values: [(string) $php->id],
            request: Request::create('/rel-editable/belongs-to-many/set', 'POST'),
            config: null,
            explicitAuthorize: true,
        );
        $this->assertFalse($loadedOrder->relationLoaded('tags'));
        $this->assertSame([$php->id], $loadedOrder->tags->pluck('id')->all());

        $this->assertTrue($loadedOrder->relationLoaded('tags'));
        EditableRelationSaver::syncManyToMany(
            row: $loadedOrder,
            relation: 'tags',
            lookupColumn: null,
            detach: true,
            scope: null,
            values: [],
            request: Request::create('/rel-editable/belongs-to-many/set', 'POST'),
            config: null,
            explicitAuthorize: true,
        );
        $this->assertFalse($loadedOrder->relationLoaded('tags'));
        $this->assertSame([], $loadedOrder->tags->pluck('id')->all());
    }

    public function test_select_cell_options_for_row_and_multiselect_overflow_schema_props(): void
    {
        $orderA = RelOrder::create(['order_number' => 'REL-OPT-A', 'status' => 'pending', 'flags' => ['php']]);
        $orderB = RelOrder::create(['order_number' => 'REL-OPT-B', 'status' => 'shipped', 'flags' => ['rust']]);

        Route::table('/rel-editable/row-options', RelRowOptionsTable::class)->name('rel.row_options');

        $res = $this->getJson('/rel-editable/row-options?q_flag=1')->assertOk();
        $columns = collect($res->json('schema.columns'))->keyBy('key');

        $this->assertNull($columns['row_scoped_single']['component']['props']['max_visible_tags']);
        $this->assertNull($columns['row_scoped_single']['component']['props']['modal_title']);

        $this->assertSame(3, $columns['multi_default_overflow']['component']['props']['max_visible_tags']);
        $this->assertNull($columns['multi_default_overflow']['component']['props']['modal_title']);

        $this->assertSame(2, $columns['row_scoped_multi']['component']['props']['max_visible_tags']);
        $this->assertSame('Scoped Flags', $columns['row_scoped_multi']['component']['props']['modal_title']);

        $this->assertSame(1, $columns['multi_clamped']['component']['props']['max_visible_tags']);
        $this->assertNull($columns['multi_clamped']['component']['props']['modal_title']);

        $this->assertNull($columns['multi_disabled_overflow']['component']['props']['max_visible_tags']);

        $rows = collect($res->json('data'));
        $rowA = $rows->firstWhere('cells.order_number', 'REL-OPT-A');
        $rowB = $rows->firstWhere('cells.order_number', 'REL-OPT-B');

        $this->assertSame([
            ['value' => 'a_opt', 'label' => 'A Option'],
            ['value' => 'shared', 'label' => 'Shared'],
        ], $rowA['_component_props']['row_scoped_single']['options']);
        $this->assertSame([
            ['value' => 'b_opt', 'label' => 'B Option'],
        ], $rowB['_component_props']['row_scoped_single']['options']);

        $this->assertSame([
            ['value' => 'php', 'label' => 'PHP (1)'],
            ['value' => 'vue', 'label' => 'Vue (1)'],
        ], $rowA['_component_props']['row_scoped_multi']['options']);
        $this->assertSame([
            ['value' => 'rust', 'label' => 'Rust (1)'],
        ], $rowB['_component_props']['row_scoped_multi']['options']);

        $this->assertSame(['options' => []], $rowA['_component_props']['row_scoped_empty']);
        $this->assertSame([
            ['value' => 'req_a', 'label' => 'Req A'],
        ], $rowA['_component_props']['row_scoped_req_first']['options']);
        $this->assertSame([
            ['value' => 'only_req', 'label' => 'Only Req (1)'],
        ], $rowA['_component_props']['row_scoped_req_only']['options']);

        // Cross-row option rejected with 422 on single select
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'row_scoped_single',
            'interaction' => 'update',
            'payload' => ['value' => 'b_opt'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);

        // Valid row-specific option succeeds on Row A
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'row_scoped_single',
            'interaction' => 'update',
            'payload' => ['value' => 'a_opt'],
        ])->assertOk()->assertJsonPath('row.cells.row_scoped_single', 'a_opt');
        $this->assertSame('a_opt', $orderA->fresh()->status);

        // Row A's option rejected on Row B
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowB['_key'],
            'column' => 'row_scoped_single',
            'interaction' => 'update',
            'payload' => ['value' => 'a_opt'],
        ])->assertStatus(422)->assertJsonValidationErrors(['value']);

        // Cross-row multi-select option rejected with 422
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'row_scoped_multi',
            'interaction' => 'update',
            'payload' => ['value' => ['rust']],
        ])->assertStatus(422)->assertJsonValidationErrors(['value.0']);

        // Valid row-specific multi-select options succeed
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'row_scoped_multi',
            'interaction' => 'update',
            'payload' => ['value' => ['php', 'vue']],
        ])->assertOk()->assertJsonPath('row.cells.row_scoped_multi', ['php', 'vue']);
        $this->assertSame(['php', 'vue'], $orderA->fresh()->flags);

        // Empty row-specific options reject any value
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowA['_key'],
            'column' => 'row_scoped_empty',
            'interaction' => 'update',
            'payload' => ['value' => ['anything']],
        ])->assertStatus(422)->assertJsonValidationErrors(['value.0']);

        // Batch interaction enforces per-row Rule::in validation for each row independently
        $this->postJson('/rel-editable/row-options/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [
                [
                    'row_key' => $rowA['_key'],
                    'column' => 'row_scoped_single',
                    'interaction' => 'update',
                    'payload' => ['value' => 'shared'],
                ],
                [
                    'row_key' => $rowB['_key'],
                    'column' => 'row_scoped_single',
                    'interaction' => 'update',
                    'payload' => ['value' => 'a_opt'],
                ],
            ],
        ])->assertStatus(422);
        $this->assertSame('a_opt', $orderA->fresh()->status);
        $this->assertSame('shipped', $orderB->fresh()->status);
    }

    private function expectInvalidMorphConfig(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }
}

abstract class RelAbstractModel extends Model
{
    protected $table = 'rel_orders';
}

final class RelCustomer extends Model
{
    protected $table = 'rel_customers';

    protected $guarded = [];

    public function profile(): HasOne
    {
        return $this->hasOne(RelCustomerProfile::class, 'rel_customer_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(RelOrder::class, 'rel_customer_id');
    }

    public function orderItems(): HasManyThrough
    {
        return $this->hasManyThrough(RelOrderItem::class, RelOrder::class, 'rel_customer_id', 'rel_order_id', 'id', 'id');
    }
}

final class RelCustomerProfile extends Model
{
    protected $table = 'rel_customer_profiles';

    protected $guarded = [];
}

final class RelOrder extends Model
{
    protected $table = 'rel_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'flags' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(RelCustomer::class, 'rel_customer_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(RelOrderProfile::class, 'rel_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RelOrderItem::class, 'rel_order_id');
    }

    public function lineEntries(): HasMany
    {
        return $this->hasMany(RelOrderItem::class, 'rel_order_id');
    }

    public function shippingCarrier(): HasOneThrough
    {
        return $this->hasOneThrough(RelCarrier::class, RelShipment::class, 'rel_order_id', 'rel_shipment_id', 'id', 'id');
    }

    public function attachment(): MorphOne
    {
        return $this->morphOne(RelAttachment::class, 'attachable');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(RelComment::class, 'commentable');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(RelTag::class, 'rel_order_tag', 'rel_order_id', 'rel_tag_id');
    }

    public function labels(): MorphToMany
    {
        return $this->morphToMany(RelLabel::class, 'labelable', 'rel_labelables', 'labelable_id', 'rel_label_id');
    }
}

final class RelOrderWithDefaultProfile extends Model
{
    protected $table = 'rel_orders';

    protected $guarded = [];

    public function profile(): HasOne
    {
        return $this->hasOne(RelOrderProfile::class, 'rel_order_id')
            ->withDefault(['note' => 'Default note', 'tier' => 'free']);
    }
}

final class RelOrderWithDefaultPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, RelOrderWithDefaultProfile $order): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, RelOrderWithDefaultProfile $order): bool
    {
        return in_array($user->role, ['editor', 'editor_no_create'], true);
    }
}

final class RelOrderProfile extends Model
{
    protected $table = 'rel_order_profiles';

    protected $guarded = [];
}

final class RelOrderItem extends Model
{
    protected $table = 'rel_order_items';

    protected $guarded = [];

    public function order(): BelongsTo
    {
        return $this->belongsTo(RelOrder::class, 'rel_order_id');
    }
}

final class RelOrderItemWithDefaultOrder extends Model
{
    protected $table = 'rel_order_items';

    protected $guarded = [];

    public function order(): BelongsTo
    {
        return $this->belongsTo(RelOrder::class, 'rel_order_id')
            ->withDefault(['order_number' => 'DEFAULT-ORDER']);
    }
}

final class RelShipment extends Model
{
    protected $table = 'rel_shipments';

    protected $guarded = [];
}

final class RelCarrier extends Model
{
    protected $table = 'rel_carriers';

    protected $guarded = [];
}

final class RelTag extends Model
{
    protected $table = 'rel_tags';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}

final class RelAttachment extends Model
{
    protected $table = 'rel_attachments';

    protected $guarded = [];
}

final class RelComment extends Model
{
    protected $table = 'rel_comments';

    protected $guarded = [];
}

final class RelLabel extends Model
{
    protected $table = 'rel_labels';

    protected $guarded = [];

    public function orders(): MorphedByMany|MorphToMany
    {
        return $this->morphedByMany(RelOrder::class, 'labelable', 'rel_labelables', 'rel_label_id', 'labelable_id');
    }
}

final class RelActivityLog extends Model
{
    protected $table = 'rel_activity_logs';

    protected $guarded = [];

    public function subject(): MorphTo
    {
        return $this->morphTo('subject');
    }
}

final class RelOrderPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, RelOrder $order): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, RelOrder $order): bool
    {
        return in_array($user->role, ['editor', 'editor_no_create'], true);
    }
}

final class RelCustomerPolicy
{
    public function view(GenericUser $user, RelCustomer $customer): bool
    {
        return $customer->name !== 'Blocked Cust';
    }

    public function update(GenericUser $user, RelCustomer $customer): bool
    {
        return $user->role === 'editor' && $customer->name !== 'Blocked Cust';
    }
}

final class RelOrderProfilePolicy
{
    public function create(GenericUser $user): bool
    {
        return $user->role === 'editor';
    }

    public function update(GenericUser $user, RelOrderProfile $profile): bool
    {
        return in_array($user->role, ['editor', 'editor_no_create'], true);
    }
}

final class RelTagPolicy
{
    public function view(GenericUser $user, RelTag $tag): bool
    {
        return $tag->name !== 'Secret';
    }
}

final class RelActivityLogPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(?GenericUser $user, RelActivityLog $log): bool
    {
        return $user !== null;
    }

    public function update(GenericUser $user, RelActivityLog $log): bool
    {
        return $user->role === 'editor';
    }
}

final class RelAttachmentPolicy
{
    public function create(GenericUser $user): bool
    {
        return $user->role === 'editor';
    }

    public function update(GenericUser $user, RelAttachment $attachment): bool
    {
        return $user->role === 'editor';
    }
}

final class RelLabelPolicy
{
    public function viewAny(?GenericUser $user): bool
    {
        return $user !== null;
    }

    public function view(GenericUser $user, RelLabel $label): bool
    {
        return $label->name !== 'Blocked Label';
    }

    public function update(GenericUser $user, RelLabel $label): bool
    {
        return $user->role === 'editor';
    }
}

final class RelBelongsToTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrder::query()->with(['customer']);
    }

    public function columns(): array
    {
        $byIdOptions = static fn (): array => RelCustomer::query()->pluck('name', 'id')->all();
        $byCodeOptions = static fn (): array => RelCustomer::query()->pluck('name', 'code')->all();

        return [
            TextColumn::make('order_number'),
            Column::make('customer_name')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('customer_rel_id')
                ->component(
                    SelectCell::make()
                        ->options($byIdOptions)
                        ->nullable()
                        ->saveForeignKey('customer'),
                ),
            Column::make('customer_rel_code')
                ->component(
                    SelectCell::make()
                        ->options($byCodeOptions)
                        ->saveForeignKey(
                            'customer',
                            lookupColumn: 'code',
                            scope: static fn (Builder $query) => $query->where('country', 'US'),
                        ),
                ),
            Column::make('customer_raw_fk')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(
                    SelectCell::make()
                        ->options($byIdOptions)
                        ->saveForeignKey('rel_customer_id'),
                ),
            Column::make('customer_raw_fk_plain')
                ->attribute('rel_customer_id')
                ->component(
                    SelectCell::make()
                        ->options($byIdOptions)
                        ->saveForeignKey('rel_customer_id'),
                ),
            Column::make('raw_fk_with_scope')
                ->component(
                    SelectCell::make()
                        ->options($byIdOptions)
                        ->saveForeignKey('rel_customer_id', scope: static fn (Builder $query) => $query->where('country', 'US')),
                ),
            Column::make('raw_fk_with_lookup')
                ->component(
                    SelectCell::make()
                        ->options($byCodeOptions)
                        ->saveForeignKey('rel_customer_id', lookupColumn: 'code'),
                ),
            Column::make('invalid_fk_has_one')
                ->component(
                    SelectCell::make()
                        ->options($byIdOptions)
                        ->saveForeignKey('profile'),
                ),
            Column::make('create_missing_belongs_to')
                ->attribute('customer.name')
                ->component(EditableTextCell::make()->createIfMissing(['code' => 'AUTO'])),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderPolicy::class);
    }
}

final class RelHasOneTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrder::query()->with(['profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('profile_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['rel_order_id' => 999999, 'tier' => 'silver']),
                ),
            Column::make('profile_tier')
                ->attribute('profile.tier')
                ->with(['profile'])
                ->component(EditableTextCell::make()->createIfMissing()),
            Column::make('profile_closure_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(static fn (mixed $value, Request $request, Model $row): array => [
                            'tier' => 'closure:'.$row->getAttribute('order_number').':'.(string) $value,
                        ]),
                ),
            Column::make('profile_strict_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderPolicy::class);
    }
}

final class RelHasOnePartialTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrder::query()->with(['profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('profile_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(EditableTextCell::make()->createIfMissing(['tier' => 'silver'])),
            Column::make('profile_tier')
                ->attribute('profile.tier')
                ->with(['profile'])
                ->component(EditableTextCell::make()->createIfMissing()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderPolicy::class);
        $config->allowBatchCellEditing(enabled: true, transactional: false);
    }
}

final class RelHasOneWithDefaultTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrderWithDefaultProfile::query()->with(['profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('profile_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(EditableTextCell::make()->createIfMissing(['tier' => 'silver'])),
            Column::make('profile_tier')
                ->attribute('profile.tier')
                ->with(['profile'])
                ->component(EditableTextCell::make()->createIfMissing()),
            Column::make('profile_strict_note')
                ->attribute('profile.note')
                ->with(['profile'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderWithDefaultPolicy::class);
    }
}

final class RelIntermediateWithDefaultTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrderItemWithDefaultOrder::query()->with(['order.profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('order_profile_note')
                ->attribute('order.profile.note')
                ->with(['order.profile'])
                ->component(EditableTextCell::make()->createIfMissing()),
        ];
    }
}

final class RelHasManyTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrder::query()->with(['items']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('items_sku')
                ->attribute('lineEntries.sku')
                ->with(['lineEntries'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('items_sku_create')
                ->attribute('lineEntries.sku')
                ->with(['lineEntries'])
                ->component(EditableTextCell::make()->createIfMissing()),
            Column::make('first_item_sku')
                ->value(static fn (RelOrder $o): ?string => $o->items->first()?->sku)
                ->with(['items'])
                ->component(
                    EditableTextCell::make()->saveUsing(static function (RelOrder $order, mixed $value): void {
                        $first = $order->items()->first();

                        if ($first !== null) {
                            $first->update(['sku' => $value]);
                        }
                    }),
                ),
        ];
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->detail(static function (RowDetail $detail, RelOrder $order): void {
                $detail->subTable('items', RelOrderItemsSubTable::class, static function (RelOrderItemsSubTable $sub) use ($order): void {
                    $sub->forOrderId($order->id);
                });
            });
    }
}

final class RelOrderItemsSubTable extends AbstractTable
{
    private ?int $orderId = null;

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function forOrderId(int $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function query(): Builder
    {
        /** @var RelOrder|null $parent */
        $parent = $this->context()->parent('order');
        $id = $parent?->id ?? $this->orderId;

        return RelOrderItem::query()->when($id !== null, static fn (Builder $q) => $q->where('rel_order_id', $id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            NumberColumn::make('qty')->component(EditableNumberCell::make()),
        ];
    }
}

final class RelBelongsToManyTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrder::query();
    }

    public function columns(): array
    {
        $idOptions = static fn (): array => RelTag::query()->pluck('name', 'id')->all();
        $slugOptions = static fn (): array => RelTag::query()->pluck('name', 'slug')->all();

        return [
            TextColumn::make('order_number'),
            Column::make('flags')
                ->component(
                    SelectCell::make()
                        ->options(['fast' => 'Fast', 'insured' => 'Insured'])
                        ->multiple(),
                ),
            Column::make('tags')
                ->component(
                    SelectCell::make()
                        ->options($idOptions)
                        ->multiple()
                        ->syncRelation('tags'),
                ),
            Column::make('tags_attach_only')
                ->value(static fn (RelOrder $o): array => $o->tags->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all())
                ->with(['tags'])
                ->component(
                    SelectCell::make()
                        ->options($idOptions)
                        ->multiple()
                        ->syncRelation('tags', detach: false),
                ),
            Column::make('tags_by_slug')
                ->value(static fn (RelOrder $o): array => $o->tags->pluck('slug')->all())
                ->with(['tags'])
                ->component(
                    SelectCell::make()
                        ->options($slugOptions)
                        ->multiple()
                        ->syncRelation(
                            'tags',
                            lookupColumn: 'slug',
                            scope: static fn (Builder $query) => $query->where('is_active', true),
                        ),
                ),
            Column::make('tags_required_min')
                ->value(static fn (RelOrder $o): array => $o->tags->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all())
                ->with(['tags'])
                ->component(
                    SelectCell::make()
                        ->options($idOptions)
                        ->multiple()
                        ->rules(['required', 'min:1'])
                        ->syncRelation('tags'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderPolicy::class);
    }
}

final class RelHasOneThroughTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrder::query()->with(['shippingCarrier']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('carrier_name')
                ->attribute('shippingCarrier.name')
                ->with(['shippingCarrier'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('carrier_name_create')
                ->attribute('shippingCarrier.name')
                ->with(['shippingCarrier'])
                ->component(EditableTextCell::make()->createIfMissing()),
        ];
    }
}

final class RelHasManyThroughTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelCustomer::query()->with(['orderItems']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name'),
            Column::make('order_items_sku')
                ->attribute('orderItems.sku')
                ->with(['orderItems'])
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }
}

final class RelMorphToNestedTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelActivityLog::query()->with(['subject']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('summary'),
            Column::make('subject_customer_name')
                ->attribute('subject.customer.name')
                ->component(EditableTextCell::make()->allowRelationSave()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelActivityLogPolicy::class);
    }
}

final class RelMorphToTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelActivityLog::query();
    }

    public function columns(): array
    {
        $morphMap = [
            'order' => RelOrder::class,
            'customer' => RelCustomer::class,
        ];

        $pkOptions = static function (): array {
            $opts = [];

            foreach (RelOrder::query()->get() as $order) {
                $opts["order:{$order->id}"] = $order->order_number;
            }

            foreach (RelCustomer::query()->get() as $customer) {
                $opts["customer:{$customer->id}"] = $customer->name;
            }

            return $opts;
        };

        $codeOptions = static function (): array {
            $opts = [];

            foreach (RelOrder::query()->get() as $order) {
                $opts["order:{$order->order_number}"] = $order->order_number;
            }

            return $opts;
        };

        return [
            TextColumn::make('summary'),
            Column::make('subject_target')
                ->component(
                    SelectCell::make()
                        ->options($pkOptions)
                        ->nullable()
                        ->saveMorphRelation('subject', $morphMap),
                ),
            Column::make('subject_target_code')
                ->component(
                    SelectCell::make()
                        ->options($codeOptions)
                        ->saveMorphRelation(
                            'subject',
                            ['order' => RelOrder::class],
                            lookupColumn: 'order_number',
                            scope: static fn (Builder $query, string $alias) => $alias === 'order' ? $query->where('status', 'pending') : $query,
                        ),
                ),
            Column::make('subject_target_unrestricted_rules')
                ->component(
                    SelectCell::make()
                        ->options($pkOptions)
                        ->rules(['value' => ['required', 'string']])
                        ->saveMorphRelation('subject', $morphMap),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelActivityLogPolicy::class);
    }
}

final class RelMorphAllTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelOrder::query()->with(['attachment', 'comments', 'labels']);
    }

    public function columns(): array
    {
        $labelOptions = static fn (): array => RelLabel::query()->pluck('name', 'id')->all();

        return [
            TextColumn::make('order_number'),
            Column::make('attachment_label')
                ->attribute('attachment.label')
                ->with(['attachment'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing([
                            'attachable_type' => 'SpoofedClass',
                            'attachable_id' => 999999,
                            'disk' => 'archive',
                        ]),
                ),
            Column::make('attachment_disk')
                ->attribute('attachment.disk')
                ->with(['attachment'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['label' => 'Fallback.pdf']),
                ),
            Column::make('comments_body')
                ->attribute('comments.body')
                ->with(['comments'])
                ->component(EditableTextCell::make()->allowRelationSave()),
            Column::make('labels')
                ->with(['labels'])
                ->component(
                    SelectCell::make()
                        ->options($labelOptions)
                        ->multiple()
                        ->syncRelation('labels'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelOrderPolicy::class);
    }
}

final class RelMorphedByManyTable extends AbstractTable
{
    public function query(): Builder
    {
        return RelLabel::query()->with(['orders']);
    }

    public function columns(): array
    {
        $orderOptions = static fn (): array => RelOrder::query()->pluck('order_number', 'id')->all();

        return [
            TextColumn::make('name'),
            Column::make('orders')
                ->with(['orders'])
                ->component(
                    SelectCell::make()
                        ->options($orderOptions)
                        ->multiple()
                        ->syncRelation('orders'),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(RelLabelPolicy::class);
    }
}

final class RelNestedChainItemsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrderItem::query()->with(['order.customer.profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('customer_bio')
                ->attribute('order.customer.profile.bio')
                ->with(['order.customer.profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['tier' => 'enterprise']),
                ),
            Column::make('customer_tier')
                ->attribute('order.customer.profile.tier')
                ->with(['order.customer.profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['bio' => 'Auto bio']),
                ),
        ];
    }
}

final class RelNestedChainPartialItemsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrderItem::query()->with(['order.customer.profile']);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            Column::make('customer_bio')
                ->attribute('order.customer.profile.bio')
                ->with(['order.customer.profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['tier' => 'enterprise']),
                ),
            Column::make('customer_tier')
                ->attribute('order.customer.profile.tier')
                ->with(['order.customer.profile'])
                ->component(
                    EditableTextCell::make()
                        ->createIfMissing(['bio' => 'Auto bio']),
                ),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->allowBatchCellEditing(enabled: true, transactional: false);
    }
}

final class RelRowOptionsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function query(): Builder
    {
        return RelOrder::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('row_scoped_single')
                ->attribute('status')
                ->component(
                    SelectCell::make()
                        ->optionsForRow(static fn (RelOrder $row): array => $row->order_number === 'REL-OPT-A'
                            ? ['a_opt' => 'A Option', 'shared' => 'Shared']
                            : ['b_opt' => 'B Option'])
                        ->saveUsing(static function (RelOrder $row, mixed $value): void {
                            $row->forceFill(['status' => (string) $value])->save();
                        }),
                ),
            Column::make('row_scoped_multi')
                ->attribute('flags')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->modalTitle('  Scoped Flags  ')
                        ->optionsForRow(static fn (RelOrder $row, Request $request): array => $row->order_number === 'REL-OPT-A'
                            ? [
                                'php' => 'PHP ('.$request->query('q_flag', '0').')',
                                'vue' => 'Vue ('.$request->query('q_flag', '0').')',
                            ]
                            : [
                                'rust' => 'Rust ('.$request->query('q_flag', '0').')',
                            ])
                        ->saveUsing(static function (RelOrder $row, mixed $value): void {
                            $row->forceFill(['flags' => is_array($value) ? $value : []])->save();
                        }),
                ),
            Column::make('multi_default_overflow')
                ->attribute('flags')
                ->component(SelectCell::make()->multiple()->options(['php' => 'PHP'])),
            Column::make('multi_clamped')
                ->attribute('flags')
                ->component(SelectCell::make()->multiple()->maxVisibleTags(0)->modalTitle('   ')->options(['php' => 'PHP'])),
            Column::make('multi_disabled_overflow')
                ->attribute('flags')
                ->component(SelectCell::make()->multiple()->maxVisibleTags(null)->options(['php' => 'PHP'])),
            Column::make('row_scoped_empty')
                ->attribute('flags')
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->optionsForRow(static fn (): array => []),
                ),
            Column::make('row_scoped_req_first')
                ->attribute('status')
                ->component(
                    SelectCell::make()
                        ->optionsForRow(static fn (Request $request, RelOrder $row): array => $row->order_number === 'REL-OPT-A'
                            ? ['req_a' => 'Req A']
                            : ['req_b' => 'Req B']),
                ),
            Column::make('row_scoped_req_only')
                ->attribute('status')
                ->component(
                    SelectCell::make()
                        ->optionsForRow(static fn (Request $request): array => [
                            'only_req' => 'Only Req ('.$request->query('q_flag', '0').')',
                        ]),
                ),
        ];
    }
}
