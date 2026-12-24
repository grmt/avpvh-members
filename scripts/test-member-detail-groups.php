<?php
declare(strict_types=1);

/**
 * Renders Ledendetail (admin/member-detail.php, contact tab) through the real
 * AVPVH_Admin and saves its groups form: the Status choice is there, leden
 * and ex-leden are greyed out, and saving the groups leaves those two alone.
 * The member is made up; everything outside the page is a stand-in.
 *
 * Run:
 *   php scripts/test-member-detail-groups.php
 */

define('ABSPATH', __DIR__ . '/');
define('AVPVH_PLUGIN_DIR', dirname(__DIR__) . '/');

// --- WordPress stubs -------------------------------------------------------
final class Test_Redirect extends Exception {}
$GLOBALS['log'] = [];
function __($s, $d = '') { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_js($s) { return addslashes((string) $s); }
function esc_html__($s, $d = '') { return esc_html($s); }
function esc_attr__($s, $d = '') { return esc_html($s); }
function esc_html_e($s, $d = '') { echo esc_html($s); }
function esc_attr_e($s, $d = '') { echo esc_html($s); }
function absint($v) { return abs((int) $v); }
function wp_unslash($v) { return $v; }
function sanitize_key($k) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $k)); }
function sanitize_text_field($s) { return trim((string) $s); }
function add_query_arg($args, $url = '') { return $url . '?' . http_build_query((array) $args); }
function admin_url($p = '') { return 'https://example.test/wp-admin/' . $p; }
function _n($one, $many, $count, $domain = '') { return $count === 1 ? $one : $many; }
function number_format_i18n($number) { return (string) $number; }
function wp_kses($text, $allowed) { return $text; }
function get_option($name, $default = false) { return $GLOBALS['opts'][$name] ?? $default; }
function update_option($name, $value) { $GLOBALS['opts'][$name] = $value; return true; }
function rest_url($path) { return home_url('/wp-json/' . $path); }
function plugin_dir_url($file) { return home_url('/plugin/'); }
function avpvh_asset_version($file) { return 'fixture'; }
function wp_enqueue_script($handle, ...$args) { $GLOBALS['enqueued'][$handle] = $args; }
function wp_enqueue_style(...$args) {}
function home_url($p = '') { return 'https://example.test' . $p; }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=' . $action; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . $action . '">'; }
function check_admin_referer($action) { $GLOBALS['log'][] = "nonce $action"; return 1; }
function current_user_can($cap) { return $GLOBALS['wp_admin'] ?? true; }
function checked($v, $current = true) { echo ((bool) $v === (bool) $current) ? ' checked' : ''; }
function selected($a, $b) { echo ((string) $a === (string) $b) ? ' selected' : ''; }
function disabled($v) { echo $v ? ' disabled' : ''; }
function submit_button($text) { echo '<button type="submit">' . esc_html($text) . '</button>'; }
function current_time($f) { return '2026-11-24'; }
function wp_date($f, $t = null) { return '2026'; }
function wp_list_pluck($list, $field) { return array_map(fn($o) => is_object($o) ? $o->$field : $o[$field], (array) $list); }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_die($m) { throw new RuntimeException('wp_die: ' . $m); }
function wp_safe_redirect($url) { throw new Test_Redirect($url); }
function add_action(...$a) { /* Not needed in this test. */ }
function add_filter(...$a) { /* Not needed in this test. */ }
final class WP_Error {}

