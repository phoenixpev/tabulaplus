<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_comments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 120);
            $table->string('subject_type', 160);
            $table->string('subject_id', 64);
            $table->string('tenant_scope', 128)->default('__global__');
            $table->string('column_key', 120)->nullable();
            $table->ulid('parent_id')->nullable();
            $table->string('author_type', 160)->nullable();
            $table->string('author_id', 64);
            $table->string('author_label', 160);
            $table->string('author_handle', 80)->nullable();
            $table->string('author_avatar_url', 2048)->nullable();
            $table->text('body');
            $table->json('mentions')->nullable();
            $table->boolean('is_resolved')->default(false);
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by_id', 64)->nullable();
            $table->string('resolved_by_label', 160)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(
                ['tenant_scope', 'table_name', 'subject_type', 'subject_id', 'deleted_at', 'parent_id', 'is_resolved'],
                'tabula_comments_page_summary_idx',
            );
            $table->index(
                ['tenant_scope', 'table_name', 'subject_type', 'subject_id', 'column_key', 'deleted_at', 'created_at'],
                'tabula_comments_thread_list_idx',
            );
            $table->index(
                ['parent_id', 'deleted_at', 'created_at'],
                'tabula_comments_replies_idx',
            );
            $table->index(
                ['deleted_at', 'updated_at'],
                'tabula_comments_prune_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_comments');
    }
};
