<?php
declare(strict_types=1);
ob_start();

/**
 * Checks for the member screen of a tenant site (AVPVH_Tenant_Member_Admin)
 * and its extra login addresses (AVPVH_Tenant_Login_Addresses): who may
 * use it, adding with a confirmation link, uniqueness against the
 * directory and the other addresses, removal, the login fallback and that
 * access still follows the member group. The directory is a fake; all
 * accounts are fictitious.
 *
 * Run:
 *   php scripts/test-tenant-member-admin.php
 */

define('ABSPATH', __DIR__ . '/');

$failures = 0;
function check(string $label, bool $ok, mixed $detail = null): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok || $detail === null ? '' : ' — ' . json_encode($detail)) . "\n";
    if (!$ok) {
        $failures++;
    }
}

// --- WordPress stubs -------------------------------------------------------

class WP_User {
    public string $user_login = '';
    public function __construct(public int $ID = 0) {}
}
class WP_REST_Request {
    public function __construct(private string $method, private array $params = []) {}
    public function get_method(): string { return $this->method; }
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}
class AVPVH_Test_Exit extends RuntimeException {
    public function __construct(public string $kind, public string $detail = '', public int $status = 0) {
        parent::__construct($kind);
    }
}

$test_options    = [];
$test_transients = [];
$test_mail       = [];
$test_mail_ok    = true;
$test_can        = true;
$test_nonce_ok   = true;
$test_meta       = [];
$test_delete_ok  = true;
$test_redirects  = [];
$test_redirect_returns = false;
$test_log_file   = tempnam(sys_get_temp_dir(), 'avpvh-member-admin-log');
ini_set('error_log', $test_log_file);

function __(string $text, string $domain = ''): string { return $text; }
function esc_html__(string $text, string $domain = ''): string { return $text; }
function esc_attr__(string $text, string $domain = ''): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text); }
function esc_attr(string $text): string { return htmlspecialchars($text); }
function esc_url(string $url): string { return $url; }
function add_action(string $hook, mixed ...$args): void { $GLOBALS['test_hooks'][] = $hook; }
function add_menu_page(string $title, string $menu, string $cap, string $slug, callable $cb): string {
    $GLOBALS['test_menu'] = [$title, $cap, $slug];
    return $slug;
}
function register_rest_route(string $ns, string $route, array $args): void { $GLOBALS['test_routes'][$ns . $route] = $args; }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function home_url(string $path = '/'): string { return 'https://site.example.invalid/' . ltrim($path, '/'); }
function admin_url(string $path = ''): string { return 'https://site.example.invalid/wp-admin/' . $path; }
function rest_url(string $path = ''): string { return 'https://site.example.invalid/wp-json/' . ltrim($path, '/'); }
function add_query_arg(mixed $key, mixed $value, ?string $url = null): string {
    $args = is_array($key) ? $key : [$key => $value];
    $url  = is_array($key) ? (string) $value : (string) $url;
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
}
function sanitize_text_field(string $value): string { return trim($value); }
function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function sanitize_email(string $value): string { return filter_var(trim($value), FILTER_VALIDATE_EMAIL) ? trim($value) : ''; }
function is_email(string $value): bool { return (bool) filter_var($value, FILTER_VALIDATE_EMAIL); }
function wp_unslash(mixed $value): mixed { return $value; }
function wp_specialchars_decode(string $text, int $quotes = 0): string { return htmlspecialchars_decode($text, $quotes); }
function get_bloginfo(string $show = ''): string { return 'VvE Test &amp; Co'; }
function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['test_options'][$name] ?? $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool {
    $GLOBALS['test_options'][$name] = $value;
    $GLOBALS['test_autoload'][$name] = $autoload;
    return true;
}
function set_transient(string $key, mixed $value, int $ttl): bool { $GLOBALS['test_transients'][$key] = [$value, $ttl]; return true; }
function get_transient(string $key): mixed { return $GLOBALS['test_transients'][$key][0] ?? false; }
function delete_transient(string $key): bool {
    $had = isset($GLOBALS['test_transients'][$key]) && $GLOBALS['test_delete_ok'];
    unset($GLOBALS['test_transients'][$key]);
    return $had;
}
function current_user_can(string $cap): bool { return $GLOBALS['test_can'] && $cap === 'manage_options'; }
function check_admin_referer(string $action): int {
    if (!$GLOBALS['test_nonce_ok']) {
        throw new AVPVH_Test_Exit('die', 'nonce', 403);
    }
    return 1;
}
function wp_nonce_field(string $action): void { echo '<input type="hidden" name="_wpnonce" value="n-' . $action . '">'; }
function wp_get_current_user(): WP_User { $u = new WP_User(7); $u->user_login = 'noodbeheer'; return $u; }
function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['test_meta'][$id][$key] ?? ''; }
function wp_mail(string $to, string $subject, string $message): bool {
    $GLOBALS['test_mail'][] = compact('to', 'subject', 'message');
    return $GLOBALS['test_mail_ok'];
}
function wp_safe_redirect(string $url): void {
    $GLOBALS['test_redirects'][] = $url;
    if (!$GLOBALS['test_redirect_returns']) {
        throw new AVPVH_Test_Exit('redirect', $url);
    }
}
function wp_die(string $message = '', string $title = '', array $args = []): void { throw new AVPVH_Test_Exit('die', $message, $args['response'] ?? 0); }
function nocache_headers(): void {
    // No headers in a test.
}

