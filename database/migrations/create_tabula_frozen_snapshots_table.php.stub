<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_frozen_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('scope_fingerprint', 64)->nullable();
            $table->string('period_label', 160);
            $table->text('description')->nullable();
            $table->string('status', 32)->default('pending');

            // Capture metadata & query fingerprint
            $table->timestamp('frozen_at');
            $table->json('query_state');
            $table->string('schema_hash', 64);
            $table->string('columns_fingerprint', 64);
            $table->json('columns_manifest');
            $table->json('summary_totals')->nullable();
            $table->unsignedBigInteger('row_count')->default(0);
            $table->string('masked_mode', 24)->default('redacted');

            // Blob storage pointers
            $table->string('storage_disk', 64);
            $table->string('storage_path', 512);
            $table->string('compression', 16)->default('gzip');
            $table->unsignedBigInteger('blob_size_bytes')->default(0);
            $table->string('blob_sha256', 64)->nullable();

            // Cryptographic integrity seal
            $table->unsignedSmallInteger('format_version')->default(1);
            $table->string('row_stream_hash', 64)->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('signing_key_id', 64)->nullable();
            $table->string('signature', 128)->nullable();

            // Actor & Sign-off attestation chain
            $table->string('created_by_actor_id', 128)->nullable();
            $table->string('created_by_type', 128)->nullable();
            $table->string('created_by_id', 64)->nullable();
            $table->string('created_by_name', 160)->nullable();
            $table->unsignedSmallInteger('required_sign_offs')->default(1);
            $table->json('sign_offs')->nullable();
            $table->timestamp('signed_off_at')->nullable();

            // Retention & legal hold
            $table->boolean('is_permanently_locked')->default(false);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['table_name', 'tenant_scope', 'frozen_at'], 'tabula_fs_table_tenant_frozen_idx');
            $table->index(['table_name', 'tenant_scope', 'status'], 'tabula_fs_table_tenant_status_idx');
            $table->index(['status', 'expires_at'], 'tabula_fs_status_expires_idx');
            $table->index(['locked_until'], 'tabula_fs_locked_until_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_frozen_snapshots');
    }
};
