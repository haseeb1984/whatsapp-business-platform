<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicMarketingPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_landing_page_renders_public_marketing_home(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Marketing')
                ->where('page', 'home'));
    }


    public function test_public_pricing_page_exposes_only_active_public_subscription_plans(): void
    {
        SubscriptionPlan::query()->create([
            'name' => 'Standard',
            'slug' => 'standard',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => 25000,
            'features' => ['Shared inbox', 'Bookings'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);
        SubscriptionPlan::query()->create([
            'name' => 'Hidden Plan',
            'slug' => 'hidden-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => false,
            'is_contact_sales' => false,
            'sort_order' => 2,
        ]);
        SubscriptionPlan::query()->create([
            'name' => 'Inactive Plan',
            'slug' => 'inactive-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'limits' => [],
            'is_active' => false,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 3,
        ]);

        $this->get('/pricing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/Marketing')
                ->where('page', 'pricing')
                ->has('plans', 1)
                ->where('plans.0.name', 'Standard')
                ->where('plans.0.currency', 'PKR')
                ->where('plans.0.monthly_price', '2500.00')
                ->where('plans.0.features.0', 'Shared inbox'));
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
