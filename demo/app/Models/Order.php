<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_number',
        'customer_name',
        'customer_email',
        'category',
        'status',
        'items_count',
        'amount_cents',
        'ordered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => OrderCategory::class,
            'status' => OrderStatus::class,
            'items_count' => 'integer',
            'amount_cents' => 'integer',
            'ordered_at' => 'immutable_datetime',
        ];
    }
}
