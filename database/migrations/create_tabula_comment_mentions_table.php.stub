<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_comment_mentions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('comment_id');
            $table->string('tenant_scope', 128)->default('__global__');
            $table->string('table_name', 120);
            $table->string('subject_type', 160);
            $table->string('subject_id', 64);
            $table->string('column_key', 120)->nullable();
            $table->string('mentioned_actor_id', 64);
            $table->string('mentioned_handle', 80);
            $table->string('mentioned_label', 160);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(
                ['comment_id', 'mentioned_actor_id'],
                'tabula_comment_mentions_unique',
            );
            $table->index(
                ['tenant_scope', 'table_name', 'subject_type', 'mentioned_actor_id', 'subject_id'],
                'tabula_comment_mentions_filter_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_comment_mentions');
    }
};
