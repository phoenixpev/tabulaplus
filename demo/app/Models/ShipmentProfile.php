<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShipmentProfile extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'carrier',
        'tracking_code',
        'estimated_delivery_at',
        'signature_required',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'carrier' => 'UPS',
        'signature_required' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'estimated_delivery_at' => 'immutable_date',
            'signature_required' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
