<?php

use App\Models\DriverDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Driver documents (ID cards, licences, selfies with ID) were stored on the
 * public disk, so anyone with the /storage/... link could open them. Move
 * every file to the private disk; the app now hands out signed links.
 */
return new class extends Migration
{
    public function up(): void
    {
        $public  = Storage::disk('public');
        $private = Storage::disk(DriverDocument::DISK);

        DriverDocument::query()->whereNotNull('file_path')->each(function (DriverDocument $d) use ($public, $private) {
            if (! $public->exists($d->file_path)) return;
            if (! $private->exists($d->file_path)) {
                $private->writeStream($d->file_path, $public->readStream($d->file_path));
            }
            if ($private->size($d->file_path) === $public->size($d->file_path)) {
                $public->delete($d->file_path);
            }
        });
    }

    public function down(): void
    {
        // Not moved back: these files must not be public again.
    }
};
