<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Redirects within this site and ends the request: the end of an
 * admin-post or form handler. One place for the exit, so the handlers
 * stay testable with a redirect stub that throws.
 */
if (!function_exists('avpvh_safe_redirect_exit')) {
    function avpvh_safe_redirect_exit(string $url): never {
        wp_safe_redirect($url);
        exit;
    }
}
