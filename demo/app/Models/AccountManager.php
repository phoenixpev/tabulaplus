<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountManager extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'customer_id',
        'name',
        'region',
        'email',
        'is_vip_handler',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_vip_handler' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'is_vip_handler' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
