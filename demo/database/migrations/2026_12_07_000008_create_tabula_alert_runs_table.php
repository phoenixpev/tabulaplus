<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tabula_alert_runs')) {
            return;
        }

        Schema::create('tabula_alert_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('alert_id');
            $table->string('table_name', 128);
            $table->string('tenant_scope', 128)->nullable();
            $table->string('outcome', 32);
            $table->decimal('value', 20, 6)->nullable();
            $table->decimal('previous_value', 20, 6)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('evaluated_at');

            $table->index(['alert_id', 'evaluated_at'], 'tabula_alert_runs_alert_idx');
            $table->index('evaluated_at', 'tabula_alert_runs_prune_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabula_alert_runs');
    }
};
