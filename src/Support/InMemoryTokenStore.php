<?php

namespace ICTInnovations\CrmConnectors\Support;

/** Process-lifetime token cache. The default when none is injected. */
class InMemoryTokenStore implements TokenStore
{
    /** @var array<string, array{value:string, exp:int}> */
    private array $data = [];

    public function get(string $scope, string $key): ?string
    {
        $k = $scope . "\0" . $key;
        if (!isset($this->data[$k])) {
            return null;
        }
        $row = $this->data[$k];
        if ($row['exp'] > 0 && $row['exp'] < time()) {
            unset($this->data[$k]);
            return null;
        }
        return $row['value'];
    }

    public function put(string $scope, string $key, string $value, int $expiresAt = 0): void
    {
        $this->data[$scope . "\0" . $key] = ['value' => $value, 'exp' => $expiresAt];
    }
}
