<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_comment_reads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('tenant_scope', 128)->default('__global__');
            $table->string('table_name', 120);
            $table->string('subject_type', 160);
            $table->string('subject_id', 64);
            $table->string('actor_id', 64);
            $table->timestamp('last_read_at');

            $table->unique(
                ['tenant_scope', 'table_name', 'subject_type', 'subject_id', 'actor_id'],
                'tabula_comment_reads_unique',
            );
            $table->index(
                ['tenant_scope', 'table_name', 'subject_type', 'actor_id', 'last_read_at'],
                'tabula_comment_reads_actor_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_comment_reads');
    }
};
