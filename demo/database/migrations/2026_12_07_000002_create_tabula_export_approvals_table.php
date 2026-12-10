<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_export_approvals')) {
            return;
        }

        Schema::create('tabula_export_approvals', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128)->index();
            $table->string('tenant_scope', 128)->nullable()->index();
            $table->string('owner_id', 128)->index();
            $table->string('status', 32)->default('pending_approval')->index();
            $table->unsignedInteger('row_count')->default(0);
            $table->string('format', 32);
            $table->string('reason_code', 128)->nullable();
            $table->text('reason_note')->nullable();
            $table->longText('payload');
            $table->string('decided_by', 128)->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['tenant_scope', 'status', 'expires_at'], 'tabula_exp_approvals_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_export_approvals');
    }
};
