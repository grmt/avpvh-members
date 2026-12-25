<?php
declare(strict_types=1);

/**
 * Renders [avpvh_member_profile] for a set of viewers and targets against
 * made-up members, and checks which parts each one sees. All names and
 * addresses below are fictional.
 *
 * AVPVH_PROFILE_TEST_DUMP=<file> writes every rendered page, to compare two
 * versions of the class (AVPVH_PROFILE_TEST_CLASS=<copy>) exactly.
 *
 * Run:
 *   php scripts/test-profile-form-render.php
 */

define('ABSPATH', __DIR__ . '/');

// --- WordPress stubs -------------------------------------------------------
$GLOBALS['logged_in'] = true;
$GLOBALS['current_user_id'] = 101;
$GLOBALS['can_manage'] = false;
class WP_User {
    public function __construct(public int $ID, public string $user_email, public array $roles = ['subscriber']) {}
}
function __($s, $d = '') { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_js($s) { return addslashes((string) $s); }
function esc_html__($s, $d = '') { return esc_html($s); }
function esc_attr__($s, $d = '') { return esc_html($s); }
function esc_html_e($s, $d = '') { echo esc_html($s); }
function esc_attr_e($s, $d = '') { echo esc_html($s); }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function get_current_user_id() { return $GLOBALS['current_user_id']; }
function wp_get_current_user() { return $GLOBALS['users'][$GLOBALS['current_user_id']] ?? new WP_User(0, ''); }
function get_userdata($id) { return $GLOBALS['users'][$id] ?? false; }
function get_user_meta($id, $key, $single) { return $GLOBALS['user_meta'][$id][$key] ?? ''; }
function absint($v) { return abs((int) $v); }
function wp_unslash($v) { return $v; }
function sanitize_key($k) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $k)); }
function add_query_arg($args, $value = null, $url = null) {
    if (!is_array($args)) { $args = [$args => $value]; $url = $url ?? 'https://example.test/member-profile/'; } else { $url = $value; }
    return $url . '?' . http_build_query($args);
}
function remove_query_arg($keys, $url) { return $url; }
function wp_get_referer() { return false; }
function admin_url($p = '') { return 'https://example.test/wp-admin/' . $p; }
function home_url($p = '') { return 'https://example.test' . $p; }
function wp_list_pluck($list, $field) { return array_map(fn($o) => $o->$field, $list); }
function current_time($f) { return '2026-11-19'; }
function is_wp_error($v) { return false; }
function wp_nonce_field($action = -1, $name = '_wpnonce') { echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">'; }
function checked($v, $current = true) { echo ((string) (bool) $v === (string) (bool) $current) ? ' checked' : ''; }
function selected($a, $b) { echo ((string) $a === (string) $b) ? ' selected' : ''; }
function determine_locale() { return 'nl_NL'; }
function get_page_by_path($p) { return null; }
function get_permalink($p) { return ''; }
function mysql2date($f, $d) { return date($f, strtotime($d)); }
function wp_json_encode($v) { return json_encode($v); }
function add_action(...$a) { /* Not needed in this test. */ }
function add_shortcode(...$a) { /* Not needed in this test. */ }

// --- Plugin stubs -----------------------------------------------------------
function avpvh_format_name($m) { return trim($m->first_name . ' ' . ($m->suffix ?? '') . ' ' . $m->last_name); }
function avpvh_initials_mismatch($m) { return $m->id === 1 ? 'A.B.' : ''; }

function member(int $id, string $first, string $last, array $extra = []): object {
    return (object) array_merge([
        'id' => $id, 'first_name' => $first, 'suffix' => '', 'last_name' => $last, 'status' => 'active',
        'wp_user_id' => null, 'user_id' => '', 'email' => '', 'passport_name' => '', 'initials' => '',
        'birth_date' => null, 'birth_year' => null, 'is_student' => 0, 'diet' => '', 'phone' => '', 'mobile' => '',
        'emergency_member_id' => null, 'emergency_contact' => '', 'emergency_relation' => '', 'emergency_phone' => '',
        'emergency_address' => '', 'directory_consent' => 'granted', 'share_email' => 1, 'share_phone' => 0, 'share_address' => 1,
    ], $extra);
}

class AVPVH_DB {
    public static array $members = [];
    public static function get_member($id) { return self::$members[$id] ?? null; }
    public static function get_member_by_wp_user($uid) {
        foreach (self::$members as $m) { if ((int) $m->wp_user_id === $uid) { return $m; } }
        return null;
    }
    public static function get_manageable_members($id) {
        return in_array($id, [1, 2, 3], true) ? [self::$members[1], self::$members[2], self::$members[3]] : [self::$members[$id]];
    }
    public static function has_same_address($a, $b) { return in_array($a, [1, 2], true) && in_array($b, [1, 2], true); }
    public static function get_extended_household($id) { return in_array($id, [1, 2, 3], true) ? [self::$members[2], self::$members[4]] : []; }
    public static function get_addresses($id) {
        return $id === 1 ? [
            (object) ['street' => 'Oude Straat', 'house_number' => '1', 'house_number_addition' => '', 'postal_code' => '1000 AA', 'city' => 'Voorbeeld', 'country' => 'Nederland', 'valid_from' => '2001-01-01', 'valid_until' => '2010-01-01'],
            (object) ['street' => 'Fictieve Laan', 'house_number' => '12', 'house_number_addition' => 'B', 'postal_code' => '1234 AB', 'city' => 'Teststad', 'country' => 'Nederland', 'valid_from' => '2010-01-02', 'valid_until' => null,
                'is_incorrect' => !empty($GLOBALS['test_address_incorrect']), 'incorrect_reason' => '<b>Onleesbare bron</b>'],
        ] : [];
    }
    public static function get_member_identities($id) {
        $n = $id === 5 ? 3 : ($id === 1 ? 2 : 0);
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = (object) ['id' => $id * 10 + $i, 'email' => "lid$id-$i@example.test", 'provider' => $i === 1 ? 'google' : 'email', 'google_subject' => $i === 3 ? 'opaque-fixture' : null, 'verified_at' => $i === 2 ? null : '2026-01-01', 'is_primary' => $i === 1 ? 1 : 0];
        }
        if ($id === 5 && !empty($GLOBALS['test_newsletter_pick'])) {
            $out[2]->use_for_newsletter = 1;
        }
        if ($id === 5 && !empty($GLOBALS['test_identity_incorrect'])) {
            $out[2]->is_incorrect = 1;
            $out[2]->incorrect_reason = '<b>bounce</b>';
        }
        if ($id === 1) {
            $out[] = (object) ['id' => 14, 'email' => 'alias@example.test', 'alias_of' => 11, 'parent_email' => $out[0]->email, 'verified_at' => '2026-01-01', 'is_primary' => 0];
        }
        return $out;
    }
    public static function can_pick_for_mail($i, $by_admin = false) {
        return empty($i->alias_of) && empty($i->is_incorrect) && ($by_admin || !empty($i->verified_at) || !empty($i->is_primary));
    }
    public static function can_delete_identity($ids, $id) { return count($ids) > 1 && $id % 10 !== 1; }
    public static function get_relationships($id) {
        return $id === 1 ? [(object) ['id' => 7, 'other_member' => self::$members[3], 'label' => 'ouder van', 'valid_from' => null, 'valid_until' => null, 'my_payment_opt_out' => $GLOBALS['test_payment_opt_out'] ?? 0]] : [];
    }
    public static function payment_opt_out_kind($member, $rel) { return (int) $member->id === 1 && (int) $rel->id === 7 ? ($GLOBALS['test_payment_kind'] ?? 'parent') : ''; }
    public static function get_relationship_labels() { return [(object) ['id' => 1, 'label' => 'ouder van']]; }
    public static function get_members() { return array_values(self::$members); }
    public static function get_activities() { return [(object) ['id' => 9, 'type_name' => 'Kamp', 'name' => 'Zomerkamp', 'year' => 2026]]; }
    public static function member_has_flag($id, $flag) { return $id === 1; }
    public static function get_member_audit_log($id, $limit) {
        return $id === 1 ? [(object) ['changed_at' => '2026-11-01 10:00:00', 'field_name' => 'phone', 'user_login' => null, 'old_value' => null, 'new_value' => '0100000000']] : [];
    }
    public static function get_members_with_address($own_id, $all) { return [self::$members[1], self::$members[2], self::$members[3]]; }
}
class AVPVH_Roles {
    public static function can_manage_members() { return $GLOBALS['can_manage']; }
    public static function describe_member_roles($id) { return $id === 1 ? ['penningmeester'] : []; }
    public static function member_is_blogger($id) { return $id === 1; }
    public static function get_role_label($role) { return ucfirst($role); }
}
class AVPVH_Directory {
    public static function get_user_groups($uid) { return ['users', 'pvh-boek']; }
    public static function only_pvh_groups($groups) { return array_values(array_filter($groups, fn($g) => str_starts_with($g, 'pvh-'))); }
}
class AVPVH_Member_Merge {
    public static function real_email(string $e) { return str_ends_with($e, '@avpvh.local') ? '' : $e; }
}
class AVPVH_OAuth {
    public static function configured_providers() { return ['google' => ['label' => 'Google']]; }
    public static function add_identity_url($key, $id, $row) { return "https://example.test/oauth/$key/$id/$row"; }
}
class AVPVH_I18n {
    public static function get_supported_locales() { return ['nl_NL' => 'Nederlands', 'en_GB' => 'English']; }
}

defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
}
require_once dirname(__DIR__) . '/includes/class-email-identity.php';
require_once dirname(__DIR__) . '/tests/fixtures/access-session.php';
require_once getenv('AVPVH_PROFILE_TEST_CLASS') ?: dirname(__DIR__) . '/includes/class-member-profile-form.php';
if (!getenv('AVPVH_PROFILE_TEST_CLASS')) {
    require_once dirname(__DIR__) . '/includes/class-member-profile-page.php';
    require_once dirname(__DIR__) . '/includes/class-member-profile-sections.php';
}

AVPVH_DB::$members = [
    1 => member(1, 'Alfa', 'Voorbeeld', ['wp_user_id' => 101, 'user_id' => 'alfa', 'email' => 'alfa@example.test', 'emergency_member_id' => 3, 'birth_year' => 1980, 'birth_place' => 'Fictiefdorp', 'is_student' => 1]),
    2 => member(2, 'Bram', 'Voorbeeld', ['suffix' => 'van', 'wp_user_id' => 102]),
    3 => member(3, 'Cor', 'Voorbeeld', ['birth_date' => '1950-02-03', 'email' => 'cor@avpvh.local', 'emergency_member_id' => 2, 'directory_consent' => 'declined']),
    4 => member(4, 'Dina', 'Elders', ['wp_user_id' => 104]),
    5 => member(5, 'Eva', 'Bezoeker', ['status' => 'visitor', 'wp_user_id' => 105]),
];
$GLOBALS['users'] = [
    101 => new WP_User(101, 'lid1-1@example.test'),
    102 => new WP_User(102, 'bram@example.test', ['editor']),
    105 => new WP_User(105, 'lid5-1@example.test', []),
    900 => new WP_User(900, 'beheer@example.test', ['administrator']),
];
$GLOBALS['user_meta'] = [101 => ['avpvh_member_role' => 'penningmeester', 'locale' => 'en_GB']];

