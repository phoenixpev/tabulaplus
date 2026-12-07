<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StressTag extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_tags';

    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
        'tone',
    ];

    /**
     * @return BelongsToMany<StressShipment, $this>
     */
    public function shipments(): BelongsToMany
    {
        return $this->belongsToMany(StressShipment::class, 'stress_shipment_tag', 'tag_id', 'shipment_id')
            ->withPivot('assigned_by');
    }
}