// --- Plugin stubs: anything not listed answers with an empty list. -----------
function avpvh_format_name($m) { return trim($m->first_name . ' ' . $m->last_name); }
function avpvh_initials_mismatch($m) { return ''; }
abstract class Test_Empty_Stub {
    public static function __callStatic($name, $args) { return []; }
}
final class AVPVH_DB extends Test_Empty_Stub {
    public static object $member;
    public static bool $without_addresses = false;
    public static function get_member($id) { return (int) $id === 7 ? self::$member : null; }
    public static function get_login_stats_for_email($email) { return (object) ['first_login' => null, 'last_login' => null]; }
    public static bool $identity_incorrect = false;
    public static function get_member_identities($id) { return [(object) ['id' => 11, 'provider' => 'email', 'email' => 'fixture@example.invalid', 'verified_at' => '2026-01-01', 'is_primary' => 0,
        'is_incorrect' => (int) self::$identity_incorrect, 'incorrect_reason' => self::$identity_incorrect ? 'Mail kwam terug' : '']]; }
    public static bool $identity_deletable = true;
    public static function can_pick_for_mail($identity, $by_admin = false) { return $by_admin && empty($identity->is_incorrect); }
    public static function can_delete_identity($identities, $id) { return self::$identity_deletable; }
    public static function get_name_aliases($id) { return [(object) ['id' => 12, 'first_name' => 'Fictief', 'last_name' => 'Alias', 'conflicts' => [], 'alias_type' => 'historical', 'valid_from' => null, 'valid_until' => null, 'source' => 'Fixture', 'note' => 'Fixture']]; }
    public static function get_addresses($id) {
        if (self::$without_addresses) { return []; }
        return [
            (object) ['id' => 13, 'street' => 'Fictieve Straat', 'house_number' => '1', 'house_number_addition' => '', 'postal_code' => '1234 AB', 'city' => 'Teststad', 'country' => 'Nederland', 'valid_from' => '2026-01-01', 'valid_until' => null, 'member_entered' => 1],
            (object) ['id' => 16, 'street' => 'Oude Proefweg', 'house_number' => '9', 'house_number_addition' => '', 'postal_code' => '9999 ZZ', 'city' => 'Vroegerstad', 'country' => 'Nederland', 'valid_from' => '2009-01-01', 'valid_until' => '2010-07-13', 'member_entered' => 0,
                'is_incorrect' => 1, 'incorrect_reason' => 'Onleesbaar "bronveld"'],
        ];
    }
    public static function get_all_flags() { return [(object) ['id' => 14, 'slug' => 'nieuwsbrief', 'label' => 'Fictief "kenmerk"', 'affects_fees' => 0, 'sets_inactive' => 0]]; }
    public static function suggest_membership_years($id) { return null; }
}
final class AVPVH_Roles extends Test_Empty_Stub {
    const STATUS_GROUPS = ['active' => 'leden', 'inactive' => 'ex-leden', 'visitor' => null];
    const OFFICER_ROLES = ['voorzitter', 'secretaris', 'penningmeester'];
    const IT_ROLE = 'it_beheerder';
    const PAGE_PERMISSION_ROLES = ['bestuur', 'voorzitter', 'secretaris', 'penningmeester', self::IT_ROLE];
    public static function get_role_label($role) { return ucfirst((string) $role); }
    public static function role_email($slug, $fallback = true) { return AVPVH_Role_Emails::email((string) $slug, (bool) $fallback); }
    public static function can_manage_members() { return true; }
    public static function can_view_roles_page() { return true; }
    public static function can_manage_roles() { return true; }
    public static function can_appoint_officers() { return true; }
    public static function can_step_down($role, $id) { return true; }
    public static function get_role_labels() { return ['voorzitter' => 'Voorzitter', 'secretaris' => 'Secretaris', 'penningmeester' => 'Penningmeester']; }
    public static function get_role_holders($role, $delegated = true) { return [AVPVH_DB::$member]; }
    public static function get_active_delegations() { return [(object) ['id' => 15, 'role' => 'secretaris', 'delegated_to_member_id' => 7, 'delegated_by_member_id' => 0, 'ends_at' => null, 'created_at' => '2026-01-01']]; }
    public static function can_merge_members() { return true; }
    public static bool $history = true;
    public static function can_view_address_history() { return self::$history; }
    public static function address_is_old($a, $today) { return !empty($a->valid_until) && (string) $a->valid_until < $today; }
    public static function visible_addresses($addresses, $today) { return $addresses; }
    public static function get_status_labels() { return ['active' => 'Lid', 'inactive' => 'Ex-lid', 'visitor' => 'Bezoeker']; }
    public static function get_status_label($s) { return self::get_status_labels()[$s] ?? $s; }
}
final class AVPVH_Directory extends Test_Empty_Stub {
    public static array $groups = ['leden', 'boek', 'rsp-leden'];
    public static function list_groups() { return ['leden', 'ex-leden', 'boek', 'bloggers', 'rsp-leden']; }
    public static function get_user_groups($uid) { return self::$groups; }
    public static function only_pvh_groups(array $g) { return array_values(array_filter($g, fn($x) => !str_starts_with($x, 'rsp-'))); }
    public static function add_to_group($uid, $g) { $GLOBALS['log'][] = "add $g"; return true; }
    public static function remove_from_group($uid, $g) { $GLOBALS['log'][] = "remove $g"; return true; }
    public static function forget_groups($uid) { $GLOBALS['log'][] = 'forget'; }
}
$wpdb = new class { public function get_var($query) { return 1; } };
final class AVPVH_Directory_Cache { public static function table() { return 'fixture_directory'; } }
final class AVPVH_Member_Merge extends Test_Empty_Stub {
    public static function field_display($m, $f) { return ''; }
}
final class AVPVH_Address_Cleanup extends Test_Empty_Stub { public static function outdated_badge($address, $status) { return ''; } }
final class AVPVH_Address_Normalizer extends Test_Empty_Stub { public static function format_house_number($number, $addition) { return trim($number . ' ' . $addition); } }
final class AVPVH_Fees_Admin extends Test_Empty_Stub {}
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-profile-sections.php';