require_once __DIR__ . '/../includes/tenant/class-tenant-config.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-identity.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-directory.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-sso.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-login-addresses.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-member-admin.php';

/** The directory, with fixed accounts and groups. */
class Test_Directory extends AVPVH_Tenant_Directory {
    public bool $down = false;
    /** Only the address lookup fails; the group still answers. */
    public bool $email_down = false;
    /** @var array<string, array{dn: string, email: string, name: string, groups: string[], mails: string[]}> */
    public array $people = [
        'lid.een' => ['dn' => 'uid=lid.een,ou=people,ou=vp40-42,ou=vve,ou=rechtspreker,dc=nl', 'email' => 'lid.een@provider.example.invalid', 'name' => 'Lid Een', 'groups' => ['vp4042-leden'], 'mails' => ['lid.een@provider.example.invalid']],
        'lid.twee' => ['dn' => 'uid=lid.twee,ou=people,ou=vp40-42,ou=vve,ou=rechtspreker,dc=nl', 'email' => '', 'name' => 'Lid Twee', 'groups' => ['vp4042-leden'], 'mails' => []],
        'avp.lid' => ['dn' => 'uid=avp.lid,ou=people,ou=avpvh,dc=nl', 'email' => 'avp.lid@example.invalid', 'name' => 'Avp Lid', 'groups' => ['vp4042-leden'], 'mails' => ['avp.lid@example.invalid']],
        'buiten' => ['dn' => 'uid=buiten,ou=people,ou=vp40-42,ou=vve,ou=rechtspreker,dc=nl', 'email' => 'buiten@example.invalid', 'name' => 'Buiten', 'groups' => [], 'mails' => ['buiten@example.invalid']],
    ];
    public array $dubbel = ['dubbel@example.invalid'];

    public function __construct() {
        parent::__construct([]);
    }

    private function identity(string $uid): array {
        $p = $this->people[$uid];
        return ['status' => self::OK, 'uid' => $uid, 'dn' => $p['dn'], 'email' => $p['email'], 'name' => $p['name'], 'groups' => $p['groups']];
    }

    public function find_by_email(string $email): array {
        if ($this->down || $this->email_down) {
            return ['status' => self::ERROR];
        }
        $email = strtolower(trim($email));
        if (in_array($email, $this->dubbel, true)) {
            return ['status' => self::AMBIGUOUS];
        }
        foreach ($this->people as $uid => $p) {
            if (in_array($email, $p['mails'], true)) {
                return $this->identity($uid);
            }
        }
        return ['status' => self::NONE];
    }

