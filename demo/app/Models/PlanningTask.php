<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlanningTask extends Model
{
    protected $table = 'demo_planning_tasks';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'depends_on_id',
        'team_id',
        'assignee_id',
        'order_id',
        'wbs_code',
        'title',
        'phase',
        'priority',
        'status',
        'is_milestone',
        'progress_percent',
        'estimated_hours',
        'actual_hours',
        'budget_cents',
        'sort_order',
        'starts_at',
        'ends_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'depends_on_id' => 'integer',
            'team_id' => 'integer',
            'assignee_id' => 'integer',
            'order_id' => 'integer',
            'is_milestone' => 'boolean',
            'progress_percent' => 'integer',
            'estimated_hours' => 'float',
            'actual_hours' => 'float',
            'budget_cents' => 'integer',
            'sort_order' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function dependsOn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'depends_on_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function dependents(): HasMany
    {
        return $this->hasMany(self::class, 'depends_on_id');
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
