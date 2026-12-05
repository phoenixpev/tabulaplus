<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->after('team_id')->constrained()->nullOnDelete();
            $table->string('currency', 3)->default('USD')->after('amount_cents');
            $table->timestamp('shipped_at')->nullable()->after('ordered_at');
            $table->text('notes')->nullable()->after('shipped_at');
            $table->json('metadata')->nullable()->after('notes');
            $table->integer('sort_order')->default(0)->after('metadata');
            $table->softDeletes();

            $table->index(['team_id', 'ordered_at']);
            $table->index(['customer_id']);
            $table->index(['status', 'ordered_at']);
            $table->index(['currency']);
            $table->index(['sort_order']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['team_id', 'ordered_at']);
            $table->dropIndex(['customer_id']);
            $table->dropIndex(['status', 'ordered_at']);
            $table->dropIndex(['currency']);
            $table->dropIndex(['sort_order']);
            $table->dropConstrainedForeignId('customer_id');
            $table->dropConstrainedForeignId('team_id');
            $table->dropSoftDeletes();
            $table->dropColumn([
                'currency',
                'shipped_at',
                'notes',
                'metadata',
                'sort_order',
            ]);
        });
    }
};
