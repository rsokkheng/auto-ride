<?php

namespace Tests\Feature;

use App\Models\Ride;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The app's "notify on SOS / trip share" switches must really text the contact. */
class EmergencyContactSmsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{0:string,1:string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->sent = [];
        $test = $this;
        $this->app->instance(SmsService::class, new class($test) extends SmsService {
            public function __construct(private EmergencyContactSmsTest $test) {}
            public function send(string $to, string $message): bool
            {
                $this->test->record($to, $message);
                return true;
            }
        });
    }

    public function record(string $to, string $message): void
    {
        $this->sent[] = [$to, $message];
    }

    private function user(string $role = 'passenger'): User
    {
        return User::factory()->create([
            'role' => $role, 'name' => 'Dara',
            'api_token' => 'tok-' . uniqid(), 'token_expires_at' => now()->addHour(),
        ]);
    }

    private function contact(User $u, string $phone, bool $sos, bool $share): void
    {
        UserEmergencyContact::create([
            'user_id' => $u->id, 'name' => 'Mum', 'phone' => $phone,
            'notify_on_sos' => $sos, 'notify_on_trip_share' => $share,
        ]);
    }

    private function ride(User $passenger, string $status = Ride::STATUS_IN_PROGRESS): Ride
    {
        return Ride::create([
            'passenger_id' => $passenger->id, 'pickup_address' => 'A', 'pickup_lat' => 11.5,
            'pickup_lng' => 104.9, 'service_type' => 'tuk_tuk', 'status' => $status, 'fare' => 5000,
        ]);
    }

    private function sos(User $u, ?int $rideId = null)
    {
        return $this->withToken($u->api_token)->postJson('/api/v1/safety-incidents', array_filter([
            'incident_type' => 'sos', 'description' => 'SOS pressed', 'ride_id' => $rideId,
        ]));
    }

    public function test_sos_texts_only_contacts_who_opted_in_with_a_live_link(): void
    {
        $u = $this->user();
        $this->contact($u, '+855 12 345 678', sos: true, share: false);
        $this->contact($u, '098765432', sos: false, share: true);
        $ride = $this->ride($u);

        $this->sos($u, $ride->id)->assertCreated();

        $this->assertCount(1, $this->sent);
        [$to, $msg] = $this->sent[0];
        $this->assertSame('012345678', $to);
        $this->assertStringContainsString('Dara pressed the emergency button during a ride', $msg);
        $this->assertStringContainsString('/track/' . $ride->fresh()->share_token, $msg);
        $this->assertTrue((bool) $ride->fresh()->share_active);
    }

    public function test_sos_is_rate_limited(): void
    {
        $u = $this->user();
        $this->contact($u, '012345678', sos: true, share: true);

        $this->sos($u)->assertCreated();
        $this->sos($u)->assertCreated();

        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('/track/', $this->sent[0][1]);
    }

    public function test_sos_with_someone_elses_ride_leaks_no_link(): void
    {
        $victim = $this->user();
        $ride = $this->ride($victim);
        $u = $this->user();
        $this->contact($u, '012345678', sos: true, share: true);

        $this->sos($u, $ride->id)->assertCreated();

        $this->assertCount(1, $this->sent);
        $this->assertStringNotContainsString('/track/', $this->sent[0][1]);
        $this->assertStringNotContainsString('during a ride', $this->sent[0][1]);
        $this->assertNull($ride->fresh()->share_token);
    }

    public function test_other_incident_types_text_nobody(): void
    {
        $u = $this->user();
        $this->contact($u, '012345678', sos: true, share: true);

        $this->withToken($u->api_token)->postJson('/api/v1/safety-incidents', [
            'incident_type' => 'unsafe_driving', 'description' => 'Too fast',
        ])->assertCreated();

        $this->assertSame([], $this->sent);
    }

    public function test_sharing_a_trip_texts_opted_in_contacts_once(): void
    {
        $u = $this->user();
        $this->contact($u, '012345678', sos: true, share: true);
        $this->contact($u, '011111111', sos: true, share: false);
        $ride = $this->ride($u);

        $this->withToken($u->api_token)->postJson("/api/v1/rides/{$ride->id}/share")->assertOk();
        $this->withToken($u->api_token)->postJson("/api/v1/rides/{$ride->id}/share")->assertOk();

        $this->assertCount(1, $this->sent);
        $this->assertSame('012345678', $this->sent[0][0]);
        $this->assertStringContainsString('/track/' . $ride->fresh()->share_token, $this->sent[0][1]);
    }

    public function test_removed_fake_endpoints_are_gone(): void
    {
        $u = $this->user();
        $ride = $this->ride($u);

        $this->withToken($u->api_token)->postJson("/api/v1/rides/{$ride->id}/sos")->assertNotFound();
        $this->withToken($u->api_token)->postJson('/api/v1/safety/fake-call')->assertNotFound();
    }
}
