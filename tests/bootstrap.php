<?php
/**
 * Minimal PSR-4 autoloader so the suite (and the examples) run without a
 * `composer install`. Composer's generated autoloader is used in real projects.
 */

spl_autoload_register(function (string $class): void {
    $prefix = 'ICTInnovations\\CrmConnectors\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $rel = substr($class, strlen($prefix));
    // Tests\ maps to tests/, everything else to src/
    if (strncmp($rel, 'Tests\\', 6) === 0) {
        $path = __DIR__ . '/' . str_replace('\\', '/', substr($rel, 6)) . '.php';
    } else {
        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $rel) . '.php';
    }
    if (is_file($path)) {
        require $path;
    }
});

require dirname(__DIR__) . '/src/Support/shims.php';
