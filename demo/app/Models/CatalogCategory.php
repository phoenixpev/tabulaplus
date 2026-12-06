<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CatalogCategory extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
    ];

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'catalog_category_product', 'catalog_category_id', 'product_id');
    }

    /**
     * @return BelongsToMany<CatalogSubcategory, $this>
     */
    public function subcategories(): BelongsToMany
    {
        return $this->belongsToMany(CatalogSubcategory::class, 'catalog_category_subcategory', 'catalog_category_id', 'catalog_subcategory_id');
    }
}