require_once AVPVH_PLUGIN_DIR . 'includes/class-member-status.php';
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url, $protocols = null) { return filter_var($url, FILTER_SANITIZE_URL); }
}
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false; }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return $value; }
}
require_once AVPVH_PLUGIN_DIR . 'includes/class-site-settings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-role-emails.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-admin.php';

AVPVH_DB::$member = (object) [
    'id' => '7', 'first_name' => 'Alfa', 'suffix' => '', 'last_name' => 'Voorbeeld', 'status' => 'active',
    'lldap_user_id' => 'alfa.voorbeeld', 'email' => 'alfa@example.test', 'passport_name' => '', 'initials' => '',
    'phone' => '', 'mobile' => '', 'birth_date' => null, 'birth_year' => null, 'birth_place' => 'Geboortedorp', 'death_date' => null, 'is_student' => 0,
    'joined_year' => null, 'left_year' => null, 'archive_access' => 0,
];

function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { exit(1); }
}

// --- Ledendetail ------------------------------------------------------------
$_GET = ['page' => 'avpvh-member-detail', 'id' => '7', 'status_saved' => '1'];
$admin = new AVPVH_Admin();
ob_start();
$admin->render_member_detail();
$html = (string) ob_get_clean();
preg_match_all('~<label[^>]*>\s*<input type="checkbox" name="groups\[\]" value="([a-z-]+)"([^>]*)>~', $html, $boxes, PREG_SET_ORDER);
check('Ledendetail: birthplace shown', str_contains($html, 'Geboorteplaats') && str_contains($html, 'Geboortedorp'));
check('Ledendetail: with Oude adressen the whole history', str_contains($html, 'Adreshistorie') && str_contains($html, 'Oude Proefweg'));
check('Ledendetail: quality marker and escaped reason for historical address', str_contains($html, 'form="avpvh-address-edit-16"  checked')
    && str_contains($html, 'value="Onleesbaar &quot;bronveld&quot;"') && str_contains($html, 'Niet gemarkeerd betekent niet'));
$document = new DOMDocument();
@$document->loadHTML($html);
$xpath = new DOMXPath($document);
foreach ([13,16] as $address_id) {
    $form = 'avpvh-address-edit-' . $address_id;
    check('Ledendetail: all row controls belong to their own form ' . $address_id,
        $xpath->query("//input[@form='$form']")->length === 4
        && $xpath->query("//form[@id='$form']//input[@name='id' and @value='$address_id']")->length === 1
        && $xpath->query("//form[@id='$form']//input[@name='address_quality_present']")->length === 1);
}

AVPVH_DB::$without_addresses = true;
$empty_addresses = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
AVPVH_DB::$without_addresses = false;
$empty_document = new DOMDocument();
@$empty_document->loadHTML($empty_addresses);
$empty_xpath = new DOMXPath($empty_document);
$address_table = "//table[thead/tr/th[normalize-space(.)='Adreskwaliteit']]";
check('Ledendetail: no addresses shows one message spanning all nine columns',
    $empty_xpath->query($address_table . '/thead/tr/th')->length === 9
    && $empty_xpath->query($address_table . "/tbody/tr/td[@colspan='9' and normalize-space(.)='Geen adressen.']")->length === 1
    && $empty_xpath->query($address_table . '/tbody/tr/td')->length === 1);
