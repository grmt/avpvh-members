<?php
declare(strict_types=1);

/**
 * Accepted e-mail login attempts retain their username and connection IP.
 * DNS is a fixture, disabled only in this test's isolated PHP process.
 * Run: php scripts/test-login-attempt-email.php (it adds
 *      -d disable_functions=checkdnsrr itself)
 */
define('ABSPATH', __DIR__ . '/');
define('AVPVH_PLUGIN_DIR', dirname(__DIR__) . '/');

if (function_exists('checkdnsrr')) {
    // Run directly: start again in a PHP process with the real DNS lookup
    // switched off, so the fixture below takes its place.
    if (PHP_SAPI !== 'cli' || realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        fwrite(STDERR, "Run with php -d disable_functions=checkdnsrr.\n");
        exit(1);
    }
    passthru(escapeshellarg(PHP_BINARY) . ' -d disable_functions=checkdnsrr ' . escapeshellarg(__FILE__), $status);
    exit($status);
}
if (!function_exists('checkdnsrr')) {
    function checkdnsrr(string $host, string $type = 'MX'): bool {
        $records = ['example.invalid' => ['MX'], 'host.example.invalid' => ['A'], 'mailinator.com' => ['MX']];
        return in_array($type, $records[$host] ?? [], true);
    }
}
function is_email(string $email): bool { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field(string $value): string { return trim($value); }
function wp_unslash(mixed $value): mixed { return $value; }
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { exit(1); }
}

$wpdb = new class {
    public string $prefix = 'pvh_';
    public array $attempts = [];
    public function insert(string $table, array $row, array $formats): int {
        $this->attempts[] = ['table' => $table, 'row' => $row];
        return 1;
    }
};
require_once AVPVH_PLUGIN_DIR . 'includes/class-db.php';

$_SERVER['REMOTE_ADDR'] = ' 192.0.2.40 ';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
AVPVH_DB::log_attempt('fixture@example.invalid', 'google', 'success');
check('accepted email logs its method and result without needing a username', $wpdb->attempts === [[
    'table' => 'pvh_avm_login_attempts',
    'row' => ['email' => 'fixture@example.invalid', 'username' => '', 'method' => 'google', 'result' => 'success', 'ip' => '192.0.2.40'],
]]);

AVPVH_DB::log_attempt('fixture@example.invalid', 'proxy', 'no_account', 'fixture.member');
check('accepted email also retains the provided login name', $wpdb->attempts[1]['row'] === [
    'email' => 'fixture@example.invalid', 'username' => 'fixture.member', 'method' => 'proxy', 'result' => 'no_account', 'ip' => '192.0.2.40',
]);
check('untrusted forwarding header never replaces the connection IP', count(array_filter($wpdb->attempts, static fn($r) => $r['row']['ip'] === '198.51.100.99')) === 0);

AVPVH_DB::log_attempt('fixture@host.example.invalid', 'microsoft', 'success');
check('A-only mail domain still accepts a login attempt', count($wpdb->attempts) === 3
    && $wpdb->attempts[2]['row']['email'] === 'fixture@host.example.invalid');
AVPVH_DB::log_attempt('fixture@no-dns.example.invalid', 'google', 'success');
AVPVH_DB::log_attempt('fixture@mailinator.com', 'google', 'success');
check('missing DNS and disposable domains are still rejected', count($wpdb->attempts) === 3);

foreach (['not-an-address', 'fixture@no-dns.example.invalid', 'fixture@mailinator.com'] as $email) {
    AVPVH_DB::log_attempt($email, 'proxy', 'no_account', 'fixture.member');
}
check('known login name keeps an account-link failure even when mail validation fails', count($wpdb->attempts) === 6
    && count(array_filter(array_slice($wpdb->attempts, 3), static fn($r) => $r['row']['email'] === ''
        && $r['row']['username'] === 'fixture.member' && $r['row']['result'] === 'no_account')) === 3);

echo "Login attempt email tests: OK\n";
