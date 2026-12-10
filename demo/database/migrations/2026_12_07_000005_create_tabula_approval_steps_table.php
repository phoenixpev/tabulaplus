<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_approval_steps')) {
            return;
        }

        Schema::create('tabula_approval_steps', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('approval_request_id')
                ->constrained('tabula_approval_requests')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('submission_attempt')->default(1);
            $table->string('stage_key', 120);
            $table->string('stage_label', 160);
            $table->unsignedSmallInteger('stage_attempt')->default(1);
            $table->string('decision', 32);
            $table->string('actor_type', 160)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->string('actor_label', 160)->nullable();
            $table->string('delegated_from_type', 160)->nullable();
            $table->string('delegated_from_id', 64)->nullable();
            $table->string('delegated_from_label', 160)->nullable();
            $table->boolean('is_break_glass')->default(false);
            $table->text('break_glass_reason')->nullable();
            $table->text('comment')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->unique(
                ['approval_request_id', 'submission_attempt', 'stage_key', 'stage_attempt', 'decision', 'actor_type', 'actor_id'],
                'tabula_approval_steps_decision_unique',
            );
            $table->index(
                ['approval_request_id', 'submission_attempt', 'stage_key', 'stage_attempt'],
                'tabula_approval_steps_stage_idx',
            );
            $table->index(
                ['actor_type', 'actor_id', 'decided_at'],
                'tabula_approval_steps_actor_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_approval_steps');
    }
};
