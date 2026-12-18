<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SensitiveRouteRateLimitTest extends TestCase
{
    public function test_sensitive_integration_and_calendar_mutations_are_rate_limited(): void
    {
        $this->assertRoutesHaveRateLimits([
            'business.calendar.default.update' => 'throttle:20,1',
            'business.calendar.staff.update' => 'throttle:20,1',
            'business.calendar.disconnect' => 'throttle:5,1',
            'business.whatsapp.store' => 'throttle:10,1',
            'business.whatsapp.update' => 'throttle:10,1',
            'business.whatsapp.destroy' => 'throttle:5,1',
        ]);
    }

    public function test_business_configuration_catalog_and_membership_mutations_are_rate_limited(): void
    {
        $this->assertRoutesHaveRateLimits([
            'business.profile.update' => 'throttle:tenant-admin-write',
            'business.hours.update' => 'throttle:tenant-admin-write',
            'business.holidays.store' => 'throttle:tenant-admin-write',
            'business.holidays.update' => 'throttle:tenant-admin-write',
            'business.holidays.destroy' => 'throttle:tenant-admin-write',
            'business.services.store' => 'throttle:tenant-admin-write',
            'business.services.update' => 'throttle:tenant-admin-write',
            'business.services.destroy' => 'throttle:tenant-admin-write',
            'business.restaurant-tables.store' => 'throttle:tenant-admin-write',
            'business.restaurant-tables.update' => 'throttle:tenant-admin-write',
            'business.restaurant-tables.destroy' => 'throttle:tenant-admin-write',
            'business.products.store' => 'throttle:tenant-admin-write',
            'business.products.update' => 'throttle:tenant-admin-write',
            'business.products.destroy' => 'throttle:tenant-admin-write',
            'business.orders.status' => 'throttle:tenant-admin-write',
            'business.orders.delivery-fee' => 'throttle:tenant-admin-write',
            'business.invitations.destroy' => 'throttle:tenant-admin-write',
            'business.members.role' => 'throttle:tenant-admin-write',
            'business.members.suspend' => 'throttle:tenant-admin-write',
            'business.members.reactivate' => 'throttle:tenant-admin-write',
            'business.members.destroy' => 'throttle:tenant-admin-write',
            'business.staff.store' => 'throttle:tenant-admin-write',
            'business.staff.update' => 'throttle:tenant-admin-write',
            'business.staff.destroy' => 'throttle:tenant-admin-write',
            'business.staff.hours.update' => 'throttle:tenant-admin-write',
            'business.faqs.store' => 'throttle:tenant-admin-write',
            'business.faqs.update' => 'throttle:tenant-admin-write',
            'business.faqs.destroy' => 'throttle:tenant-admin-write',
            'business.appointments.policy.update' => 'throttle:tenant-admin-write',
            'business.staff.exceptions.store' => 'throttle:tenant-admin-write',
            'business.staff.exceptions.update' => 'throttle:tenant-admin-write',
            'business.staff.exceptions.destroy' => 'throttle:tenant-admin-write',
        ]);
    }

    public function test_conversation_and_appointment_state_changes_are_rate_limited(): void
    {
        $this->assertRoutesHaveRateLimits([
            'conversations.take' => 'throttle:tenant-admin-write',
            'conversations.release' => 'throttle:tenant-admin-write',
            'conversations.handover' => 'throttle:tenant-admin-write',
            'conversations.assign' => 'throttle:tenant-admin-write',
            'conversations.close' => 'throttle:tenant-admin-write',
            'conversations.reopen' => 'throttle:tenant-admin-write',
            'business.appointments.cancel' => 'throttle:10,1',
        ]);
    }

    /**
     * @param array<string, string> $limits
     */
    private function assertRoutesHaveRateLimits(array $limits): void
    {
        foreach ($limits as $name => $expectedMiddleware) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "Expected route [{$name}] to exist.");
            $this->assertContains(
                $expectedMiddleware,
                $route->gatherMiddleware(),
                "Expected route [{$name}] to include [{$expectedMiddleware}].",
            );
        }
    }
}
