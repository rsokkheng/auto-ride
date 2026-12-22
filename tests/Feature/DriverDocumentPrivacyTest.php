<?php

namespace Tests\Feature;

use App\Models\DriverDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** ID cards and licences must never be reachable without a signed link. */
class DriverDocumentPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        $this->driver = User::factory()->create(['role' => 'driver',
            'api_token' => 'drv-token', 'token_expires_at' => now()->addHour()]);
    }

    public function test_upload_is_private_and_served_only_through_a_signed_link(): void
    {
        $res = $this->withToken('drv-token')->post('/api/v1/driver/documents', [
            'type' => 'id_card', 'file' => UploadedFile::fake()->image('id.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $doc = DriverDocument::sole();
        Storage::disk('local')->assertExists($doc->file_path);
        Storage::disk('public')->assertMissing($doc->file_path);

        $url = $res->json('data.file_url') ?? $doc->file_url;
        $this->assertStringContainsString('signature=', $url);
        $this->get($url)->assertOk();

        // Without the signature, or after it expires: refused.
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_status_endpoint_with_partial_columns_still_works(): void
    {
        $this->driver->forceFill(['approval_status' => 'pending'])->save();
        DriverDocument::create(['driver_id' => $this->driver->id, 'type' => 'id_card',
            'file_path' => 'driver-documents/1/a.jpg', 'status' => 'pending']);

        $this->withToken('drv-token')->getJson('/api/v1/driver/approval-status')->assertOk();
    }

    public function test_migration_moves_old_public_files_to_the_private_disk(): void
    {
        $path = "driver-documents/{$this->driver->id}/id_card_old.jpg";
        Storage::disk('public')->put($path, 'old-id-card');
        $doc = DriverDocument::create(['driver_id' => $this->driver->id, 'type' => 'id_card',
            'file_path' => $path, 'status' => 'approved']);

        (require database_path('migrations/2026_12_22_000001_move_driver_documents_to_private_disk.php'))->up();

        Storage::disk('public')->assertMissing($path);
        $this->assertSame('old-id-card', Storage::disk('local')->get($path));
        $this->get($doc->file_url)->assertOk();
    }
}
