<?php

namespace ICTInnovations\CrmConnectors\Support;

/**
 * Pluggable store for OAuth access tokens (and any short-lived secret a
 * connector caches between calls). Implement this to back tokens with Redis,
 * a database, a file, etc. Two implementations ship in the box:
 * {@see InMemoryTokenStore} and {@see FileTokenStore}.
 */
interface TokenStore
{
    /**
     * @return string|null The stored value, or null if absent/expired.
     */
    public function get(string $scope, string $key): ?string;

    /**
     * @param int $expiresAt Unix timestamp; 0 = never expires.
     */
    public function put(string $scope, string $key, string $value, int $expiresAt = 0): void;
}
