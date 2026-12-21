<?php
declare(strict_types=1);
ob_start();

/**
 * Checks for the Rechtspreker tenant layer (includes/tenant/): config
 * validation, the admin hierarchy, Authelia identity parsing, local
 * provisioning, role revocation and the members-only pages. All accounts
 * and groups are fictitious.
 *
 * Run:
 *   php scripts/test-tenant-sso.php
 */

define('ABSPATH', __DIR__ . '/');

$failures = 0;
function set_transient(string $key, mixed $value, int $ttl = 0): bool { $GLOBALS['test_transients'][$key] = $value; return true; }
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $value; }
function rest_url(string $path = ''): string { return 'https://site.example.invalid/wp-json/' . ltrim($path, '/'); }
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

// --- WordPress stubs -------------------------------------------------------

class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
}
class WP_REST_Response {}
class WP_REST_Request {
    public function __construct(private string $route = '', private array $params = []) {}
    public function get_route(): string { return $this->route; }
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}
class WP_Post { public int $ID = 0; }
class WP_User {
    public array $roles = [];
    public array $allcaps = ['read' => true];
    public string $user_login = '';
    public string $user_email = '';
    public string $display_name = '';
    public function __construct(public int $ID = 0) {}
    public function set_role(string $role): void { $this->roles = [$role]; }
}
class WP_Query {}
class AVPVH_Test_Exit extends RuntimeException {
    public function __construct(public string $kind, public string $detail = '', public int $status = 0) {
        parent::__construct($kind);
    }
}
class AVPVH_I18n {}

$test_users = [];      // id => WP_User
$test_meta = [];       // id => [key => value]
$test_options = [];
$test_current = 0;
$test_auth_cookie = 0;
$test_remote = null;   // next response of wp_remote_get()
$test_remote_calls = 0;
// error_log() output goes to a temporary file that is checked at the end.
$test_log_file = tempnam(sys_get_temp_dir(), 'avpvh-tenant-log');
ini_set('error_log', $test_log_file);

function __(string $text, string $domain = ''): string { return $text; }
function esc_html__(string $text, string $domain = ''): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text); }
function esc_attr(string $text): string { return htmlspecialchars($text); }
function esc_url(string $url): string { return $url; }
function add_action(string $hook, mixed ...$args): void {
    // Hooks are called directly in this test.
}
function add_filter(string $hook, mixed ...$args): void {
    // Filters are called directly in this test.
}
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function home_url(string $path = '/'): string { return 'https://site.example.invalid/' . ltrim($path, '/'); }
// Like WordPress: strips tags, line breaks and percent-encoded octets.
function sanitize_text_field(string $value): string { return trim(preg_replace(['/[\r\n\t ]+/', '/%[a-f0-9]{2}/i'], [' ', ''], strip_tags($value))); }
function esc_url_raw($url, $protocols = null): string { return (string) filter_var((string) $url, FILTER_SANITIZE_URL); }
function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function sanitize_email(string $value): string { return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : ''; }
function sanitize_user(string $value, bool $strict = false): string { return preg_replace('/[^a-z0-9._@-]/', '', strtolower($value)); }
function wp_unslash(mixed $value): mixed { return $value; }
function untrailingslashit(string $value): string { return rtrim($value, '/'); }
function add_query_arg(string $key, string $value, string $url): string { return $url . (str_contains($url, '?') ? '&' : '?') . $key . '=' . $value; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wp_remote_get(string $url, array $args): mixed {
    $GLOBALS['test_remote_calls']++;
    $GLOBALS['test_last_request'] = $args;
    $for = $GLOBALS['test_remote_for'][$args['headers']['X-Original-URL'] ?? ''] ?? null;
    return $for ?? $GLOBALS['test_remote'];
}
function wp_doing_ajax(): bool { return $GLOBALS['test_ajax'] ?? false; }
function wp_remote_retrieve_response_code(array $response): int { return $response['code']; }
function wp_remote_retrieve_header(array $response, string $name): string { return $response['headers'][$name] ?? ''; }
function wp_validate_redirect(string $url, string $fallback): string {
    $host = parse_url($url, PHP_URL_HOST);
    return ($host === null || $host === 'site.example.invalid' || $host === 'auth.example.invalid') ? $url : $fallback;
}
function wp_safe_redirect(string $url): void { throw new AVPVH_Test_Exit('redirect', $url); }
function wp_die(string $message, string $title = '', array $args = []): void { throw new AVPVH_Test_Exit('die', $message, $args['response'] ?? 0); }
function is_user_logged_in(): bool { return $GLOBALS['test_current'] > 0; }
function get_current_user_id(): int { return $GLOBALS['test_current']; }
function wp_get_current_user(): WP_User { return $GLOBALS['test_users'][$GLOBALS['test_current']] ?? new WP_User(); }
function wp_set_current_user(int $id): void { $GLOBALS['test_current'] = $id; }
function wp_set_auth_cookie(int $id, $remember = false, $secure = '', $token = ''): void {
    $GLOBALS['test_auth_cookie'] = $id;
    $GLOBALS['test_session'] = $GLOBALS['test_sso']->attach_login_method([]);
}
function wp_get_session_token(): string { return 'test-token'; }
class WP_Session_Tokens {
    public function __construct(private int $user_id) {}
    public static function get_instance(int $id): self { return new self($id); }
    public function get(string $token): ?array {
        return $token === 'test-token' && $this->user_id === $GLOBALS['test_current'] ? $GLOBALS['test_session'] : null;
    }
}
function is_ssl(): bool { return true; }
function wp_logout(): void { $GLOBALS['test_current'] = 0; $GLOBALS['test_auth_cookie'] = 0; }
function do_action(string $hook, mixed ...$args): void {
    // Other login listeners are not part of this test.
}
function get_user_by(string $field, int $id): WP_User|false { return $GLOBALS['test_users'][$id] ?? false; }
function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['test_meta'][$id][$key] ?? ''; }
function update_user_meta(int $id, string $key, mixed $value): bool { $GLOBALS['test_meta'][$id][$key] = $value; return true; }
function get_users(array $args): array {
    $ids = [];
    foreach ($GLOBALS['test_meta'] as $id => $meta) {
        if (($meta[$args['meta_key']] ?? null) === $args['meta_value']) {
            $ids[] = $id;
        }
    }
    return array_slice($ids, 0, $args['number']);
}
function username_exists(string $login): int|false {
    foreach ($GLOBALS['test_users'] as $user) {
        if ($user->user_login === $login) {
            return $user->ID;
        }
    }
    return false;
}
function email_exists(string $email): int|false {
    foreach ($GLOBALS['test_users'] as $user) {
        if ($user->user_email === $email) {
            return $user->ID;
        }
    }
    return false;
}
function wp_generate_password(int $length, bool $special = true, bool $extra = false): string { return str_repeat('x', $length); }
function wp_insert_user(array $data): int {
    $id = count($GLOBALS['test_users']) + 100;
    $user = new WP_User($id);
    $user->user_login = $data['user_login'];
    $user->user_email = $data['user_email'];
    $user->display_name = $data['display_name'];
    $user->roles = [$data['role']];
    $GLOBALS['test_users'][$id] = $user;
    return $id;
}
function wp_update_user(array $data): int {
    $user = $GLOBALS['test_users'][$data['ID']];
    foreach (['display_name', 'user_email'] as $field) {
        if (isset($data[$field])) {
            $user->$field = $data[$field];
        }
    }
    return $data['ID'];
}
function add_option(string $name, mixed $value, string $deprecated = '', mixed $autoload = null): bool {
    if (array_key_exists($name, $GLOBALS['test_options'])) {
        return false;
    }
    $GLOBALS['test_options'][$name] = $value;
    return true;
}
function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['test_options'][$name] ?? $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool { $GLOBALS['test_options'][$name] = $value; return true; }
function delete_option(string $name): bool { unset($GLOBALS['test_options'][$name]); return true; }
function wp_create_nonce(string $action): string { return 'nonce-' . $action; }
function wp_verify_nonce(string $nonce, string $action): bool { return $nonce === 'nonce-' . $action; }
function wp_logout_url(): string { return 'https://site.example.invalid/?avpvh_tenant_logout=nonce-avpvh_tenant_logout'; }
function admin_url(string $path = ''): string { return home_url('/wp-admin/' . ltrim($path, '/')); }
function current_user_can(string $cap): bool {
    $user = $GLOBALS['test_users'][$GLOBALS['test_current']] ?? null;
    return $user && in_array('administrator', $user->roles, true);
}

