<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StressShipment extends Model
{
    use SoftDeletes;

    protected $connection = 'stress';

    protected $table = 'stress_shipments';

    /** @var list<string> */
    protected $fillable = [
        'reference_code',
        'organization_id',
        'warehouse_id',
        'carrier_id',
        'status',
        'priority',
        'service_tier',
        'declared_value_cents',
        'weight_grams',
        'risk_score',
        'is_insured',
        'requires_signature',
        'metadata',
        'dispatched_at',
        'eta_at',
        'delivered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'warehouse_id' => 'integer',
            'carrier_id' => 'integer',
            'declared_value_cents' => 'integer',
            'weight_grams' => 'integer',
            'risk_score' => 'integer',
            'is_insured' => 'boolean',
            'requires_signature' => 'boolean',
            'metadata' => 'array',
            'dispatched_at' => 'immutable_datetime',
            'eta_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StressOrganization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(StressOrganization::class, 'organization_id');
    }

    /**
     * @return BelongsTo<StressWarehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(StressWarehouse::class, 'warehouse_id');
    }

    /**
     * @return BelongsTo<StressCarrier, $this>
     */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(StressCarrier::class, 'carrier_id');
    }

    /**
     * @return HasOne<StressCustomsDeclaration, $this>
     */
    public function customsDeclaration(): HasOne
    {
        return $this->hasOne(StressCustomsDeclaration::class, 'shipment_id');
    }

    /**
     * @return HasMany<StressShipmentLeg, $this>
     */
    public function legs(): HasMany
    {
        return $this->hasMany(StressShipmentLeg::class, 'shipment_id')->orderBy('sequence');
    }

    /**
     * @return BelongsToMany<StressTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(StressTag::class, 'stress_shipment_tag', 'shipment_id', 'tag_id')
            ->withPivot('assigned_by');
    }

    /**
     * @return MorphMany<StressAuditNote, $this>
     */
    public function auditNotes(): MorphMany
    {
        return $this->morphMany(StressAuditNote::class, 'notable')->orderByDesc('id');
    }
}
