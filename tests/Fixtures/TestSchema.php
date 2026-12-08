<?php

declare(strict_types=1);

namespace Tabula\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\SchemaColumnCache;

/**
 * Creates the shared in-memory SQLite tables for Tabula unit and feature tests.
 */
final class TestSchema
{
    public static function migrate(): void
    {
        TableQueryEngine::clearNullableColumnCache();
        SchemaColumnCache::clear();
        Schema::dropAllTables();

        Schema::create('teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('customers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('country')->default('US');
            $table->timestamps();
        });

        Schema::create('orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->integer('amount_cents')->default(0);
            $table->string('currency')->default('USD');
            $table->boolean('is_priority')->default(false);
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('internal_secret')->nullable();
            $table->json('metadata')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('sku');
            $table->integer('qty')->default(1);
            $table->timestamps();
        });

        Schema::create('payments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->integer('amount_cents');
            $table->string('status')->default('paid');
            $table->timestamps();
        });

        Schema::create('invoices', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('invoice_number');
            $table->timestamps();
        });
    }
}
