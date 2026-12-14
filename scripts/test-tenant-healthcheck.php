<?php
declare(strict_types=1);

/**
 * Runs includes/tenant/healthcheck.php against a fictitious tenant: the
 * output per protected page (with its groups), the Authelia answer and the
 * exit code. The healthcheck ends the script, so the checks run in a
 * shutdown function.
 *
 * Run:
 *   php scripts/test-tenant-healthcheck.php
 */

define('ABSPATH', __DIR__ . '/');
define('AVPVH_TENANT_CONFIG', [
    'tenant_id'               => 'rsp',
    'ancestors'               => [],
    'ancestor_admin_groups'   => [],
    'canonical_host'          => 'site.example.invalid',
    'authelia_url'            => 'https://auth.example.invalid',
    'authelia_authz_url'      => 'http://authelia:9091/api/authz/auth-request',
    'authelia_session_cookie' => 'test_session',
    'member_group'            => 'rsp-leden',
    'admin_group'             => 'rsp-admins',
    'members_only_pages'      => ['leden', 'brief-aan-x' => ['groep-x', 'rsp-admins'], 'weg' => ['groep-x']],
]);

$test_request = [];
function wp_parse_url(string $u, int $c = -1): mixed { return parse_url($u, $c); }
function home_url(string $p = '/'): string { return 'https://site.example.invalid/' . ltrim($p, '/'); }
function sanitize_title(string $v): string { return strtolower(trim($v)); }
function wp_remote_get(string $url, array $args): array {
    $GLOBALS['test_request'] = [$url, $args['headers']['X-Original-URL'] ?? ''];
    return ['code' => 401];
}
function is_wp_error(mixed $v): bool { return false; }
function wp_remote_retrieve_response_code(array $r): int { return $r['code']; }

$wpdb = new class {
    public string $posts = 'wp_posts';
    public function prepare(string $sql, string $slug): string { return $slug; }
    public function get_col(string $slug): array { return ['leden' => ['12'], 'brief-aan-x' => ['20']][$slug] ?? []; }
};

register_shutdown_function(static function (): void {
    $out = (string) ob_get_clean();
    $failures = 0;
    $check = static function (string $label, bool $ok) use (&$failures, $out): void {
        echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok ? '' : ' — ' . json_encode($out)) . "\n";
        $failures += $ok ? 0 : 1;
    };
    $check('the configuration is valid', str_contains($out, "Configuratie geldig.\n"));
    $check('the whole-site setting is shown', str_contains($out, "Hele site alleen voor leden: nee\n"));
    $check('a plain slug shows the content groups', str_contains($out, "Afgeschermde pagina 'leden': 12 (voor rsp-leden)\n"));
    $check('a page with its own groups shows them', str_contains($out, "Afgeschermde pagina 'brief-aan-x': 20 (voor groep-x, rsp-admins)\n"));
    $check('a missing page is reported', str_contains($out, "Afgeschermde pagina 'weg': NIET GEVONDEN (voor groep-x)\n"));
    $check('Authelia is asked about the probe URL', $GLOBALS['test_request'] === ['http://authelia:9091/api/authz/auth-request', 'https://site.example.invalid/avpvh-sso/']
        && str_contains($out, ': 401'));
    $check('without a directory Google/Microsoft is reported off', str_contains($out, 'Directory: niet ingesteld'));
    echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
    if ($failures !== 0) {
        exit(1);
    }
});

ob_start();
require __DIR__ . '/../includes/tenant/healthcheck.php';
