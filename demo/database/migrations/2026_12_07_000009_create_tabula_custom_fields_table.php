<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_custom_fields')) {
            return;
        }

        Schema::create('tabula_custom_fields', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('key', 64);
            $table->string('label', 120);
            $table->string('type', 24);
            $table->string('storage_mode', 16)->default('json');
            $table->string('storage_target', 128);
            $table->boolean('sortable')->default(false);
            $table->boolean('searchable')->default(false);
            $table->boolean('filterable')->default(true);
            $table->boolean('editable')->default(false);
            $table->boolean('exportable')->default(true);
            $table->boolean('importable')->default(false);
            $table->boolean('hidden_by_default')->default(false);
            $table->boolean('required')->default(false);
            $table->json('default_value')->nullable();
            $table->json('validation_rules')->nullable();
            $table->json('options')->nullable();
            $table->json('settings')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['table_name', 'tenant_scope', 'key'], 'tabula_custom_fields_tenant_key_uq');
            $table->index(['table_name', 'tenant_scope', 'is_active', 'position'], 'tabula_custom_fields_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_custom_fields');
    }
};
