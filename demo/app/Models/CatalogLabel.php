<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class CatalogLabel extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'color',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'color' => 'indigo',
    ];

    /**
     * @return MorphToMany<Order, $this>
     */
    public function labeledOrders(): MorphToMany
    {
        return $this->morphedByMany(Order::class, 'labelable', 'catalog_labelables')
            ->withPivot('priority');
    }
}
