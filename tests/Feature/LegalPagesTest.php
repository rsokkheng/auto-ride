<?php

namespace Tests\Feature;

use Tests\TestCase;

/** App Store and Play need a public Privacy Policy URL. */
class LegalPagesTest extends TestCase
{
    public function test_privacy_policy_is_public_in_both_languages(): void
    {
        config(['mail.from.address' => 'support@roteh.test']);

        $this->get('/privacy')->assertOk()
            ->assertSee('Privacy Policy — ROTEH APP')
            ->assertSee('គោលការណ៍ឯកជនភាព')
            ->assertSee('mailto:support@roteh.test', false)
            ->assertSee('/delete-account', false)
            ->assertDontSee('CONTACT_EMAIL')
            ->assertDontSee('[EMAIL]');
    }
}
