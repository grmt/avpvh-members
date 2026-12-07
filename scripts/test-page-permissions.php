<?php
declare(strict_types=1);

/**
 * Checks for the Paginarechten matrix (AVPVH_Roles page permissions).
 *
 * Run:
 *   php scripts/test-page-permissions.php
 */

define('ABSPATH', __DIR__ . '/');

$test_option = [];
$test_is_admin = false;
$test_groups = [];        // directory groups of the current user
$test_delegations = [];   // delegated roles of the current user

function __(string $text): string { return $text; }
function sanitize_key(string $key): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)); }
function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['test_option'] ?: $default; }
function update_option(string $name, mixed $value, mixed $autoload = null): bool { $GLOBALS['test_option'] = $value; return true; }
function current_user_can(string $cap): bool { return $cap === 'manage_options' && $GLOBALS['test_is_admin']; }
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 1; }
function avpvh_get_member_by_wp_user(int $id): object { return (object) ['id' => 10]; }
function current_time(string $type): string { return '2026-01-01 12:00:00'; }

// Delegations: the "role" argument of prepare() decides the answer.
$wpdb = new class {
    public string $prefix = 'wp_';
    public function prepare(string $sql, mixed ...$args): string { return (string) $args[0]; }
    public function get_var(string $role): int { return in_array($role, $GLOBALS['test_delegations'], true) ? 1 : 0; }
};

class AVPVH_DB {
    public static function get_member(int $id): object { return (object) ['id' => $id, 'user_id' => 'test.user', 'status' => 'active']; }
}
class AVPVH_Directory {
    public static function cached_user_groups(string $uid): array { return $GLOBALS['test_groups']; }
}

require_once dirname(__DIR__) . '/includes/class-roles.php';
require_once dirname(__DIR__) . '/includes/class-role-emails.php';
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return $value; }
}
if (!function_exists('home_url')) {
    function home_url($path = '/') { return 'https://www.example.org' . $path; }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
}

function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

function as_user(array $groups, bool $admin = false, array $delegations = []): void {
    $GLOBALS['test_groups'] = $groups;
    $GLOBALS['test_is_admin'] = $admin;
    $GLOBALS['test_delegations'] = $delegations;
}

// Defaults = the rules from before the matrix, plus IT everywhere.
as_user(['secretaris']);
check('secretaris: Ledenbeheer', AVPVH_Roles::can_manage_members());
check('secretaris: Activiteiten', AVPVH_Roles::can_manage_activities());
check('secretaris (impliciet bestuur): verzendlijsten beheren', AVPVH_Roles::current_user_can_access_page('mailing_lists'));
check('secretaris: geen Loginpogingen', !AVPVH_Roles::can_view_login_attempts());
check('secretaris: geen DMARC-rapporten', !AVPVH_Roles::can_view_dmarc());
check('secretaris: geen Paginarechten', !AVPVH_Roles::can_manage_page_permissions());

as_user(['penningmeester']);
check('penningmeester: Ledenbeheer', AVPVH_Roles::can_manage_members());
check('penningmeester: geen Activiteiten', !AVPVH_Roles::can_manage_activities());
check('penningmeester: E-mail log', AVPVH_Roles::can_view_email_log());
as_user(['secretaris']);
check('secretaris: standaard geen E-mail log', !AVPVH_Roles::can_view_email_log());

as_user(['it-beheer']);
check('IT-beheerder: alle pagina\'s', AVPVH_Roles::can_manage_members() && AVPVH_Roles::can_manage_activities()
    && AVPVH_Roles::current_user_can_access_page('mailing_lists') && AVPVH_Roles::can_view_login_attempts()
    && AVPVH_Roles::can_view_dmarc());
check('IT-beheerder: Paginarechten', AVPVH_Roles::can_manage_page_permissions());
check('IT-beheerder: geen Rollen & delegatie', !AVPVH_Roles::can_manage_roles());
check('IT-beheerder: mag wp-admin in', AVPVH_Roles::current_user_needs_wp_admin());

as_user(['voorzitter']);
check('voorzitter: Paginarechten', AVPVH_Roles::can_manage_page_permissions());
check('voorzitter: standaard geen Ledenbeheer', !AVPVH_Roles::can_manage_members());
check('voorzitter: standaard geen DMARC-rapporten', !AVPVH_Roles::can_view_dmarc());

as_user(['penningmeester'], false, ['secretaris']);
check('penningmeester met delegatie secretaris: Activiteiten', AVPVH_Roles::can_manage_activities());

as_user(['leden'], false, ['it_beheerder']);
check('IT-beheer is niet te delegeren', !AVPVH_Roles::can_manage_members() && !AVPVH_Roles::can_manage_page_permissions());

as_user(['leden']);
check('gewoon lid: geen wp-admin', !AVPVH_Roles::current_user_needs_wp_admin());
check('gewoon lid: niets', !AVPVH_Roles::can_manage_members() && !AVPVH_Roles::can_view_login_attempts()
    && !AVPVH_Roles::current_user_can_access_page('mailing_lists')
    && !AVPVH_Roles::can_manage_page_permissions() && !AVPVH_Roles::can_view_dmarc());

// Leden samenvoegen: nobody but WP admins by default.
as_user(['penningmeester']);
check('penningmeester: Ledenbeheer', AVPVH_Roles::can_manage_members());
check('penningmeester: standaard niet samenvoegen', !AVPVH_Roles::can_merge_members());
as_user(['it-beheer']);
check('IT-beheerder: standaard niet samenvoegen', !AVPVH_Roles::can_merge_members());

