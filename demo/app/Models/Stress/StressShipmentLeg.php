<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StressShipmentLeg extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_shipment_legs';

    /** @var list<string> */
    protected $fillable = [
        'shipment_id',
        'sequence',
        'origin_code',
        'destination_code',
        'transport_mode',
        'status',
        'distance_km',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipment_id' => 'integer',
            'sequence' => 'integer',
            'distance_km' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StressShipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(StressShipment::class, 'shipment_id');
    }
}
