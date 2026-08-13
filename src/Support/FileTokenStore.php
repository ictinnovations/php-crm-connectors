<?php

namespace ICTInnovations\CrmConnectors\Support;

/**
 * JSON-file token cache that survives process restarts. Suitable for a single
 * worker; for multi-process use inject a shared store (Redis/DB) instead.
 */
class FileTokenStore implements TokenStore
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function get(string $scope, string $key): ?string
    {
        $all = $this->read();
        $k = $scope . '|' . $key;
        if (!isset($all[$k])) {
            return null;
        }
        $row = $all[$k];
        if (($row['exp'] ?? 0) > 0 && $row['exp'] < time()) {
            return null;
        }
        return $row['value'] ?? null;
    }

    public function put(string $scope, string $key, string $value, int $expiresAt = 0): void
    {
        $all = $this->read();
        $all[$scope . '|' . $key] = ['value' => $value, 'exp' => $expiresAt];
        @file_put_contents($this->path, json_encode($all), LOCK_EX);
    }

    private function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $j = json_decode((string) file_get_contents($this->path), true);
        return is_array($j) ? $j : [];
    }
}
