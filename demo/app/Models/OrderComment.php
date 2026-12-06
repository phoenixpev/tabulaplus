<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class OrderComment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'commentable_type',
        'commentable_id',
        'author_name',
        'body',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'author_name' => 'Operations',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commentable_id' => 'integer',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }
}
