<?php
declare(strict_types=1);

/**
 * Checks for a members-only tenant site ('members_only_site' => true): who
 * gets the pages, the REST API, admin-ajax and the files under uploads/,
 * and what everyone else gets (the login, 401 or 403). The site, users and
 * groups are fictitious.
 *
 * Run:
 *   php scripts/test-tenant-site.php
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

class Test_Exit extends RuntimeException {
    public function __construct(public string $kind, public string $detail = '', public int $status = 0) {
        parent::__construct($kind);
    }
}

class WP_Error {
    public function __construct(public string $code = '', public string $message = '', public array $data = []) {}
}
class WP_REST_Server {}
class WP_REST_Request {
    public function __construct(private string $route) {}
    public function get_route(): string { return $this->route; }
}

$test_user      = 0;
$test_meta      = [];
$test_robots    = false;
$test_ajax      = false;
$test_hooks     = [];
$test_authelia  = 0; // user ID the Authelia session logs in, 0 for none
$_SERVER['REQUEST_URI'] = '/nieuws/?x=1';

function __(string $t, string $d = ''): string { return $t; }
function esc_html__(string $t, string $d = ''): string { return $t; }
function add_action(string $h, mixed $cb, int $prio = 10, int $args = 1): void { $GLOBALS['test_hooks'][$h] = $prio; }
function add_filter(string $h, mixed $cb, int $prio = 10, int $args = 1): void { $GLOBALS['test_hooks'][$h] = $prio; }
function wp_parse_url(string $u, int $c = -1): mixed { return parse_url($u, $c); }
function home_url(string $p = '/'): string { return 'https://site.example.invalid/' . ltrim($p, '/'); }
function sanitize_text_field(string $v): string { return trim($v); }
function esc_url_raw($url, $protocols = null): string { return (string) filter_var((string) $url, FILTER_SANITIZE_URL); }
function wp_unslash(mixed $v): mixed { return $v; }
function is_user_logged_in(): bool { return $GLOBALS['test_user'] > 0; }
function get_current_user_id(): int { return $GLOBALS['test_user']; }
function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['test_meta'][$id][$key] ?? ''; }
function is_robots(): bool { return $GLOBALS['test_robots']; }
function wp_doing_ajax(): bool { return $GLOBALS['test_ajax']; }
function nocache_headers(): void {
    // No headers in a test.
}
function wp_safe_redirect(string $url): void { throw new Test_Exit('redirect', $url); }
function wp_die(string $message = '', string $title = '', array $args = []): void { throw new Test_Exit('die', $message, $args['response'] ?? 0); }

/** Only what the gate uses of the real class. */
class AVPVH_Tenant_SSO {
    const SUBJECT_META = 'avpvh_directory_subject';
    const GROUPS_META  = 'avpvh_directory_groups';
    public static function user_groups(int $id): array {
        $groups = get_user_meta($id, self::GROUPS_META, true);
        return is_array($groups) ? $groups : [];
    }
    public function try_authelia_login(): bool {
        $GLOBALS['test_user'] = $GLOBALS['test_authelia'];
        return $GLOBALS['test_user'] > 0;
    }
    public function login_url(string $redirect_to = ''): string {
        return 'https://site.example.invalid/avpvh-login/?redirect_to=' . rawurlencode($redirect_to);
    }
}

/** The members-only pages' rule, as the real class has it: content_groups only. */
class AVPVH_Tenant_Content {
    public function __construct(private AVPVH_Tenant_Config $config) {}
    public function current_user_may_read(): bool {
        return is_user_logged_in()
            && (bool) array_intersect(AVPVH_Tenant_SSO::user_groups(get_current_user_id()), $this->config->content_groups());
    }
}

/** The Authelia session nginx's request carries: $test_identity. */
class AVPVH_Tenant_Identity {
    const OK        = 'ok';
    const ANONYMOUS = 'anonymous';
    public static function probe(AVPVH_Tenant_Config $config): array {
        return $GLOBALS['test_identity'];
    }
}
$test_identity = ['status' => AVPVH_Tenant_Identity::ANONYMOUS, 'groups' => []];

require_once __DIR__ . '/../includes/tenant/class-tenant-config.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-site.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-files.php';

function config(array $extra = []): AVPVH_Tenant_Config {
    return AVPVH_Tenant_Config::from_array($extra + [
        'tenant_id'               => 'org_rsp',
        'ancestors'               => ['org'],
        'ancestor_admin_groups'   => ['org-admins'],
        'canonical_host'          => 'site.example.invalid',
        'authelia_url'            => 'https://auth.example.invalid',
        'authelia_authz_url'      => 'http://authelia:9091/api/authz/auth-request',
        'authelia_session_cookie' => 'test_session',
        'member_group'            => 'rsp-leden',
        'admin_group'             => 'rsp-admins',
        'members_only_site'       => true,
    ], 'site.example.invalid');
}

