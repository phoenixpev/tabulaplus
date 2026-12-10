<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_export_audits')) {
            return;
        }

        Schema::create('tabula_export_audits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('fingerprint', 64)->index();
            $table->string('table_class', 255);
            $table->string('table_name', 128)->index();
            $table->string('tenant_scope', 128)->nullable()->index();
            $table->string('actor_id', 128)->index();
            $table->string('actor_type', 128)->nullable();
            $table->string('actor_identifier', 128)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent_hash', 64)->nullable();
            $table->string('format', 32);
            $table->string('scope', 32);
            $table->string('mode', 32);
            $table->string('status', 32)->index();
            $table->unsignedInteger('row_count')->default(0);
            $table->json('columns');
            $table->string('redaction_profile', 128)->nullable();
            $table->json('redacted_columns')->nullable();
            $table->json('filter_snapshot')->nullable();
            $table->string('reason_code', 128)->nullable()->index();
            $table->text('reason_note')->nullable();
            $table->string('approval_status', 32)->default('not_required')->index();
            $table->string('approved_by', 128)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_scope', 'table_name', 'created_at'], 'tabula_exp_audits_tenant_tbl_idx');
            $table->index(['actor_id', 'created_at'], 'tabula_exp_audits_actor_idx');
            $table->index('created_at', 'tabula_exp_audits_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_export_audits');
    }
};
