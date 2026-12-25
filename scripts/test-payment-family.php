<?php
declare(strict_types=1);

/**
 * AVPVH_DB::get_payment_family() with its real SQL on SQLite: whose open
 * items a parent may pay ("Betaal ook voor"), adult children elsewhere and
 * their partners included, and the opt-out per relationship side.
 *
 * Run:
 *   php scripts/test-payment-family.php
 */
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: needs pdo_sqlite.\n";
    exit(0);
}
define('ABSPATH', __DIR__ . '/');
function current_time(string $format): string { return $format === 'Y' ? '2026' : '2026-06-15'; }
function get_current_user_id(): int { return 900; }
function add_action(...$args): void {}
require dirname(__DIR__) . '/includes/class-directory.php';
require dirname(__DIR__) . '/includes/class-directory-cache.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-address-normalizer.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-address-matcher.php';
require dirname(__DIR__) . '/includes/class-db.php';

$wpdb = new class {
    public string $prefix = 'wp_';
    public PDO $db;
    public function __construct() {
        $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $member_columns = 'first_name, suffix, last_name, passport_name, initials, birth_date, birth_year, birth_place, death_date, is_student, non_student_confirmed,'
            . ' phone, mobile, emergency_contact, emergency_member_id, emergency_relation, emergency_phone, emergency_address, diet,'
            . ' joined_year, left_year, archive_access, directory_consent, directory_consent_at,'
            . ' share_email, share_phone, share_address, share_activity_history, created_at, updated_at';
        $this->db->exec("CREATE TABLE wp_avm_members (id INTEGER PRIMARY KEY, lldap_user_id TEXT, wp_user_id INTEGER, status TEXT DEFAULT 'active', $member_columns)");
        $this->db->exec('CREATE TABLE wp_avm_directory_users (user_id TEXT PRIMARY KEY, email TEXT, lowercase_email TEXT, display_name TEXT, synced_at TEXT)');
        $this->db->exec('CREATE TABLE wp_avm_addresses (id INTEGER PRIMARY KEY, member_id INTEGER, street TEXT, house_number TEXT, house_number_addition TEXT DEFAULT "", postal_code TEXT, city TEXT, country TEXT, valid_from TEXT, valid_until TEXT, member_entered INTEGER DEFAULT 0, is_incorrect INTEGER DEFAULT 0)');
        $this->db->exec('CREATE TABLE wp_avm_relationship_labels (id INTEGER PRIMARY KEY, code TEXT, label TEXT, category TEXT, inverse_id INTEGER)');
        $this->db->exec('CREATE TABLE wp_avm_relationships (id INTEGER PRIMARY KEY, member_id INTEGER, related_member_id INTEGER, label_id INTEGER, valid_from TEXT, valid_until TEXT, note TEXT DEFAULT "", payment_opt_out_member INTEGER NOT NULL DEFAULT 0, payment_opt_out_related INTEGER NOT NULL DEFAULT 0)');
        $this->db->exec('CREATE TABLE wp_avm_member_audit_log (id INTEGER PRIMARY KEY, member_id INTEGER, changed_by INTEGER, field_name TEXT, old_value TEXT, new_value TEXT)');
        $this->db->exec("INSERT INTO wp_avm_relationship_labels VALUES (1, 'ouder', 'ouder van', 'ouder_kind', 2), (2, 'kind', 'kind van', 'ouder_kind', 1), (3, 'partner', 'partner van', 'partner', 3)");
    }
    public function prepare(string $sql, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        foreach ($args as $arg) {
            $sql = preg_replace_callback('/%[ds]/', fn($m) => $m[0] === '%d' ? (string) (int) $arg : $this->db->quote((string) $arg), $sql, 1);
        }
        return $sql;
    }
    public function get_var(string $sql): mixed { $v = $this->db->query($sql)->fetchColumn(); return $v === false ? null : $v; }
    public function get_row(string $sql): ?object { return $this->db->query($sql)->fetchObject() ?: null; }
    public function get_col(string $sql): array { return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN); }
    public function get_results(string $sql): array { return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ); }
    public function query(string $sql): int|false { return $this->db->exec($sql); }
    public function insert(string $table, array $data, ...$args): int|false {
        return $this->db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data)) ? 1 : false;
    }
    public function member(int $id, string $first, string $status = 'active', ?string $birth_date = '1990-01-01'): void {
        $this->db->exec("INSERT INTO wp_avm_directory_users (user_id, email, display_name) VALUES ('u$id', 'u$id@example.test', '$first')");
        $this->db->prepare("INSERT INTO wp_avm_members (id, lldap_user_id, status, first_name, suffix, last_name, birth_date) VALUES (?, ?, ?, ?, '', 'Voorbeeld', ?)")
            ->execute([$id, "u$id", $status, $first, $birth_date]);
    }
    public function lives(int $member_id, string $number): void {
        $this->db->prepare("INSERT INTO wp_avm_addresses (member_id, street, house_number, postal_code, city, country, valid_from) VALUES (?, 'Teststraat', ?, '1234 AB', 'Teststad', 'Nederland', '2000-01-01')")
            ->execute([$member_id, $number]);
    }
    /** "$related is [label] of $member", the stored meaning. */
    public function relate(int $member, int $related, int $label, ?string $until = null): int {
        $this->db->prepare('INSERT INTO wp_avm_relationships (member_id, related_member_id, label_id, valid_until) VALUES (?, ?, ?, ?)')->execute([$member, $related, $label, $until]);
        return (int) $this->db->lastInsertId();
    }
};

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    $failures += $ok ? 0 : 1;
}
function payers_of(int $member_id): array {
    $ids = array_map(static fn($m) => (int) $m->id, AVPVH_DB::get_payment_family($member_id));
    sort($ids);
    return $ids;
}