require_once dirname(__DIR__) . '/includes/tenant/class-tenant-config.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-identity.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-directory.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-sso.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-oidc.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-oauth.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-content.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-files.php';
require_once dirname(__DIR__) . '/includes/class-account-privacy.php';

// --- Configuration ---------------------------------------------------------

function tenant_config(array $override = []): AVPVH_Tenant_Config {
    return AVPVH_Tenant_Config::from_array($override + [
        'tenant_id'               => 'rsp_vve_vp4042',
        'ancestors'               => ['rsp', 'rsp_vve'],
        'canonical_host'          => 'site.example.invalid',
        'authelia_url'            => 'https://auth.example.invalid',
        'authelia_authz_url'      => 'https://authelia.example.invalid/api/authz/auth-request',
        'authelia_session_cookie' => 'test_session',
        'member_group'            => 'vp4042-leden',
        'admin_group'             => 'rsp-vve-vp4042-admins',
        'ancestor_admin_groups'   => ['rsp-admins', 'rsp-vve-admins'],
        'members_only_pages'      => ['leden'],
        'menu_locations'          => ['primary'],
    ], 'site.example.invalid');
}

$vp = tenant_config();
check('valid VP40-42 config', $vp->is_valid());
check('admin groups include both ancestors', $vp->admin_groups() === ['rsp-admins', 'rsp-vve-admins', 'rsp-vve-vp4042-admins']);
check('content groups default to the member group', $vp->content_groups() === ['vp4042-leden']);
check('ancestor chain must prefix the tenant ID', in_array('ancestors', tenant_config(['ancestors' => ['rsp', 'other']])->errors(), true));
check('canonical host must match the site', in_array('canonical_host', tenant_config(['canonical_host' => 'other.example.invalid'])->errors(), true));
// The insecure URL is the point of this check: it must be rejected.
$insecure_portal = 'http://auth.example.invalid'; // NOSONAR
check('Authelia portal must be https', in_array('authelia_url', tenant_config(['authelia_url' => $insecure_portal])->errors(), true));
check('member group may not be an admin group', in_array('groups', tenant_config(['member_group' => 'rsp-admins'])->errors(), true));
check('one admin group per ancestor', in_array('ancestor_admin_groups', tenant_config(['ancestor_admin_groups' => ['rsp-admins']])->errors(), true));
$share = ['title' => 'Test', 'file' => 'test.zip', 'emails' => ['Gast@Example.invalid']];
check('share addresses are lowercased', tenant_config(['shares' => ['test' => $share]])->get('shares')['test']['emails'] === ['gast@example.invalid']);
check('share file may not leave delen/', in_array('shares', tenant_config(['shares' => ['test' => ['file' => '../wp-config.php'] + $share]])->errors(), true));
check('share needs valid addresses', in_array('shares', tenant_config(['shares' => ['test' => ['emails' => ['geen-adres']] + $share]])->errors(), true));
check('invalid plugin_locale is rejected', in_array('plugin_locale', tenant_config(['plugin_locale' => 'nl'])->errors(), true));
check('unknown keys are ignored', tenant_config(['local_login' => false, 'evil' => 1])->get('evil') === null);
check('local login is off by default', $vp->get('local_login') === false);
check('local login can be switched on', tenant_config(['local_login' => true])->get('local_login') === true);
$directory = ['url' => 'ldap://openldap:1389', 'bind_dn' => 'cn=tenant-reader,dc=nl', 'bind_password_file' => '/run/secrets/reader', 'base_dn' => 'dc=nl'];
check('directory is optional', $vp->directory() === null);
check('valid directory config', ($d = tenant_config(['directory' => $directory]))->is_valid() && $d->directory()['timeout'] === 5);
check('directory url must be ldap(s)', in_array('directory', tenant_config(['directory' => ['url' => 'https://ldap.example.invalid'] + $directory])->errors(), true));
check('directory bind DN must be a DN', in_array('directory', tenant_config(['directory' => ['bind_dn' => 'reader'] + $directory])->errors(), true));
check('directory base DN must be a DN', in_array('directory', tenant_config(['directory' => ['base_dn' => ''] + $directory])->errors(), true));
check('directory password file must be an absolute path', in_array('directory', tenant_config(['directory' => ['bind_password_file' => 'secret'] + $directory])->errors(), true));
check('directory password file may not climb', in_array('directory', tenant_config(['directory' => ['bind_password_file' => '/run/../etc/passwd'] + $directory])->errors(), true));
check('directory timeout is capped', tenant_config(['directory' => ['timeout' => 999] + $directory])->directory()['timeout'] === 30);
$google = ['client_id' => 'test-client.apps.example.invalid', 'client_secret_file' => '/run/secrets/google'];
check('oauth is optional', $vp->oauth_clients() === []);
check('valid oauth config', ($o = tenant_config(['directory' => $directory, 'oauth' => ['google' => $google]]))->is_valid() && array_keys($o->oauth_clients()) === ['google']);
check('oauth needs a directory', in_array('oauth', tenant_config(['oauth' => ['google' => $google]])->errors(), true));
check('oauth: unknown provider is rejected', in_array('oauth', tenant_config(['directory' => $directory, 'oauth' => ['facebook' => $google]])->errors(), true));
check('oauth: secret file or inline, not both', in_array('oauth', tenant_config(['directory' => $directory, 'oauth' => ['google' => ['client_secret' => 'x'] + $google]])->errors(), true));
check('oauth: a secret is required', in_array('oauth', tenant_config(['directory' => $directory, 'oauth' => ['google' => ['client_id' => 'x']]])->errors(), true));
check('oauth: secret file may not climb', in_array('oauth', tenant_config(['directory' => $directory, 'oauth' => ['google' => ['client_secret_file' => '/run/../etc/passwd'] + $google]])->errors(), true));

