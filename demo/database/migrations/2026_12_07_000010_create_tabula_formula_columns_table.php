<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_formula_columns')) {
            return;
        }

        Schema::create('tabula_formula_columns', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('owner_type', 128)->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->boolean('is_shared')->default(true);
            $table->string('key', 80);
            $table->string('label', 120);
            $table->text('expression');
            $table->string('format', 24)->default('number');
            $table->json('format_options')->nullable();
            $table->boolean('sql_sortable')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['table_name', 'tenant_scope', 'key'], 'tabula_formula_columns_tenant_key_uq');
            $table->index(['table_name', 'tenant_scope', 'is_active', 'position'], 'tabula_formula_columns_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_formula_columns');
    }
};