    public function find_by_uid(string $uid): array {
        if ($this->down) {
            return ['status' => self::ERROR];
        }
        return isset($this->people[$uid]) ? $this->identity($uid) : ['status' => self::NONE];
    }

    public function group_members(string $group): array {
        if ($this->down) {
            return ['status' => self::ERROR];
        }
        $members = [];
        foreach ($this->people as $uid => $p) {
            if (in_array($group, $p['groups'], true)) {
                $members[] = ['uid' => $uid, 'dn' => $p['dn'], 'email' => $p['email'], 'name' => $p['name']];
            }
        }
        return ['status' => self::OK, 'members' => $members];
    }
}

function test_config(array $override = []): AVPVH_Tenant_Config {
    return AVPVH_Tenant_Config::from_array($override + [
        'tenant_id'               => 'rsp_vve_vp4042',
        'ancestors'               => ['rsp', 'rsp_vve'],
        'canonical_host'          => 'site.example.invalid',
        'authelia_url'            => 'https://auth.example.invalid',
        'authelia_authz_url'      => 'http://authelia:9091/api/authz/auth-request',
        'authelia_session_cookie' => 'test_session',
        'member_group'            => 'vp4042-leden',
        'admin_group'             => 'rsp-vve-vp4042-admins',
        'ancestor_admin_groups'   => ['rsp-admins', 'rsp-vve-admins'],
        'member_admin'            => true,
        'directory'               => [
            'url'                => 'ldap://openldap:1389',
            'bind_dn'            => 'cn=tenant-reader,dc=nl',
            'bind_password_file' => '/run/secrets/tenant_reader_password',
            'base_dn'            => 'dc=nl',
        ],
    ], 'site.example.invalid');
}

/** Runs $fn and returns how it ended: [kind, detail, status, output]. */
function run(callable $fn): array {
    ob_start();
    try {
        $fn();
        return ['return', '', 0, (string) ob_get_clean()];
    } catch (AVPVH_Test_Exit $e) {
        return [$e->kind, $e->detail, $e->status, (string) ob_get_clean()];
    }
}

function notice_of(array $result): string {
    parse_str((string) parse_url($result[1], PHP_URL_QUERY), $query);
    return (string) ($query['avpvh_notice'] ?? '');
}

function add_address(AVPVH_Tenant_Member_Admin $admin, string $uid, string $email): array {
    $_POST = ['uid' => $uid, 'email' => $email];
    return run(fn() => $admin->handle_add());
}

/** The token of the last confirmation mail. */
function last_token(): string {
    $mail = end($GLOBALS['test_mail']);
    return preg_match('/token=([0-9a-f]{64})/', (string) ($mail['message'] ?? ''), $m) ? $m[1] : '';
}

// --- Config ------------------------------------------------------------------

check('member_admin is off without a directory', AVPVH_Tenant_Config::from_array([], 'x')->get('member_admin') === false);
check('member_admin is on by itself with a directory', test_config(['member_admin' => null])->get('member_admin') === true);
check('member_admin => false turns it off', test_config(['member_admin' => false])->get('member_admin') === false && test_config(['member_admin' => false])->is_valid());
check('no directory and no member_admin is valid', AVPVH_Tenant_Config::from_array([], 'x')->get('member_admin') === false && !in_array('member_admin', AVPVH_Tenant_Config::from_array([], 'x')->errors(), true));
check('member_admin with a directory is valid', test_config()->is_valid(), test_config()->errors());
$no_dir = test_config(['directory' => null]);
check('member_admin without a directory is invalid', in_array('member_admin', $no_dir->errors(), true), $no_dir->errors());

// --- Directory helper --------------------------------------------------------

check('home of a tenant account: OUs top down, without people',
    AVPVH_Tenant_Directory::home_of('uid=lid.een,ou=people,ou=vp40-42,ou=vve,ou=rechtspreker,dc=nl') === 'rechtspreker › vve › vp40-42');