// --- Authorisation matrix --------------------------------------------------

$rsp = tenant_config([
    'tenant_id' => 'rsp', 'ancestors' => [], 'admin_group' => 'rsp-admins',
    'ancestor_admin_groups' => [], 'member_group' => 'rsp-leden',
]);
$vve = tenant_config([
    'tenant_id' => 'rsp_vve', 'ancestors' => ['rsp'], 'admin_group' => 'rsp-vve-admins',
    'ancestor_admin_groups' => ['rsp-admins'], 'member_group' => 'vve-leden',
]);
check('RSP and VvE configs are valid', $rsp->is_valid() && $vve->is_valid());
$matrix = [
    // groups, [RSP, VvE, VP40-42]
    [['rsp-admins'],            ['administrator', 'administrator', 'administrator']],
    [['rsp-vve-admins'],        [null, 'administrator', 'administrator']],
    [['rsp-vve-vp4042-admins'], [null, null, 'administrator']],
    [['vp4042-leden'],          [null, null, 'subscriber']],
    [['boek', 'leden'],         [null, null, null]],
    [[],                        [null, null, null]],
];
foreach ($matrix as [$groups, $expected]) {
    $actual = array_map(static fn($config) => AVPVH_Tenant_SSO::role_for_groups($groups, $config), [$rsp, $vve, $vp]);
    check('matrix ' . (implode('+', $groups) ?: 'no groups'), $actual === $expected);
}

// --- Identity from Authelia ------------------------------------------------

function authz(int $code, array $headers = []): array {
    return ['code' => $code, 'headers' => $headers];
}
$ok = AVPVH_Tenant_Identity::interpret(authz(200, [
    'remote-user' => 'Test.Beheerder', 'remote-groups' => 'vp4042-leden, RSP-ADMINS',
    'remote-email' => 'beheerder@example.invalid', 'remote-name' => 'Test Beheerder',
]));
check('200 gives the user and lowercased groups', $ok['status'] === 'ok' && $ok['uid'] === 'test.beheerder' && $ok['groups'] === ['vp4042-leden', 'rsp-admins']);
check('401 is anonymous', AVPVH_Tenant_Identity::interpret(authz(401))['status'] === 'anonymous');
check('200 without a user is an error, not a login', AVPVH_Tenant_Identity::interpret(authz(200))['status'] === 'error');
check('a transport error is an error', AVPVH_Tenant_Identity::interpret(new WP_Error('http_request_failed'))['status'] === 'error');
check('a 500 is an error', AVPVH_Tenant_Identity::interpret(authz(500))['status'] === 'error');

$_SERVER['HTTP_REMOTE_USER'] = 'test.beheerder';
$_SERVER['HTTP_REMOTE_GROUPS'] = 'rsp-admins';
$_COOKIE = [];
$test_remote_calls = 0;
check('spoofed Remote-* headers without a session are ignored', AVPVH_Tenant_Identity::probe($vp)['status'] === 'anonymous' && $test_remote_calls === 0);

$_COOKIE['test_session'] = 'session-value';
$test_remote = authz(401);
AVPVH_Tenant_Identity::probe($vp);
$sent = $test_last_request['headers'];
check('probe replays only the session cookie for the probe URL', $sent['Cookie'] === 'test_session=session-value' && $sent['X-Original-URL'] === 'https://site.example.invalid/avpvh-sso/');

// --- SSO callback and provisioning -----------------------------------------

