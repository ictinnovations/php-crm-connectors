<?php

namespace ICTInnovations\CrmConnectors\Support;

/**
 * Minimal logger seam. PSR-3 compatible in spirit without the dependency; if
 * you use a PSR-3 logger, wrap it in {@see CallableLogger}. Defaults to
 * {@see NullLogger}.
 */
interface Logger
{
    public function log(string $level, string $message): void;
}
