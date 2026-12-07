<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StressOrganization extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_organizations';

    /** @var list<string> */
    protected $fillable = [
        'region_id',
        'code',
        'name',
        'tier',
        'sla_hours',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'region_id' => 'integer',
            'sla_hours' => 'integer',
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
        return $this->hasMany(StressShipment::class, 'organization_id');
    }
}
