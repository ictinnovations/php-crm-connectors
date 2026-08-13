<?php

/**
 * Compatibility shims for helper functions the connectors reference in their
 * ICTContact-native form() descriptors. Guarded by function_exists so this is
 * a no-op when the library runs inside a host (ICTContact, a framework) that
 * already defines them. Loaded automatically via composer "files" autoload.
 */

if (!function_exists('t')) {
    /** Translate/echo helper — identity in standalone mode. */
    function t($string, $args = [])
    {
        if (!empty($args) && is_array($args)) {
            return strtr($string, $args);
        }
        return $string;
    }
}
