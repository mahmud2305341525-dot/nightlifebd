<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_switch_between_bengali_and_english_across_pages(): void
    {
        $this->from(route('home'))->get(route('lang', 'bn'))->assertRedirect(route('home'));
        $this->get(route('home'))->assertSee('মূল কনটেন্টে যান');

        $this->from(route('home'))->get(route('lang', 'en'))->assertRedirect(route('home'));
        $this->get(route('home'))->assertSee('Skip to main content');
    }

    public function test_authenticated_users_keep_the_selected_locale(): void
    {
        $user = $this->userWithRole('user');

        $this->actingAs($user)
            ->from(route('home'))
            ->get(route('lang', 'bn'))
            ->assertRedirect(route('home'));

        $this->assertSame('bn', $user->fresh()->locale);
        $this->get(route('home'))->assertSee('মূল কনটেন্টে যান');
    }
}