function render(array $as, array $get = []): string {
    $GLOBALS['logged_in'] = $as['logged_in'] ?? true;
    $GLOBALS['current_user_id'] = $as['user'] ?? 101;
    $GLOBALS['can_manage'] = $as['admin'] ?? false;
    $_GET = $get;
    $html = (new AVPVH_Member_Profile_Form())->render_shortcode();
    if (getenv('AVPVH_PROFILE_TEST_DUMP')) {
        file_put_contents(getenv('AVPVH_PROFILE_TEST_DUMP'), json_encode([$as, $get]) . "\n" . $html . "\n=====\n", FILE_APPEND);
    }
    return $html;
}
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { exit(1); }
}
$has = static fn(string $html, string ...$needles): bool => array_reduce($needles, fn($c, $n) => $c && str_contains($html, $n), true);
$lacks = static fn(string $html, string ...$needles): bool => array_reduce($needles, fn($c, $n) => $c && !str_contains($html, $n), true);

$h = render(['logged_in' => false]);
check('logged out: asked to log in', $has($h, 'Log in om je profiel te bewerken.'));

$h = render(['user' => 500]);
check('no member for this account: not found', $has($h, 'Ledenprofiel niet gevonden.'));

$h = render(['user' => 900, 'admin' => true], ['member_id' => '77']);
check('admin, unknown member: not found', $has($h, 'Ledenprofiel niet gevonden.'));

