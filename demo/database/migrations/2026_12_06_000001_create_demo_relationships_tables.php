<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_tag', function (Blueprint $table): void {
            $table->string('role', 40)->nullable()->after('tag_id');
        });

        Schema::create('shipment_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->string('carrier', 64)->default('UPS');
            $table->string('tracking_code', 64)->nullable();
            $table->date('estimated_delivery_at')->nullable();
            $table->boolean('signature_required')->default(false);
            $table->timestamps();
        });

        Schema::create('account_managers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('region', 64);
            $table->string('email', 160);
            $table->boolean('is_vip_handler')->default(false);
            $table->timestamps();
        });

        Schema::create('order_attachments', function (Blueprint $table): void {
            $table->id();
            $table->morphs('attachable');
            $table->string('label', 160)->nullable();
            $table->string('url', 500)->nullable();
            $table->boolean('is_public')->default(false);
            $table->timestamps();
        });

        Schema::create('order_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 200);
            $table->nullableMorphs('notable');
            $table->text('body')->nullable();
            $table->timestamps();
        });

        Schema::create('order_comments', function (Blueprint $table): void {
            $table->id();
            $table->morphs('commentable');
            $table->string('author_name', 120)->default('Operations');
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('catalog_labels', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 64)->unique();
            $table->string('color', 32)->default('indigo');
            $table->timestamps();
        });

        Schema::create('catalog_labelables', function (Blueprint $table): void {
            $table->foreignId('catalog_label_id')->constrained('catalog_labels')->cascadeOnDelete();
            $table->morphs('labelable');
            $table->integer('priority')->default(1);

            $table->primary(['catalog_label_id', 'labelable_type', 'labelable_id'], 'catalog_labelables_primary');
        });

        Schema::create('catalog_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 64)->unique();
            $table->timestamps();
        });

        Schema::create('catalog_subcategories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 64)->unique();
            $table->timestamps();
        });

        Schema::create('catalog_category_product', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('catalog_category_id')->constrained('catalog_categories')->cascadeOnDelete();

            $table->primary(['product_id', 'catalog_category_id'], 'catalog_category_product_primary');
        });

        Schema::create('catalog_category_subcategory', function (Blueprint $table): void {
            $table->foreignId('catalog_category_id')->constrained('catalog_categories')->cascadeOnDelete();
            $table->foreignId('catalog_subcategory_id')->constrained('catalog_subcategories')->cascadeOnDelete();

            $table->primary(['catalog_category_id', 'catalog_subcategory_id'], 'catalog_category_subcategory_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_category_subcategory');
        Schema::dropIfExists('catalog_category_product');
        Schema::dropIfExists('catalog_subcategories');
        Schema::dropIfExists('catalog_categories');
        Schema::dropIfExists('catalog_labelables');
        Schema::dropIfExists('catalog_labels');
        Schema::dropIfExists('order_comments');
        Schema::dropIfExists('order_notes');
        Schema::dropIfExists('order_attachments');
        Schema::dropIfExists('account_managers');
        Schema::dropIfExists('shipment_profiles');

        if (Schema::hasTable('order_tag') && Schema::hasColumn('order_tag', 'role')) {
            Schema::table('order_tag', function (Blueprint $table): void {
                $table->dropColumn('role');
            });
        }
    }
};
