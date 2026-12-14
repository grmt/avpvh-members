<?php
declare(strict_types=1);

/**
 * avpvh_safe_redirect_exit() really ends the request after redirecting.
 * Unlike the other tests, the redirect stub here does not throw, so the
 * exit runs: this process ends there and the shutdown function reports.
 *
 * Run: php scripts/test-redirect-exit.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

$redirected = [];
function wp_safe_redirect(string $url): bool {
    $GLOBALS['redirected'][] = $url;
    return true;
}

register_shutdown_function(static function (): void {
    $ok = $GLOBALS['redirected'] === ['https://club.example.test/wp-admin/admin.php?page=x'];
    echo ($ok ? '[OK] ' : '[FAIL] ') . 'redirects once to the given address, then exits' . PHP_EOL;
});

require_once dirname(__DIR__) . '/includes/redirect.php';
avpvh_safe_redirect_exit('https://club.example.test/wp-admin/admin.php?page=x');
echo '[FAIL] the request went on after the redirect' . PHP_EOL;
