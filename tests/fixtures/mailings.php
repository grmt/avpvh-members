<?php
declare(strict_types=1);

/**
 * Shared fixture for the mailing tests: WordPress functions, the plugin
 * classes the mailing code calls, and an in-memory $wpdb that answers the
 * queries of AVPVH_Mailing_Lists and AVPVH_Mailings. Fictitious people only.
 */

define('ABSPATH', dirname(__DIR__, 2) . '/');
define('AVPVH_PLUGIN_DIR', dirname(__DIR__, 2) . '/');

final class Test_Redirect extends RuntimeException {}
final class Test_Die extends RuntimeException {}

class WP_Error {
    public function __construct(private string $code = '', private string $message = '') {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

$GLOBALS['test'] = [];

function test_reset(): void {
    $GLOBALS['test'] = [
        'user_id'     => 1,
        'manager'     => false,
        'groups'      => [],
        'mail_ok'     => true,
        'mails'       => [],
        'scheduled'   => [],
        'actions'     => [],
        'nonces'      => [],
        'user_email'  => 'beheerder@example.test',
        'display_name' => 'Anna Voorbeeld',
        'member'      => (object) ['id' => 1, 'email' => 'anna@example.test'],
        'options'     => [],
        'wp_admin'    => false,
        'activities'  => [],
    ];
    $GLOBALS['wpdb'] = new Test_Mailings_Wpdb();
    $_GET = [];
    $_POST = [];
    $_FILES = [];
}

function __($text, $domain = null) { return $text; }
function _n($single, $plural, $number, $domain = null) { return $number === 1 ? $single : $plural; }
function esc_html__($text, $domain = null) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr__($text, $domain = null) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html_e($text, $domain = null): void { echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr_e($text, $domain = null): void { echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function wp_parse_url($url, $component = -1) { return parse_url((string) $url, $component); }
function wp_kses_post($html) { return preg_replace('#<(script|form)\b[^>]*>.*?</\1>#is', '', (string) $html); }
function wp_strip_all_tags($html) { return trim(strip_tags((string) $html)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function wp_unslash($value) { return $value; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function absint($value) { return abs((int) $value); }
function wp_json_encode($value) { return json_encode($value); }
function is_email($email) { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function current_time($type) { return $type === 'Y-m-d' ? '2026-11-29' : '2026-11-29 10:00:00'; }
function sanitize_file_name($name) { return preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $name); }
function get_current_user_id() { return $GLOBALS['test']['user_id']; }
function is_user_logged_in() { return $GLOBALS['test']['user_id'] > 0; }
function number_format_i18n($n) { return (string) $n; }
function mysql2date($format, $date) { return (string) $date; }
function checked($a, $b = true, $echo = true) { $out = $a == $b ? ' checked="checked"' : ''; if ($echo) { echo $out; } return $out; }
function disabled($a, $b = true, $echo = true) { $out = $a == $b ? ' disabled="disabled"' : ''; if ($echo) { echo $out; } return $out; }
function selected($a, $b = true, $echo = true) { $out = (string) $a === (string) $b ? ' selected="selected"' : ''; if ($echo) { echo $out; } return $out; }
function get_option($name, $default = false) { return $GLOBALS['test']['options'][$name] ?? $default; }
function update_option($name, $value) { $GLOBALS['test']['options'][$name] = $value; return true; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . $action . '">'; }
function check_admin_referer($action) { $GLOBALS['test']['nonces'][] = $action; return true; }
function admin_url($path = '') { return 'https://club.example.test/wp-admin/' . $path; }
function wp_nonce_url($url, $action = -1) { return $url . '&_wpnonce=' . $action; }
function _x($text, $context, $domain = null) { return $text; }
function esc_url_raw($url, $protocols = null) { return filter_var($url, FILTER_SANITIZE_URL); }
function get_bloginfo($show = '') { return $show === 'name' ? 'Voorbeeldvereniging' : ''; }
function home_url($path = '/') { return 'https://club.example.test' . $path; }
function date_i18n($format, $timestamp) { return gmdate($format, (int) $timestamp); }
function add_query_arg($args, $url, $extra = null) {
    if (is_string($args)) {
        $base = $extra ?? '';
        $sep = str_contains($base, '?') ? '&' : '?';
        return $base . $sep . http_build_query([$args => $url]);
    }
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . http_build_query($args);
}
function wp_safe_redirect($url) { throw new Test_Redirect($url); }
const MINUTE_IN_SECONDS = 60;
function esc_js($text) { return addslashes((string) $text); }
function esc_textarea($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function wp_kses($html, $allowed = []) { return (string) $html; }
function set_transient($key, $value, $ttl = 0) { $GLOBALS['test']['transients'][$key] = $value; return true; }
function get_transient($key) { return $GLOBALS['test']['transients'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['test']['transients'][$key]); return true; }
function wp_die($message = '', $title = '', $args = []) { throw new Test_Die((string) $message); }
function wp_editor($content, $id, $settings = []) { echo '<textarea id="' . $id . '" name="' . $settings['textarea_name'] . '">' . esc_html($content) . '</textarea>'; }
function submit_button($text = '', $type = '', $name = '', $wrap = true) { echo '<button type="submit">' . esc_html($text) . '</button>'; }
function get_userdata($id) { return (object) ['display_name' => 'Gebruiker ' . $id]; }
function apply_filters($hook, $value, ...$args) {
    foreach ($GLOBALS['test']['actions'][$hook] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
function add_filter($hook, $callback, $priority = 10, $args = 1) { add_action($hook, $callback, $priority, $args); }
function remove_filter($hook, $callback, $priority = 10) { remove_action($hook, $callback); }
function current_user_can($cap) { return $cap === 'manage_options' && $GLOBALS['test']['wp_admin']; }
function wp_get_current_user() { return (object) ['user_email' => $GLOBALS['test']['user_email'], 'display_name' => $GLOBALS['test']['display_name']]; }
function avpvh_get_member_by_wp_user($id) { return $GLOBALS['test']['member']; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['test']['actions'][$hook][] = $callback; }
function remove_action($hook, $callback) {
    $GLOBALS['test']['actions'][$hook] = array_values(array_filter($GLOBALS['test']['actions'][$hook] ?? [], static fn($c) => $c !== $callback));
}
function do_action($hook, ...$args) { foreach ($GLOBALS['test']['actions'][$hook] ?? [] as $callback) { $callback(...$args); } }
function wp_next_scheduled($hook, $args = []) { return $GLOBALS['test']['scheduled'][$hook . json_encode($args)] ?? false; }
function wp_schedule_single_event($time, $hook, $args = []) { $GLOBALS['test']['scheduled'][$hook . json_encode($args)] = $time; return true; }
function wp_mail($to, $subject, $body, $headers = []) {
    $GLOBALS['test']['mails'][] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers, 'from_name' => apply_filters('wp_mail_from_name', 'WordPress'), 'from' => apply_filters('wp_mail_from', 'site@example.test')];
    if (!$GLOBALS['test']['mail_ok']) {
        do_action('wp_mail_failed', new WP_Error('wp_mail_failed', 'SMTP weigert'));
    }
    return $GLOBALS['test']['mail_ok'];
}

function avpvh_format_name(object $member, string $format = 'full'): string {
    return trim(preg_replace('/\s+/', ' ', ($member->first_name ?? '') . ' ' . ($member->suffix ?? '') . ' ' . ($member->last_name ?? '')));
}

/** Fictitious people: id => [first, last, status, email, uid, death date]. */
const TEST_PEOPLE = [
    1 => ['Anna', 'Voorbeeld', 'active', 'anna@example.test', 'anna.voorbeeld', null],
    2 => ['Bram', 'Proef', 'active', 'bram@example.test', 'bram.proef', null],
    3 => ['Cor', 'Fictief', 'inactive', 'cor@example.test', 'cor.fictief', null],
    4 => ['Dien', 'Test', 'visitor', 'dien.test@avpvh.local', 'dien.test', null],
    5 => ['Eef', 'Gedeeld', 'active', 'anna@example.test', 'eef.gedeeld', null],
    6 => ['Fem', 'Overleden', 'inactive', 'fem@example.test', 'fem.overleden', '2020-01-01'],
];

class AVPVH_DB {
    const MAIL_PURPOSES = ['club', 'newsletter'];
    public static function mailing_relationships(): array { return $GLOBALS['test']['relationships'] ?? []; }
    /** Lower-case addresses marked as wrong (AVPVH_DB::incorrect_identity_emails()). */
    public static function incorrect_identity_emails(): array { return array_fill_keys($GLOBALS['test']['incorrect'] ?? [], true); }
    /** Picked addresses per purpose (AVPVH_DB::mail_choices()). */
    public static function mail_choices(string $purpose): array { return $GLOBALS['test']['choices'][$purpose] ?? []; }
    public static function get_members(array $args = []): array {
        $flag_members = [7 => $GLOBALS['test']['newsletter'] ?? [1, 2, 5]];
        $out = [];
        foreach (TEST_PEOPLE as $id => [$first, $last, $status, $email, $uid, $death]) {
            if (!empty($args['status']) && !in_array($status, (array) $args['status'], true)) {
                continue;
            }
            if (!empty($args['flag_id']) && !in_array($id, $flag_members[(int) $args['flag_id']] ?? [], true)) {
                continue;
            }
            if (!empty($args['search']) && stripos("$first $last", (string) $args['search']) === false) {
                continue;
            }
            $out[] = self::get_member($id);
        }
        return $out;
    }
    public static function get_member(int $id): ?object {
        if (!isset(TEST_PEOPLE[$id])) {
            return null;
        }
        [$first, $last, $status, $email, $uid, $death] = TEST_PEOPLE[$id];
        return (object) ['id' => $id, 'first_name' => $first, 'suffix' => '', 'last_name' => $last, 'status' => $status, 'email' => $email, 'user_id' => $uid, 'death_date' => $death];
    }
    public static function get_all_flags(): array {
        return [(object) ['id' => 7, 'slug' => 'nieuwsbrief', 'label' => 'Nieuwsbrief'], (object) ['id' => 8, 'slug' => 'ere-lid', 'label' => 'Erelid']];
    }
    public static function get_activity(int $id): ?object {
        if (isset($GLOBALS['test']['activities'][$id])) {
            return $GLOBALS['test']['activities'][$id];
        }
        return $id === 30 ? (object) ['id' => 30, 'name' => 'Opgraving', 'year' => 2026, 'start_date' => '2026-07-24', 'end_date' => '2026-08-08'] : null;
    }
    public static function get_activities(): array {
        return $GLOBALS['test']['activities'] ? array_values($GLOBALS['test']['activities']) : [self::get_activity(30)];
    }
    public static function get_current_camp_activity(): ?object {
        return self::get_activities()[0] ?? null;
    }
    public static function get_activity_types(): array {
        return [(object) ['id' => 2, 'name' => 'Weekend'], (object) ['id' => 7, 'name' => 'Contributie']];
    }
    public static function get_activity_delete_blockers(int $id): array {
        return [];
    }
    public static function get_participation_for_activity(int $id): array {
        return [];
    }
    public static function get_participation_by_id(int $id): ?object {
        return $GLOBALS['test']['participations'][$id] ?? null;
    }
    public static function get_participation_days(int $id): array {
        return [];
    }
    public static function delete_participation(int $id): void {
        unset($GLOBALS['test']['participations'][$id]);
        $GLOBALS['test']['deleted_participations'][] = $id;
    }
    const SITE_ACTIVITY_TYPES = ['Kamp', 'Weekend', 'Uitje', 'Wandeling', 'Feest', 'Congres', 'Anders'];
    public static function default_show_on_site(int $type_id): bool {
        return in_array($type_id, [1, 2, 3], true);
    }
    public static function is_registration_open(object $activity, ?string $today = null): bool {
        if (empty($activity->registration_open)) {
            return false;
        }
        $today = $today ?? '2026-03-01';
        $deadline = (string) ($activity->registration_deadline ?? '');
        if ($deadline !== '' && $today > $deadline) {
            return false;
        }
        $end = (string) ($activity->end_date ?? ($activity->start_date ?? ''));
        return $end === '' || $today <= $end;
    }
    public static function get_or_create_activity(string $name, int $year, string $kenmerk = '', ?string $start_date = null, ?string $end_date = null, int $type_id = 0, array $extra = []): int {
        $id = $GLOBALS['test']['next_activity_id'] = ($GLOBALS['test']['next_activity_id'] ?? 40) + 1;
        $GLOBALS['test']['activities'][$id] = (object) ($extra + [
            'id' => $id, 'name' => $name, 'year' => $year, 'kenmerk' => $kenmerk,
            'start_date' => $start_date, 'end_date' => $end_date, 'type_id' => $type_id ?: null,
            'show_on_site' => 0, 'registration_open' => 0, 'registration_deadline' => null,
            'location' => '', 'description' => '', 'details' => '',
        ]);
        return $id;
    }
}

class AVPVH_Directory {
    const PVH_GROUPS = ['leden', 'ex-leden', 'bestuur', 'voorzitter', 'secretaris', 'penningmeester', 'boek'];
    public static function cached_all_group_memberships(): array {
        return ['anna.voorbeeld' => ['leden', 'voorzitter'], 'bram.proef' => ['leden', 'boek'], 'cor.fictief' => ['ex-leden']];
    }
}

class AVPVH_Roles {
    const OFFICER_ROLES = ['voorzitter', 'secretaris', 'penningmeester'];
    const STATUS_LABELS = ['active' => 'Lid', 'inactive' => 'Ex-lid', 'visitor' => 'Bezoeker'];
    public static function current_user_can_access_page(string $page): bool { return $page === 'mailing_lists' && $GLOBALS['test']['manager']; }
    public static function user_filelist_groups(array $groups, int $user_id): array { return $GLOBALS['test']['groups']; }
    public static function can_manage_activities(): bool { return $GLOBALS['test']['manager'] || in_array('secretaris', $GLOBALS['test']['groups'], true); }
    const IT_ROLE = 'it_beheerder';
    const PAGE_PERMISSION_ROLES = ['bestuur', 'voorzitter', 'secretaris', 'penningmeester', self::IT_ROLE];
    public static function get_role_label(string $role): string { return ucfirst($role); }
    public static function current_user_has_role(string $role): bool { return in_array($role, $GLOBALS['test']['groups'], true); }
    public static function current_user_is_it_admin(): bool { return in_array('it-beheer', $GLOBALS['test']['groups'], true); }
    public static function role_email(string $slug, bool $fallback = true): string { return AVPVH_Role_Emails::email($slug, $fallback); }
}

class AVPVH_Nav_Auth {
    public static function profile_url(): string { return 'https://club.example.test/leden/profiel/'; }
}

/** In-memory tables; answers the fixed queries of the mailing classes. */
final class Test_Mailings_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];
    private array $next = [];

    public function __construct() {
        foreach (TEST_PEOPLE as $id => [$first, $last, $status, $email, $uid]) {
            $this->tables['wp_avm_members'][$id] = ['id' => $id, 'first_name' => $first, 'suffix' => '', 'last_name' => $last, 'lldap_user_id' => $uid];
        }
        $this->tables['wp_avm_activity_participation'] = [1 => ['member_id' => 2, 'activity_id' => 30], 2 => ['member_id' => 3, 'activity_id' => 30]];
        $this->tables['wp_avb_orders'] = [
            1 => ['member_id' => 2, 'email' => 'bram@example.test', 'attend_presentation' => 1, 'keep_updated' => 0],
            2 => ['member_id' => 3, 'email' => 'cor@example.test', 'attend_presentation' => 0, 'keep_updated' => 1],
            3 => ['member_id' => null, 'email' => 'los@example.test', 'attend_presentation' => 1, 'keep_updated' => 1],
            // Dien's record only has a placeholder; the order form has her address.
            4 => ['member_id' => 4, 'email' => 'dien.oud@example.test', 'attend_presentation' => 1, 'keep_updated' => 0],
            5 => ['member_id' => 4, 'email' => 'dien@example.test', 'attend_presentation' => 1, 'keep_updated' => 0],
            6 => ['member_id' => 4, 'email' => 'geen-adres', 'attend_presentation' => 1, 'keep_updated' => 0],
        ];
    }

    public function esc_like(string $text): string { return $text; }

    public function prepare(string $sql, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        return preg_replace_callback('/%[dsi]/', static function (array $m) use (&$args): string {
            $value = array_shift($args);
            return match ($m[0]) {
                '%d'    => (string) (int) $value,
                '%i'    => '`' . str_replace('`', '', (string) $value) . '`',
                default => "'" . addslashes((string) $value) . "'",
            };
        }, $sql);
    }

    private const DEFAULTS = [
        'wp_avm_mailing_lists'          => ['description' => '', 'created_at' => '2026-11-29 09:00:00'],
        'wp_avm_mailing_list_sources'   => ['created_at' => '2026-11-29 09:00:00'],
        'wp_avm_mailing_list_exclusions' => ['reason' => '', 'created_at' => '2026-11-29 09:00:00'],
        'wp_avm_mailings'               => ['status' => 'draft', 'from_name' => '', 'from_email' => '', 'reply_to' => '', 'cc_info' => 0, 'copies' => '', 'recipient_count' => 0, 'failed_count' => 0, 'created_by' => null, 'sent_by' => null, 'sent_at' => null, 'finished_at' => null, 'updated_at' => '2026-11-29 09:00:00'],
        'wp_avm_mailing_recipients'     => ['error' => '', 'sent_at' => null],
    ];

    public function insert(string $table, array $row) {
        $id = $this->next[$table] = ($this->next[$table] ?? 0) + 1;
        $this->tables[$table][$id] = ['id' => $id] + $row + (self::DEFAULTS[$table] ?? []);
        $this->insert_id = $id;
        return 1;
    }

    private function matches(array $row, array $where): bool {
        foreach ($where as $key => $value) {
            if ((string) ($row[$key] ?? '') !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    /** Tables where an update finds nothing, as if another process changed the row first. */
    public array $refuse_updates = [];

    public function update(string $table, array $data, array $where) {
        if (in_array($table, $this->refuse_updates, true)) {
            return 0;
        }
        $n = 0;
        foreach ($this->tables[$table] ?? [] as $id => $row) {
            if ($this->matches($row, $where)) {
                $this->tables[$table][$id] = $data + $row;
                $n++;
            }
        }
        return $n;
    }

    public function delete(string $table, array $where) {
        $n = 0;
        foreach ($this->tables[$table] ?? [] as $id => $row) {
            if ($this->matches($row, $where)) {
                unset($this->tables[$table][$id]);
                $n++;
            }
        }
        return $n;
    }

    private function rows(string $table, array $where = []): array {
        return array_values(array_filter($this->tables[$table] ?? [], fn(array $r): bool => $this->matches($r, $where)));
    }

    /** @return list<object> */
    public function get_results(string $sql): array {
        $objects = static fn(array $rows): array => array_map(static fn(array $r): object => (object) $r, $rows);
        if (preg_match('/^SELECT \* FROM (\S+) ORDER BY name/', $sql, $m)) {
            $rows = $this->rows($m[1]);
            usort($rows, static fn($a, $b) => strcmp($a['name'], $b['name']));
            return $objects($rows);
        }
        if (preg_match('/^SELECT \* FROM (\S+) ORDER BY COALESCE/', $sql, $m)) {
            return $objects(array_reverse($this->rows($m[1])));
        }
        if (preg_match('/^SELECT \* FROM (\S+) WHERE list_id = (\d+)/', $sql, $m)) {
            return $objects($this->rows($m[1], ['list_id' => $m[2]]));
        }
        if (preg_match('/^SELECT r\.\*.* FROM (\S+) r.*mailing_id = (\d+)/s', $sql, $m)) {
            return $objects(array_map(fn(array $r): array => $r + array_intersect_key($this->tables['wp_avm_members'][$r['member_id']] ?? [], array_flip(['first_name', 'suffix', 'last_name'])), $this->rows($m[1], ['mailing_id' => $m[2]])));
        }
        if (preg_match("/^SELECT id, email FROM (\S+) WHERE mailing_id = (\d+) AND status = 'pending' ORDER BY id LIMIT (\d+)/", $sql, $m)) {
            return $objects(array_slice($this->rows($m[1], ['mailing_id' => $m[2], 'status' => 'pending']), 0, (int) $m[3]));
        }
        if (preg_match('/^SELECT member_id, email FROM wp_avb_orders WHERE `(\w+)` = 1/', $sql, $m)) {
            return $objects(array_values(array_filter($this->tables['wp_avb_orders'], static fn(array $r): bool => $r[$m[1]] && $r['member_id'] !== null)));
        }
        if (preg_match('/^SELECT status, COUNT\(\*\) AS n FROM (\S+) WHERE mailing_id = (\d+)/', $sql, $m)) {
            $counts = [];
            foreach ($this->rows($m[1], ['mailing_id' => $m[2]]) as $row) {
                $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
            }
            return array_map(static fn($status, $n) => (object) ['status' => $status, 'n' => $n], array_keys($counts), $counts);
        }
        throw new LogicException('Unexpected query: ' . $sql);
    }

    public function get_row(string $sql): ?object {
        if (preg_match('/^SELECT \* FROM (\S+) WHERE id = (\d+)/', $sql, $m)) {
            $row = $this->tables[$m[1]][(int) $m[2]] ?? null;
            return $row ? (object) $row : null;
        }
        throw new LogicException('Unexpected query: ' . $sql);
    }

    public function get_var(string $sql) {
        if (preg_match("/^SHOW TABLES LIKE '(\S+)'/", $sql, $m)) {
            return isset($this->tables[$m[1]]) ? $m[1] : null;
        }
        throw new LogicException('Unexpected query: ' . $sql);
    }

    /** @return list<string> */
    public function get_col(string $sql): array {
        if (preg_match('/LOWER\(lldap_user_id\) IN \((.*)\)/', $sql, $m)) {
            $uids = array_map(static fn($v) => trim($v, "' "), explode(',', $m[1]));
            $ids = [];
            foreach ($this->tables['wp_avm_members'] as $id => $row) {
                if (in_array(strtolower($row['lldap_user_id']), $uids, true)) {
                    $ids[] = (string) $id;
                }
            }
            return $ids;
        }
        if (preg_match('/avm_activity_participation p.*activity_id = (\d+)/s', $sql, $m)) {
            return array_map(static fn($r) => (string) $r['member_id'], $this->rows('wp_avm_activity_participation', ['activity_id' => $m[1]]));
        }
        if (preg_match('/FROM wp_avb_orders WHERE `(\w+)` = 1/', $sql, $m)) {
            $ids = array_filter(array_map(static fn($r) => $r[$m[1]] ? $r['member_id'] : null, $this->tables['wp_avb_orders']));
            return array_values(array_unique(array_map('strval', $ids)));
        }
        throw new LogicException('Unexpected query: ' . $sql);
    }
}

require_once AVPVH_PLUGIN_DIR . 'includes/class-site-settings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-role-emails.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-lists.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-list-sources.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-list-rights.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-mail.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-sender.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailings-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-lists-admin.php';

$GLOBALS['test_failures'] = 0;
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    $GLOBALS['test_failures'] += $ok ? 0 : 1;
}

/** Runs a handler; returns the redirect URL or 'die: message'. */
function run_handler(callable $handler): string {
    try {
        $handler();
    } catch (Test_Redirect $r) {
        return $r->getMessage();
    } catch (Test_Die $d) {
        return 'die: ' . $d->getMessage();
    }
    return '';
}

/** Renders the Mailings page with $get as the query string. */
function render_page(array $get): string {
    $_GET = $get;
    ob_start();
    try {
        AVPVH_Mailings_Admin::render();
    } catch (Test_Die $d) {
        ob_end_clean();
        return 'die: ' . $d->getMessage();
    }
    return (string) ob_get_clean();
}

/** A list with sources, as the bestuur would make it. */
function make_list(string $name, string $kind, array $owners, array $senders, array $statuses, array $sources, int $group_copy = 0, string $reply_to = ''): int {
    $id = AVPVH_Mailing_Lists::save_list(['name' => $name, 'description' => '', 'kind' => $kind, 'owner_groups' => $owners, 'sender_groups' => $senders, 'statuses' => $statuses, 'group_copy' => $group_copy, 'reply_to' => $reply_to]);
    foreach ($sources as [$type, $value]) {
        AVPVH_Mailing_Lists::add_source($id, $type, (string) $value);
    }
    return $id;
}

function finish_tests(string $name): void {
    echo $GLOBALS['test_failures'] ? "FAIL: {$GLOBALS['test_failures']}\n" : "$name tests: OK\n";
    exit($GLOBALS['test_failures'] ? 1 : 0);
}
