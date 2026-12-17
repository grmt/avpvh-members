<?php
declare(strict_types=1);

/**
 * Accepted and rejected authentication steps from Authelia end up in the login
 * attempts with the right result, the member's e-mail address and what was
 * typed; a login name alone is enough for log_attempt(). Steps for another
 * site stay out (and an earlier copy is removed).
 *
 * Run:
 *   php scripts/test-login-attempt-import.php
 */

define('ABSPATH', __DIR__ . '/');

class AVPVH_Directory_Cache {
    public static function table(): string { return 'pvh_avm_directory_users'; }
}

class AVPVH_Test_WPDB {
    public string $prefix = 'pvh_';
    public array $rows = [];
    public array $inserted = [];
    public array $deleted = [];
    public bool $fail_write = false;
    public function prepare(string $query, mixed ...$args): string {
        foreach ($args as $arg) {
            $query = (string) preg_replace('/%[sd]/', "'" . addslashes((string) $arg) . "'", $query, 1);
        }
        return $query;
    }
    public function get_row(string $query): ?object {
        // The member lookup by LDAP uid: only "fixture.member" exists.
        return str_contains($query, "'fixture.member'") ? (object) ['id' => 10, 'email' => 'fixture@example.invalid'] : null;
    }
    public function query(string $query): int|false {
        if ($this->fail_write) { return false; }
        if (preg_match("/\\ADELETE .* external_id = 'authelia:(\\d+)'\\z/s", $query, $d)) {
            $this->deleted[] = (int) $d[1];
            $found = isset($this->rows[$d[1]]);
            unset($this->rows[$d[1]]);
            return $found ? 1 : 0;
        }
        preg_match("/'authelia', '([a-z_0-9]+)', '[^']*', 'authelia:(\d+)'/", $query, $m);
        if (!$m) { return 0; }
        if (isset($this->rows[$m[2]])) { return 0; } // INSERT IGNORE on external_id
        preg_match("/VALUES \('([^']*)', '([^']*)', '([^']*)'/", $query, $v);
        $this->rows[$m[2]] = ['time' => $v[1], 'email' => $v[2], 'username' => $v[3], 'result' => $m[1]];
        return 1;
    }
    public function insert(string $table, array $data, array $format): int {
        $this->inserted[] = [$table, $data];
        return 1;
    }
}
$wpdb = new AVPVH_Test_WPDB();

function is_email(string $email): bool { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field(string $value): string { return trim($value); }
function wp_unslash(mixed $value): mixed { return $value; }
function home_url(string $path = ''): string { return $GLOBALS['home_url'] . $path; }
$GLOBALS['home_url'] = 'https://www.example.invalid';
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }

require_once dirname(__DIR__) . '/includes/class-db.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { $failures++; }
}

