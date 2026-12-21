<?php
declare(strict_types=1);

/**
 * Regression test: an Authelia (Remote-User) login that can't produce a WP
 * session sends the member to the login page with a reason, instead of
 * silently showing the bare login page again; a working login still signs
 * the member in through the shared account helper.
 *
 * Run:
 *   php scripts/test-proxy-login-failure.php
 */

define('ABSPATH', __DIR__ . '/');
ini_set('error_log', '/dev/null');

class AVPVH_Test_Redirect extends RuntimeException {
    public function __construct(public readonly string $url) { parent::__construct('Redirect captured'); }
}
class WP_User {
    public function __construct(public int $ID, public string $user_login = 'fixture.member') {}
}

class AVPVH_Nav_Auth {
    public static function authelia_url(): string { return 'https://auth.example.invalid'; }
}
class AVPVH_OAuth {
    public static function configured_providers(): array { return []; }
    public static function login_url(string $provider, string $redirect_to): string { return ''; }
}
class AVPVH_Directory_Cache {
    public static function refresh_user(string $uid): void {}
}
class AVPVH_DB {
    public static ?object $member = null;
    /** When set, successive lookups return these in turn (then $member). */
    public static array $lookups = [];
    public static ?WP_User $account = null;
    public static array $attempts = [];
    public static function get_member_by_lldap_uid(string $uid): ?object {
        return self::$lookups ? array_shift(self::$lookups) : self::$member;
    }
    public static function sync_primary_email_identity(int $member_id, string $email): void {}
    public static function get_or_create_wp_user(string $email, object $member): ?WP_User { return self::$account; }
    public static function log_attempt(string $email, string $method, string $result, string $username = ''): void { self::$attempts[] = [$method, $result, $email, $username]; }
}

$GLOBALS['test_user_id'] = 0;
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function add_action(mixed ...$args): void {}
function add_filter(mixed ...$args): void {}
function do_action(mixed ...$args): void {}
function sanitize_text_field(string $value): string { return trim($value); }
function esc_url_raw($url, $protocols = null): string { return (string) filter_var((string) $url, FILTER_SANITIZE_URL); }
function wp_unslash(mixed $value): mixed { return $value; }
function is_user_logged_in(): bool { return $GLOBALS['test_user_id'] > 0; }
function get_current_user_id(): int { return $GLOBALS['test_user_id']; }
function wp_set_current_user(int $id): void { $GLOBALS['test_user_id'] = $id; }
function wp_set_auth_cookie(int $id): void { $GLOBALS['test_cookie_for'] = $id; }
function home_url(string $path = '/'): string { return 'https://www.example.invalid' . $path; }
function wp_safe_redirect(string $url): void { throw new AVPVH_Test_Redirect($url); }
// For rendering the login page.
function is_page(string $slug): bool { return $slug === 'avpvh-login'; }
function add_query_arg(string $key, string $value, string $url): string { return $url . (str_contains($url, '?') ? '&' : '?') . $key . '=' . $value; }
function wp_login_url(string $redirect = ''): string { return 'https://www.example.invalid/wp-login.php'; }
function wp_enqueue_script(mixed ...$args): void {}
function plugin_dir_url(string $file): string { return 'https://www.example.invalid/plugin/'; }
function avpvh_asset_version(string $path): string { return '1'; }
function wp_json_encode(mixed $value): string { return (string) json_encode($value); }
function sanitize_key(string $key): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($key)); }
function __(string $text, string $domain = ''): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_html__(string $text, string $domain = ''): string { return esc_html($text); }

require_once dirname(__DIR__) . '/includes/class-access.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { $failures++; }
}
function sso_redirect(AVPVH_Access $access): string {
    try { $access->handle_sso_callback(); } catch (AVPVH_Test_Redirect $r) { return $r->url; }
    return '';
}

$_SERVER['REQUEST_URI'] = '/avpvh-sso/';
$_SERVER['HTTP_REMOTE_USER'] = 'fixture.member';
$new = static fn(): AVPVH_Access => (new ReflectionClass(AVPVH_Access::class))->newInstanceWithoutConstructor();

// No member for the Remote-User.
$access = $new();
AVPVH_DB::$member = null;
AVPVH_DB::$attempts = [];
$access->auto_login_from_proxy_header();
$url = sso_redirect($access);
check('no member: not logged in', !is_user_logged_in());
check('no member: login page says no_member', str_ends_with($url, '/avpvh-login/?login_error=no_member'));
check('no member: attempt logged with the login name', AVPVH_DB::$attempts === [['proxy', 'no_member', '', 'fixture.member']]);

// The member disappears when the cache is refreshed before the session starts.
$access = $new();
AVPVH_DB::$lookups = [(object) ['id' => 10, 'email' => 'fixture@example.invalid', 'wp_user_id' => null], null];
$access->auto_login_from_proxy_header();
$url = sso_redirect($access);
check('member gone after refresh: not logged in', !is_user_logged_in());
check('member gone after refresh: login page says no_member', str_ends_with($url, '/avpvh-login/?login_error=no_member'));
check('member gone after refresh: attempt logged', end(AVPVH_DB::$attempts) === ['proxy', 'no_member', '', 'fixture.member']);
AVPVH_DB::$lookups = [];
AVPVH_DB::$attempts = [];

// A member, but no WP account could be found or made.
$access = $new();
AVPVH_DB::$member = (object) ['id' => 10, 'email' => 'fixture@example.invalid', 'wp_user_id' => null];
AVPVH_DB::$account = null;
$access->auto_login_from_proxy_header();
$url = sso_redirect($access);
check('no account: not logged in', !is_user_logged_in());
check('no account: login page says account_link', str_ends_with($url, '/avpvh-login/?login_error=account_link'));
check('no account: logged as no_account with e-mail and login name', AVPVH_DB::$attempts === [['proxy', 'no_account', 'fixture@example.invalid', 'fixture.member']]);
AVPVH_DB::$attempts = [];

// Working login: signed in via the shared helper, then on to the target.
$access = $new();
AVPVH_DB::$account = new WP_User(42);
$access->auto_login_from_proxy_header();
check('working login: signed in as the helper\'s account', get_current_user_id() === 42 && ($GLOBALS['test_cookie_for'] ?? 0) === 42);
check('working login: success attempt logged', AVPVH_DB::$attempts === [['proxy', 'success', 'fixture@example.invalid', 'fixture.member']]);
$url = sso_redirect($access);
check('working login: no error on the way out', !str_contains($url, 'login_error'));

// A plain visit to /avpvh-sso/ without any Authelia login keeps the old behaviour.
$GLOBALS['test_user_id'] = 0;
unset($_SERVER['HTTP_REMOTE_USER']);
$access = $new();
$access->auto_login_from_proxy_header();
check('no Remote-User: plain login page', sso_redirect($access) === 'https://www.example.invalid/avpvh-login/');

// The login page explains account_link (and stays silent for unknown codes).
$GLOBALS['test_user_id'] = 0;
$_GET = ['login_error' => 'account_link'];
$page = $new()->inject_login_form('');
check('login page explains account_link', str_contains($page, 'avpvh-login-error') && str_contains($page, 'kon niet worden gekoppeld'));
$_GET = ['login_error' => 'bogus'];
check('login page shows no error for an unknown code', !str_contains($new()->inject_login_form(''), 'avpvh-login-error'));
$_GET = [];

if ($failures) { exit(1); }
echo "Proxy login failure tests: OK\n";
