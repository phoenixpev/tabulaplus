<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sku',
        'name',
        'category',
        'unit_price_cents',
        'currency',
        'stock_qty',
        'max_stock',
        'is_active',
        'attributes',
        'sort_order',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'USD',
        'stock_qty' => 0,
        'max_stock' => 100,
        'is_active' => true,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price_cents' => 'integer',
            'stock_qty' => 'integer',
            'max_stock' => 'integer',
            'is_active' => 'boolean',
            'attributes' => 'array',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return BelongsToMany<CatalogCategory, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogCategory::class, 'catalog_category_product', 'product_id', 'catalog_category_id');
    }

    /**
     * @return BelongsToMany<CatalogSubcategory, $this>
     */
    public function subcategories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogSubcategory::class, 'catalog_product_subcategory', 'product_id', 'catalog_subcategory_id');
    }
}