/** A directory user with these groups, or a local account with $groups null. */
function as_user(int $id, ?array $groups): void {
    $GLOBALS['test_user'] = $id;
    $GLOBALS['test_meta'][$id] = $groups === null ? [] : [
        AVPVH_Tenant_SSO::SUBJECT_META => 'org_rsp/user' . $id,
        AVPVH_Tenant_SSO::GROUPS_META  => $groups,
    ];
}

function visit(AVPVH_Tenant_Site $site): string {
    try {
        $site->guard_request();
        return 'ok';
    } catch (Test_Exit $e) {
        return $e->kind === 'die' ? (string) $e->status : $e->kind . ' ' . $e->detail;
    }
}

function rest(AVPVH_Tenant_Site $site, string $route): string {
    $result = $site->guard_rest(null, new WP_REST_Server(), new WP_REST_Request($route));
    return $result instanceof WP_Error ? (string) $result->data['status'] : 'ok';
}

function ajax(AVPVH_Tenant_Site $site, bool $ajax, string $page = 'admin-ajax.php'): string {
    $GLOBALS['test_ajax'] = $ajax;
    $GLOBALS['pagenow'] = $page;
    try {
        $site->guard_ajax();
        return 'ok';
    } catch (Test_Exit $e) {
        return (string) $e->status;
    } finally {
        $GLOBALS['test_ajax'] = false;
    }
}

// --- Config -------------------------------------------------------------------

check('members_only_site is off by default', config(['members_only_site' => null])->get('members_only_site') === false
    && AVPVH_Tenant_Config::from_array(['canonical_host' => 'x'], 'x')->get('members_only_site') === false);
check('members_only_site true is kept', config()->get('members_only_site') === true && config()->is_valid(), config()->errors());

$site = new AVPVH_Tenant_Site(config(), new AVPVH_Tenant_SSO());
check('the page gate runs before everything else on template_redirect', ($test_hooks['template_redirect'] ?? null) === 0);
check('REST and admin-ajax are guarded too', isset($test_hooks['rest_pre_dispatch'], $test_hooks['admin_init']));

// --- Pages ----------------------------------------------------------------------

$test_user = 0;
check('logged out: to the login, back to the requested page', visit($site) === 'redirect https://site.example.invalid/avpvh-login/?redirect_to=' . rawurlencode('https://site.example.invalid/nieuws/?x=1'), visit($site));
$test_robots = true;
check('robots.txt stays open', visit($site) === 'ok');
$test_robots = false;
$test_authelia = 7;
$test_meta[7] = [AVPVH_Tenant_SSO::SUBJECT_META => 'org_rsp/user7', AVPVH_Tenant_SSO::GROUPS_META => ['rsp-leden']];
check('logged out with an Authelia session of a member: logged in and let through', visit($site) === 'ok' && $test_user === 7);
$test_authelia = 0;
as_user(8, []);
$test_authelia = 8;
$test_user = 0;
check('logged out with an Authelia session without groups: 403', visit($site) === '403');
$test_authelia = 0;

as_user(2, ['rsp-leden']);
check('a member sees the site', visit($site) === 'ok' && $site->current_user_may_enter());
as_user(3, ['rsp-admins']);
check('an admin of the site sees it without being a member', visit($site) === 'ok');
as_user(4, ['org-admins']);
check('an ancestor admin sees it', visit($site) === 'ok');
as_user(5, ['kb-leden']);
check('a member of another site only: 403', visit($site) === '403' && !$site->current_user_may_enter());
as_user(6, null);
check('a local account (no directory account) is let in', visit($site) === 'ok');

$custom = new AVPVH_Tenant_Site(config(['content_groups' => ['rsp-lezers']]), new AVPVH_Tenant_SSO());
as_user(2, ['rsp-leden']);
check('content_groups decide, not the member group itself', visit($custom) === '403');
as_user(9, ['rsp-lezers']);
check('a member of content_groups sees the site', visit($custom) === 'ok');

// --- REST --------------------------------------------------------------------------

$test_user = 0;
check('REST logged out: 401', rest($site, '/wp/v2/pages') === '401');
check('the Google/Microsoft login routes stay open', rest($site, '/avpvh/v1/tenant-oauth/google/start') === 'ok'
    && rest($site, '/avpvh/v1/tenant-oauth/microsoft/callback') === 'ok');
