<?php

namespace ICTInnovations\CrmConnectors\Support;

/** Adapts any callable(string $level, string $message) into a Logger. */
final class CallableLogger implements Logger
{
    /** @var callable */
    private $fn;

    public function __construct(callable $fn)
    {
        $this->fn = $fn;
    }

    public function log(string $level, string $message): void
    {
        ($this->fn)($level, $message);
    }
}
