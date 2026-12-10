<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_export_quota_events')) {
            return;
        }

        Schema::create('tabula_export_quota_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('actor_id', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->unsignedInteger('row_count');
            $table->string('status', 16)->default('reserved');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['actor_id', 'status', 'created_at'], 'tabula_exp_quota_actor_idx');
            $table->index(['tenant_scope', 'status', 'created_at'], 'tabula_exp_quota_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_export_quota_events');
    }
};
