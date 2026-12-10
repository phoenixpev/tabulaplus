<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_scheduled_exports')) {
            return;
        }

        Schema::create('tabula_scheduled_exports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('table_class', 255);
            $table->string('owner_type', 128);
            $table->string('owner_id', 64);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('saved_view_id', 64)->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('name', 120);
            $table->string('format', 32);
            $table->json('columns')->nullable();
            $table->json('state');
            $table->json('execution_meta')->nullable();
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
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();

            $table->index(['is_enabled', 'next_run_at'], 'tabula_sched_due_idx');
            $table->index(['table_name', 'owner_type', 'owner_id', 'tenant_scope'], 'tabula_sched_owner_idx');
            $table->index(['tenant_scope', 'is_enabled'], 'tabula_sched_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_scheduled_exports');
    }
};
