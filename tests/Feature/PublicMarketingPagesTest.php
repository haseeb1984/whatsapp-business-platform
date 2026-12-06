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

    public function test_public_sitemap_and_robots_directives_are_available(): void
    {
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('https://wa.juncsys.com/', false)
            ->assertSee('https://wa.juncsys.com/onboarding-pricing', false);

        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('User-agent: *')
            ->assertSee('Sitemap: https://wa.juncsys.com/sitemap.xml');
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
