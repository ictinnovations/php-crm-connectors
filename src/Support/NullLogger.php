<?php

namespace ICTInnovations\CrmConnectors\Support;

/** Discards everything. The default when no logger is injected. */
final class NullLogger implements Logger
{
    public function log(string $level, string $message): void {}
}
