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

    public function test_public_sitemap_and_robots_files_contain_expected_seo_directives(): void
    {
        $sitemapPath = public_path('sitemap.xml');
        $robotsPath = public_path('robots.txt');

        $this->assertFileExists($sitemapPath);
        $this->assertFileExists($robotsPath);

        $sitemap = file_get_contents($sitemapPath);
        $robots = file_get_contents($robotsPath);

        $this->assertIsString($sitemap);
        $this->assertIsString($robots);
        $this->assertStringContainsString('https://wa.juncsys.com/', $sitemap);
        $this->assertStringContainsString('https://wa.juncsys.com/onboarding-pricing', $sitemap);
        $this->assertStringContainsString('User-agent: *', $robots);
        $this->assertStringContainsString('Sitemap: https://wa.juncsys.com/sitemap.xml', $robots);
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
