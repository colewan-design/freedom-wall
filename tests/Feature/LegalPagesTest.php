<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    public function test_the_privacy_notice_is_public(): void
    {
        $this->get('/privacy')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Legal/Privacy'));
    }

    public function test_the_terms_show_the_same_rules_and_helplines_as_the_wall_and_the_app(): void
    {
        $this->get('/terms')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Legal/Terms')
                ->where('rules', config('mobile.rules'))
                ->where('helplines', config('moderation.support.lines')));
    }

    public function test_both_have_named_routes_for_links(): void
    {
        $this->assertSame(url('/privacy'), route('privacy'));
        $this->assertSame(url('/terms'), route('terms'));
    }
}