// 1 parent and 2 partner at home; 3 adult child elsewhere with partner 4;
// 5 minor child elsewhere; 6 adult child elsewhere (kind-row) with partner 7;
// 8 inactive adult child; 9 child whose relationship ended; 10 child with
// partner 11; 12 someone unrelated.
$wpdb->member(1, 'Ouder');
$wpdb->member(2, 'Partner');
$wpdb->member(3, 'Dochter');
$wpdb->member(4, 'Vriend', 'visitor');
$wpdb->member(5, 'Klein', 'active', '2015-03-01');
$wpdb->member(6, 'Bram');
$wpdb->member(7, 'Vriendin');
$wpdb->member(8, 'Oud', 'inactive');
$wpdb->member(9, 'Eerder');
$wpdb->member(10, 'Cas');
$wpdb->member(11, 'Lief');
$wpdb->member(12, 'Vreemd');
foreach ([1 => '1', 2 => '1', 3 => '3', 4 => '4', 5 => '5', 6 => '6', 7 => '7', 8 => '8', 9 => '9', 10 => '10', 11 => '11', 12 => '12'] as $id => $number) {
    $wpdb->lives($id, $number);
}
$wpdb->relate(1, 2, 3);
$rel_dochter = $wpdb->relate(3, 1, 1);           // 1 is ouder van 3
$wpdb->relate(3, 4, 3);
$wpdb->relate(5, 1, 1);
$rel_bram = $wpdb->relate(1, 6, 2);           // 6 is kind van 1
$rel_bram_partner = $wpdb->relate(6, 7, 3);
$wpdb->relate(8, 1, 1);
$wpdb->relate(9, 1, 1, '2026-01-01');
$wpdb->relate(10, 1, 1);
$rel_cas_partner = $wpdb->relate(10, 11, 3);

check('a parent pays for the partner at home, the minor child, adult children elsewhere and their partners',
    payers_of(1) === [1, 2, 3, 4, 5, 6, 7, 10, 11]);
