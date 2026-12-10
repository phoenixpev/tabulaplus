<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('demo_planning_tasks')) {
            return;
        }

        Schema::create('demo_planning_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('demo_planning_tasks')->nullOnDelete();
            $table->foreignId('depends_on_id')->nullable()->constrained('demo_planning_tasks')->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('wbs_code')->unique();
            $table->string('title');
            $table->string('phase', 64);
            $table->string('priority', 32);
            $table->string('status', 32);
            $table->boolean('is_milestone')->default(false);
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->decimal('estimated_hours', 8, 2)->default(0);
            $table->decimal('actual_hours', 8, 2)->default(0);
            $table->unsignedInteger('budget_cents')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['parent_id', 'sort_order']);
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_planning_tasks');
    }
};
