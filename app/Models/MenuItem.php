<?php

namespace App\Models;

use App\Enums\MealType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuItem extends Model
{
    protected $fillable = [
        'household_id',
        'user_id',
        'date',
        'meal_type',
        'recipe_id',
        'shopping_list_added_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'meal_type' => MealType::class,
            'shopping_list_added_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (MenuItem $menuItem) {
            if ($menuItem->isDirty('recipe_id')) {
                $menuItem->shopping_list_added_at = null;
            }
        });
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
