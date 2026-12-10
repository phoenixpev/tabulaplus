<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('tabula.security.break_glass.audit_table', 'tabula_pii_reveal_audits');
        $connection = config('tabula.security.break_glass.database_connection');
        $conn = is_string($connection) && $connection !== '' ? $connection : null;

        Schema::connection($conn)->create($tableName, function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('event_type', 32)->index();
            $table->string('outcome', 32)->index();
            $table->string('table_class', 255);
            $table->string('table_name', 128)->index();
            $table->string('column_key', 128)->index();
            $table->string('column_label', 255)->nullable();
            $table->string('row_key_hash', 64)->index();
            $table->string('tenant_id', 128)->nullable()->index();
            $table->string('actor_id', 128)->index();
            $table->string('actor_type', 128)->nullable();
            $table->string('actor_identifier', 128)->nullable();
            $table->string('reason_code', 128)->nullable()->index();
            $table->text('reason_note')->nullable();
            $table->unsignedInteger('ttl_seconds')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent_hash', 64)->nullable();
            $table->string('request_id', 128)->nullable();
            $table->string('parent_audit_id', 64)->nullable()->index();
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['tenant_id', 'table_name', 'created_at'], 'tabula_pii_aud_tenant_tbl_idx');
            $table->index(['actor_id', 'created_at'], 'tabula_pii_aud_actor_idx');
            $table->index(['row_key_hash', 'column_key'], 'tabula_pii_aud_row_col_idx');
        });
    }

    public function down(): void
    {
        $tableName = (string) config('tabula.security.break_glass.audit_table', 'tabula_pii_reveal_audits');
        $connection = config('tabula.security.break_glass.database_connection');
        $conn = is_string($connection) && $connection !== '' ? $connection : null;

        Schema::connection($conn)->dropIfExists($tableName);
    }
};