$sso = new AVPVH_Tenant_SSO($vp);
$test_sso = $sso;
$test_session = [];
function callback(AVPVH_Tenant_SSO $sso, string $redirect_to = '', array $extra = []): AVPVH_Test_Exit {
    $_GET = ($redirect_to !== '' ? ['redirect_to' => $redirect_to] : []) + $extra;
    $_SERVER['REQUEST_URI'] = '/avpvh-sso/' . ($_GET ? '?' . http_build_query($_GET) : '');
    try {
        $sso->handle_sso_callback();
    } catch (AVPVH_Test_Exit $exit) {
        return $exit;
    }
    return new AVPVH_Test_Exit('none');
}
function member_response(array $groups, string $uid = 'test.lid', string $email = 'lid@example.invalid'): array {
    return authz(200, ['remote-user' => $uid, 'remote-groups' => implode(',', $groups), 'remote-email' => $email, 'remote-name' => 'Test Lid']);
}

$test_remote = member_response(['vp4042-leden']);
$exit = callback($sso, 'https://site.example.invalid/leden/');
$member_id = $test_current;
check('member logs in and returns to the page', $exit->kind === 'redirect' && $exit->detail === 'https://site.example.invalid/leden/' && $test_auth_cookie === $member_id && $member_id > 0);
check('the session is marked as started via Authelia', ($test_session['avpvh_login'] ?? '') === 'authelia');
check('member is provisioned as subscriber', $test_users[$member_id]->roles === ['subscriber']);
check('user is linked to the tenant-bound subject', $test_meta[$member_id]['avpvh_directory_subject'] === 'rsp_vve_vp4042/test.lid');

$encoded = 'https://site.example.invalid/zoeken/?s=' . rawurlencode('a&b c');
$exit = callback($sso, $encoded);
check('an encoded query in the page survives the callback', $exit->kind === 'redirect' && $exit->detail === $encoded);

$exit = callback($sso, 'https://evil.example.invalid/');
check('second login reuses the user', $test_current === $member_id && count($test_users) === 1);
check('external redirect is refused', $exit->detail === 'https://site.example.invalid/');

wp_logout();
$test_remote = member_response(['boek']);
$exit = callback($sso);
check('identity without tenant access gets 403 and no session', $exit->kind === 'die' && $exit->status === 403 && $test_current === 0);

$test_remote = authz(503);
$exit = callback($sso);
check('Authelia failure gives no session', $exit->kind === 'die' && $test_current === 0);
check('Authelia failure says try again later (503)', $exit->status === 503);

// No session at the callback: once back to Authelia, then advice to log out.
$saved_cookie = $_COOKIE;
$_COOKIE = [];
$log_file = tempnam(sys_get_temp_dir(), 'avm-log');
$saved_log = ini_set('error_log', $log_file);
$_SERVER['HTTP_COOKIE'] = 'other=1; test_session=; test_session=' . str_repeat('a', 32);
$exit = callback($sso, 'https://site.example.invalid/leden/');
$logged = (string) file_get_contents($log_file);
check('anonymous callback logs the cookie shape and that Authelia was not asked', str_contains($logged, 'decision=anonymous cookies=2:0,32 authz=0') && !str_contains($logged, str_repeat('a', 32)));
ini_set('error_log', (string) $saved_log);
unlink($log_file);
unset($_SERVER['HTTP_COOKIE']);
check('cookie shape without the cookie', AVPVH_Tenant_Identity::cookie_shape('absent') === '0');
check('Authelia 401 is reported as anonymous with its code', AVPVH_Tenant_Identity::interpret(authz(401)) === ['status' => 'anonymous', 'http' => 401]);
check('anonymous callback goes back to Authelia once', $exit->kind === 'redirect'
    && str_starts_with($exit->detail, 'https://auth.example.invalid/?rd=')
    && str_contains(rawurldecode($exit->detail), '/avpvh-sso/?redirect_to=') && str_contains(rawurldecode($exit->detail), 'avpvh_retry=1')
    && str_contains(rawurldecode(rawurldecode($exit->detail)), 'https://site.example.invalid/leden/'));
$exit = callback($sso, 'https://site.example.invalid/leden/', ['avpvh_retry' => '1']);
check('anonymous again after the retry: advice to log out, no loop', $exit->kind === 'die' && $exit->status === 401
    && str_contains($exit->detail, 'Log uit') && $test_current === 0);
$_COOKIE = $saved_cookie;

// A local account with the same login is never taken over.
$local = new WP_User(50);
$local->user_login = 'test.lokaal';
$local->roles = ['administrator'];
$test_users[50] = $local;
$test_remote = member_response(['rsp-admins'], 'test.lokaal', 'lokaal@example.invalid');
$exit = callback($sso);
check('existing local login is not taken over', $exit->kind === 'die' && $exit->status === 409 && $test_current === 0);

// Admin through an ancestor group, then revoked.
$test_remote = member_response(['rsp-vve-admins'], 'test.vve', 'vve@example.invalid');
callback($sso);
$admin_id = $test_current;
check('VvE admin is administrator on VP40-42', $test_users[$admin_id]->roles === ['administrator']);

$test_meta[$admin_id]['avpvh_directory_checked'] = time() - 3600;
$test_remote = member_response(['vp4042-leden'], 'test.vve', 'vve@example.invalid');
$_SERVER['REQUEST_URI'] = '/';
$sso->recheck_session();
check('removed admin group is revoked to subscriber', $test_current === $admin_id && $test_users[$admin_id]->roles === ['subscriber']);

$test_meta[$admin_id]['avpvh_directory_checked'] = time() - 3600;
$test_remote = member_response([], 'test.vve', 'vve@example.invalid');
$sso->recheck_session();
check('losing all tenant groups ends the session', $test_current === 0);

