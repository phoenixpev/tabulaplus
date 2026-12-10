<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_approval_requests')) {
            return;
        }

        Schema::create('tabula_approval_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('chain_key', 120);
            $table->string('subject_type', 160);
            $table->string('subject_id', 64);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedSmallInteger('submission_attempt')->default(1);
            $table->string('current_stage_key', 120)->nullable();
            $table->unsignedSmallInteger('stage_attempt')->default(1);
            $table->unsignedSmallInteger('quorum_current')->default(0);
            $table->unsignedSmallInteger('quorum_required')->default(1);
            $table->string('maker_type', 160)->nullable();
            $table->string('maker_id', 64)->nullable();
            $table->string('submitted_by_type', 160)->nullable();
            $table->string('submitted_by_id', 64)->nullable();
            $table->string('submitted_by_label', 160)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->text('submission_note')->nullable();
            $table->string('external_driver', 80)->nullable();
            $table->string('external_reference_id', 160)->nullable();
            $table->string('external_reference_url', 2048)->nullable();
            $table->timestamp('stage_started_at')->nullable();
            $table->timestamp('stage_due_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(
                ['chain_key', 'subject_type', 'subject_id', 'tenant_scope'],
                'tabula_approval_req_subject_unique',
            );
            $table->index(
                ['tenant_scope', 'chain_key', 'status', 'current_stage_key'],
                'tabula_approval_req_queue_idx',
            );
            $table->index(
                ['external_driver', 'external_reference_id'],
                'tabula_approval_req_external_idx',
            );
            $table->index(
                ['status', 'stage_due_at', 'overdue_notified_at'],
                'tabula_approval_req_sla_idx',
            );
            $table->index(
                ['status', 'completed_at'],
                'tabula_approval_req_prune_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_approval_requests');
    }
};
