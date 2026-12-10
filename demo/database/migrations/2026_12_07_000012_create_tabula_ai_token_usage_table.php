<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('tabula.ai.token_budgets.stores.database.table', 'tabula_ai_token_usage');

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope_type', 16);
            $table->string('subject_key', 191);
            $table->string('tenant_id', 128)->nullable()->index();
            $table->string('actor_id', 128)->nullable()->index();
            $table->string('window_type', 16);
            $table->string('window_key', 16);
            $table->timestamp('window_resets_at')->index();

            $table->unsignedBigInteger('billable_tokens')->default(0);
            $table->unsignedBigInteger('reserved_tokens')->default(0);
            $table->unsignedBigInteger('prompt_tokens')->default(0);
            $table->unsignedBigInteger('completion_tokens')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->unsignedBigInteger('thought_tokens')->default(0);
            $table->unsignedBigInteger('cached_tokens')->default(0);
            $table->unsignedInteger('request_count')->default(0);

            $table->json('active_reservations')->nullable();
            $table->unsignedTinyInteger('threshold_notified_percent')->nullable();
            $table->timestamp('threshold_notified_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['scope_type', 'subject_key', 'window_type', 'window_key'],
                'tabula_ai_token_usage_window_unique',
            );
            $table->index(['tenant_id', 'window_type', 'window_key'], 'tabula_ai_token_usage_tenant_window_idx');
        });
    }

    public function down(): void
    {
        $tableName = (string) config('tabula.ai.token_budgets.stores.database.table', 'tabula_ai_token_usage');

        Schema::dropIfExists($tableName);
    }
};
