<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'customer_id',
        'order_number',
        'customer_name',
        'customer_email',
        'category',
        'status',
        'items_count',
        'amount_cents',
        'currency',
        'ordered_at',
        'shipped_at',
        'notes',
        'metadata',
        'documents',
        'sort_order',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'USD',
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'team_id' => 'integer',
            'customer_id' => 'integer',
            'category' => OrderCategory::class,
            'status' => OrderStatus::class,
            'items_count' => 'integer',
            'amount_cents' => 'integer',
            'ordered_at' => 'immutable_datetime',
            'shipped_at' => 'immutable_datetime',
            'metadata' => 'array',
            'documents' => 'array',
            'sort_order' => 'integer',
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
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role');
    }

    /**
     * @return HasOne<ShipmentProfile, $this>
     */
    public function shipmentProfile(): HasOne
    {
        return $this->hasOne(ShipmentProfile::class);
    }

    /**
     * @return HasOneThrough<AccountManager, Customer, $this>
     */
    public function accountManager(): HasOneThrough
    {
        return $this->hasOneThrough(AccountManager::class, Customer::class, 'id', 'customer_id', 'customer_id', 'id');
    }

    /**
     * @return HasManyThrough<Product, OrderItem, $this>
     */
    public function products(): HasManyThrough
    {
        return $this->hasManyThrough(Product::class, OrderItem::class, 'order_id', 'id', 'id', 'product_id');
    }

    /**
     * @return MorphOne<OrderAttachment, $this>
     */
    public function primaryAttachment(): MorphOne
    {
        return $this->morphOne(OrderAttachment::class, 'attachable');
    }

    /**
     * @return MorphMany<OrderComment, $this>
     */
    public function comments(): MorphMany
    {
        return $this->morphMany(OrderComment::class, 'commentable');
    }

    /**
     * @return MorphToMany<CatalogLabel, $this>
     */
    public function morphLabels(): MorphToMany
    {
        return $this->morphToMany(CatalogLabel::class, 'labelable', 'catalog_labelables')
            ->withPivot('priority');
    }

    /**
     * @return MorphMany<OrderNote, $this>
     */
    public function notesMorphs(): MorphMany
    {
        return $this->morphMany(OrderNote::class, 'notable');
    }

    /**
     * @return HasMany<AuditLog, $this>
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
