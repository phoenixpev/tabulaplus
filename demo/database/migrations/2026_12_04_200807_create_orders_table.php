<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_number', 32)->unique();
            $table->string('customer_name', 120)->index();
            $table->string('customer_email', 160);
            $table->string('category', 32)->index();
            $table->string('status', 32)->index();
            $table->unsignedInteger('items_count');
            $table->unsignedInteger('amount_cents')->index();
            $table->timestamp('ordered_at')->index();
            $table->timestamps();

            $table->index(['status', 'category', 'ordered_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