$h = render([]);
check('alias under verified address leaves a third slot', $has($h, 'alias van lid1-1@example.test', 'name="alias_of" value="11"', 'avpvh-new-identity-email')
    && $lacks($h, 'name="alias_of" value="14"', 'name="alias_of" value="12"'));
check('own profile: link a verified address only, even when its historical provider was Google',
    $has($h, 'Google koppelen', '/oauth/google/1/11') && $lacks($h, '/oauth/google/1/12'));
check('own profile: summary card with badges, groups, roles, household', $has($h, 'avpvh-summary-card', 'Penningmeester', 'Actief lid', 'pvh-boek', 'Rollen:', 'Huisgenoten:', 'Familie (elders wonend):', 'Ook verbonden'));
check('own profile: current address, not the old one', $has($h, 'Fictieve Laan') && $lacks($h, 'Oude Straat'));
check('own profile: self-service identities, consent, newsletter, blogging, audit', $has($h, 'Inlog-e-mailadressen', 'Zichtbaarheid in ledenlijst', 'Nieuwsbrief', 'Bloggen', 'Wijzigingsgeschiedenis'));
check('own profile: no admin-only fields or notes', $lacks($h, 'name="birth_date"', 'Beheerder bewerkt', 'avpvh-admin-emails', 'Je bewerkt het profiel van'));
check('own profile: an unverified address gets a Bevestigen button that resends its link',
    $has($h, 'name="email" value="lid1-2@example.test"', '>Bevestigen</button>') && $lacks($h, 'name="email" value="lid1-1@example.test"', 'Vraag om bevestiging'));
check('own profile: the primary address explains why it cannot be removed', $has($h, 'Het primaire adres kan niet worden verwijderd.'));
check('own profile: initials warning, emergency member chosen, locale from user meta', $has($h, 'A.B.', 'value="3"  selected', 'value="en_GB"  selected'));
check('own profile: no membership request for an active member', $lacks($h, 'Lidmaatschap aanvragen'));
check('own profile: own birth year and birthplace, read-only', $has($h, 'Geboortedatum en -plaats', '1980, Fictiefdorp') && $lacks($h, 'name="birth_place"'));
check('own profile: from 26, a year can be removed, the birthplace too', $has($h, 'name="birth_keep"', 'value="none"', 'name="birth_place_remove"') && $lacks($h, 'de hele datum', 'Tot je 26e'));
$alfa = AVPVH_DB::$members[1];
AVPVH_DB::$members[1] = member(1, 'Alfa', 'Voorbeeld', ['wp_user_id' => 101, 'user_id' => 'alfa', 'email' => 'alfa@example.test', 'birth_date' => '1980-05-06']);
$h = render([]);
check('own profile: a full date offers the whole date, the year or nothing; no birthplace to remove', $has($h, '1980-05-06', 'de hele datum', 'alleen het jaar') && $lacks($h, 'name="birth_place_remove"'));
AVPVH_DB::$members[1] = member(1, 'Alfa', 'Voorbeeld', ['wp_user_id' => 101, 'user_id' => 'alfa', 'email' => 'alfa@example.test', 'birth_date' => '2001-12-01']);
$h = render([]);
check('own profile: under 26 the date stays, with the reason', $has($h, '2001-12-01', 'Tot je 26e') && $lacks($h, 'name="birth_keep"', 'name="birth_place_remove"'));
AVPVH_DB::$members[1] = member(1, 'Alfa', 'Voorbeeld', ['wp_user_id' => 101, 'user_id' => 'alfa', 'email' => 'alfa@example.test', 'birth_place' => 'Fictiefdorp']);
$h = render([]);
check('own profile: only a birthplace can be removed', $has($h, 'Fictiefdorp', 'name="birth_place_remove"') && $lacks($h, 'name="birth_keep"', 'Tot je 26e'));
AVPVH_DB::$members[1] = $alfa;
$h = render([]);
$GLOBALS['test_address_incorrect'] = true;
$h = render([]);
check('own profile: known wrong address warning, source shown and reason escaped', $has($h,
    'Dit adres is als onjuist gemarkeerd.', 'value="Fictieve Laan"', '&lt;b&gt;Onleesbare bron&lt;/b&gt;'));
unset($GLOBALS['test_address_incorrect']);

