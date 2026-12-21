<?php
declare(strict_types=1);

/**
 * Checks for per-page groups on a tenant site: members_only_pages with a
 * group list per slug. Who sees which page in menus, page lists, the
 * Navigation block, queries and REST, and who gets a 403. The site, users
 * and groups are fictitious.
 *
 * Run:
 *   php scripts/test-tenant-page-groups.php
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

class WP_Query {
    public array $vars = [];
    public function __construct(private bool $main = false, private bool $page = false) {}
    public function is_main_query(): bool { return $this->main; }
    public function is_page(): bool { return $this->page; }
    public function is_search(): bool { return false; }
    public function get(string $key): mixed { return $this->vars[$key] ?? []; }
    public function set(string $key, mixed $value): void { $this->vars[$key] = $value; }
}

// Pages: 10 leden (11, 12 below it), 20 brief-nils, 30 bestuur under leden
// (31 below it), 40 public.
$test_slugs    = ['leden' => [10], 'brief-nils' => [20], 'bestuur' => [30]];
$test_children = [10 => [11, 12, 30, 31], 20 => [], 30 => [31]];
$test_user     = 0;
$test_meta     = [];
$test_queried  = 0;
$test_is_page  = true;

function __(string $t, string $d = ''): string { return $t; }
function esc_html__(string $t, string $d = ''): string { return $t; }
function add_action(string $h, mixed ...$a): void {}
function add_filter(string $h, mixed ...$a): void {}
function sanitize_title(string $v): string { return strtolower(trim($v)); }
function wp_parse_url(string $u, int $c = -1): mixed { return parse_url($u, $c); }
function home_url(string $p = '/'): string { return 'https://site.example.invalid/' . ltrim($p, '/'); }
function sanitize_text_field(string $v): string { return trim($v); }
function esc_url_raw($url, $protocols = null): string { return (string) filter_var((string) $url, FILTER_SANITIZE_URL); }
function wp_unslash(mixed $v): mixed { return $v; }
function get_posts(array $args): array { return $GLOBALS['test_slugs'][$args['name'] ?? ''] ?? []; }
function get_pages(array $args): array {
    return array_map(static fn(int $id): object => (object) ['ID' => $id], $GLOBALS['test_children'][$args['child_of'] ?? 0] ?? []);
}
function wp_list_pluck(array $list, string $field): array { return array_map(static fn($o) => $o->$field, $list); }
function is_user_logged_in(): bool { return $GLOBALS['test_user'] > 0; }
function get_current_user_id(): int { return $GLOBALS['test_user']; }
function get_user_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['test_meta'][$id][$key] ?? ''; }
function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function is_page(): bool { return $GLOBALS['test_is_page']; }
function get_queried_object_id(): int { return $GLOBALS['test_queried']; }
function nocache_headers(): void {
    // No headers in a test.
}
function wp_safe_redirect(string $url): void { throw new Test_Exit('redirect', $url); }
function wp_die(string $message = '', string $title = '', array $args = []): void { throw new Test_Exit('die', $message, $args['response'] ?? 0); }

require_once __DIR__ . '/../includes/tenant/class-tenant-config.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-identity.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-sso.php';
require_once __DIR__ . '/../includes/tenant/class-tenant-content.php';

function config(array $pages, array $extra = []): AVPVH_Tenant_Config {
    return AVPVH_Tenant_Config::from_array($extra + [
        'tenant_id'               => 'rsp',
        'ancestors'               => [],
        'ancestor_admin_groups'   => [],
        'canonical_host'          => 'site.example.invalid',
        'authelia_url'            => 'https://auth.example.invalid',
        'authelia_authz_url'      => 'http://authelia:9091/api/authz/auth-request',
        'authelia_session_cookie' => 'test_session',
        'member_group'            => 'rsp-leden',
        'admin_group'             => 'rsp-admins',
        'members_only_pages'      => $pages,
    ], 'site.example.invalid');
}

/** A content filter for $config, with an SSO object that only answers login URLs. */
function content(AVPVH_Tenant_Config $config): AVPVH_Tenant_Content {
    $sso = new class ($config) extends AVPVH_Tenant_SSO {
        public function __construct(AVPVH_Tenant_Config $config) {
            // No hooks in a test.
        }
        public function try_authelia_login(): bool {
            return false;
        }
        public function login_url(string $redirect_to = ''): string { return 'https://site.example.invalid/avpvh-login/'; }
    };
    return new AVPVH_Tenant_Content($config, $sso);
}

function as_user(int $id, array $groups): void {
    $GLOBALS['test_user'] = $id;
    $GLOBALS['test_meta'][$id][AVPVH_Tenant_SSO::GROUPS_META] = $groups;
}

function visit(AVPVH_Tenant_Content $content, int $page): string {
    $GLOBALS['test_queried'] = $page;
    try {
        $content->guard_request();
        return 'ok';
    } catch (Test_Exit $e) {
        return $e->kind === 'die' ? (string) $e->status : $e->kind;
    }
}

// --- Config -------------------------------------------------------------------

