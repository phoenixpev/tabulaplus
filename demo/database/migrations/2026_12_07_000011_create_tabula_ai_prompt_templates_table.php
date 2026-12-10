<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_ai_prompt_templates')) {
            return;
        }

        Schema::create('tabula_ai_prompt_templates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('owner_type', 128);
            $table->string('owner_id', 64);
            $table->string('owner_name', 120)->nullable();
            $table->string('tenant_scope', 128)->nullable();
            $table->string('scope', 16)->default('personal');
            $table->string('target', 16)->default('query');
            $table->string('title', 120);
            $table->string('description', 280)->nullable();
            $table->string('category', 64)->nullable();
            $table->string('merge_mode', 16)->nullable();
            $table->text('template');
            $table->json('parameters')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->json('visible_to_roles')->nullable();
            $table->json('shared_with_users')->nullable();
            $table->json('shared_with_teams')->nullable();
            $table->timestamps();

            $table->index(['table_name', 'tenant_scope', 'scope'], 'tabula_ai_prompts_scope_idx');
            $table->index(['table_name', 'owner_type', 'owner_id'], 'tabula_ai_prompts_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_ai_prompt_templates');
    }
};
