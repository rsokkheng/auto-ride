<?php

namespace Tests\Feature;

use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The admin app's Promo tab: list, create, edit and delete codes. */
class AdminPromoApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role, 'api_token' => 'tok-' . uniqid(), 'token_expires_at' => now()->addHour(),
        ]);
    }

    public function test_admin_creates_edits_lists_and_deletes_a_code(): void
    {
        $admin = $this->user('admin');
        $api = $this->withToken($admin->api_token);

        $id = $api->postJson('/api/v1/admin/promos', [
            'code' => 'newyear', 'discount' => 5000, 'max_uses' => 100, 'expires_at' => '2027-01-31', 'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'NEWYEAR')
            ->assertJsonPath('data.discount', 5000)
            ->assertJsonPath('data.uses_remaining', 100)
            ->json('data.id');

        $promo = PromoCode::find($id);
        $this->assertSame('fixed', $promo->type);
        $this->assertSame('all', $promo->service_type);
        $this->assertSame(1, (int) $promo->per_user_limit);
        // Valid through the whole last day in Cambodia.
        $this->assertSame('2027-01-31 23:59', $promo->expires_at->setTimezone('Asia/Phnom_Penh')->format('Y-m-d H:i'));

        $api->patchJson("/api/v1/admin/promos/{$id}", ['discount' => 7000, 'is_active' => false])->assertOk();
        $this->assertSame(7000, (int) $promo->fresh()->value);
        $this->assertFalse($promo->fresh()->active);
        $this->assertSame('NEWYEAR', $promo->fresh()->code);

        $api->getJson('/api/v1/admin/promos')->assertOk()->assertJsonPath('data.0.id', $id);

        $api->deleteJson("/api/v1/admin/promos/{$id}")->assertOk();
        $this->assertNull(PromoCode::find($id));
    }

    public function test_web_made_percent_code_keeps_its_type_and_rejects_over_100(): void
    {
        $admin = $this->user('admin');
        $promo = PromoCode::create([
            'code' => 'TENOFF', 'type' => 'percent', 'value' => 10, 'per_user_limit' => 1,
            'service_type' => 'rides', 'active' => true,
        ]);

        $this->withToken($admin->api_token)->getJson('/api/v1/admin/promos')
            ->assertJsonPath('data.0.type', 'percent');
        $this->withToken($admin->api_token)->patchJson("/api/v1/admin/promos/{$promo->id}", ['discount' => 500])
            ->assertStatus(422);
        $this->withToken($admin->api_token)->patchJson("/api/v1/admin/promos/{$promo->id}", ['discount' => 15])
            ->assertOk();
        $this->assertSame('percent', $promo->fresh()->type);
        $this->assertSame('rides', $promo->fresh()->service_type);
    }

    public function test_duplicate_codes_and_non_admins_are_refused(): void
    {
        $admin = $this->user('admin');
        PromoCode::create(['code' => 'TAKEN', 'type' => 'fixed', 'value' => 1000, 'per_user_limit' => 1, 'service_type' => 'all']);

        $this->withToken($admin->api_token)->postJson('/api/v1/admin/promos', ['code' => 'taken', 'discount' => 1000])
            ->assertStatus(422);
        $this->withToken($this->user('passenger')->api_token)->postJson('/api/v1/admin/promos', ['code' => 'X1', 'discount' => 1000])
            ->assertUnauthorized();
        $this->withToken($this->user('driver')->api_token)->getJson('/api/v1/admin/promos')->assertUnauthorized();
    }

    public function test_admin_lists_and_edits_vehicle_fares_used_for_pricing(): void
    {
        $admin = $this->user('admin');
        $row = \App\Models\RidePricing::create([
            'service_type' => 'tuk_tuk', 'label' => 'Tuk-Tuk', 'name_en' => 'Tuk-Tuk', 'icon' => 'fa-motorcycle',
            'base' => 3000, 'per_km' => 1500, 'per_min' => 0, 'booking_fee' => 0, 'minimum' => 4000,
            'capacity' => 3, 'active' => true,
        ]);
        \Illuminate\Support\Facades\Cache::put('ride_pricing_all', ['stale' => true], 600);

        $this->withToken($admin->api_token)->getJson('/api/v1/admin/fares')->assertOk()
            ->assertJsonPath('data.0.vehicle_type', 'tuk_tuk')
            ->assertJsonPath('data.0.base_fare', 3000)
            ->assertJsonPath('data.0.minimum_fare', 4000);

        $this->withToken($admin->api_token)->patchJson("/api/v1/admin/fares/{$row->id}", [
            'base_fare' => 3500, 'per_km' => 1600, 'minimum_fare' => 4500, 'is_active' => true,
        ])->assertOk()->assertJsonPath('data.base_fare', 3500);

        $row->refresh();
        $this->assertSame([3500, 1600, 4500], [$row->base, $row->per_km, $row->minimum]);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('ride_pricing_all'), 'fare cache must be cleared');

        $this->withToken($this->user('driver')->api_token)
            ->patchJson("/api/v1/admin/fares/{$row->id}", ['base_fare' => 1])->assertUnauthorized();
    }
}
