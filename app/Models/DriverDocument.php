<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class DriverDocument extends Model
{
    protected $fillable = [
        'driver_id',
        'type',
        'file_path',
        'status',
        'admin_note',
        'reviewed_at',
        'reviewed_by',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    protected $appends = ['file_url'];

    /** ID cards and licences live on the private disk, never under /storage. */
    public const DISK = 'local';

    /**
     * A link that works for one hour, handed only to the driver and admins.
     * Signed on the path alone, so it survives proxies changing http/https.
     */
    public function getFileUrlAttribute(): ?string
    {
        // Partial selects (no id / path) have no file to link to.
        if (! $this->getKey() || ! $this->file_path) return null;
        return url(URL::temporarySignedRoute('driver-documents.file', now()->addHour(), $this, absolute: false));
    }

    /** Removes the file wherever it is (older uploads were on the public disk). */
    public function deleteFile(): void
    {
        if (! $this->file_path) return;
        Storage::disk(self::DISK)->delete($this->file_path);
        Storage::disk('public')->delete($this->file_path);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
