<?php

namespace App\Models;

use App\Enums\AiRequestStatus;
use App\Enums\AiRequestType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiRequest extends Model
{
    use HasFactory;

    /**
     * Minutes after which a request that never finished is considered lost.
     */
    public const STALE_AFTER_MINUTES = 5;

    protected $fillable = [
        'household_id',
        'user_id',
        'type',
        'status',
        'payload',
        'result',
        'error',
        'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => AiRequestType::class,
            'status' => AiRequestStatus::class,
            'payload' => 'array',
            'result' => 'array',
            'consumed_at' => 'datetime',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Latest request of the household that the user has not reviewed yet.
     */
    public static function latestOpen(int $householdId, AiRequestType $type): ?self
    {
        return static::query()
            ->where('household_id', $householdId)
            ->where('type', $type)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();
    }

    public function isPending(): bool
    {
        return $this->status === AiRequestStatus::Pending && ! $this->isStale();
    }

    public function isStale(): bool
    {
        return $this->status === AiRequestStatus::Pending
            && $this->created_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function complete(array $result): void
    {
        $this->update(['status' => AiRequestStatus::Completed, 'result' => $result]);
    }

    public function fail(string $message): void
    {
        $this->update(['status' => AiRequestStatus::Failed, 'error' => $message]);
    }

    public function consume(): void
    {
        $this->update(['consumed_at' => now()]);
    }
}
