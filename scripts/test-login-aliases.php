<?php
declare(strict_types=1);

/** Real identity SQL + directory facade, with SQLite and a recording backend. */
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP: needs pdo_sqlite.\n";
    exit(0);
}
define('ABSPATH', __DIR__ . '/');
define('AVPVH_LDAP_LOGIN_ALIASES', getenv('TEST_ALIASES_DISABLED') !== '1');
class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($v): bool { return $v instanceof WP_Error; }
function is_email($v): bool { return filter_var($v, FILTER_VALIDATE_EMAIL) !== false; }
function sanitize_key($v): string { return strtolower(trim($v)); }
function sanitize_email($v): string { return trim($v); }
function sanitize_text_field($v): string { return trim(strip_tags((string) $v)); }
function get_current_user_id(): int { return 900; }
function current_time($v): string { return '2026-01-01 12:00:00'; }
function add_action(...$args): void {}
require dirname(__DIR__) . '/includes/class-directory.php';
require dirname(__DIR__) . '/includes/class-directory-cache.php';
require dirname(__DIR__) . '/includes/class-db.php';
require dirname(__DIR__) . '/includes/class-login-aliases.php';
require dirname(__DIR__) . '/includes/class-oauth-links.php';

class Alias_Test_DB {
    public string $prefix = 'wp_';
    public PDO $db;
    public bool $lock_ok = true;
    public bool $fail_delete = false;
    public bool $fail_write = false;
    public int $held = 0;
    public function __construct() {
        $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec("CREATE TABLE wp_avm_members (id INTEGER PRIMARY KEY, lldap_user_id TEXT, wp_user_id INTEGER, status TEXT DEFAULT 'active')");
        $this->db->exec('CREATE TABLE wp_avm_member_identities (id INTEGER PRIMARY KEY, member_id INTEGER, provider TEXT, alias_of INTEGER, email TEXT UNIQUE, is_primary INTEGER, verified_at TEXT, is_incorrect INTEGER NOT NULL DEFAULT 0, incorrect_reason TEXT NOT NULL DEFAULT "", use_for_club INTEGER NOT NULL DEFAULT 0, use_for_newsletter INTEGER NOT NULL DEFAULT 0, google_subject TEXT UNIQUE, microsoft_subject TEXT UNIQUE)');
        $this->db->exec('CREATE TABLE wp_avm_member_audit_log (id INTEGER PRIMARY KEY, member_id INTEGER, changed_by INTEGER, field_name TEXT, old_value TEXT, new_value TEXT, changed_at TEXT)');
        $this->db->exec('CREATE TABLE wp_avm_directory_users (user_id TEXT PRIMARY KEY, email TEXT, lowercase_email TEXT, display_name TEXT, synced_at TEXT)');
        $this->db->exec("INSERT INTO wp_avm_members (id, lldap_user_id) VALUES (1, 'fixture.member'), (2, 'other.member'), (3, '')");
    }
    public function prepare(string $sql, ...$args): string {
        foreach ($args as $arg) {
            $sql = preg_replace_callback('/%[ds]/', fn($m) => $m[0] === '%d' ? (string) (int) $arg : $this->db->quote((string) $arg), $sql, 1);
        }
        return $sql;
    }
    public function get_var(string $sql): mixed {
        if (str_contains($sql, 'GET_LOCK')) { if (!$this->lock_ok) { return 0; } $this->held++; return 1; }
        if (str_contains($sql, 'RELEASE_LOCK')) { $this->held--; return 1; }
        $v = $this->db->query($sql)->fetchColumn();
        return $v === false ? null : $v;
    }
    public function get_row(string $sql): ?object {
        // Only identity/uid/email fields matter to these flows; the production
        // member SELECT also asks for business fields absent from this fixture.
        if (str_contains($sql, 'FROM wp_avm_directory_users u')) {
            $sql = preg_replace('/^SELECT .*? FROM /s', 'SELECT m.id, m.lldap_user_id, u.email FROM ', $sql);
        }
        return $this->db->query($sql)->fetchObject() ?: null;
    }
    public function get_col(string $sql): array { return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN); }
    public function get_results(string $sql): array { return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ); }
    public function query(string $sql): int|false { return $this->db->exec($sql); }
    public function insert(string $table, array $data, ...$args): int|false {
        if ($this->fail_write) { return false; }
        return $this->db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data)) ? 1 : false;
    }
    public function replace(string $table, array $data, ...$args): int|false {
        return $this->db->prepare('INSERT OR REPLACE INTO ' . $table . ' (' . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data)) ? 1 : false;
    }
    public function update(string $table, array $data, array $where, ...$args): int|false {
        if ($this->fail_write) { return false; }
        $pairs = fn($a) => implode(' AND ', array_map(fn($k) => "$k = ?", array_keys($a)));
        // SQLite IS compares non-null values too, and models wpdb's IS NULL for null conditions.
        $stmt = $this->db->prepare("UPDATE $table SET " . str_replace(' AND ', ', ', $pairs($data)) . ' WHERE ' . str_replace(' = ?', ' IS ?', $pairs($where)));
        $stmt->execute([...array_values($data), ...array_values($where)]);
        return $stmt->rowCount();
    }
    public function delete(string $table, array $where, ...$args): int|false {
        if ($this->fail_delete) { return false; }
        if ($this->held !== 1 && AVPVH_Login_Aliases::enabled()) { throw new RuntimeException('Deletion outside alias lock'); }
        $stmt = $this->db->prepare("DELETE FROM $table WHERE " . implode(' AND ', array_map(fn($k) => "$k = ?", array_keys($where))));
        $stmt->execute(array_values($where));
        return $stmt->rowCount();
    }
}
class Alias_Test_Backend implements AVPVH_Directory_Backend {
    public array $users = ['fixture.member' => ['uid' => 'fixture.member', 'mail' => 'primary@example.test', 'display_name' => 'Fixture Member', 'login_aliases' => []]];
    public array $writes = [];
    public bool $fail = false;
    public function get_user(string $uid): ?array { return $this->users[$uid] ?? null; }
    public function update_user(string $uid, array $fields): true|WP_Error {
        if (isset($fields['login_aliases']) && $GLOBALS['wpdb']->held < 1) { throw new RuntimeException('Alias write outside member lock'); }
        if ($this->fail) { return new WP_Error('directory', 'Fixture directory unavailable'); }
        $this->writes[] = $fields;
        $this->users[$uid] = array_replace($this->users[$uid], $fields);
        return true;
    }
    public function create_user(string $uid, string $mail, string $display_name): true|WP_Error { throw new LogicException(); }
    public function delete_user(string $uid): true|WP_Error { throw new LogicException(); }
    public function list_groups(): array|WP_Error { return []; }
    public function get_user_groups(string $uid): array|WP_Error { return []; }
    public function get_all_group_memberships(): array|WP_Error { return []; }
    public function add_to_group(string $uid, string $group): true|WP_Error { throw new LogicException(); }
    public function remove_from_group(string $uid, string $group): true|WP_Error { throw new LogicException(); }
    public function list_users(): array|WP_Error { return array_values($this->users); }
    public function test_connection(): true|WP_Error { return true; }
}
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { exit(1); }
}
$wpdb = new Alias_Test_DB();
$backend = new Alias_Test_Backend();
AVPVH_Directory::set_backend($backend);
AVPVH_Directory_Cache::upsert($backend->users['fixture.member']);
AVPVH_DB::ensure_identity(1, 'email', 'primary@example.test', true, true);
AVPVH_DB::ensure_identity(1, 'email', 'extra@example.test', false, false);
check('unverified address never becomes a password alias', $backend->users['fixture.member']['login_aliases'] === []);
AVPVH_DB::ensure_identity(1, 'email', 'EXTRA@example.test', false, true);
$row = AVPVH_DB::get_identity_by_email('extra@example.test');
$google = hash('sha256', 'fixture-google');
$microsoft = hash('sha256', 'fixture-microsoft');
check('profile attaches both providers to the same existing address',
    AVPVH_OAuth_Links::bind('google', $google, 1, $row->id, $row->email, false)
    && AVPVH_OAuth_Links::bind('microsoft', $microsoft, 1, $row->id, $row->email, false)
    && AVPVH_DB::get_member_identity_count(1) === 2);
