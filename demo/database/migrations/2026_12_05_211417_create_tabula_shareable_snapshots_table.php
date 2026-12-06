<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabula_shareable_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128)->index();
            $table->string('owner_type', 128)->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->string('tenant_scope', 128)->nullable();
            $table->json('state');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_shareable_snapshots');
    }
};
