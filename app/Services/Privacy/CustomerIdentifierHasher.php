<?php

namespace App\Services\Privacy;

use RuntimeException;

class CustomerIdentifierHasher
{
    public function hash(string $identifier): string
    {
        return hash_hmac('sha256', $identifier, $this->currentKey());
    }

    /**
     * Include the current key and explicitly retained previous keys so existing
     * deletion tombstones remain effective during a controlled key rotation.
     *
     * @return array<int, string>
     */
    public function hashes(string $identifier): array
    {
        return array_values(array_unique(array_map(
            static fn (string $key): string => hash_hmac('sha256', $identifier, $key),
            $this->keys(),
        )));
    }

    private function currentKey(): string
    {
        $key = config('services.customer_deletion.identifier_hmac_key') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Customer deletion HMAC key is not configured.');
        }
        return $key;
    }

    /** @return array<int, string> */
    private function keys(): array
    {
        $current = $this->currentKey();
        $previous = config('services.customer_deletion.identifier_hmac_previous_keys', []);
        $previous = is_array($previous) ? $previous : [];

        return array_values(array_unique(array_filter(
            [$current, ...$previous],
            static fn ($key): bool => is_string($key) && $key !== '',
        )));
    }
}