// A role changed by hand is a deliberate exception and stays.
$test_users[$member_id]->roles = ['editor'];
$test_remote = member_response(['vp4042-leden']);
callback($sso);
check('manually changed role is left alone', $test_users[$member_id]->roles === ['editor']);
$test_users[$member_id]->roles = ['administrator'];
callback($sso);
check('administrator set by hand is revoked without an admin group', $test_users[$member_id]->roles === ['subscriber'] && $test_meta[$member_id]['avpvh_provisioned_role'] === 'subscriber');
$test_users[$member_id]->roles = ['administrator'];
unset($test_meta[$member_id]['avpvh_provisioned_role']);
callback($sso);
check('account linked by hand does not stay administrator', $test_users[$member_id]->roles === ['subscriber']);
$test_users[$member_id]->roles = ['subscriber'];

// Recheck: a different Authelia user, a logged-out Authelia session, and
// an unreachable Authelia all end the WordPress session.
foreach ([
    'another Authelia user' => member_response(['vp4042-leden'], 'test.ander'),
    'ended Authelia session' => authz(401),
    'unreachable Authelia' => new WP_Error('http_request_failed'),
] as $label => $response) {
    $_SERVER['REQUEST_URI'] = '/';
    $test_current = $member_id;
    $test_meta[$member_id]['avpvh_directory_checked'] = time() - 3600;
    $test_remote = $response;
    $sso->recheck_session();
    check("recheck: $label ends the session", $test_current === 0);
}

$test_current = $member_id;
$test_meta[$member_id]['avpvh_directory_checked'] = time();
$test_remote_calls = 0;
$sso->recheck_session();
check('no Authelia call within the recheck interval', $test_remote_calls === 0 && $test_current === $member_id);

// A session started with Google/Microsoft is rechecked against the
// directory, never Authelia; without a reachable directory it ends.
$test_current = $member_id;
$test_meta[$member_id]['avpvh_directory_checked'] = time() - 3600;
$test_session = ['avpvh_login' => 'google'];
$test_remote = member_response(['vp4042-leden']);
$test_remote_calls = 0;
$sso->recheck_session();
check('OAuth session: no directory ends the session, Authelia is not asked', $test_current === 0 && $test_remote_calls === 0);
$test_session = ['avpvh_login' => 'authelia'];

$test_current = 50;
$test_remote_calls = 0;
$sso->recheck_session();
check('local emergency account is not rechecked', $test_remote_calls === 0 && $test_current === 50);

// Concurrent first login: a held lock refuses instead of creating twice.
$test_current = 0;
$test_options['avpvh_tenant_lock_' . substr(hash('sha256', 'rsp_vve_vp4042/test.nieuw'), 0, 32)] = time();
$test_remote = member_response(['vp4042-leden'], 'test.nieuw', 'nieuw@example.invalid');
$users_before = count($test_users);
$exit = callback($sso);
check('held provisioning lock creates no user', $exit->kind === 'die' && count($test_users) === $users_before);

// --- Login and logout URLs -------------------------------------------------

function local_login_exit(AVPVH_Tenant_SSO $sso, array $request): AVPVH_Test_Exit {
    $_REQUEST = $request;
    $_GET = $request;
    try {
        $sso->redirect_local_login();
    } catch (AVPVH_Test_Exit $exit) {
        return $exit;
    } finally {
        $_REQUEST = $_GET = [];
    }
    return new AVPVH_Test_Exit('none');
}
$exit = local_login_exit($sso, []);
check('wp-login.php goes to the login choice by default', $exit->kind === 'redirect' && str_starts_with($exit->detail, 'https://auth.example.invalid/'));
check('wp-login.php logout still works by default', local_login_exit($sso, ['action' => 'logout'])->kind === 'none');
check('wp-login.php stays open with local_login on', local_login_exit(new AVPVH_Tenant_SSO(tenant_config(['local_login' => true])), [])->kind === 'none');

$test_current = 0;
$test_remote = member_response(['rsp-vve-admins'], 'test.vve', 'vve@example.invalid');
$exit = local_login_exit($sso, ['redirect_to' => 'https://site.example.invalid/wp-admin/admin.php?page=avbk-companies']);
check('wp-login.php with an active Authelia session logs in and redirects straight to the target', $exit->kind === 'redirect' && $exit->detail === 'https://site.example.invalid/wp-admin/admin.php?page=avbk-companies' && $test_current === $admin_id);

// The step-up target nests an encoded page: the %XX in it must survive.
$nested = 'https://site.example.invalid/wp-admin/?avpvh_continue=' . rawurlencode('https://site.example.invalid/concepten/brief/');
$exit = local_login_exit($sso, ['redirect_to' => $nested]);
check('a nested encoded target survives the login redirect', $exit->kind === 'redirect' && $exit->detail === $nested);

// The login choice sends a logged-in visitor on, with the same target.
$oauth = new AVPVH_Tenant_OAuth(tenant_config(), $sso);
$_SERVER['REQUEST_URI'] = '/avpvh-login/?redirect_to=' . rawurlencode($nested);
$_GET = ['redirect_to' => $nested];
try {
    $oauth->render_chooser();
    $exit = new AVPVH_Test_Exit('none');
} catch (AVPVH_Test_Exit $e) {
    $exit = $e;
} finally {
    $_GET = [];
}
check('the login choice keeps a nested encoded target', $exit->kind === 'redirect' && $exit->detail === $nested);

// Starting a Google login stores the same target for after the callback.
$test_transients = [];
$google_oauth = new AVPVH_Tenant_OAuth(tenant_config(['directory' => $directory, 'oauth' => ['google' => $google]]), $sso);
try {
    $google_oauth->start('google', new WP_REST_Request('', ['redirect_to' => $nested]));
    $exit = new AVPVH_Test_Exit('none');
} catch (AVPVH_Test_Exit $e) {
    $exit = $e;
}
$stored = array_values($test_transients)[0] ?? [];
check('a Google login keeps a nested encoded target for the callback', $exit->kind === 'redirect' && ($stored['redirect_to'] ?? '') === $nested);

