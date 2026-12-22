<?php

namespace Tests\Unit;

use App\Services\Privacy\CustomerIdentifierHasher;
use Tests\TestCase;

class CustomerIdentifierHasherTest extends TestCase
{
    public function test_current_and_previous_hmac_keys_continue_to_match_existing_tombstones(): void
    {
        config([
            'services.customer_deletion.identifier_hmac_key' => 'new-dedicated-stable-key',
            'services.customer_deletion.identifier_hmac_previous_keys' => ['previous-app-key'],
        ]);

        $hasher = app(CustomerIdentifierHasher::class);
        $identifier = '923001112233';

        $this->assertSame(hash_hmac('sha256', $identifier, 'new-dedicated-stable-key'), $hasher->hash($identifier));
        $this->assertContains(hash_hmac('sha256', $identifier, 'previous-app-key'), $hasher->hashes($identifier));
        $this->assertContains($hasher->hash($identifier), $hasher->hashes($identifier));
    }
}
