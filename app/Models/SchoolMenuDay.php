<?php

namespace App\Models;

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
        'snack',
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

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