check('Ledendetail: no addresses offers no edit, confirm or delete actions',
    $empty_xpath->query($address_table . '//form | ' . $address_table . '//input')->length === 0);
$_GET['section'] = 'addresses';
$history_html = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
check('Ledendetail: address question link opens history immediately', str_contains($history_html, 'id="avpvh-address-history" open')
    && str_contains($history_html, 'page=avpvh-address-review&amp;member_id=7#persoon-7'));
unset($_GET['section']);
check('Ledendetail: the board picks where club mail and the newsletter go', str_contains($html, 'value="avpvh_save_mail_choice"')
    && str_contains($html, 'name="mail_newsletter"') && str_contains($html, '<option value="11"'));
check('Ledendetail: an address can be marked as wrong', str_contains($html, 'Markeer als onjuist') && str_contains($html, 'value="avpvh_mark_identity_incorrect"'));
AVPVH_DB::$identity_incorrect = true;
$_GET['identity_marked_incorrect'] = '1';
$incorrect_html = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
AVPVH_DB::$identity_incorrect = false;
unset($_GET['identity_marked_incorrect']);
foreach (['identity_marked_correct' => 'Markering onjuist weggehaald.', 'identity_error' => 'Markeren is niet gelukt.',
    'mail_choice_saved' => 'Keuze voor de mail opgeslagen.', 'mail_choice' => 'Dat adres kan niet gekozen worden.'] as $param => $notice) {
    $value = ['identity_error' => 'not_marked', 'mail_choice' => 'mail_choice'][$param] ?? '1';
    $param = $param === 'mail_choice' ? 'identity_error' : $param;
    $_GET[$param] = $value;
    $notice_html = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
    unset($_GET[$param]);
    check('Ledendetail: notice ' . $notice, str_contains($notice_html, $notice));
}
check('Ledendetail: a wrong address is struck through, cannot be made primary, and the mark can go',
    str_contains($incorrect_html, 'fixture@example.invalid</del>') && str_contains($incorrect_html, 'Onjuist: Mail kwam terug')
    && str_contains($incorrect_html, 'Toch juist') && !str_contains($incorrect_html, 'value="avpvh_primary_identity"')
    && str_contains($incorrect_html, 'Adres gemarkeerd als onjuist'));
AVPVH_DB::$identity_deletable = false;
$_GET['identity_error'] = 'laatste';
$alias_html = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
AVPVH_DB::$identity_deletable = true;
unset($_GET['identity_error']);
check('Ledendetail: an address with aliases shows why it cannot go, and no delete form',
    str_contains($alias_html, 'Dit adres kan niet weg: verwijder eerst de aliassen eronder.')
    && str_contains($alias_html, 'title="Verwijder eerst de aliassen van dit adres."')
    && !str_contains($alias_html, 'value="avpvh_delete_identity"'));

$box = [];
foreach ($boxes as [, $group, $attrs]) {
    $box[$group] = trim($attrs);
}
check('status row: the choice, current status selected', str_contains($html, 'name="action" value="avpvh_set_status"') && str_contains($html, 'value="active"  selected>Lid'));
check('status notice shown after saving', str_contains($html, 'Status opgeslagen.'));
check('groups: hint that leden and ex-leden follow the status', str_contains($html, 'De groepen leden en ex-leden volgen de status hierboven.'));
check('groups: only PvH groups, in order', array_keys($box) === ['leden', 'ex-leden', 'boek', 'bloggers']);
check('groups: leden ticked and greyed out, ex-leden greyed out', $box['leden'] === 'checked disabled' && $box['ex-leden'] === 'disabled');
check('groups: boek and bloggers can be changed', $box['boek'] === 'checked' && $box['bloggers'] === '');

