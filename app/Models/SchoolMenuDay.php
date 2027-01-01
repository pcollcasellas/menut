<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolMenuDay extends Model
{
    use HasFactory;

    protected $fillable = [
        'household_id',
        'date',
        'dishes',
        'is_closed',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'dishes' => 'array',
            'is_closed' => 'boolean',
        ];
    }

    /**
     * Days of a household, as long as it has the school menu turned on.
     */
    public function scopeVisibleTo(Builder $query, int $householdId): void
    {
        $query->where('household_id', $householdId)
            ->whereRelation('household', 'school_menu_enabled', true);
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
