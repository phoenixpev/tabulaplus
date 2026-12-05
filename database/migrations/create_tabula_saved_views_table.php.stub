<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_saved_views', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128)->index();
            $table->string('owner_type', 128);
            $table->string('owner_id', 64);
            $table->string('tenant_scope', 128)->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->string('name', 120);
            $table->string('group', 80)->nullable();
            $table->boolean('is_shared')->default(false);
            $table->boolean('is_locked')->default(false);
            $table->json('visible_to_roles')->nullable();
            $table->json('shared_with_users')->nullable();
            $table->json('shared_with_teams')->nullable();
            $table->boolean('is_default')->default(false);
            $table->json('state');
            $table->timestamps();

            $table->index(['table_name', 'tenant_scope', 'is_shared'], 'tabula_saved_views_shared_idx');
            $table->index(['table_name', 'owner_type', 'owner_id'], 'tabula_saved_views_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_saved_views');
    }
};
