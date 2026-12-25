<?php

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\ChatConversation;
use App\Models\Ride;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Services\RideDispatchService;
use App\Support\ContentFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Reporting, blocking and suspension (App Store Guideline 1.2). */
class ModerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Redis::del('drivers:geo');
    }

    private function user(string $role, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'role'              => $role,
            'api_token'         => 'test-token-' . uniqid(),
            'token_expires_at'  => now()->addHour(),
            'available'         => $role === 'driver',
            'current_latitude'  => 11.5564,
            'current_longitude' => 104.9282,
            'rating'            => 5.0,
        ], $extra));
    }

    private function ride(User $passenger, ?User $driver = null, string $status = Ride::STATUS_COMPLETED): Ride
    {
        return Ride::create([
            'passenger_id' => $passenger->id, 'driver_id' => $driver?->id,
            'pickup_address' => 'A', 'pickup_lat' => 11.5564, 'pickup_lng' => 104.9282,
            'service_type' => 'motorcycle', 'status' => $status, 'fare' => 5000,
        ]);
    }

    public function test_passenger_reports_and_blocks_driver_after_a_trip(): void
    {
        User::factory()->create(['role' => 'admin']);
        $passenger = $this->user('passenger');
        $driver    = $this->user('driver');
        $ride      = $this->ride($passenger, $driver);

        $this->withToken($passenger->api_token)->postJson('/api/v1/reports', [
            'user_id' => $driver->id, 'context' => 'ride_chat', 'context_id' => (string) $ride->id,
            'reason' => 'harassment', 'message_text' => 'rude message', 'block' => true,
        ])->assertOk()->assertJsonPath('data.blocked', true);

        $this->assertDatabaseHas('user_reports', ['reporter_id' => $passenger->id, 'reported_user_id' => $driver->id, 'status' => 'open']);
        $this->assertTrue(UserBlock::between($passenger->id, $driver->id));
        $this->assertSame(1, AdminNotification::where('type', AdminNotification::USER_REPORT)->count());

        $this->withToken($passenger->api_token)->getJson('/api/v1/blocks')
            ->assertOk()->assertJsonPath('data.blocks.0.user_id', $driver->id);
    }

    public function test_report_from_rating_screen_finds_the_driver_from_the_ride(): void
    {
        $passenger = $this->user('passenger');
        $driver    = $this->user('driver');
        $ride      = $this->ride($passenger, $driver);

        $this->withToken($passenger->api_token)->postJson('/api/v1/reports', [
            'context' => 'rating', 'context_id' => (string) $ride->id, 'reason' => 'safety', 'block' => true,
        ])->assertOk();

        $this->assertDatabaseHas('user_reports', ['reported_user_id' => $driver->id, 'context' => 'rating']);
        $this->assertTrue(UserBlock::between($passenger->id, $driver->id));

        // Someone else's ride can't be used to report its driver.
        $stranger = $this->user('passenger');
        $this->withToken($stranger->api_token)->postJson('/api/v1/reports', [
            'context' => 'rating', 'context_id' => (string) $ride->id, 'reason' => 'spam',
        ])->assertForbidden();
    }

    public function test_cannot_report_or_block_a_stranger(): void
    {
        $a = $this->user('passenger');
        $b = $this->user('driver');

        $this->withToken($a->api_token)->postJson('/api/v1/reports', [
            'user_id' => $b->id, 'context' => 'chat', 'reason' => 'spam',
        ])->assertForbidden();
        $this->withToken($a->api_token)->postJson('/api/v1/blocks', ['user_id' => $b->id])->assertForbidden();
    }

    public function test_blocked_driver_is_never_offered_or_able_to_take_the_passengers_ride(): void
    {
        $passenger = $this->user('passenger');
        $blocked   = $this->user('driver');
        $other     = $this->user('driver');
        UserBlock::create(['blocker_id' => $passenger->id, 'blocked_id' => $blocked->id]);

        $ride = $this->ride($passenger, null, Ride::STATUS_REQUESTED);
        app(RideDispatchService::class)->start($ride->fresh());
        $ride->refresh();

        $this->assertNotContains($blocked->id, $ride->dispatch_queue ?? []);
        $this->assertContains($other->id, $ride->dispatch_queue ?? []);

        $this->withToken($blocked->api_token)->postJson("/api/v1/rides/{$ride->id}/accept")
            ->assertForbidden()->assertJsonPath('code', 'blocked');

        $ids = collect($this->withToken($blocked->api_token)->getJson('/api/v1/rides/available')->json('data.rides.data'))->pluck('id');
        $this->assertNotContains($ride->id, $ids);
    }

    public function test_block_stops_chat_and_hides_conversation_until_unblocked(): void
    {
        $passenger = $this->user('passenger');
        $driver    = $this->user('driver');
        $conv = ChatConversation::create(['passenger_id' => $passenger->id, 'driver_id' => $driver->id, 'status' => 'open']);

        $this->withToken($driver->api_token)->postJson('/api/v1/blocks', ['user_id' => $passenger->id])->assertOk();

        $this->withToken($passenger->api_token)->postJson("/api/v1/chats/{$conv->id}/messages", ['message' => 'hi'])
            ->assertForbidden();
        $this->assertCount(0, $this->withToken($passenger->api_token)->getJson('/api/v1/chats')->json('data.conversations'));

        $this->withToken($driver->api_token)->deleteJson("/api/v1/blocks/{$passenger->id}")->assertOk();
        $this->assertFalse(UserBlock::between($passenger->id, $driver->id));
    }

    public function test_admin_suspension_signs_the_user_out_and_blocks_login(): void
    {
        $admin     = User::factory()->create(['role' => 'admin']);
        $passenger = $this->user('passenger');
        $driver    = $this->user('driver', ['password' => 'secret-pass-1']);
        $this->ride($passenger, $driver);
        $report = UserReport::create([
            'reporter_id' => $passenger->id, 'reported_user_id' => $driver->id,
            'context' => 'ride', 'reason' => 'safety',
        ]);
        $token = $driver->api_token;

        $this->withoutMiddleware(\App\Http\Middleware\AdminAuth::class)->actingAs($admin)
            ->post(route('admin.user-reports.suspend', $report))->assertRedirect();

        $this->assertNotNull($driver->fresh()->suspended_at);
        $this->assertSame('actioned', $report->fresh()->status);
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $driver->email, 'password' => 'secret-pass-1'])
            ->assertForbidden()->assertJsonPath('code', 'account_suspended');
    }

    public function test_objectionable_words_are_masked(): void
    {
        $this->assertSame('you **** idiot, Shitake ok', ContentFilter::clean('you fuck idiot, Shitake ok'));
        $this->assertSame('សួស្តី', ContentFilter::clean('សួស្តី'));
    }
}