$login = $sso->login_url('https://site.example.invalid/leden/');
check('login goes to Authelia with the probe path as target', str_starts_with($login, 'https://auth.example.invalid/?rd=') && str_contains(rawurldecode($login), 'https://site.example.invalid/avpvh-sso/?redirect_to='));
$_GET = ['avpvh_tenant_logout' => 'nonce-avpvh_tenant_logout'];
$test_current = $member_id;
try {
    $sso->handle_logout();
    $exit = new AVPVH_Test_Exit('none');
} catch (AVPVH_Test_Exit $exit) {
}
check('logout ends the session and the Authelia session', $test_current === 0 && str_starts_with($exit->detail, 'https://auth.example.invalid/logout?rd='));
$_GET = [];

// --- Members-only pages ----------------------------------------------------

$content = (new ReflectionClass(AVPVH_Tenant_Content::class))->newInstanceWithoutConstructor();
foreach (['config' => $vp, 'sso' => $sso] as $property => $value) {
    $reflection = new ReflectionProperty(AVPVH_Tenant_Content::class, $property);
    $reflection->setValue($content, $value);
}
// protected_ids() caches in a static; prime it through a subclass-free path.
$ids_property = (new ReflectionMethod(AVPVH_Tenant_Content::class, 'protected_ids'));
function get_posts(array $args): array { return $args['name'] === 'leden' ? [10] : []; }
function sanitize_title(string $title): string { return $title; }
function get_pages(array $args): array {
    $child = new WP_Post();
    $child->ID = 11;
    return $args['child_of'] === 10 ? [$child] : [];
}
function wp_list_pluck(array $list, string $field): array { return array_map(static fn($item) => $item->$field, $list); }
check('protected pages are the root and its descendants', $content->protected_ids() === [10, 11]);

function menu_item(int $id, int $object_id, int $parent = 0): object {
    return (object) ['ID' => $id, 'object' => 'page', 'object_id' => $object_id, 'menu_item_parent' => $parent];
}
$menu = [menu_item(1, 5), menu_item(2, 10), menu_item(3, 99, 2), menu_item(4, 11)];
$test_current = 0;
check('menu hides protected pages and their submenu for visitors', array_column($content->filter_menu_objects($menu), 'ID') === [1]);
$test_current = $member_id;
$test_meta[$member_id]['avpvh_directory_groups'] = ['vp4042-leden'];
check('menu shows everything to members', count($content->filter_menu_objects($menu)) === 4);

$test_meta[$admin_id]['avpvh_directory_groups'] = ['rsp-vve-admins'];
$test_current = $admin_id;
check('admin group alone does not open members-only pages', !$content->current_user_may_read());

$page = new WP_Post();
$page->ID = 11;
$test_current = 0;
check('REST hides a protected page from visitors', $content->hide_from_rest_item(null, [], new WP_REST_Request('/wp/v2/pages/11')) instanceof WP_Error);
check('REST hides revisions of a protected page', $content->hide_from_rest_item(null, [], new WP_REST_Request('/wp/v2/pages/10/revisions')) instanceof WP_Error);
check('REST leaves public pages alone', $content->hide_from_rest_item(null, [], new WP_REST_Request('/wp/v2/pages/12')) === null);
check('REST listing excludes protected pages for visitors', $content->exclude_from_rest_query([])['post__not_in'] === [10, 11]);

// --- Account names are not shown to visitors ------------------------------

$accounts = new AVPVH_Account_Privacy();
$endpoints = ['/' => 1, '/wp/v2/pages' => 1, '/wp/v2/users' => 1, '/wp/v2/users/(?P<id>[\\d]+)' => 1, '/wp/v2/users/me' => 1, '/wp/v2/usersx' => 1];
$test_current = 0;
check('REST user routes are gone for visitors, the rest stays', array_keys($accounts->filter_rest_endpoints($endpoints)) === ['/', '/wp/v2/pages', '/wp/v2/usersx']);
$test_current = $member_id;
check('REST user routes are gone for a logged-in reader', array_keys($accounts->filter_rest_endpoints($endpoints)) === ['/', '/wp/v2/pages', '/wp/v2/usersx']);
$test_users[9001] = (object) ['ID' => 9001, 'roles' => ['administrator']];
$test_current = 9001;
check('REST user routes stay for someone who writes', $accounts->filter_rest_endpoints($endpoints) === $endpoints);
check('oEmbed drops the author', $accounts->hide_oembed_author(['title' => 't', 'author_name' => 'a', 'author_url' => 'u']) === ['title' => 't']);
check('the users sitemap is dropped', $accounts->drop_user_sitemap('provider', 'users') === false && $accounts->drop_user_sitemap('provider', 'posts') === 'provider');

$test_is_author = true;
$test_status = 0;
$test_removed = [];
function is_author(): bool { return $GLOBALS['test_is_author']; }
function status_header(int $code): void { $GLOBALS['test_status'] = $code; }
function nocache_headers(): void {}
function remove_action(string $hook, string $callback): bool { $GLOBALS['test_removed'][] = "$hook:$callback"; return true; }
$wp_query = new class { public bool $is_404 = false; public function set_404(): void { $this->is_404 = true; } };
$test_current = 0;
$accounts->hide_author_archive();
check('author archive is a 404 for visitors, without the canonical redirect', $wp_query->is_404 && $test_status === 404 && in_array('template_redirect:redirect_canonical', $test_removed, true));
$wp_query->is_404 = false;
$test_current = $member_id;
$accounts->hide_author_archive();
check('author archive hides account names from logged-in readers', $wp_query->is_404);

// --- Back to the file after the login --------------------------------------

