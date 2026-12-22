<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SocialLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function google(array $claims): \Illuminate\Testing\TestResponse
    {
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/*' => Http::response($claims + [
            'sub' => 'g-1', 'name' => 'Dara', 'email' => 'dara@example.com', 'email_verified' => 'true',
        ])]);

        return $this->postJson('/api/v1/auth/social', ['provider' => 'google', 'token' => 'x']);
    }

    public function test_google_accepts_our_apps(): void
    {
        $this->google(['aud' => '302191973529-abc.apps.googleusercontent.com'])->assertOk();
    }

    public function test_google_rejects_another_apps_token_even_with_no_client_id_configured(): void
    {
        config(['services.google.client_id' => null]);
        $this->google(['aud' => '999999999999-abc.apps.googleusercontent.com'])->assertUnauthorized();
        $this->assertSame(0, User::count());
    }

    public function test_google_unverified_email_does_not_take_over_an_account(): void
    {
        $owner = User::factory()->create(['email' => 'dara@example.com']);
        $this->google(['aud' => '302191973529-abc.apps.googleusercontent.com', 'email_verified' => 'false'])->assertOk();
        $this->assertNull($owner->fresh()->social_id);
        $this->assertSame(2, User::count());
    }

    public function test_google_signup_without_email_gets_a_placeholder_nobody_can_own(): void
    {
        $this->google(['aud' => '302191973529-abc.apps.googleusercontent.com', 'email' => null])->assertOk();
        $this->assertStringEndsWith('@no-email.invalid', User::first()->email);
    }

    public function test_facebook_is_off_without_an_app_id_and_rejects_other_apps(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/app*' => Http::response(['id' => '111']),
            'graph.facebook.com/me*'  => Http::response(['id' => 'fb-1', 'name' => 'Dara', 'email' => 'dara@example.com']),
        ]);
        $login = fn () => $this->postJson('/api/v1/auth/social', ['provider' => 'facebook', 'token' => 'x']);

        config(['services.facebook.app_id' => null]);
        $login()->assertUnauthorized();
        config(['services.facebook.app_id' => '999']);
        $login()->assertUnauthorized();
        $this->assertSame(0, User::count());

        config(['services.facebook.app_id' => '111']);
        $login()->assertOk();
    }
}
