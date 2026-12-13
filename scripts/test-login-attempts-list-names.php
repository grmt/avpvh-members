<?php
declare(strict_types=1);

/**
 * The login attempts list shows the member's name (by login name, else by
 * e-mail address) only with Ledenbeheer, the typed login name, and labels
 * for the failed Authelia results.
 *
 * Run:
 *   php scripts/test-login-attempts-list-names.php
 */

define('ABSPATH', __DIR__ . '/');
define('AVPVH_PLUGIN_DIR', dirname(__DIR__) . '/');

class WP_List_Table {
    public array $items = [];
    protected array $_column_headers = [];
    public array $pagination = [];
    public function __construct(array $args = []) {}
    public function get_items_per_page(string $option, int $default = 20): int { return $default; }
    public function get_pagenum(): int { return 1; }
    public function set_pagination_args(array $args): void { $this->pagination = $args; }
    public function search_box(string $label, string $id): void { echo '<input type="search">'; }
    public function display(): void { foreach ($this->items as $item) { echo $this->column_default($item, 'result'); } }
}
class AVPVH_Roles {
    public static bool $manage = true;
    public static bool $view = true;
    public static function can_manage_members(): bool { return self::$manage; }
    public static function can_view_login_attempts(): bool { return self::$view; }
}
class AVPVH_DB {
    public static array $lookups = [];
    public static int $queries = 0;
    public static function query_login_attempts(array $args): array {
        self::$queries++;
        return ['items' => [
            (object) ['id' => 1, 'attempted_at' => '2026-12-12 01:11:00', 'email' => 'fixture@example.invalid', 'username' => 'Fixture.Member', 'method' => 'authelia', 'result' => 'wrong_password', 'ip' => '192.0.2.7'],
            (object) ['id' => 2, 'attempted_at' => '2026-12-12 01:12:00', 'email' => 'other@example.invalid', 'username' => '', 'method' => 'google', 'result' => 'success', 'ip' => '192.0.2.8'],
            (object) ['id' => 3, 'attempted_at' => '2026-12-12 01:13:00', 'email' => '', 'username' => 'test', 'method' => 'authelia', 'result' => 'unknown_user', 'ip' => '192.0.2.9'],
            (object) ['id' => 4, 'attempted_at' => '2026-12-12 01:14:00', 'email' => '', 'username' => 'test', 'method' => 'authelia', 'result' => 'unknown_user', 'ip' => '192.0.2.9'],
            (object) ['id' => 5, 'attempted_at' => '2026-12-12 01:15:00', 'email' => 'fixture@example.invalid', 'username' => 'fixture.member', 'method' => 'proxy', 'result' => 'success', 'ip' => '192.0.2.7'],
            (object) ['id' => 6, 'attempted_at' => '2026-12-12 01:16:00', 'email' => 'deleted@example.invalid', 'username' => '', 'method' => 'email', 'result' => 'link_sent', 'ip' => '192.0.2.6'],
            (object) ['id' => 7, 'attempted_at' => '2026-12-12 01:17:00', 'email' => 'other@example.invalid', 'username' => '', 'method' => 'microsoft', 'result' => 'oauth_pending', 'ip' => '192.0.2.5'],
        ], 'total' => 7];
    }
    public static function get_member_ids_by_emails(array $emails): array {
        return ['fixture@example.invalid' => 10, 'other@example.invalid' => 20, 'deleted@example.invalid' => 30];
    }
    public static function normalize_identity_email(string $email): string { return strtolower(trim($email)); }
    public static function get_member_by_lldap_uid(string $uid): ?object {
        self::$lookups[] = 'uid:' . $uid;
        return $uid === 'fixture.member' ? (object) ['id' => 10, 'first_name' => 'Fictief', 'last_name' => 'Voorbeeld'] : null;
    }
    public static function get_member(int $id): ?object {
        self::$lookups[] = 'id:' . $id;
        return $id === 20 ? (object) ['id' => 20, 'first_name' => 'Ander', 'last_name' => 'Lid'] : null;
    }
}
function avpvh_format_name(object $member): string { return $member->first_name . ' ' . $member->last_name; }
function __(string $text, string $domain = ''): string { return $text; }
function esc_html_e(string $text, string $domain = ''): void { echo esc_html($text); }
function wp_die(string $text): never { throw new RuntimeException($text); }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_html__(string $text, string $domain = ''): string { return esc_html($text); }
function esc_attr(string $text): string { return esc_html($text); }
function esc_attr__(string $text, string $domain = ''): string { return esc_attr($text); }
function esc_url(string $url): string { return $url; }
function is_email(string $email): bool { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function admin_url(string $path = ''): string { return 'https://www.example.invalid/wp-admin/' . $path; }
function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
function get_current_screen(): ?object { return null; }
function get_hidden_columns(mixed $screen): array { return []; }
function wp_date(string $format, ?int $timestamp = null): string { return date($format, $timestamp ?? strtotime('2026-12-12 12:00:00')); }
function sanitize_text_field(string $value): string { return trim($value); }
function sanitize_key(string $key): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($key)); }
function wp_unslash(mixed $value): mixed { return $value; }

require_once dirname(__DIR__) . '/admin/class-login-attempts-list-table.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { $failures++; }
}

$table = new AVPVH_Login_Attempts_List_Table();
$columns = $table->get_columns();
check('Naam, Gebruikersnaam and Stap columns', isset($columns['name'], $columns['username'], $columns['stage']));
check('login name is sortable', isset($table->get_sortable_columns()['username']));
check('Authelia method and failure results are labelled', isset(AVPVH_Login_Attempts_List_Table::method_labels()['authelia'])
    && !array_diff(['wrong_password', 'wrong_2fa', 'unknown_user', 'banned', 'no_account'], array_keys(AVPVH_Login_Attempts_List_Table::result_labels())));

