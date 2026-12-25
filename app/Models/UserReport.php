<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserReport extends Model
{
    public const REASONS  = ['harassment', 'inappropriate', 'spam', 'safety', 'fraud', 'other'];
    public const CONTEXTS = ['ride_chat', 'chat', 'ride', 'delivery', 'rating'];
    public const STATUSES = ['open', 'actioned', 'dismissed'];

    protected $fillable = [
        'reporter_id', 'reported_user_id', 'context', 'context_id', 'reason', 'details',
        'message_text', 'status', 'admin_note', 'handled_by', 'handled_at',
    ];

    protected $casts = ['handled_at' => 'datetime'];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reportedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
