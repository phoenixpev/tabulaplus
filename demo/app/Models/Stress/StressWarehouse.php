<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StressWarehouse extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_warehouses';

    /** @var list<string> */
    protected $fillable = [
        'region_id',
        'code',
        'name',
        'city',
        'country_code',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'region_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StressRegion, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(StressRegion::class, 'region_id');
    }

    /**
     * @return HasMany<StressShipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(StressShipment::class, 'warehouse_id');
    }
}
