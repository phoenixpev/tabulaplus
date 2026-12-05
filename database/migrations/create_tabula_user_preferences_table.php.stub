<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_user_preferences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128)->index();
            $table->string('owner_type', 128);
            $table->string('owner_id', 64);
            $table->string('tenant_scope', 128)->nullable();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('preferences');
            $table->timestamps();

            $table->unique(['table_name', 'owner_type', 'owner_id', 'tenant_scope'], 'tabula_user_prefs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_user_preferences');
    }
};