$files = (new ReflectionClass(AVPVH_Tenant_Files::class))->newInstanceWithoutConstructor();
$original_url = new ReflectionMethod(AVPVH_Tenant_Files::class, 'original_url');
foreach ([
    '/wp-content/uploads/private/notulen.pdf'          => 'https://site.example.invalid/wp-content/uploads/private/notulen.pdf',
    '/wp-content/uploads/kb-kennis/2009_Test_Werk.pdf' => 'https://site.example.invalid/wp-content/uploads/kb-kennis/2009_Test_Werk.pdf',
    '/wp-content/uploads/kb-kennis/a.pdf?x=1'          => 'https://site.example.invalid/wp-content/uploads/kb-kennis/a.pdf',
    '/wp-content/uploads/../wp-config.php'             => 'https://site.example.invalid/',
    '/wp-content/uploads//evil.example.invalid/x'      => 'https://site.example.invalid/',
    '/wp-content/uploads/a"<b>.pdf'                    => 'https://site.example.invalid/',
    '/leden/'                                          => 'https://site.example.invalid/',
    'https://evil.example.invalid/wp-content/uploads/x.pdf' => 'https://site.example.invalid/wp-content/uploads/x.pdf', // stays on this site
    ''                                                 => 'https://site.example.invalid/',
] as $uri => $expected) {
    $_SERVER['HTTP_X_ORIGINAL_URI'] = $uri;
    $got = $original_url->invoke($files);
    check("return after login: '$uri'", $got === $expected);
}
unset($_SERVER['HTTP_X_ORIGINAL_URI']);
$test_current = 0;

$items = $content->add_account_item('', (object) ['theme_location' => 'primary']);
check('menu offers Inloggen to visitors', str_contains($items, 'Inloggen') && str_contains($items, 'auth.example.invalid'));
check('visitors see the soft-red login badge, as on avpvh.nl', str_contains($items, '#d9534f') && !str_contains($items, '#1e8e3e'));
check('visitors do not get a dropdown or Beheer link', !str_contains($items, '<details') && !str_contains($items, '/wp-admin/'));
ob_start();
$content->account_menu_styles();
check('no account menu styles emitted for visitors', ob_get_clean() === '');

$test_current = $member_id;
$items = $content->add_account_item('', (object) ['theme_location' => 'primary']);
check('menu offers Uitloggen inside dropdown when logged in', str_contains($items, '<details class="avpvh-account-menu">') && str_contains($items, 'Uitloggen'));
check('logged in shows the green check badge, as on avpvh.nl', str_contains($items, '#1e8e3e') && !str_contains($items, '#d9534f'));
check('regular member does not get Beheer link', !str_contains($items, '/wp-admin/') && !str_contains($items, '>Beheer<'));
ob_start();
$content->account_menu_styles();
check('account menu styles emitted when logged in', str_contains((string) ob_get_clean(), 'avpvh-tenant-account-menu'));

// A 1FA-downgraded directory admin (subscriber WP role, admin group in LDAP)
// must still see "Beheer" (/wp-admin/) so clicking it triggers Authelia 2FA.
$saved_member_groups = $test_meta[$member_id][AVPVH_Tenant_SSO::GROUPS_META];
$test_meta[$member_id][AVPVH_Tenant_SSO::GROUPS_META] = ['vp4042-leden', 'rsp-vve-vp4042-admins'];
$admin_1fa_items = $content->add_account_item('', (object) ['theme_location' => 'primary']);
check('1FA-downgraded directory admin still sees Beheer link to /wp-admin/', str_contains($admin_1fa_items, 'https://site.example.invalid/wp-admin/') && str_contains($admin_1fa_items, '>Beheer<') && str_contains($admin_1fa_items, 'Uitloggen'));
$test_meta[$member_id][AVPVH_Tenant_SSO::GROUPS_META] = $saved_member_groups;

$test_current = $admin_id;
$admin_items = $content->add_account_item('', (object) ['theme_location' => 'primary']);
check('2FA administrator sees Beheer link to /wp-admin/', str_contains($admin_items, 'https://site.example.invalid/wp-admin/') && str_contains($admin_items, '>Beheer<'));

$saved_name = $test_users[$member_id]->display_name;
$test_users[$member_id]->display_name = '';
$test_current = $member_id;
$nameless_items = $content->add_account_item('', (object) ['theme_location' => 'primary']);
check('empty display_name omits name header and falls back to Ingelogd label', !str_contains($nameless_items, 'avpvh-account-name') && str_contains($nameless_items, 'title="Ingelogd"'));
$test_users[$member_id]->display_name = $saved_name;

