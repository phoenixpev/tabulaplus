<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_table_alerts')) {
            return;
        }

        Schema::create('tabula_table_alerts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('table_class', 255);
            $table->string('owner_type', 128);
            $table->string('owner_id', 64);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('saved_view_id', 64)->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('name', 120);
            $table->json('state');
            $table->json('execution_meta')->nullable();
            $table->string('metric_key', 128);
            $table->string('operator', 32);
            $table->decimal('threshold', 20, 6);
            $table->boolean('only_on_state_change')->default(true);
            $table->boolean('notify_on_recovery')->default(false);
            $table->unsignedInteger('cooldown_minutes')->default(60);
            $table->string('cadence_preset', 32);
            $table->json('cadence_config');
            $table->string('cron_expression', 64);
            $table->string('timezone', 64)->default('UTC');
            $table->string('channel', 64)->default('mail');
            $table->json('recipients')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('status', 32)->default('active');
            $table->string('paused_reason', 64)->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->boolean('is_in_alert_state')->default(false);
            $table->decimal('last_value', 20, 6)->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamp('last_triggered_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();

            $table->index(['is_enabled', 'next_run_at'], 'tabula_alerts_due_idx');
            $table->index(['table_name', 'owner_type', 'owner_id', 'tenant_scope'], 'tabula_alerts_owner_idx');
            $table->index(['tenant_scope', 'is_enabled'], 'tabula_alerts_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_table_alerts');
    }
};