check('home of an AVP-PvH account', AVPVH_Tenant_Directory::home_of('uid=avp.lid,ou=people,ou=avpvh,dc=nl') === 'avpvh');
check('an escaped comma in a value does not split it',
    AVPVH_Tenant_Directory::home_of('uid=a\\,b,ou=x\\,y,dc=nl') === 'x\\,y');

// --- Setup -------------------------------------------------------------------

$config    = test_config();
$directory = new Test_Directory();
$admin     = new AVPVH_Tenant_Member_Admin($config, $directory);
$admin->register_menu();
$admin->register_routes();
check('the screen needs manage_options', ($GLOBALS['test_menu'][1] ?? '') === 'manage_options');
check('the confirmation route is registered', isset($GLOBALS['test_routes']['avpvh/v1/tenant-login-address/confirm']));
check('the add and remove actions are registered', in_array('admin_post_avpvh_tenant_add_address', $GLOBALS['test_hooks'], true)
    && in_array('admin_post_avpvh_tenant_remove_address', $GLOBALS['test_hooks'], true));

// --- Who may ----------------------------------------------------------------

$test_can = false;
$r = run(fn() => $admin->render_page());
check('without manage_options the screen is refused', $r[0] === 'die' && $r[2] === 403);
$r = add_address($admin, 'lid.een', 'lid.een@gmail.example.invalid');
check('without manage_options adding is refused', $r[0] === 'die' && $r[2] === 403 && $test_mail === []);
$_POST = ['email' => 'x@example.invalid'];
$r = run(fn() => $admin->handle_remove());
check('without manage_options removing is refused', $r[0] === 'die' && $r[2] === 403);
$test_can = true;
$test_nonce_ok = false;
$r = add_address($admin, 'lid.een', 'lid.een@gmail.example.invalid');
check('without a valid nonce adding is refused', $r[0] === 'die' && $test_mail === []);
$test_nonce_ok = true;

// --- The screen --------------------------------------------------------------

$r = run(fn() => $admin->render_page());
check('the screen lists the members of the group', str_contains($r[3], 'Lid Een') && str_contains($r[3], 'Avp Lid') && str_contains($r[3], 'Lid Twee'));
check('the screen leaves out people outside the group', !str_contains($r[3], 'buiten@example.invalid'));
check('the screen shows where a person is kept', str_contains($r[3], 'rechtspreker › vve › vp40-42') && str_contains($r[3], '<td>avpvh</td>'));
check('a member without an address shows a dash', str_contains($r[3], '<td>—</td>'));
check('every member has an add form with a nonce', substr_count($r[3], 'value="avpvh_tenant_add_address"') === 3 && str_contains($r[3], 'n-avpvh_tenant_add_address'));
$directory->down = true;
$r = run(fn() => $admin->render_page());
check('a directory failure is shown, not an empty list', str_contains($r[3], 'niet uit de directory') && !str_contains($r[3], '<table'));
$directory->down = false;
$_GET = ['avpvh_notice' => 'sent'];
$r = run(fn() => $admin->render_page());
check('a notice is shown after a redirect', str_contains($r[3], 'notice-success') && str_contains($r[3], 'bevestigingslink'));
$_GET = [];

// --- Adding -------------------------------------------------------------------

check('an invalid address is refused', notice_of(add_address($admin, 'lid.een', 'geen-adres')) === 'invalid');
check('someone outside the member group is refused', notice_of(add_address($admin, 'buiten', 'buiten@gmail.example.invalid')) === 'not_member');
check('an unknown uid is refused', notice_of(add_address($admin, 'niemand', 'niemand@gmail.example.invalid')) === 'not_member');
check('an address in the directory is refused (own account)', notice_of(add_address($admin, 'lid.een', 'lid.een@provider.example.invalid')) === 'in_use');
check('an address in the directory is refused (other account)', notice_of(add_address($admin, 'lid.een', 'AVP.Lid@example.invalid')) === 'in_use');
check('an ambiguous directory address is refused', notice_of(add_address($admin, 'lid.een', 'dubbel@example.invalid')) === 'in_use');
$directory->down = true;
check('with the directory down nothing is added', notice_of(add_address($admin, 'lid.een', 'lid.een@gmail.example.invalid')) === 'unavailable');
$directory->down = false;
$directory->email_down = true;
check('with only the address lookup failing nothing is added either', notice_of(add_address($admin, 'lid.een', 'lid.een@gmail.example.invalid')) === 'unavailable');
$directory->email_down = false;
check('no mail for refused additions', $test_mail === []);