$h = render([], ['identity_error' => 'limit', 'consent_saved' => '1']);
check('own profile: notices', $has($h, 'maximaal drie', 'Je voorkeuren zijn opgeslagen.'));

$h = render([], ['member_id' => '2']);
check('household edit: note, request button, consent, no blogging', $has($h, 'Je bewerkt het profiel van', 'Vraag Bram om een e-mailadres', 'Zichtbaarheid in ledenlijst') && $lacks($h, 'Bloggen'));

$h = render([], ['member_id' => '3']);
check('family elsewhere: editable', $has($h, 'Je bewerkt het profiel van', 'id="avpvh-profile-form"'));
check('family elsewhere: no birth date or birthplace', $lacks($h, '1950-02-03', 'Geboortedatum en -plaats'));

$h = render([], ['member_id' => '4']);
check('extended family: request-only page', $has($h, 'Je kunt hier een verzoek sturen aan', 'Inlog-e-mailadres verifiëren') && $lacks($h, 'avpvh-profile-form"', 'avpvh-summary-card'));

$h = render([], ['member_id' => '5']);
check('unrelated member: own profile instead', $has($h, 'Alfa') && $lacks($h, 'Je bewerkt het profiel van'));

$h = render(['user' => 900, 'admin' => true], ['member_id' => '3']);
check('admin edit: note, member e-mail "geen", birth date, admin e-mail block, relationship form', $has($h, 'Beheerder bewerkt', 'E-mail lid:', 'geen', 'name="birth_date"', 'value="1950-02-03"', 'avpvh-admin-emails', 'Relatie toevoegen'));
check('admin edit: no self-service sections', $lacks($h, 'Zichtbaarheid in ledenlijst', 'Nieuwsbrief', 'Bloggen', 'Lidmaatschap aanvragen'));

$h = render(['user' => 900, 'admin' => true], ['member_id' => '1']);
check('admin cannot link someone else’s Google account', $lacks($h, '/oauth/google/', 'avpvh_unlink_oauth'));
check('admin edit: ask for confirmation of an unverified address only',
    $has($h, 'avpvh_request_email_confirmation', 'name="identity_id" value="12"', 'Vraag om bevestiging') && $lacks($h, '>Bevestigen</button>'));
$h2 = render(['user' => 900, 'admin' => true], ['member_id' => '1', 'identity_confirmation_requested' => '1']);
check('admin edit: notice after asking for confirmation', $has($h2, 'Bevestigingslink verstuurd naar dat adres.'));
$h3 = render(['user' => 900, 'admin' => true], ['member_id' => '1', 'identity_confirmed' => '1']);
check('notice after confirming an address', $has($h3, 'E-mailadres bevestigd.'));
check('admin edit: birth year when no date', $has($h, 'value="1980"', 'alfa@example.test'));
check('admin edit: birthplace field', $has($h, 'name="birth_place"', 'value="Fictiefdorp"') && $lacks($h, 'Geboortedatum en -plaats'));

// Which address gets club mail and which the newsletter.
$GLOBALS['test_newsletter_pick'] = true;
$h = render(['user' => 105]);
$select = static function (string $html, string $purpose): string {
    preg_match('~<select[^>]*name="mail_' . $purpose . '"[^>]*>(.*?)</select>~s', $html, $m);
    return $m[1] ?? '';
};
check('own profile: a mail choice per kind, primary by default, confirmed addresses only',
    $has($h, 'avpvh_save_mail_choice', 'Waar gaat de mail heen?', 'Primair adres (lid5-1@example.test)')
    && str_contains($select($h, 'club'), 'value="53" >lid5-3') && !str_contains($select($h, 'club'), 'value="52"')
    && !str_contains($select($h, 'club'), 'value="51"'));
check('own profile: the current pick is selected', str_contains($select($h, 'newsletter'), 'value="53"  selected') && !str_contains($select($h, 'club'), 'selected'));
$h = render(['user' => 900, 'admin' => true], ['member_id' => '5']);
check('admin edit: unconfirmed addresses can be picked too, marked as such',
    str_contains($select($h, 'club'), 'lid5-2@example.test (onbevestigd)') && $has($h, 'Kies per soort mail een adres van het lid.'));
