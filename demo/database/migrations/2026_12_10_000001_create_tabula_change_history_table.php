<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('tabula.change_history.drivers.database.table', 'tabula_change_history');

        Schema::connection(config('tabula.change_history.drivers.database.connection'))
            ->create(is_string($tableName) && $tableName !== '' ? $tableName : 'tabula_change_history', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('table_name', 120);
                $table->string('subject_type', 160);
                $table->string('subject_id', 64);
                $table->string('tenant_scope', 128)->nullable();
                $table->string('event', 48);
                $table->json('changes');
                $table->json('changed_fields');
                $table->string('actor_type', 160)->nullable();
                $table->string('actor_id', 64)->nullable();
                $table->string('actor_label', 160)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->text('reason')->nullable();
                $table->string('ticket_id', 80)->nullable();
                $table->string('approval_request_id', 64)->nullable();
                $table->string('approval_chain_key', 120)->nullable();
                $table->string('batch_id', 64)->nullable();
                $table->string('reverted_from_entry_id', 64)->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('occurred_at', 6);
                $table->timestamp('created_at', 6)->nullable();

                $table->index(
                    ['subject_type', 'subject_id', 'tenant_scope', 'occurred_at', 'id'],
                    'tabula_ch_subject_timeline_idx',
                );
                $table->index(
                    ['table_name', 'tenant_scope', 'occurred_at'],
                    'tabula_ch_table_time_idx',
                );
                $table->index(
                    ['actor_id', 'occurred_at'],
                    'tabula_ch_actor_time_idx',
                );
                $table->index(
                    ['approval_request_id'],
                    'tabula_ch_approval_idx',
                );
                $table->index(
                    ['occurred_at'],
                    'tabula_ch_prune_idx',
                );
            });
    }

    public function down(): void
    {
        $tableName = config('tabula.change_history.drivers.database.table', 'tabula_change_history');

        Schema::connection(config('tabula.change_history.drivers.database.connection'))
            ->dropIfExists(is_string($tableName) && $tableName !== '' ? $tableName : 'tabula_change_history');
    }
};