$test_mail_ok = false;
check('a mail failure is reported', notice_of(add_address($admin, 'lid.een', 'lid.een@gmail.example.invalid')) === 'mail_failed');
check('and its token is withdrawn', AVPVH_Tenant_Login_Addresses::pending(last_token()) === null && $test_transients === []);
$test_mail_ok = true;
$test_mail = [];

$r = add_address($admin, 'lid.een', ' Lid.Een@Gmail.Example.invalid ');
check('a free address gets a confirmation mail', notice_of($r) === 'sent' && count($test_mail) === 1);
check('the mail goes to the new address, lowercased', ($test_mail[0]['to'] ?? '') === 'lid.een@gmail.example.invalid');
check('the mail names the member and the site, decoded', str_contains($test_mail[0]['message'], 'Lid Een') && str_contains($test_mail[0]['subject'], 'VvE Test & Co'));
$token = last_token();
check('the mail has the confirmation link', $token !== '' && str_contains($test_mail[0]['message'], 'https://site.example.invalid/wp-json/avpvh/v1/tenant-login-address/confirm?token='));
check('the address does not count before confirmation', AVPVH_Tenant_Login_Addresses::uid_for('lid.een@gmail.example.invalid') === null);
check('the raw token is not stored', !str_contains(json_encode($test_transients), $token) && count($test_transients) === 1);
check('the token lives 7 days', (array_values($test_transients)[0][1] ?? 0) === 7 * 86400);
$pending = AVPVH_Tenant_Login_Addresses::pending($token);
check('the pending addition records who added it (WordPress login without directory subject)', ($pending['added_by'] ?? '') === 'noodbeheer');

// --- Confirming ---------------------------------------------------------------

$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('GET', ['token' => str_repeat('0', 64)])));
check('an unknown token is refused', $r[0] === 'die' && $r[2] === 400);
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('GET', ['token' => 'kort'])));
check('a malformed token is refused', $r[0] === 'die' && $r[2] === 400);
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('GET', ['token' => $token])));
check('GET only shows a confirm button', $r[2] === 200 && str_contains($r[1], 'method="post"') && str_contains($r[1], 'lid.een@gmail.example.invalid'));
check('GET does not use the token up', AVPVH_Tenant_Login_Addresses::pending($token) !== null && AVPVH_Tenant_Login_Addresses::uid_for('lid.een@gmail.example.invalid') === null);
$test_mail = [];
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('POST confirms', $r[2] === 200 && str_contains($r[1], 'bevestigd') && str_contains($r[1], '/avpvh-login/'));
check('the address now points at the account', AVPVH_Tenant_Login_Addresses::uid_for('LID.EEN@gmail.example.invalid') === 'lid.een');
check('the option is not autoloaded', ($GLOBALS['test_autoload'][AVPVH_Tenant_Login_Addresses::OPTION] ?? null) === false);
check('the member is told at the directory address', count($test_mail) === 1 && $test_mail[0]['to'] === 'lid.een@provider.example.invalid'
    && str_contains($test_mail[0]['message'], 'lid.een@gmail.example.invalid'));
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('the link works once', $r[0] === 'die' && $r[2] === 400);

// Two clicks at once: the other one used the token between check and use.
add_address($admin, 'avp.lid', 'avp.lid@tweede.example.invalid');
$test_delete_ok = false;
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => last_token()])));
$test_delete_ok = true;
check('a token used up meanwhile adds nothing', $r[0] === 'die' && $r[2] === 400 && AVPVH_Tenant_Login_Addresses::uid_for('avp.lid@tweede.example.invalid') === null);
AVPVH_Tenant_Login_Addresses::consume(last_token());