check('subject resolves only in its own provider namespace',
    AVPVH_OAuth_Links::find('google', $google)->member_id === 1
    && AVPVH_OAuth_Links::find('microsoft', $google) === null);
check('provider accounts cannot be replaced implicitly, even after mailbox confirmation',
    !AVPVH_OAuth_Links::bind('google', hash('sha256', 'new-google'), 1, $row->id, $row->email, true));
check('cannot bind across members or after replacement of the row',
    !AVPVH_OAuth_Links::bind('google', $google, 2, $row->id, $row->email, true)
    && !AVPVH_OAuth_Links::bind('google', $google, 1, 999, $row->email, true));
check('unlink requires correct owner and removes just one provider',
    !AVPVH_OAuth_Links::unlink('google', 2, $row->id, $google)
    && AVPVH_OAuth_Links::unlink('google', 1, $row->id, $google)
    && !AVPVH_OAuth_Links::find('google', $google)
    && AVPVH_OAuth_Links::find('microsoft', $microsoft)->id === $row->id);
check('address remains verified after unlink', AVPVH_DB::get_identity_by_email($row->email)->verified_at !== null);
AVPVH_Directory_Cache::upsert(['uid' => 'other.member', 'mail' => 'other@example.test', 'display_name' => 'Test']);
check('a directory address requires mailbox proof and cannot steal a subject',
    !AVPVH_OAuth_Links::bind('google', $google, 2, 0, 'other@example.test', false)
    && !AVPVH_OAuth_Links::bind('microsoft', $microsoft, 2, 0, 'other@example.test', true));