$table->prepare_items();
$cell = static fn(int $i, string $col): string => $table->column_default($table->items[$i], $col);
check('name by login name (case ignored), linked to the profile', str_contains($cell(0, 'name'), 'Fictief Voorbeeld') && str_contains($cell(0, 'name'), 'id=10'));
check('name by e-mail address when there is no login name', str_contains($cell(1, 'name'), 'Ander Lid') && str_contains($cell(1, 'name'), 'id=20'));
check('unknown login name: no name', $cell(2, 'name') === '');
check('a member id without a member record: no name', $cell(5, 'name') === '');
check('login name links to all steps, clearing unrelated filters', str_contains($cell(2, 'username'), '>test</a>')
    && str_contains($cell(2, 'username'), 'page=avpvh-login-attempts') && str_contains($cell(2, 'username'), 's=test'));
check('missing login name has no empty link', $cell(1, 'username') === '');
check('typed input is escaped in the link text', str_contains($table->column_default((object) ['username' => '<input>'], 'username'), '&lt;input&gt;'));
check('Authelia password and website steps are distinguished', $cell(0, 'stage') === 'Wachtwoord' && $cell(4, 'stage') === 'Website');
foreach (['second_factor_ok', 'wrong_2fa'] as $result) {
    check($result . ' has the second-factor stage', $table->column_default((object) ['method' => 'authelia', 'result' => $result], 'stage') === 'Tweestapsverificatie');
}
check('password reset is an account-management step', $table->column_default((object) ['method' => 'password_reset'], 'stage') === 'Accountbeheer');
foreach (['password_ok' => 'Wachtwoord geaccepteerd', 'second_factor_ok' => '2FA geaccepteerd'] as $result => $label) {
    $html = $table->column_default((object) ['result' => $result], 'result');
    check($result . ' is a blue accepted step with its own label', str_contains($html, $label)
        && str_contains($html, 'color:#2271b1') && !str_contains($html, 'Website-login gelukt'));
}
check('an unconfirmed provider hint does not identify a member or offer an admin link',
    $cell(6, 'name') === '' && $cell(6, 'email') === 'other@example.invalid'
    && $cell(6, 'stage') === 'Account koppelen' && str_contains($cell(6, 'result'), 'nog te bevestigen'));
check('completed website login is explicitly labelled', str_contains($cell(4, 'result'), 'Website-login gelukt'));
foreach (['Microsoft', 'Google'] as $provider) {
    $html = $table->column_default((object) ['method' => strtolower($provider), 'result' => 'no_member'], 'result');
    check($provider . ' accepted the sign-in but the website could not link the address',
        str_contains($html, 'Aangemeld bij ' . $provider) && str_contains($html, 'Geen website-login')
        && str_contains($html, 'e-mailadres niet gekoppeld') && !str_contains($html, 'Website-login gelukt'));
}
check('proxy failure does not imply OAuth success', !str_contains(
    $table->column_default((object) ['method' => 'proxy', 'result' => 'no_member'], 'result'), 'Aangemeld bij'));
check('each login name and member looked up once', array_count_values(AVPVH_DB::$lookups) === ['uid:fixture.member' => 1, 'id:20' => 1, 'uid:test' => 1, 'id:30' => 1]);
check('failed result shown in red', str_contains($cell(2, 'result'), 'color:#c00'));
check('known email links to the member without an unlinked warning', str_contains($cell(0, 'email'), 'id=10')
    && !str_contains($cell(0, 'email'), 'dashicons-admin-links'));
$unlinked = $table->column_default((object) ['email' => 'new@example.invalid'], 'email');
check('unlinked email keeps its link and red warning icon', str_contains($unlinked, 'page=avpvh-link-email')
    && str_contains($unlinked, 'style="color:#c00;font-size:16px"'));
foreach (['no_member', 'wrong_password', 'wrong_2fa', 'unknown_user'] as $result) {
    check($result . ' retains red styling', str_contains($table->column_default((object) ['result' => $result], 'result'), 'style="color:#c00"'));
}
foreach (['banned', 'no_account', 'identity_mismatch'] as $result) {
    check($result . ' retains bold red styling', str_contains($table->column_default((object) ['result' => $result], 'result'), 'style="color:#c00;font-weight:bold"'));
}
check('identity mismatch explains the website/LDAP account conflict', str_contains(
    $table->column_default((object) ['result' => 'identity_mismatch'], 'result'), 'WordPress- en LDAP-account komen niet overeen'));

AVPVH_Roles::$manage = false;
$table = new AVPVH_Login_Attempts_List_Table();
$table->prepare_items();
check('without Ledenbeheer: no names', $table->column_default($table->items[0], 'name') === '');
check('without Ledenbeheer: email remains plain text', $table->column_default($table->items[0], 'email') === 'fixture@example.invalid');

ob_start();
require dirname(__DIR__) . '/admin/login-attempts.php';
$page = ob_get_clean();
check('page explains the separate authentication steps and update interval', str_contains($page, 'als afzonderlijke stappen') && str_contains($page, 'elke 15 minuten'));
check('page explains how to inspect a stopped flow without guessing a failure', str_contains($page, 'Klik op een gebruikersnaam') && str_contains($page, 'zelf zijn gestopt'));
AVPVH_Roles::$view = false;
$queries = AVPVH_DB::$queries;
$denied = false;
try {
    require dirname(__DIR__) . '/admin/login-attempts.php';
} catch (RuntimeException $error) {
    $denied = $error->getMessage() === 'Geen toegang.';
}
check('login details remain denied before querying without permission', $denied && AVPVH_DB::$queries === $queries);

if ($failures) { exit(1); }
echo "Login attempts list name tests: OK\n";