unset($GLOBALS['test_newsletter_pick']);
check('nothing to pick: no mail choice', $lacks(render(['user' => 900, 'admin' => true], ['member_id' => '3']), 'avpvh_save_mail_choice'));
check('notice after saving the mail choice', $has(render(['user' => 105], ['mail_choice_saved' => '1']), 'Keuze voor de mail opgeslagen.')
    && $has(render(['user' => 105], ['identity_error' => 'mail_choice']), 'Dat adres kan niet gekozen worden.'));

// An address the board marked as wrong.
$make_primary = static fn(string $html, int $id): bool => (bool) preg_match('~value="avpvh_make_primary_identity">\s*<input[^>]*>\s*<input type="hidden" name="identity_id" value="' . $id . '"~', $html);
$h = render(['user' => 900, 'admin' => true], ['member_id' => '5']);
check('admin edit: every own address can be marked as wrong', substr_count($h, 'Markeer als onjuist') === 3 && $has($h, 'avpvh_mark_identity_incorrect', 'name="incorrect" value="1"'));
$GLOBALS['test_identity_incorrect'] = true;
$h = render(['user' => 105]);
check('own profile: a wrong address is struck through, with the escaped reason',
    $has($h, '<del class="avpvh-identity-incorrect"', 'lid5-3@example.test</del>', 'Onjuist: &lt;b&gt;bounce&lt;/b&gt;'));
check('own profile: a wrong address can be confirmed again, not made primary',
    $has($h, 'name="email" value="lid5-3@example.test"') && !$make_primary($h, 53) && $make_primary($h, 52));
$h = render(['user' => 900, 'admin' => true], ['member_id' => '5', 'identity_marked_incorrect' => '1']);
check('admin edit: the mark can be taken away and confirmation asked',
    $has($h, 'Toch juist', 'name="incorrect" value="0"', 'name="identity_id" value="53"', 'Adres gemarkeerd als onjuist') && substr_count($h, 'Markeer als onjuist') === 2);
unset($GLOBALS['test_identity_incorrect']);
check('admin edit: notice after taking the mark away', $has(render(['user' => 900, 'admin' => true], ['member_id' => '5', 'identity_marked_correct' => '1']), 'Markering onjuist weggehaald.'));

$h = render(['user' => 105]);
check('alias actions at address limit', $has($h, 'name="alias_of" value="51"', 'name="alias_of" value="53"'));
check('provider actions at address limit, without revealing the subject',
    $has($h, 'Google loskoppelen', 'Google koppelen', 'avpvh_unlink_oauth_google_53') && $lacks($h, 'opaque-fixture'));
check('visitor: membership request, Bezoeker badge, three identities so no add', $has($h, 'Lidmaatschap aanvragen', 'Bezoeker', 'Gebruiker') && $lacks($h, 'Voeg een e-mailadres toe en verifieer het'));

$h = render([]);
check('own profile, a parent elsewhere: may pay along, with a button to stop it',
    $has($h, 'kan je openstaande posten meebetalen.', 'name="action" value="avpvh_set_payment_opt_out"', 'name="relationship_id" value="7"', 'name="opt_out" value="1"', 'Niet meer'));
$GLOBALS['test_payment_opt_out'] = 1;
check('own profile, opted out: says so, with a button to undo it',
    $has(render([], ['payment_opt_out_saved' => '1']), 'betaalt je openstaande posten niet meer mee.', 'name="opt_out" value="0"', 'Toch weer', 'Opgeslagen: wie je openstaande posten mag betalen.'));
$GLOBALS['test_payment_kind'] = 'partner_parents';
check('a child\'s partner, opted out: about the partner\'s parents', $has(render([]), 'De ouders van', 'betalen je openstaande posten niet meer mee.'));
unset($GLOBALS['test_payment_opt_out']);
check('a child\'s partner: the partner\'s parents may pay along', $has(render([]), 'De ouders van', 'kunnen je openstaande posten meebetalen.'));
$GLOBALS['test_payment_kind'] = '';
check('no choice for the relationship (a minor, at home): no button', $lacks(render([]), 'avpvh_set_payment_opt_out', 'openstaande posten'));
unset($GLOBALS['test_payment_kind']);
check('the board sees the same choice on the member', $has(render(['user' => 900, 'admin' => true], ['member_id' => '1']), 'avpvh_set_payment_opt_out'));

echo "Profile form render tests: OK\n";