$backend->users['other.member'] = ['uid' => 'other.member', 'mail' => 'other@example.test', 'display_name' => 'Test', 'login_aliases' => []];
check('directory-only address can be bootstrapped after confirmation',
    AVPVH_OAuth_Links::bind('google', $google, 2, 0, 'other@example.test', true)
    && AVPVH_OAuth_Links::find('google', $google)->member_id === 2);
$wpdb->db->exec('DELETE FROM wp_avm_member_identities WHERE member_id=2');
AVPVH_Directory_Cache::upsert(['uid' => 'other.member', 'mail' => 'primary@example.test', 'display_name' => 'Test']);
check('ambiguous directory address cannot select a member', !AVPVH_OAuth_Links::target('primary@example.test'));
AVPVH_Directory_Cache::upsert($backend->users['other.member']);
$parent = (int) $row->id;
check('a directory address cannot be claimed even without an identity row',
    !AVPVH_Login_Aliases::add_confirmed_alias(1, $parent, 'other@example.test')
    && !AVPVH_DB::ensure_identity(1, 'email', 'other@example.test'));
check('parent must be a verified address of this member', !AVPVH_Login_Aliases::add_confirmed_alias(2, $parent, 'alias@example.test'));
AVPVH_DB::ensure_identity(1, 'email', 'pending@example.test');
$pending = AVPVH_DB::get_identity_by_email('pending@example.test');
check('unconfirmed parent cannot accept aliases', !AVPVH_Login_Aliases::add_confirmed_alias(1, $pending->id, 'alias@example.test'));
check('alias can be added with three slots filled', AVPVH_Login_Aliases::add_confirmed_alias(1, $parent, 'Alias@example.test')
    && AVPVH_DB::get_member_identity_count(1) === 3 && !AVPVH_DB::ensure_identity(1, 'email', 'fourth@example.test'));
$alias = AVPVH_OAuth_Links::target('ALIAS@example.test');
$linked = hash('sha256', 'fixture-alias');
check('confirmed alias resolves and supports a provider link', $alias && $alias->alias_of === $parent
    && AVPVH_OAuth_Links::bind('google', $linked, 1, $alias->id, $alias->email, false)
    && AVPVH_OAuth_Links::find('google', $linked)->member_id === 1);
check('alias cannot be reused, promoted or nested',
    !AVPVH_DB::ensure_identity(2, 'email', 'ALIAS@example.test')
    && !AVPVH_DB::ensure_identity(1, 'email', $alias->email, true)
    && !AVPVH_DB::set_primary_identity(1, $alias->id)
    && !AVPVH_Login_Aliases::add_confirmed_alias(1, $alias->id, 'nested@example.test')
    && is_wp_error(AVPVH_Directory::update_user('other.member', ['mail' => $alias->email]))
    && is_wp_error(AVPVH_Directory::create_user('third.member', $alias->email, 'Fixture')));
check('parent protected until alias is removed', !AVPVH_DB::can_delete_identity(AVPVH_DB::get_member_identities(1), $parent)
    && AVPVH_DB::delete_identity_by_id(1, $alias->id) && !AVPVH_OAuth_Links::find('google', $linked)
    && AVPVH_DB::can_delete_identity(AVPVH_DB::get_member_identities(1), $parent));
