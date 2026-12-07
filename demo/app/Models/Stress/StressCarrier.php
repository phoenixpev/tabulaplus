<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StressCarrier extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_carriers';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'service_class',
        'on_time_rate',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'on_time_rate' => 'integer',
        ];
    }

    /**
     * @return HasMany<StressShipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(StressShipment::class, 'carrier_id');
    }
}