check('other plugin routes do not', rest($site, '/avpvh/v1/other') === '401');
as_user(5, ['kb-leden']);
check('REST logged in without access: 403', rest($site, '/wp/v2/pages') === '403');
as_user(2, ['rsp-leden']);
check('REST for a member', rest($site, '/wp/v2/pages') === 'ok');
$earlier = new WP_Error('other', '', ['status' => 400]);
$test_user = 0;
check('an earlier result is left alone', $site->guard_rest($earlier, new WP_REST_Server(), new WP_REST_Request('/wp/v2/pages')) === $earlier);

// --- admin-ajax / admin-post -----------------------------------------------------------

$test_user = 0;
check('admin-ajax logged out: 401', ajax($site, true) === '401');
check('admin-post logged out: 401', ajax($site, false, 'admin-post.php') === '401');
check('other wp-admin pages are left to the admin guard', ajax($site, false, 'index.php') === 'ok');
as_user(5, ['kb-leden']);
check('admin-ajax logged in without access: 403', ajax($site, true) === '403');
as_user(2, ['rsp-leden']);
check('admin-ajax for a member', ajax($site, true) === 'ok');

// --- Files under uploads/ (nginx's auth_request) ---------------------------------------

$decide = new ReflectionMethod(AVPVH_Tenant_Files::class, 'decide');
$site_files  = new AVPVH_Tenant_Files(config(), new AVPVH_Tenant_SSO(), new AVPVH_Tenant_Content(config()), $site);
$plain_files = new AVPVH_Tenant_Files(config(['members_only_site' => false]), new AVPVH_Tenant_SSO(), new AVPVH_Tenant_Content(config()));
function file_status(ReflectionMethod $decide, AVPVH_Tenant_Files $files, string $uri): int {
    $_SERVER['HTTP_X_ORIGINAL_URI'] = $uri;
    return $decide->invoke($files);
}
$_SERVER['REQUEST_URI'] = '/leden/?q=' . rawurlencode('a/b');
$site_files->handle();
check('the file check leaves other requests alone', true);
$image = '/wp-content/uploads/2025/07/image.png';
$private = '/wp-content/uploads/private/notulen.pdf';

as_user(3, ['rsp-admins']);
check('an admin who sees the pages sees their images', file_status($decide, $site_files, $image) === 204);
check('but not the members-only files in private/', file_status($decide, $site_files, $private) === 403);
check('without members_only_site an admin keeps the pages\' rule for images too', file_status($decide, $plain_files, $image) === 403);
as_user(6, null);
check('a local account sees the images', file_status($decide, $site_files, $image) === 204);
check('a local account does not get private/', file_status($decide, $site_files, $private) === 403);
as_user(2, ['rsp-leden']);
check('a member gets both', file_status($decide, $site_files, $image) === 204 && file_status($decide, $site_files, $private) === 204);
as_user(5, ['kb-leden']);
check('a member of another site gets neither', file_status($decide, $site_files, $image) === 403 && file_status($decide, $site_files, $private) === 403);

as_user(3, ['rsp-admins']);
foreach ([
    '/wp-content/uploads/%70rivate/notulen.pdf',
    '/wp-content/uploads/PRIVATE/notulen.pdf',
    '/wp-content/uploads/./private/notulen.pdf',
    '/wp-content/uploads/x/%2e%2e/private/notulen.pdf',
    '/wp-content/uploads/%2fprivate/notulen.pdf',
    '/wp-content/uploads/x%5c..%5cprivate/notulen.pdf',
    '/wp-content/uploads/../uploads/private/notulen.pdf',
    '',
] as $uri) {
    check("a path that may be private counts as private: '$uri'", file_status($decide, $site_files, $uri) === 403);
}
unset($_SERVER['HTTP_X_ORIGINAL_URI']);

$test_user = 0;
check('logged out without an Authelia session: 401', file_status($decide, $site_files, $image) === 401);
$test_identity = ['status' => AVPVH_Tenant_Identity::OK, 'groups' => ['rsp-admins']];
check('an Authelia session of an admin opens the images', file_status($decide, $site_files, $image) === 204);
check('but not private/', file_status($decide, $site_files, $private) === 403);
check('nor without members_only_site', file_status($decide, $plain_files, $image) === 403);
$test_identity = ['status' => AVPVH_Tenant_Identity::OK, 'groups' => ['rsp-leden']];
check('an Authelia session of a member opens private/', file_status($decide, $site_files, $private) === 204);
$test_identity = ['status' => AVPVH_Tenant_Identity::ANONYMOUS, 'groups' => []];
unset($_SERVER['HTTP_X_ORIGINAL_URI']);
check('the site gate lists content_groups and the admin groups once', $site->entry_groups() === ['rsp-leden', 'org-admins', 'rsp-admins'], $site->entry_groups());

ob_start();
$site->noindex();
check('the site asks not to be indexed', str_contains((string) ob_get_clean(), 'noindex'));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