$r = run(fn() => $admin->render_page());
check('the screen shows the extra address with a remove form', str_contains($r[3], 'lid.een@gmail.example.invalid') && str_contains($r[3], 'value="avpvh_tenant_remove_address"'));

check('the same extra address cannot be added again', notice_of(add_address($admin, 'avp.lid', 'lid.een@gmail.example.invalid')) === 'in_use');

// Taken between request and click: by the directory.
add_address($admin, 'lid.twee', 'lid.twee@gmail.example.invalid');
$token = last_token();
$directory->people['avp.lid']['mails'][] = 'lid.twee@gmail.example.invalid';
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('confirming an address the directory got meanwhile is refused', $r[2] === 409 && AVPVH_Tenant_Login_Addresses::uid_for('lid.twee@gmail.example.invalid') === null);
array_pop($directory->people['avp.lid']['mails']);

// Removed from the group between request and click.
add_address($admin, 'lid.twee', 'lid.twee@gmail.example.invalid');
$token = last_token();
$directory->people['lid.twee']['groups'] = [];
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('confirming for someone who left the group is refused', $r[2] === 409 && AVPVH_Tenant_Login_Addresses::uid_for('lid.twee@gmail.example.invalid') === null);
$directory->people['lid.twee']['groups'] = ['vp4042-leden'];

// A member without a directory address: confirmed, nobody to tell.
add_address($admin, 'lid.twee', 'lid.twee@gmail.example.invalid');
$token = last_token();
$test_mail = [];
$r = run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('a member without a directory address can get one', $r[2] === 200 && AVPVH_Tenant_Login_Addresses::uid_for('lid.twee@gmail.example.invalid') === 'lid.twee' && $test_mail === []);

// The added_by of an administrator with a directory account.
$test_meta[7][AVPVH_Tenant_SSO::SUBJECT_META] = 'rsp_vve_vp4042/beheer';
add_address($admin, 'avp.lid', 'avp.lid@gmail.example.invalid');
check('added_by is the administrator\'s directory uid', (AVPVH_Tenant_Login_Addresses::pending(last_token())['added_by'] ?? '') === 'beheer');
run(fn() => $admin->handle_confirm(new WP_REST_Request('POST', ['token' => last_token()])));
check('and it is kept with the address', (AVPVH_Tenant_Login_Addresses::all()['avp.lid@gmail.example.invalid']['added_by'] ?? '') === 'beheer');

// --- Login fallback -----------------------------------------------------------

$id = AVPVH_Tenant_Login_Addresses::resolve($directory, 'Lid.Een@gmail.example.invalid');
check('login: an extra address finds the account with its groups', $id['status'] === 'ok' && $id['uid'] === 'lid.een' && AVPVH_Tenant_SSO::role_for_groups($id['groups'], $config) === 'subscriber');
check('login: the WordPress user keeps the directory address', ($id['email'] ?? '') === 'lid.een@provider.example.invalid');
$id = AVPVH_Tenant_Login_Addresses::resolve($directory, 'avp.lid@example.invalid');
check('login: the directory mail still works', $id['status'] === 'ok' && $id['uid'] === 'avp.lid');
check('login: an unknown address finds nobody', AVPVH_Tenant_Login_Addresses::resolve($directory, 'niemand@example.invalid')['status'] === 'none');
// The directory wins when it gets the address for another account later.
$directory->people['avp.lid']['mails'][] = 'lid.een@gmail.example.invalid';
check('login: the directory wins over an extra address', AVPVH_Tenant_Login_Addresses::resolve($directory, 'lid.een@gmail.example.invalid')['uid'] === 'avp.lid');
array_pop($directory->people['avp.lid']['mails']);
$test_options[AVPVH_Tenant_Login_Addresses::OPTION]['dubbel@example.invalid'] = ['uid' => 'lid.een', 'added_by' => 'x', 'added_at' => 0];
check('login: an extra address does not overrule an ambiguous directory', AVPVH_Tenant_Login_Addresses::resolve($directory, 'dubbel@example.invalid')['status'] === 'ambiguous');
unset($test_options[AVPVH_Tenant_Login_Addresses::OPTION]['dubbel@example.invalid']);
$directory->down = true;
check('login: a directory failure stays a failure', AVPVH_Tenant_Login_Addresses::resolve($directory, 'lid.een@gmail.example.invalid')['status'] === 'error');
$directory->down = false;

