<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserBlock extends Model
{
    protected $fillable = ['blocker_id', 'blocked_id'];

    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_id');
    }

    /** Ids of everyone this user blocked or was blocked by: the two are never matched or chat. */
    public static function idsBlockedWith(int $userId): array
    {
        return static::where('blocker_id', $userId)->pluck('blocked_id')
            ->merge(static::where('blocked_id', $userId)->pluck('blocker_id'))
            ->unique()->values()->all();
    }

    public static function between(int $a, int $b): bool
    {
        return static::where(fn ($q) => $q->where('blocker_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($q) => $q->where('blocker_id', $b)->where('blocked_id', $a))
            ->exists();
    }
}