AVPVH_DB::delete_identity_by_id(1, $pending->id);
if (!AVPVH_Login_Aliases::enabled()) {
    check('disabled scheduled sync skips all directory work', AVPVH_Login_Aliases::sync_all() === ['synced' => 0, 'failed' => 0]);
    check('disabled feature makes no LDAP writes or locks', $backend->writes === [] && $wpdb->held === 0);
    exit(0);
}
check('confirmation adds the normalized password alias', $backend->users['fixture.member']['login_aliases'] === ['extra@example.test']);
check('mailing-list cache and LDAP primary stay unchanged', AVPVH_DB::get_member(1)->email === 'primary@example.test' && $backend->users['fixture.member']['mail'] === 'primary@example.test');
check('another member cannot claim the verified address', !AVPVH_DB::ensure_identity(2, 'email', 'extra@example.test', false, true));
AVPVH_DB::sync_primary_email_identity(1, 'primary@example.test');
check('password login preserves a separate verified plain-email identity', count(AVPVH_DB::get_member_identities(1)) === 2 && $backend->users['fixture.member']['login_aliases'] === ['extra@example.test']);
AVPVH_DB::ensure_identity(1, 'google', 'google@example.test', false, true);
check('verified OAuth identities work as password aliases too', $backend->users['fixture.member']['login_aliases'] === ['extra@example.test', 'google@example.test']);
$extra = AVPVH_DB::get_identity_by_email('extra@example.test');
$log = tempnam(sys_get_temp_dir(), 'alias-test-log-');
$previous_log = ini_get('error_log');
ini_set('error_log', $log);
try {
    $account = $backend->users['fixture.member'];
    unset($backend->users['fixture.member']);
    $missing = AVPVH_Login_Aliases::sync_member(1);
    check('unreadable directory account fails without changing identities', is_wp_error($missing) && $missing->code === 'avpvh_alias_read' && count(AVPVH_DB::get_member_identities(1)) === 3 && $wpdb->held === 0);
    $backend->users['fixture.member'] = $account;
    $backend->fail = true;
    check('failed LDAP revocation refuses deletion', !AVPVH_DB::delete_identity_by_id(1, (int) $extra->id));
    check('failed revocation keeps the identity and releases the lock', AVPVH_DB::get_identity_by_email('extra@example.test') !== null && $wpdb->held === 0);
    $backend->fail = false;
    $wpdb->lock_ok = false;
    check('busy lock prevents deletion', !AVPVH_DB::delete_identity_by_id(1, (int) $extra->id));
    $wpdb->lock_ok = true;
    check('successful removal revokes LDAP and deletes SQL', AVPVH_DB::delete_identity_by_id(1, (int) $extra->id) && AVPVH_DB::get_identity_by_email('extra@example.test') === null && $backend->users['fixture.member']['login_aliases'] === ['google@example.test']);
    check('removing the login address also revokes its provider link', !AVPVH_OAuth_Links::find('microsoft', $microsoft));
    AVPVH_Login_Aliases::sync_member(1);
    check('periodic retry never restores a deleted alias', $backend->users['fixture.member']['login_aliases'] === ['google@example.test']);
    $primary = AVPVH_DB::get_identity_by_email('primary@example.test');
    check('primary cannot be falsely reported as revoked', !AVPVH_DB::delete_identity_by_id(1, (int) $primary->id));
    // As "Maak primair" does it: the flag first, then the directory.
    AVPVH_DB::set_primary_identity(1, (int) AVPVH_DB::get_identity_by_email('google@example.test')->id);
    AVPVH_Directory::update_user('fixture.member', ['mail' => 'google@example.test']);
    check('choosing a new primary preserves the old verified login', $backend->users['fixture.member']['login_aliases'] === ['primary@example.test'] && AVPVH_DB::get_member(1)->email === 'google@example.test');
    $google = AVPVH_DB::get_identity_by_email('google@example.test');
    check('a member cannot remove the primary address', !AVPVH_DB::delete_identity_by_id(1, (int) $google->id) && AVPVH_DB::get_identity_by_email('google@example.test') !== null);
    check('old primary can now be removed', AVPVH_DB::delete_identity_by_id(1, (int) $primary->id) && $backend->users['fixture.member']['login_aliases'] === []);
    $backend->fail = true;
    AVPVH_DB::ensure_identity(1, 'email', 'retry@example.test', false, true);
    check('directory outage keeps ownership proof for retry', AVPVH_DB::get_identity_by_email('retry@example.test')->verified_at !== null && $backend->users['fixture.member']['login_aliases'] === []);
    $backend->fail = false;
    AVPVH_Login_Aliases::sync_member(1);
    check('retry applies the confirmed address after recovery', $backend->users['fixture.member']['login_aliases'] === ['retry@example.test']);
    $wpdb->fail_delete = true;
    $retry = AVPVH_DB::get_identity_by_email('retry@example.test');
    check('SQL failure never reports a successful removal', !AVPVH_DB::delete_identity_by_id(1, (int) $retry->id));
    $wpdb->fail_delete = false;
    AVPVH_Login_Aliases::sync_member(1);
    check('failed SQL removal can be reconciled', $backend->users['fixture.member']['login_aliases'] === ['retry@example.test']);
    $backend->users['fixture.member']['login_aliases'] = [];
    check('scheduled backfill repairs existing verified aliases', AVPVH_Login_Aliases::sync_all()['failed'] === 0 && $backend->users['fixture.member']['login_aliases'] === ['retry@example.test']);
    $backend->users['fixture.member']['login_aliases'] = [];
    $backend->fail = true;
    check('scheduled sync reports failures for later retry', AVPVH_Login_Aliases::sync_all()['failed'] === 1);
    $backend->fail = false;
    check('member without directory account is skipped', AVPVH_Login_Aliases::sync_member(3) === true);
    check('all locks released', $wpdb->held === 0);
    // Imported/proxy accounts may have a contact address without a matching
    // primary identity row. Reconciliation must insert it, never repurpose
    // a verified non-primary plain-email row and lose that working login.
    $wpdb = new Alias_Test_DB();
    $backend = new Alias_Test_Backend();
    AVPVH_Directory::set_backend($backend);
    AVPVH_Directory_Cache::upsert($backend->users['fixture.member']);
    AVPVH_DB::ensure_identity(1, 'email', 'separate@example.test', false, true);
    AVPVH_DB::sync_primary_email_identity(1, 'primary@example.test');
    check('missing primary row is inserted without overwriting verified extra',
        count(AVPVH_DB::get_member_identities(1)) === 2
        && AVPVH_DB::get_identity_by_email('separate@example.test') !== null
        && $backend->users['fixture.member']['login_aliases'] === ['separate@example.test']);
    $typed = fn(): ?object => $wpdb->get_row("SELECT email, is_primary, verified_at FROM wp_avm_member_identities WHERE member_id = 2 AND is_primary = 1");
    AVPVH_DB::sync_primary_email_identity(2, 'typed@example.test', false);
    check('an admin-typed primary address is recorded unconfirmed', ($typed()->email ?? '') === 'typed@example.test' && $typed()->verified_at === null);
    AVPVH_DB::sync_primary_email_identity(2, 'typed@example.test');
    check('a password login then confirms it', $typed()->verified_at !== null);
    AVPVH_DB::sync_primary_email_identity(2, 'typed@example.test', false);
    check('typing the same address again keeps it confirmed', $typed()->verified_at !== null);
    AVPVH_DB::sync_primary_email_identity(2, 'changed@example.test', false);
    check('typing a different address replaces it, unconfirmed', ($typed()->email ?? '') === 'changed@example.test' && $typed()->verified_at === null
        && AVPVH_DB::get_identity_by_email('typed@example.test') === null);
    // Marking an address as wrong.
    $changed = (int) AVPVH_DB::get_identity_by_email('changed@example.test')->id;
    $mark = fn(): ?object => $wpdb->get_row("SELECT is_incorrect, incorrect_reason FROM wp_avm_member_identities WHERE id = $changed");
    check('the board marks an address as wrong, with a reason', AVPVH_DB::set_identity_incorrect(2, $changed, true, ' <b>bounce</b> ')
        && (int) $mark()->is_incorrect === 1 && $mark()->incorrect_reason === 'bounce'
        && AVPVH_DB::incorrect_identity_emails() === ['changed@example.test' => true]);
    AVPVH_DB::set_identity_incorrect(1, $changed, false);
    check('another member id cannot clear the mark', (int) $mark()->is_incorrect === 1);
    AVPVH_DB::ensure_identity(2, 'email', 'second@example.test', false, true);
    $second = (int) AVPVH_DB::get_identity_by_email('second@example.test')->id;
    AVPVH_DB::set_identity_incorrect(2, $second, true);
    check('a wrong address cannot become primary', !AVPVH_DB::set_primary_identity(2, $second)
        && (int) $wpdb->get_var("SELECT is_primary FROM wp_avm_member_identities WHERE id = $changed") === 1);
    check('clearing the mark also clears the reason', AVPVH_DB::set_identity_incorrect(2, $changed, false, 'ignored')
        && (int) $mark()->is_incorrect === 0 && $mark()->incorrect_reason === ''
        && AVPVH_DB::incorrect_identity_emails() === ['second@example.test' => true]);
    // Picking an address for club mail or the newsletter (member 2:
    // primary changed@ (unconfirmed), second@ marked wrong).
    $choice = fn(string $column): array => $wpdb->get_col("SELECT email FROM wp_avm_member_identities WHERE member_id = 2 AND $column = 1");
    $log_rows = fn(): array => $wpdb->get_results("SELECT field_name, old_value, new_value FROM wp_avm_member_audit_log ORDER BY id");
    AVPVH_DB::set_identity_incorrect(2, $second, false);
    $wpdb->db->exec("UPDATE wp_avm_member_identities SET verified_at = NULL WHERE id = $second");
    check('a member cannot pick an unconfirmed address, nor for an unknown purpose',
        !AVPVH_DB::set_mail_choice(2, 'newsletter', $second) && !AVPVH_DB::set_mail_choice(2, 'bogus', $second) && !$choice('use_for_newsletter'));
    $row = fn(array $fields): object => (object) ($fields + ['email' => 'a@example.test', 'verified_at' => '2026-01-01', 'alias_of' => null, 'is_incorrect' => 0, 'is_primary' => 0]);
    check('never an alias or a placeholder; the primary always, unconfirmed or not',
        !AVPVH_DB::can_pick_for_mail($row(['alias_of' => 4]), true) && !AVPVH_DB::can_pick_for_mail($row(['email' => 'x@avpvh.local']), true)
        && AVPVH_DB::can_pick_for_mail($row(['verified_at' => null, 'is_primary' => 1])) && AVPVH_DB::can_pick_for_mail($row([])));
    check('a member administrator can pick an unconfirmed one', AVPVH_DB::set_mail_choice(2, 'newsletter', $second, true)
        && $choice('use_for_newsletter') === ['second@example.test'] && !$choice('use_for_club')
        && AVPVH_DB::mail_choices('newsletter') === [2 => 'second@example.test'] && AVPVH_DB::mail_choices('club') === [] && AVPVH_DB::mail_choices('bogus') === []);
    $logged = $log_rows();
    check('the pick is logged', count($logged) === 1 && $logged[0]->field_name === 'mail_newsletter' && $logged[0]->old_value === null && $logged[0]->new_value === 'second@example.test');
    $wpdb->db->exec("UPDATE wp_avm_member_identities SET verified_at = '2026-01-02' WHERE id = $second");
    check('a confirmed address: the member picks it for club mail, separately', AVPVH_DB::set_mail_choice(2, 'club', $second)
        && $choice('use_for_club') === ['second@example.test'] && $choice('use_for_newsletter') === ['second@example.test']);
    $cleared = AVPVH_DB::set_mail_choice(2, 'club', $changed);
    $logged = $log_rows();
    check('picking the primary address clears the pick', $cleared && !$choice('use_for_club') && end($logged)->new_value === null);
    $count = count($log_rows());
    check('clearing again changes nothing and logs nothing', AVPVH_DB::set_mail_choice(2, 'club', null) && count($log_rows()) === $count);
    AVPVH_DB::set_identity_incorrect(2, $second, true);
    check('a pick marked wrong no longer counts, and cannot be picked', AVPVH_DB::mail_choices('newsletter') === []
        && !AVPVH_DB::set_mail_choice(2, 'club', $second));
    AVPVH_DB::set_identity_incorrect(2, $second, false);
    check('another member\'s address cannot be picked', !AVPVH_DB::set_mail_choice(1, 'club', $second));
    AVPVH_DB::delete_identity_by_id(2, $second, true);
    check('removing the picked address removes the pick', AVPVH_DB::mail_choices('newsletter') === []);
    $wpdb->fail_write = true;
    $before = $backend->writes;
    check('failed identity storage does not publish an alias', !AVPVH_DB::ensure_identity(1, 'email', 'unsaved@example.test', false, true)
        && AVPVH_DB::get_identity_by_email('unsaved@example.test') === null && $backend->writes === $before);
} finally {
    ini_set('error_log', $previous_log);
    unlink($log);
}
echo "Login alias tests: OK\n";