$base = ['successful' => 0, 'banned' => 0, 'auth_type' => '1FA', 'ip' => '192.0.2.7'];
$rows = [
    ['id' => 1, 'time' => '2026-12-11 19:55:19', 'username' => '', 'input' => 'unknown@example.invalid'] + $base,
    ['id' => 2, 'time' => '2026-12-12 01:10:11', 'username' => '', 'input' => 'test'] + $base,
    ['id' => 3, 'time' => '2026-12-12 01:11:00', 'username' => 'fixture.member', 'input' => ''] + $base,
    ['id' => 4, 'time' => '2026-12-12 01:12:00', 'username' => 'fixture.member', 'auth_type' => 'TOTP'] + $base,
    ['id' => 5, 'time' => '2026-12-12 01:13:00', 'username' => 'fixture.member', 'banned' => 1] + $base,
    ['id' => 6, 'time' => '2026-12-12 01:14:00', 'username' => 'gone.member'] + $base,
    ['id' => 7, 'time' => '2026-12-12 01:15:00', 'username' => 'fixture.member', 'successful' => 1] + $base,
    ['id' => 8, 'time' => 'yesterday', 'username' => 'fixture.member'] + $base,
    ['id' => 0, 'time' => '2026-12-12 01:16:00', 'username' => 'fixture.member'] + $base,
    ['id' => 9, 'time' => '2026-12-12 01:17:00', 'username' => 'fixture.member', 'successful' => 1, 'auth_type' => 'WebAuthn'] + $base,
    ['id' => 10, 'time' => '2026-12-12 01:18:00', 'username' => 'fixture.member', 'successful' => 1, 'auth_type' => 'TOTP'] + $base,
];
$added = AVPVH_DB::import_authelia_attempts($rows);
$r = $wpdb->rows;
check('accepted and rejected steps added; bad time and missing id skipped', $added === 9 && array_keys($r) === [1, 2, 3, 4, 5, 6, 7, 9, 10]);
check('unknown address: typed e-mail kept as e-mail and input', $r['1'] === ['time' => '2026-12-11 19:55:19', 'email' => 'unknown@example.invalid', 'username' => 'unknown@example.invalid', 'result' => 'unknown_user']);
check('unknown name: no e-mail, typed name kept', $r['2']['email'] === '' && $r['2']['username'] === 'test' && $r['2']['result'] === 'unknown_user');
check('known user, wrong password: member e-mail and uid', $r['3'] === ['time' => '2026-12-12 01:11:00', 'email' => 'fixture@example.invalid', 'username' => 'fixture.member', 'result' => 'wrong_password']);
check('second factor failure', $r['4']['result'] === 'wrong_2fa');
check('ban wins over the other results', $r['5']['result'] === 'banned');
check('LDAP user without member: uid kept, no e-mail', $r['6']['email'] === '' && $r['6']['username'] === 'gone.member' && $r['6']['result'] === 'wrong_password');
check('accepted password is an Authelia step, not a website session', $r[7]['result'] === 'password_ok');
check('accepted WebAuthn and TOTP are second-factor steps', $r[9]['result'] === 'second_factor_ok' && $r[10]['result'] === 'second_factor_ok');
check('importing the same rows again adds nothing', AVPVH_DB::import_authelia_attempts($rows) === 0);
$step = ['id' => 20, 'time' => '2026-12-12 02:00:00', 'username' => 'fixture.member', 'successful' => 1] + $base;
$other = ['request_uri' => 'https://www.other.invalid/avpvh-sso/'] + $step;
$wpdb->rows = [];
check('a step for another site is not stored', AVPVH_DB::import_authelia_attempts([$other]) === 0 && $wpdb->rows === []);
check('a step for this site is stored', AVPVH_DB::import_authelia_attempts([['request_uri' => 'https://WWW.example.invalid./avpvh-sso/?x=1'] + $step]) === 1 && isset($wpdb->rows[20]));
check('importing it again as another site\'s step removes the earlier copy', AVPVH_DB::import_authelia_attempts([$other]) === 0 && !isset($wpdb->rows[20]) && $wpdb->deleted === [20, 20]);
check('the bare domain and a subdomain are this site', AVPVH_DB::import_authelia_attempts([
    ['id' => 21, 'request_uri' => 'https://example.invalid/'] + $step,
    ['id' => 22, 'request_uri' => 'https://sub.example.invalid/wp-admin/'] + $step,
]) === 2);
check('a look-alike domain is not this site', AVPVH_DB::import_authelia_attempts([['id' => 23, 'request_uri' => 'https://notexample.invalid/'] + $step]) === 0);
check('empty request_uri: a member\'s step is stored', AVPVH_DB::import_authelia_attempts([['id' => 24, 'request_uri' => ''] + $step]) === 1);
check('empty request_uri: a non-member\'s or unknown user\'s step is not', AVPVH_DB::import_authelia_attempts([
    ['id' => 25, 'request_uri' => '', 'username' => 'gone.member'] + $step,
    ['id' => 26, 'request_uri' => '', 'username' => '', 'input' => 'test'] + $step,
]) === 0 && !isset($wpdb->rows[25]) && !isset($wpdb->rows[26]));

$wpdb->fail_write = true;
$thrown = false;
try {
    AVPVH_DB::import_authelia_attempts([['id' => 11, 'time' => '2026-12-12 01:19:00', 'username' => 'fixture.member'] + $base]);
} catch (AVPVH_Login_Attempt_Import_Exception $error) {
    $thrown = str_contains($error->getMessage(), 'could not be stored');
}
check('storage failure propagates so the importer can retry', $thrown);
$thrown = false;
try {
    AVPVH_DB::import_authelia_attempts([$other]);
} catch (AVPVH_Login_Attempt_Import_Exception $error) {
    $thrown = str_contains($error->getMessage(), 'could not be removed');
}
check('failure to remove another site\'s copy propagates too', $thrown);
$wpdb->fail_write = false;

$_SERVER['REMOTE_ADDR'] = '192.0.2.9';
AVPVH_DB::log_attempt('', 'proxy', 'no_member', 'fixture.member');
check('log_attempt with only a login name stores it', $wpdb->inserted === [['pvh_avm_login_attempts',
    ['email' => '', 'username' => 'fixture.member', 'method' => 'proxy', 'result' => 'no_member', 'ip' => '192.0.2.9']]]);
AVPVH_DB::log_attempt('not-an-address', 'proxy', 'no_member');
check('log_attempt still skips an invalid address without a login name', count($wpdb->inserted) === 1);

if ($failures) { exit(1); }
echo "Login attempt import tests: OK\n";