$plain = config(['leden']);
check('a plain list still means content_groups for every page', $plain->page_groups() === ['leden' => ['rsp-leden']] && $plain->get('members_only_pages') === ['leden']);
$mixed = config(['leden', 'Brief-Nils' => ['rsp-brief-nils', 'rsp-bestuur'], 'bestuur' => 'rsp-bestuur'], ['content_groups' => ['rsp-leden', 'rsp-oud']]);
check('slugs with their own groups, lowercased; a single group as a string', $mixed->page_groups() === [
    'leden' => ['rsp-leden', 'rsp-oud'],
    'brief-nils' => ['rsp-brief-nils', 'rsp-bestuur'],
    'bestuur' => ['rsp-bestuur'],
], $mixed->page_groups());
check('members_only_pages lists the slugs', $mixed->get('members_only_pages') === ['leden', 'brief-nils', 'bestuur'] && $mixed->is_valid(), $mixed->errors());
check('a numeric slug stays a string', config(['2024' => ['rsp-leden']])->get('members_only_pages') === ['2024']);
check('an empty slug is dropped', config(['', '  '])->get('members_only_pages') === []);
check('a page without any group is invalid', in_array('members_only_pages', config(['geheim' => []])->errors(), true));
check('page groups are checked like other group names', in_array('groups', config(['geheim' => ['Niet Geldig!']])->errors(), true));

// --- Who may read what ---------------------------------------------------------

$config  = config(['leden', 'brief-nils' => ['rsp-brief-nils'], 'bestuur' => ['rsp-bestuur']]);
$content = content($config);
check('protected pages: each listed page and its descendants', $content->protected_ids() === [10, 11, 12, 30, 31, 20], $content->protected_ids());

as_user(0, []);
check('logged out: every protected page is hidden', $content->hidden_ids() === [10, 11, 12, 30, 31, 20], $content->hidden_ids());
as_user(5, ['rsp-leden']);
check('a member sees the member pages, not the letter or the board pages', $content->hidden_ids() === [30, 31, 20], $content->hidden_ids());
as_user(6, ['rsp-leden', 'rsp-brief-nils']);
check('a member in the letter group also sees the letter', $content->hidden_ids() === [30, 31], $content->hidden_ids());
as_user(7, ['rsp-bestuur']);
check('a page below two listed pages needs a group of each', $content->hidden_ids() === [10, 11, 12, 30, 31, 20], $content->hidden_ids());
as_user(8, ['rsp-leden', 'rsp-bestuur']);
check('member and board: the board pages too', $content->hidden_ids() === [20], $content->hidden_ids());
as_user(9, ['rsp-brief-nils']);
check('only the letter group: only the letter', $content->hidden_ids() === [10, 11, 12, 30, 31], $content->hidden_ids());

// --- Menus, page lists, Navigation block, queries --------------------------------

as_user(5, ['rsp-leden']);
$item = static fn(int $id, int $object_id, int $parent = 0): object => (object) ['ID' => $id, 'object' => 'page', 'object_id' => $object_id, 'menu_item_parent' => $parent];
$menu = $content->filter_menu_objects([$item(1, 40), $item(2, 10), $item(3, 20), $item(4, 30), $item(5, 40, 4)]);
check('menu: a member keeps public and member items, loses the letter and the board with its sub-items', array_map(static fn($i) => $i->ID, $menu) === [1, 2], $menu);
$list = $content->filter_page_list([(object) ['ID' => 40], (object) ['ID' => 11], (object) ['ID' => 20]]);
check('page list: the letter is left out', array_map(static fn($p) => $p->ID, $list) === [40, 11]);
$link = static fn(int $id): array => ['attrs' => ['id' => $id, 'kind' => 'post-type']];
check('Navigation block: no link to the letter', $content->filter_navigation_link('<a>brief</a>', $link(20)) === '');
check('Navigation block: the member page stays', $content->filter_navigation_link('<a>leden</a>', $link(10)) === '<a>leden</a>');
$query = new WP_Query();
$content->exclude_from_queries($query);
check('queries leave out only what this user may not read', $query->vars['post__not_in'] === [30, 31, 20], $query->vars);
check('REST queries too', $content->exclude_from_rest_query(['post__in' => [10, 20]])['post__in'] === [10]);
check('oEmbed of the letter is refused, of a member page not', $content->hide_from_oembed(20) === 0 && $content->hide_from_oembed(11) === 11);

as_user(6, ['rsp-leden', 'rsp-brief-nils']);
$menu = $content->filter_menu_objects([$item(1, 40), $item(3, 20)]);
check('menu: the letter group keeps the letter', count($menu) === 2);

as_user(8, ['rsp-leden', 'rsp-bestuur', 'rsp-brief-nils']);
$query = new WP_Query();
$content->exclude_from_queries($query);
check('nothing hidden: queries stay as they are', $query->vars === []);

// --- Direct visits -------------------------------------------------------------

as_user(5, ['rsp-leden']);
check('a member opens a member page', visit($content, 11) === 'ok');
check('a member gets a 403 on the letter', visit($content, 20) === '403');
check('a public page is not guarded', visit($content, 40) === 'ok');
as_user(0, []);
check('logged out: the letter leads to the login', visit($content, 20) === 'redirect');
as_user(6, ['rsp-leden', 'rsp-brief-nils']);
check('the letter group opens the letter', visit($content, 20) === 'ok');

// --- Files and shares keep following content_groups -----------------------------

as_user(9, ['rsp-brief-nils']);
check('the private files follow content_groups, not the page groups', !$content->current_user_may_read());
as_user(5, ['rsp-leden']);
check('a member may read the private files', $content->current_user_may_read());

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