// Oude adressen: secretaris and IT; the penningmeester sees the current address only.
as_user(['secretaris']);
check('secretaris: oude adressen', AVPVH_Roles::can_view_address_history());
as_user(['it-beheer']);
check('IT-beheerder: oude adressen', AVPVH_Roles::can_view_address_history());
as_user(['penningmeester']);
check('penningmeester: geen oude adressen', !AVPVH_Roles::can_view_address_history());
as_user(['leden']);
check('gewoon lid: geen oude adressen', !AVPVH_Roles::can_view_address_history());
$today = '2026-11-29';
$rows = [(object) ['id' => 1, 'valid_until' => '2010-07-13'], (object) ['id' => 2, 'valid_until' => null], (object) ['id' => 3, 'valid_until' => '2030-01-01']];
as_user(['penningmeester']);
check('penningmeester: alleen lopende en toekomstige adressen', array_column(AVPVH_Roles::visible_addresses($rows, $today), 'id') === [2, 3]);
as_user(['secretaris']);
check('secretaris: alle adressen', array_column(AVPVH_Roles::visible_addresses($rows, $today), 'id') === [1, 2, 3]);
check('een beeindigd adres is oud', AVPVH_Roles::address_is_old((object) ['valid_until' => '2010-07-13'], $today));
check('een lopend of toekomstig adres is niet oud', !AVPVH_Roles::address_is_old((object) ['valid_until' => null], $today)
    && !AVPVH_Roles::address_is_old((object) ['valid_until' => $today], $today) && !AVPVH_Roles::address_is_old((object) [], $today));

// Saving overrides the defaults; unknown roles and pages are dropped.
AVPVH_Roles::save_page_permissions([
    'members'        => ['voorzitter', 'hacker'],
    'login_attempts' => ['bestuur'],
    'bogus_page'     => ['secretaris'],
    'merge_members'  => ['penningmeester'],
]);
$saved_without_history = $test_option;
as_user(['penningmeester']);
check('samenvoegen zonder oude adressen: niet toegestaan', !AVPVH_Roles::can_merge_members());
AVPVH_Roles::save_page_permissions([
    'members'         => ['voorzitter', 'hacker'],
    'login_attempts'  => ['bestuur'],
    'bogus_page'      => ['secretaris'],
    'merge_members'   => ['penningmeester'],
    'address_history' => ['penningmeester'],
]);
check('onbekende rol/pagina niet opgeslagen', $test_option === [
    'members' => ['voorzitter'], 'activities' => [], 'mailing_lists' => [], 'login_attempts' => ['bestuur'], 'dmarc' => [],
    'email_log' => [], 'merge_members' => ['penningmeester'], 'address_history' => ['penningmeester'],
]);
check('oude adressen niet toegekend: leeg opgeslagen', $saved_without_history['address_history'] === []);
as_user(['penningmeester']);
check('penningmeester: samenvoegen na toekennen', AVPVH_Roles::can_merge_members() && AVPVH_Roles::current_user_needs_wp_admin());
as_user(['voorzitter']);
check('voorzitter: Ledenbeheer na opslaan', AVPVH_Roles::can_manage_members());
check('voorzitter (impliciet bestuur): Loginpogingen', AVPVH_Roles::can_view_login_attempts());
as_user(['secretaris']);
check('secretaris: Ledenbeheer kwijt na opslaan', !AVPVH_Roles::can_manage_members());
as_user(['it-beheer']);
check('IT-beheerder: Paginarechten blijft (geen lockout)', AVPVH_Roles::can_manage_page_permissions());

as_user([], true);
check('WP-beheerder: altijd alles', AVPVH_Roles::can_manage_members() && AVPVH_Roles::can_manage_activities()
    && AVPVH_Roles::can_view_login_attempts() && AVPVH_Roles::can_manage_page_permissions()
    && AVPVH_Roles::can_view_dmarc() && AVPVH_Roles::can_merge_members());

// AV-PvH File List group filters: directory groups + implied bestuur + delegations.
as_user(['voorzitter', 'leden']);
check('File List-groepen: voorzitter geeft ook impliciet bestuur', AVPVH_Roles::user_filelist_groups([], 1) === ['voorzitter', 'leden', 'bestuur']);
as_user(['leden'], false, ['secretaris']);
check('File List-groepen: delegatie secretaris geeft ook secretaris en bestuur', AVPVH_Roles::user_filelist_groups([], 1) === ['leden', 'secretaris', 'bestuur']);
check('File List-groepen: anonieme bezoeker blijft leeg', AVPVH_Roles::user_filelist_groups([], 0) === []);
check('File List-groepen: beschikbare groepen bevatten leden en bestuur', in_array('leden', AVPVH_Roles::available_filelist_groups([]), true)
    && in_array('bestuur', AVPVH_Roles::available_filelist_groups([]), true));

// AVPVH_Roles::role_email(): the public entry point to the role addresses.
$GLOBALS['test_option'] = ['secretaris' => ['address' => 'secretaris@example.org', 'role' => 'secretaris']];
check('role_email: a role\'s own address, else the general contact address',
    AVPVH_Roles::role_email('secretaris') === 'secretaris@example.org' && AVPVH_Roles::role_email('penningmeester') === 'info@example.org'
    && AVPVH_Roles::role_email('penningmeester', false) === '');
$GLOBALS['test_option'] = false;

echo "Page permission tests: OK\n";
