<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicMarketingPagesTest extends TestCase
{
    public function test_guest_landing_page_renders_public_marketing_home(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Marketing')
                ->where('page', 'home'));
    }

    public function test_public_information_pages_are_available_to_guests(): void
    {
        foreach ([
            '/about' => 'about',
            '/pricing' => 'pricing',
            '/contact' => 'contact',
            '/terms' => 'terms',
            '/privacy' => 'privacy',
        ] as $uri => $pageName) {
            $this->get($uri)
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Public/Marketing')
                    ->where('page', $pageName));
        }
    }
}
