<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('tabula.imports.profiles.table', 'tabula_import_mapping_profiles');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('table_name', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('owner_id', 128)->nullable();
            $table->string('visibility', 16)->default('personal');
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('header_signature', 64)->nullable();
            $table->json('mapping');
            $table->json('header_aliases');
            $table->json('slot_mappings')->nullable();
            $table->json('sheet_mappings')->nullable();
            $table->json('transforms');
            $table->json('column_defaults');
            $table->string('match_mode', 32)->default('upsert');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['table_name', 'tenant_scope', 'owner_id', 'visibility'], 'tabula_import_profiles_scope_idx');
            $table->index(['table_name', 'tenant_scope', 'header_signature'], 'tabula_import_profiles_signature_idx');
        });
    }

    public function down(): void
    {
        $tableName = (string) config('tabula.imports.profiles.table', 'tabula_import_mapping_profiles');

        Schema::dropIfExists($tableName);
    }
};