$header_html = '<header><nav><ul class="wp-block-navigation__container"><li>x</li></ul></nav></header>';
$header_content = (new ReflectionClass(AVPVH_Tenant_Content::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(AVPVH_Tenant_Content::class, 'config'))->setValue($header_content, tenant_config(['navigation_refs' => 'header']));
(new ReflectionProperty(AVPVH_Tenant_Content::class, 'sso'))->setValue($header_content, $sso);
$rendered_header = $header_content->add_account_header_item($header_html, ['attrs' => ['slug' => 'header']]);
check('header template part gets the account item', substr_count($rendered_header, 'avpvh-account-item') === 1);
check('block header dropdown puts block nav class on summary', str_contains($rendered_header, '<summary class="wp-block-navigation-item__content"'));
check('footer template part is left alone', $header_content->add_account_header_item($header_html, ['attrs' => ['slug' => 'footer']]) === $header_html);
check('header mode adds nothing to other Navigation blocks', $header_content->add_account_block_item($header_html, ['attrs' => []]) === $header_html);
check('other menus are left alone', $content->add_account_item('<li>x</li>', (object) ['theme_location' => 'footer']) === '<li>x</li>');

// --- AV-PvH File List group filters ----------------------------------------

check('File List gets the member\'s confirmed tenant groups', $sso->filter_filelist_user_groups([], $member_id) === ['vp4042-leden']);
check('File List gets nothing for an anonymous visitor', $sso->filter_filelist_user_groups([], 0) === []);
check('File List offers the tenant\'s member and admin groups', $sso->filter_filelist_available_groups([]) === ['vp4042-leden', 'rsp-admins', 'rsp-vve-admins', 'rsp-vve-vp4042-admins']);

$test_logs = file($test_log_file, FILE_IGNORE_NEW_LINES) ?: [];
unlink($test_log_file);
check('decisions are logged', count(preg_grep('/\[avpvh-tenant\] tenant=rsp_vve_vp4042 /', $test_logs)) > 0);
foreach ($test_logs as $line) {
    if (preg_match('/test\.|example\.invalid/', $line)) {
        check('logs contain no user names or addresses', false);
        break;
    }
}

$test_current = $member_id;
$test_users[$member_id]->roles = ['subscriber'];
$test_users[$member_id]->allcaps = ['read' => true, 'custom_privileged_action' => true];
check('raw custom capabilities make a subscriber ineligible for OAuth', !AVPVH_Tenant_SSO::user_is_subscriber_only($member_id));
$before_meta = $test_meta[$member_id];
$subject = $test_meta[$member_id][AVPVH_Tenant_SSO::SUBJECT_META];
$uid = explode('/', $subject, 2)[1];
$result = $sso->provision(['uid' => $uid, 'name' => 'Fictief Gewijzigd', 'email' => 'changed@example.invalid', 'groups' => ['vp4042-leden']], 'subscriber', true);
check('OAuth refuses elevated existing accounts before provisioning changes metadata', is_wp_error($result) && $test_meta[$member_id] === $before_meta);
$test_meta[$member_id][AVPVH_Tenant_SSO::CHECKED_META] = 0;
$test_session = ['avpvh_login' => 'google', 'avpvh_checked' => 0];
$_SERVER['REQUEST_URI'] = '/';
$sso->recheck_session();
check('OAuth recheck rejects raw elevated capabilities', $test_current === 0);
$_GET = ['avpvh_tenant_logout' => 'nonce-avpvh_tenant_logout'];
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
try { $sso->handle_logout(); } catch (AVPVH_Test_Exit $exit) {}
check('signed-out logout asks for explicit confirmation', $exit->kind === 'die' && $exit->status === 200 && str_contains($exit->detail, 'method="post"'));
$cookie_name = '__Host-avpvh_tenant_logout_confirm';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['avpvh_tenant_logout' => 'nonce-avpvh_tenant_logout', 'avpvh_logout_confirmation' => 'another-browser'];
try { $sso->handle_logout(); } catch (AVPVH_Test_Exit $exit) {}
check('a confirmation from another browser cannot end this session', $exit->kind === 'die' && !str_contains($exit->detail, '/logout?rd='));
$_POST['avpvh_logout_confirmation'] = $_COOKIE[$cookie_name];
$cookie = $_COOKIE[$cookie_name];
unset($_COOKIE[$cookie_name]);
try { $sso->handle_logout(); } catch (AVPVH_Test_Exit $exit) {}
check('signed-out confirmation needs its browser cookie', $exit->kind === 'die' && $exit->status === 200);
$_POST['avpvh_logout_confirmation'] = $_COOKIE[$cookie_name];
try { $sso->handle_logout(); } catch (AVPVH_Test_Exit $exit) {}
check('confirmed deny-page logout ends Authelia after WordPress logged out', $exit->kind === 'redirect' && str_starts_with($exit->detail, 'https://auth.example.invalid/logout?rd=') && !isset($_COOKIE[$cookie_name]));

// --- 2FA step-up keeps the page that was asked for ------------------------

$sso_2fa = new AVPVH_Tenant_SSO($vp);
wp_logout();
$test_remote = member_response(['rsp-vve-admins'], 'test.vve', 'vve@example.invalid');
$test_remote_for = ['https://site.example.invalid/wp-admin/' => authz(401)];
$exit = callback($sso_2fa, 'https://site.example.invalid/concepten/brief/');
$step_up = 'https://auth.example.invalid/?rd=' . rawurlencode('https://site.example.invalid/wp-admin/?avpvh_continue=' . rawurlencode('https://site.example.invalid/concepten/brief/'));
check('admin with one factor steps up via wp-admin and keeps the page', $exit->kind === 'redirect' && $exit->detail === $step_up && $test_current === 0);
$exit = callback($sso_2fa);
check('step-up without a page goes to the dashboard as before', $exit->detail === 'https://auth.example.invalid/?rd=' . rawurlencode('https://site.example.invalid/wp-admin/'));
$test_remote_for = [];

function continue_exit(AVPVH_Tenant_SSO $sso, array $get): AVPVH_Test_Exit {
    $_GET = $get;
    try {
        $sso->continue_after_step_up();
    } catch (AVPVH_Test_Exit $exit) {
        return $exit;
    }
    return new AVPVH_Test_Exit('none');
}
callback($sso_2fa);
$test_users[$test_current]->roles = ['administrator'];
$exit = continue_exit($sso_2fa, ['avpvh_continue' => 'https://site.example.invalid/concepten/brief/']);
check('after the step-up the administrator goes on to the page', $exit->kind === 'redirect' && $exit->detail === 'https://site.example.invalid/concepten/brief/');
$exit = continue_exit($sso_2fa, ['avpvh_continue' => $encoded]);
check('an encoded query in the page survives the continuation', $exit->kind === 'redirect' && $exit->detail === $encoded);
$exit = continue_exit($sso_2fa, ['avpvh_continue' => 'https://evil.example.invalid/']);
check('the step-up continuation stays on this site', $exit->detail === 'https://site.example.invalid/');
check('wp-admin without the continuation is left alone', continue_exit($sso_2fa, [])->kind === 'none');
$test_ajax = true;
check('AJAX requests are left alone', continue_exit($sso_2fa, ['avpvh_continue' => 'https://site.example.invalid/x/'])->kind === 'none');
$test_ajax = false;
$test_users[$test_current]->roles = ['subscriber'];
check('the continuation needs an editor or administrator', continue_exit($sso_2fa, ['avpvh_continue' => 'https://site.example.invalid/x/'])->kind === 'none');

echo $failures ? "\n$failures check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
