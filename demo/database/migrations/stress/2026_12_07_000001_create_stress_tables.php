<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = true;

    protected $connection = 'stress';

    public function up(): void
    {
        $schema = Schema::connection('stress');

        $schema->create('stress_regions', static function (Blueprint $table): void {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name', 80);
            $table->string('hub_timezone', 64);
            $table->timestamps();
        });

        $schema->create('stress_organizations', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('region_id')->constrained('stress_regions')->cascadeOnDelete();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('tier', 24);
            $table->unsignedInteger('sla_hours');
            $table->timestamps();

            $table->index('region_id', 'stress_orgs_region_idx');
        });

        $schema->create('stress_warehouses', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('region_id')->constrained('stress_regions')->cascadeOnDelete();
            $table->string('code', 24)->unique();
            $table->string('name', 120);
            $table->string('city', 80);
            $table->string('country_code', 4);
            $table->timestamps();

            $table->index('region_id', 'stress_wh_region_idx');
        });

        $schema->create('stress_carriers', static function (Blueprint $table): void {
            $table->id();
            $table->string('code', 24)->unique();
            $table->string('name', 120);
            $table->string('service_class', 16);
            $table->unsignedSmallInteger('on_time_rate');
            $table->timestamps();
        });

        $schema->create('stress_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('name', 64);
            $table->string('tone', 16);
            $table->timestamps();
        });

        $schema->create('stress_shipments', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('reference_code', 24)->unique();
            $table->foreignId('organization_id')->constrained('stress_organizations');
            $table->foreignId('warehouse_id')->constrained('stress_warehouses');
            $table->foreignId('carrier_id')->constrained('stress_carriers');
            $table->string('status', 32);
            $table->string('priority', 16);
            $table->string('service_tier', 24);
            $table->unsignedBigInteger('declared_value_cents');
            $table->unsignedInteger('weight_grams');
            $table->unsignedTinyInteger('risk_score');
            $table->boolean('is_insured');
            $table->boolean('requires_signature');
            $table->json('metadata');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('eta_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['deleted_at', 'id'], 'stress_shipments_deleted_id_idx');
            $table->index(['status', 'id'], 'stress_shipments_status_id_idx');
            $table->index(['priority', 'id'], 'stress_shipments_priority_id_idx');
            $table->index(['organization_id', 'id'], 'stress_shipments_org_id_idx');
            $table->index(['warehouse_id', 'id'], 'stress_shipments_wh_id_idx');
            $table->index(['carrier_id', 'id'], 'stress_shipments_carrier_id_idx');
            $table->index(['declared_value_cents', 'id'], 'stress_shipments_value_id_idx');
            $table->index(['risk_score', 'id'], 'stress_shipments_risk_id_idx');
            $table->index(['dispatched_at', 'id'], 'stress_shipments_dispatched_id_idx');
            $table->index(['status', 'priority', 'id'], 'stress_shipments_status_priority_id_idx');
        });

        $connection = $schema->getConnection();

        if ($connection->getDriverName() === 'sqlite') {
            // Leading deleted_at lets SQLite satisfy SoftDeletes + sort/search indexes without temp B-tree sorts.
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_ref_nocase_idx ON stress_shipments (deleted_at, reference_code COLLATE NOCASE, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_value_id_idx ON stress_shipments (deleted_at, declared_value_cents, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_risk_id_idx ON stress_shipments (deleted_at, risk_score, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_dispatched_id_idx ON stress_shipments (deleted_at, dispatched_at, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_status_id_idx ON stress_shipments (deleted_at, status, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_priority_id_idx ON stress_shipments (deleted_at, priority, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_status_priority_id_idx ON stress_shipments (deleted_at, status, priority, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_org_id_idx ON stress_shipments (deleted_at, organization_id, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_wh_id_idx ON stress_shipments (deleted_at, warehouse_id, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_carrier_id_idx ON stress_shipments (deleted_at, carrier_id, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_ref_id_idx ON stress_shipments (deleted_at, reference_code, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_service_tier_id_idx ON stress_shipments (deleted_at, service_tier, id)');
            $connection->statement('CREATE INDEX IF NOT EXISTS stress_shipments_active_status_risk_id_idx ON stress_shipments (deleted_at, status, risk_score, id)');
            $connection->statement("CREATE INDEX IF NOT EXISTS stress_shipments_active_dispatched_coalesce_id_idx ON stress_shipments (deleted_at, COALESCE(dispatched_at, '9999-12-31 23:59:59'), id)");
        }

        $schema->create('stress_customs_declarations', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id')->unique()->constrained('stress_shipments')->cascadeOnDelete();
            $table->string('declaration_number', 32);
            $table->string('clearance_status', 16);
            $table->unsignedInteger('duty_cents');
            $table->string('broker_name', 64);
            $table->timestamps();

            $table->index(['clearance_status', 'shipment_id'], 'stress_customs_status_shipment_idx');
        });

        $schema->create('stress_shipment_legs', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id')->constrained('stress_shipments')->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->string('origin_code', 12);
            $table->string('destination_code', 12);
            $table->string('transport_mode', 16);
            $table->string('status', 16);
            $table->unsignedInteger('distance_km');
            $table->timestamps();

            $table->index(['shipment_id', 'sequence'], 'stress_legs_shipment_seq_idx');
        });

        $schema->create('stress_shipment_tag', static function (Blueprint $table): void {
            $table->foreignId('shipment_id')->constrained('stress_shipments')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('stress_tags')->cascadeOnDelete();
            $table->string('assigned_by', 32);

            $table->primary(['shipment_id', 'tag_id']);
            $table->index(['tag_id', 'shipment_id'], 'stress_shipment_tag_reverse_idx');
        });

        $schema->create('stress_audit_notes', static function (Blueprint $table): void {
            $table->id();
            $table->string('notable_type', 120);
            $table->unsignedBigInteger('notable_id');
            $table->string('author', 64);
            $table->string('category', 24);
            $table->string('body', 255);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['notable_type', 'notable_id', 'id'], 'stress_audit_notes_notable_idx');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('stress');

        $schema->dropIfExists('stress_audit_notes');
        $schema->dropIfExists('stress_shipment_tag');
        $schema->dropIfExists('stress_shipment_legs');
        $schema->dropIfExists('stress_customs_declarations');
        $schema->dropIfExists('stress_shipments');
        $schema->dropIfExists('stress_tags');
        $schema->dropIfExists('stress_carriers');
        $schema->dropIfExists('stress_warehouses');
        $schema->dropIfExists('stress_organizations');
        $schema->dropIfExists('stress_regions');
    }
};
