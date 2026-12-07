<?php

declare(strict_types=1);

namespace App\Models\Stress;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StressAuditNote extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'stress';

    protected $table = 'stress_audit_notes';

    /** @var list<string> */
    protected $fillable = [
        'notable_type',
        'notable_id',
        'author',
        'category',
        'body',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notable_id' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function notable(): MorphTo
    {
        return $this->morphTo('notable');
    }
}
