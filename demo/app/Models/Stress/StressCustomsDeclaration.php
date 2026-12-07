<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StressCustomsDeclaration extends Model
{
    protected $connection = 'stress';

    protected $table = 'stress_customs_declarations';

    /** @var list<string> */
    protected $fillable = [
        'shipment_id',
        'declaration_number',
        'clearance_status',
        'duty_cents',
        'broker_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipment_id' => 'integer',
            'duty_cents' => 'integer',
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