// Access still follows the group.
$directory->people['lid.een']['groups'] = [];
$id = AVPVH_Tenant_Login_Addresses::resolve($directory, 'lid.een@gmail.example.invalid');
check('login: out of the member group, an extra address gives no access', $id['status'] === 'ok' && AVPVH_Tenant_SSO::role_for_groups($id['groups'], $config) === null);
$r = run(fn() => $admin->render_page());
check('the screen lists the address of someone who left under its own heading', str_contains($r[3], 'geen lid meer') && str_contains($r[3], 'lid.een@gmail.example.invalid'));
$directory->people['lid.een']['groups'] = ['vp4042-leden'];
// An administrator is not let in by OAuth either way (class-tenant-oauth).
$directory->people['lid.een']['groups'] = ['vp4042-leden', 'rsp-vve-admins'];
$id = AVPVH_Tenant_Login_Addresses::resolve($directory, 'lid.een@gmail.example.invalid');
check('login: an ancestor admin found by an extra address is an administrator (sent to 2FA)', AVPVH_Tenant_SSO::role_for_groups($id['groups'], $config) === 'administrator');
$directory->people['lid.een']['groups'] = ['vp4042-leden'];

// --- Removing -----------------------------------------------------------------

$test_mail = [];
$_POST = ['email' => 'LID.EEN@gmail.example.invalid'];
$r = run(fn() => $admin->handle_remove());
check('removing works', notice_of($r) === 'removed' && AVPVH_Tenant_Login_Addresses::uid_for('lid.een@gmail.example.invalid') === null);
check('the member is told of the removal', count($test_mail) === 1 && $test_mail[0]['to'] === 'lid.een@provider.example.invalid' && str_contains($test_mail[0]['message'], 'verwijderd'));
check('login: a removed address finds nobody', AVPVH_Tenant_Login_Addresses::resolve($directory, 'lid.een@gmail.example.invalid')['status'] === 'none');
$r = run(fn() => $admin->handle_remove());
check('removing it again: not found', notice_of($r) === 'not_found');

// --- Store edge cases ---------------------------------------------------------

check('the store refuses an empty address', !AVPVH_Tenant_Login_Addresses::add('lid.een', '  ', 'x'));
$test_options[AVPVH_Tenant_Login_Addresses::OPTION] = 'kapot';
check('a broken option reads as empty', AVPVH_Tenant_Login_Addresses::all() === [] && AVPVH_Tenant_Login_Addresses::uid_for('a@b.invalid') === null);

// --- Log ----------------------------------------------------------------------

$log = (string) file_get_contents($test_log_file);
check('admin decisions are logged', substr_count($log, 'step=member-admin') >= 5 && str_contains($log, 'decision=confirmed') && str_contains($log, 'decision=removed'));
check('the log has no e-mail addresses or uids', !str_contains($log, '@') && !str_contains($log, 'lid.een'));
unlink($test_log_file);

// --- The real exit after a redirect --------------------------------------------
// Last, because it ends the script: with a redirect that returns, as
// WordPress's does, back() itself must stop the request.

register_shutdown_function(static function (): void {
    global $failures;
    check('a handler stops after its redirect', count($GLOBALS['test_redirects']) === 1 && str_contains($GLOBALS['test_redirects'][0], 'avpvh_notice=invalid'));
    ob_end_flush();
    echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
    if ($failures !== 0) {
        exit(1);
    }
});
$test_redirect_returns = true;
$test_redirects = [];
$_POST = ['uid' => 'lid.een', 'email' => 'geen-adres'];
$admin->handle_add();
check('no code runs after the redirect', false);