check('contact actions use data attributes without inline confirmation', substr_count($html, 'data-avpvh-confirm=') >= 4 && !str_contains($html, 'onsubmit='));
$GLOBALS['wp_admin'] = false;
$readonly = (static function (): string { ob_start(); include AVPVH_PLUGIN_DIR . 'admin/member-detail.php'; return (string) ob_get_clean(); })();
check('officer group controls are disabled and have no save button', str_contains($readonly, '<fieldset  disabled>') && !str_contains($readonly, 'Groepen opslaan') && str_contains($readonly, 'Alleen een beheerder kan toegangsrechten wijzigen.'));
$GLOBALS['wp_admin'] = true;
$_GET = ['page' => 'avpvh-settings'];
$_POST = [];
$admin->enqueue_admin_assets();
check('admin pages enqueue the shared behavior script', isset($GLOBALS['enqueued']['avpvh-ui-actions']) && str_ends_with($GLOBALS['enqueued']['avpvh-ui-actions'][0], '/assets/ui-actions.js'));
ob_start(); $admin->render_settings(); $settings = (string) ob_get_clean();
check('flag removal confirms through an escaped data attribute', str_contains($settings, 'data-avpvh-confirm=') && str_contains($settings, '&quot;kenmerk') && !str_contains($settings, 'onsubmit='));
$_GET['role_emails_ok'] = '1';
ob_start(); $admin->render_roles(); $roles = (string) ob_get_clean();
unset($_GET['role_emails_ok']);
check('settings: site rows with site-derived defaults as placeholder', str_contains($settings, 'name="avpvh_authelia_url"') && str_contains($settings, 'name="avpvh_privacy_url"') && str_contains($settings, 'name="avpvh_mail_from_name"'));
check('roles: function addresses for administrators, one row per function plus a new one', str_contains($roles, 'Functieadressen') && str_contains($roles, 'name="rows[secretaris][address]"')
    && str_contains($roles, 'name="new_slug"') && str_contains($roles, 'value="administrators"') && str_contains($roles, 'avpvh_save_role_emails'));
check('role and delegation actions use shared confirmations', substr_count($roles, 'data-avpvh-confirm=') >= 3 && !str_contains($roles, 'onclick='));

// --- Saving the groups form ----------------------------------------------------
$_POST = ['member_id' => '7', 'groups' => ['ex-leden', 'bloggers']];
$GLOBALS['log'] = [];
try {
    $admin->handle_save_groups();
    $redirect = '';
} catch (Test_Redirect $r) {
    $redirect = $r->getMessage();
}
check('save: bloggers added, boek removed, leden and ex-leden untouched',
    $GLOBALS['log'] === ['nonce avpvh_save_groups', 'add bloggers', 'remove boek', 'forget']);
check('save: back to Ledendetail with a notice', str_contains($redirect, 'page=avpvh-member-detail') && str_contains($redirect, 'id=7') && str_contains($redirect, 'groups_saved=1'));

// --- Function addresses and site settings: administrators only ------------------
check('roles: saved notice for function addresses', str_contains($roles, 'Functieadressen opgeslagen.'));
$_GET = [];
$_POST = ['rows' => ['secretaris' => ['address' => 'secretaris@example.org', 'role' => 'secretaris']]];
$GLOBALS['log'] = [];
try { $admin->handle_save_role_emails(); $redirect = ''; } catch (Test_Redirect $r) { $redirect = $r->getMessage(); }
check('function addresses: an administrator saves them', $GLOBALS['log'] === ['nonce avpvh_save_role_emails'] && str_contains($redirect, 'role_emails_ok=1')
    && ($GLOBALS['opts'][AVPVH_Role_Emails::OPTION]['secretaris'] ?? null) === ['address' => 'secretaris@example.org', 'role' => 'secretaris']);
$GLOBALS['wp_admin'] = false;
$_POST = ['rows' => ['secretaris' => ['address' => 'ander@example.org', 'role' => '']]];
try { $admin->handle_save_role_emails(); $denied = ''; } catch (RuntimeException $e) { $denied = $e->getMessage(); }
check('function addresses: refused for others', str_starts_with($denied, 'wp_die:') && $GLOBALS['opts'][AVPVH_Role_Emails::OPTION]['secretaris']['address'] === 'secretaris@example.org');
$GLOBALS['wp_admin'] = true;
$_POST = ['avpvh_authelia_url' => 'https://auth.example.org/', 'avpvh_privacy_url' => '', 'avpvh_mail_from_name' => 'Voorbeeld'];
try { $admin->handle_save_settings(); } catch (Test_Redirect $r) { }
check('settings: the site settings are saved with the form', ($GLOBALS['opts']['avpvh_authelia_url'] ?? '') === 'https://auth.example.org'
    && ($GLOBALS['opts']['avpvh_mail_from_name'] ?? '') === 'Voorbeeld' && ($GLOBALS['opts']['avpvh_privacy_url'] ?? null) === '');

echo "Member detail groups tests: OK\n";
