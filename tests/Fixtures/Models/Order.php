<?php

declare(strict_types=1);

namespace Tabula\Tests\Fixtures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int|null $team_id
 * @property int|null $customer_id
 * @property string $order_number
 * @property string $status
 * @property int $amount_cents
 * @property string $currency
 * @property bool $is_priority
 * @property CarbonImmutable|null $ordered_at
 * @property CarbonImmutable|null $shipped_at
 * @property CarbonImmutable|null $due_at
 * @property string|null $notes
 * @property string|null $internal_secret
 * @property array<string, mixed>|null $metadata
 */
final class Order extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'is_priority' => 'boolean',
            'ordered_at' => 'immutable_datetime',
            'shipped_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasOne<Invoice, $this>
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }
}
