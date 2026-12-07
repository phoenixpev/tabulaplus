<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StressRegion extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_regions';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'hub_timezone',
    ];

    /**
     * @return HasMany<StressOrganization, $this>
     */
    public function organizations(): HasMany
    {
        return $this->hasMany(StressOrganization::class, 'region_id');
    }

    /**
     * @return HasMany<StressWarehouse, $this>
     */
    public function warehouses(): HasMany
    {
        return $this->hasMany(StressWarehouse::class, 'region_id');
    }
}