check('not for an inactive child, an ended relationship or someone unrelated', !array_intersect(payers_of(1), [8, 9, 12]));
check('an adult child elsewhere does not pay for the parents', !in_array(1, payers_of(3), true));
check('the partner at home does not get the other parent\'s adult children', payers_of(2) === [1, 2]);

$dochter = AVPVH_DB::get_member(3);
$rels = static fn(int $id) => AVPVH_DB::get_relationships($id);
$by_id = static fn(array $rows, int $rel_id) => current(array_filter($rows, static fn($r) => (int) $r->id === $rel_id));
check('an adult child elsewhere may opt out per parent', AVPVH_DB::payment_opt_out_kind($dochter, $by_id($rels(3), $rel_dochter)) === 'parent');
check('a child\'s partner may opt out of the parents paying', AVPVH_DB::payment_opt_out_kind(AVPVH_DB::get_member(7), $by_id($rels(7), $rel_bram_partner)) === 'partner_parents');
check('a minor child cannot opt out', AVPVH_DB::payment_opt_out_kind(AVPVH_DB::get_member(5), current($rels(5))) === '');
check('the parent has nothing to opt out of', AVPVH_DB::payment_opt_out_kind(AVPVH_DB::get_member(1), $by_id($rels(1), $rel_dochter)) === '');
$wpdb->lives(3, '1');
check('an adult child back home cannot opt out: the household rule applies', AVPVH_DB::payment_opt_out_kind($dochter, $by_id($rels(3), $rel_dochter)) === '');
$wpdb->db->exec('DELETE FROM wp_avm_addresses WHERE member_id = 3 AND house_number = "1"');

check('opting out of the parent (ouder row)', AVPVH_DB::set_payment_opt_out($rel_dochter, 3, true));
check('opting out of the parent (kind row)', AVPVH_DB::set_payment_opt_out($rel_bram, 6, true));
check('a partner opts out for themselves', AVPVH_DB::set_payment_opt_out($rel_cas_partner, 11, true));
check('after opting out: the child and the partner that came through them are gone; the partner who opted out too',
    payers_of(1) === [1, 2, 5, 10]);
check('a partner\'s opt-out is their own side only', $by_id($rels(10), $rel_cas_partner)->my_payment_opt_out == 0
    && $by_id($rels(11), $rel_cas_partner)->my_payment_opt_out == 1);
check('someone else\'s relationship cannot be changed', !AVPVH_DB::set_payment_opt_out($rel_dochter, 12, true));
check('saving the same value again changes nothing', AVPVH_DB::set_payment_opt_out($rel_dochter, 3, true));
$log = $wpdb->get_results("SELECT member_id, field_name, old_value, new_value FROM wp_avm_member_audit_log ORDER BY id");
check('each change is logged once, on the member who opted out', count($log) === 3 && $log[0]->member_id == 3
    && $log[0]->field_name === 'payment_opt_out' && $log[0]->old_value === 'Ouder Voorbeeld: aan' && $log[0]->new_value === 'Ouder Voorbeeld: uit');
check('opting in again', AVPVH_DB::set_payment_opt_out($rel_dochter, 3, false) && payers_of(1) === [1, 2, 3, 4, 5, 10]);
$wpdb->db->exec("UPDATE wp_avm_members SET status = 'inactive' WHERE id = 1");
check('an inactive parent pays for no children, only with their partner', payers_of(1) === [1, 2]);
$wpdb->db->exec("UPDATE wp_avm_members SET status = 'active' WHERE id = 1");
check('the public function for other plugins', array_map(static fn($m) => (int) $m->id, avpvh_mbrs_payment_family(3)) === array_map(static fn($m) => (int) $m->id, AVPVH_DB::get_payment_family(3)));

echo $failures ? "Payment family tests: $failures FAILED" . PHP_EOL : 'Payment family tests: OK' . PHP_EOL;
exit($failures ? 1 : 0);
