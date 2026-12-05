<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('name', 160)->index();
            $table->string('category', 32)->index();
            $table->unsignedInteger('unit_price_cents');
            $table->string('currency', 3)->default('USD')->index();
            $table->unsignedInteger('stock_qty')->default(0);
            $table->unsignedInteger('max_stock')->default(100);
            $table->boolean('is_active')->default(true)->index();
            $table->json('attributes')->nullable();
            $table->integer('sort_order')->default(0)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
