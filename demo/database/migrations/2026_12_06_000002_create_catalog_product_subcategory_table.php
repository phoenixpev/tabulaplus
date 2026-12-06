<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_product_subcategory', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('catalog_subcategory_id')->constrained('catalog_subcategories')->cascadeOnDelete();

            $table->primary(['product_id', 'catalog_subcategory_id'], 'catalog_product_subcategory_primary');
            $table->index('catalog_subcategory_id', 'catalog_product_subcategory_sub_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_product_subcategory');
    }
};
