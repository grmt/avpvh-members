<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Identity directory (accounts + groups) in OpenLDAP. Everything in the
 * plugin goes through this class; the backend interface stays so tests can
 * inject a fake (set_backend()).
 *
 * Groups are identified by name (cn). Users are plain arrays:
 * ['uid' => ..., 'mail' => ..., 'display_name' => ...].
 *
 * Every successful account write is mirrored into the local cache table
 * straight away (AVPVH_Directory_Cache), so member lists and searches stay
 * plain SQL.
 */
final class AVPVH_Directory {

    // The directory may hold more than avpvh's groups (OpenLDAP is scoped by
    // ACL, but keep the guard). Only these are PvH's to show and hand out
    // from this plugin.
    public const PVH_GROUPS = [
        'leden', 'ex-leden', 'ere-leden', 'bestuur', 'voorzitter',
        'secretaris', 'penningmeester', 'boek', 'bloggers', 'it-beheer',
    ];

    private static ?AVPVH_Directory_Backend $backend = null;

    public static function backend(): AVPVH_Directory_Backend {
        if (self::$backend === null) {
            self::$backend = new AVPVH_Directory_OpenLDAP();
        }
        return self::$backend;
    }

    /** For tests: inject a backend. */
    public static function set_backend(?AVPVH_Directory_Backend $backend): void {
        self::$backend = $backend;
    }

    public static function is_pvh_group(string $name): bool {
        $allowed = (array) apply_filters('avpvh_pvh_groups', self::PVH_GROUPS);
        return in_array(strtolower($name), $allowed, true);
    }

    /** @param string[] $names */
    public static function only_pvh_groups(array $names): array {
        return array_values(array_filter($names, static fn($n) => self::is_pvh_group((string) $n)));
    }

    public static function get_user(string $uid): ?array {
        return self::backend()->get_user($uid);
    }

    public static function user_exists(string $uid): bool {
        return self::get_user($uid) !== null;
    }

    public static function create_user(string $uid, string $mail, string $display_name): true|\WP_Error {
        return self::with_available_mail($uid, $mail, static function () use ($uid, $mail, $display_name) {
            $result = self::backend()->create_user($uid, $mail, $display_name);
            if ($result === true) {
                AVPVH_Directory_Cache::upsert(['uid' => $uid, 'mail' => $mail, 'display_name' => $display_name]);
            }
            return $result;
        });
    }

    private static function with_available_mail(string $uid, string $mail, callable $write): true|\WP_Error {
        if ($mail === '' || !class_exists('AVPVH_Login_Aliases')) {
            return $write();
        }
        return AVPVH_Login_Aliases::with_address_lock($mail, static function () use ($uid, $mail, $write) {
            $owner = AVPVH_DB::get_identity_by_email($mail);
            if (($owner && (!empty($owner->alias_of) || strcasecmp((string) $owner->lldap_user_id, $uid) !== 0))
                || !AVPVH_Login_Aliases::directory_available($mail, $uid)) {
                return new \WP_Error('avpvh_mail_conflict', 'Dit e-mailadres kan niet als contactadres worden gebruikt.');
            }
            return $write();
        });
    }

    /** @param array{mail?: string, display_name?: string, login_aliases?: string[]} $fields */
    public static function update_user(string $uid, array $fields): true|\WP_Error {
        $fields = array_intersect_key($fields, ['mail' => 1, 'display_name' => 1, 'login_aliases' => 1]);
        if (!$fields) {
            return true;
        }
        $result = self::with_available_mail($uid, $fields['mail'] ?? '', static function () use ($uid, $fields) {
            $result = self::backend()->update_user($uid, $fields);
            if ($result === true) {
                AVPVH_Directory_Cache::refresh_user($uid);
            }
            return $result;
        });
        if ($result === true && array_key_exists('mail', $fields)
            && class_exists('AVPVH_Login_Aliases') && AVPVH_Login_Aliases::enabled()) {
            $member = AVPVH_DB::get_member_by_lldap_uid($uid);
            if ($member) {
                AVPVH_Login_Aliases::sync_after_change((int) $member->id);
            }
        }
        return $result;
    }

    public static function delete_user(string $uid): true|\WP_Error {
        $result = self::backend()->delete_user($uid);
        if ($result === true) {
            AVPVH_Directory_Cache::delete($uid);
        }
        return $result;
    }

    /** @return string[]|\WP_Error group names */
    public static function list_groups(): array|\WP_Error {
        return self::backend()->list_groups();
    }

    /** @return string[]|\WP_Error group names */
    public static function get_user_groups(string $uid): array|\WP_Error {
        return self::backend()->get_user_groups($uid);
    }

    /** @return array<string, string[]>|\WP_Error uid => group names */
    public static function get_all_group_memberships(): array|\WP_Error {
        return self::backend()->get_all_group_memberships();
    }

    public static function add_to_group(string $uid, string $group): true|\WP_Error {
        return self::backend()->add_to_group($uid, strtolower($group));
    }

    public static function remove_from_group(string $uid, string $group): true|\WP_Error {
        return self::backend()->remove_from_group($uid, strtolower($group));
    }

    /** @return array<int, array{uid: string, mail: string, display_name: string}>|\WP_Error */
    public static function list_users(): array|\WP_Error {
        return self::backend()->list_users();
    }

    public static function test_connection(): true|\WP_Error {
        return self::backend()->test_connection();
    }

    /** Clears the per-user and all-members group caches after a group change. */
    public static function forget_groups(string ...$uids): void {
        if (class_exists('AVPVH_Roles')) {
            AVPVH_Roles::forget_elevated_groups(...$uids);
        }
        foreach ($uids as $uid) {
            delete_transient('avpvh_dir_groups_' . strtolower($uid));
        }
        delete_transient('avpvh_all_group_memberships');
    }

    /** Cached (15 min) group names of one user; [] on error. */
    public static function cached_user_groups(string $uid): array {
        $key = 'avpvh_dir_groups_' . strtolower($uid);
        $groups = get_transient($key);
        if (!is_array($groups)) {
            $result = self::get_user_groups($uid);
            $groups = is_wp_error($result) ? [] : $result;
            set_transient($key, $groups, is_wp_error($result) ? MINUTE_IN_SECONDS : 15 * MINUTE_IN_SECONDS);
        }
        return $groups;
    }

    /** Cached (15 min) uid => group names for everyone; [] on error. */
    public static function cached_all_group_memberships(): array {
        $map = get_transient('avpvh_all_group_memberships');
        if (!is_array($map)) {
            $result = self::get_all_group_memberships();
            $map = is_wp_error($result) ? [] : $result;
            set_transient('avpvh_all_group_memberships', $map, is_wp_error($result) ? MINUTE_IN_SECONDS : 15 * MINUTE_IN_SECONDS);
        }
        return $map;
    }
}

interface AVPVH_Directory_Backend {
    public function get_user(string $uid): ?array;
    public function create_user(string $uid, string $mail, string $display_name): true|\WP_Error;
    public function update_user(string $uid, array $fields): true|\WP_Error;
    public function delete_user(string $uid): true|\WP_Error;
    public function list_groups(): array|\WP_Error;
    public function get_user_groups(string $uid): array|\WP_Error;
    public function get_all_group_memberships(): array|\WP_Error;
    public function add_to_group(string $uid, string $group): true|\WP_Error;
    public function remove_from_group(string $uid, string $group): true|\WP_Error;
    public function list_users(): array|\WP_Error;
    public function test_connection(): true|\WP_Error;
}

/**
 * OpenLDAP backend (php-ldap). Binds as cn=avpvh-admin,dc=nl, which may
 * manage ou=avpvh,dc=nl and nothing else (docker-scripts
 * openldap-avpvh-admin.sh). Configuration, all optional:
 *   AVPVH_LDAP_URL            ldap://openldap:1389
 *   AVPVH_LDAP_BIND_DN        cn=avpvh-admin,dc=nl
 *   AVPVH_LDAP_PASSWORD_FILE  /run/secrets/openldap_avpvh_admin_password
 *   AVPVH_LDAP_BASE           ou=avpvh,dc=nl
 *
 * Groups are groupOfNames under ou=groups (member is mandatory), people are
 * inetOrgPerson under ou=people. A group that would become empty keeps the
 * placeholder cn=vacant,<base> as its only member instead.
 */
final class AVPVH_Directory_OpenLDAP implements AVPVH_Directory_Backend {

    private const USER_FILTER = '(objectClass=inetOrgPerson)';
    private const NO_SUCH_OBJECT   = 32;
    private const NO_SUCH_ATTRIBUTE = 16;
    private const ALREADY_EXISTS   = 68;
    private const VALUE_EXISTS     = 20;

    /** @var \LDAP\Connection|null */
    private $conn = null;

    private bool $has_ldap;

    /**
     * Without the ldap extension (a test site) every call returns a
     * WP_Error instead of a fatal error. $has_ldap: null checks for the
     * extension; a test passes false to act as if it is missing.
     */
    public function __construct(?bool $has_ldap = null) {
        $this->has_ldap = $has_ldap ?? function_exists('ldap_connect');
    }

    private static function conf(string $name, string $default): string {
        return defined($name) ? (string) constant($name) : $default;
    }

    private function base(): string {
        return self::conf('AVPVH_LDAP_BASE', 'ou=avpvh,dc=nl');
    }

    private function people_dn(): string {
        return 'ou=people,' . $this->base();
    }

    private function groups_dn(): string {
        return 'ou=groups,' . $this->base();
    }

    private function vacant_dn(): string {
        return 'cn=vacant,' . $this->base();
    }

    private function user_dn(string $uid): string {
        return 'uid=' . $this->escape(strtolower($uid)) . ',' . $this->people_dn();
    }

    private function group_dn(string $group): string {
        return 'cn=' . $this->escape(strtolower($group)) . ',' . $this->groups_dn();
    }

    /**
     * ldap_escape() for a DN value, or for a filter value. Without the ldap
     * extension it returns '': the call then stops at connection() with its
     * own error, rather than a fatal error here.
     */
    private function escape(string $value, bool $for_filter = false): string {
        if (!$this->has_ldap) {
            return '';
        }
        return ldap_escape($value, '', $for_filter ? LDAP_ESCAPE_FILTER : LDAP_ESCAPE_DN);
    }

    /** uid from a member DN under ou=people of our base, or null (placeholder, other subtree). */
    private function uid_from_dn(string $dn): ?string {
        $suffix = ',' . strtolower($this->people_dn());
        $dn = strtolower(trim($dn));
        if (!str_starts_with($dn, 'uid=') || !str_ends_with($dn, $suffix)) {
            return null;
        }
        $rdn_value = substr($dn, 4, -strlen($suffix));
        return str_contains($rdn_value, ',') ? null : $rdn_value;
    }

    private function error(string $what): \WP_Error {
        $code = $this->conn ? ldap_errno($this->conn) : -1;
        $msg  = $this->conn ? ldap_error($this->conn) : 'geen verbinding';
        return new \WP_Error('avpvh_ldap', "{$what}: {$msg}", ['ldap_errno' => $code]);
    }

    /** @return \LDAP\Connection|\WP_Error */
    private function connection() {
        if ($this->conn) {
            return $this->conn;
        }
        if (!$this->has_ldap) {
            return new \WP_Error('avpvh_ldap', 'De PHP ldap-extensie ontbreekt.');
        }
        $file = self::conf('AVPVH_LDAP_PASSWORD_FILE', '/run/secrets/openldap_avpvh_admin_password');
        $password = is_readable($file) ? trim((string) file_get_contents($file)) : '';
        if ($password === '') {
            return new \WP_Error('avpvh_ldap', 'Wachtwoord voor de directory-koppeling ontbreekt.');
        }
        $conn = ldap_connect(self::conf('AVPVH_LDAP_URL', 'ldap://openldap:1389'));
        if (!$conn) {
            return new \WP_Error('avpvh_ldap', 'Kan geen verbinding maken met de directory.');
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 5);
        $this->conn = $conn;
        if (!@ldap_bind($conn, self::conf('AVPVH_LDAP_BIND_DN', 'cn=avpvh-admin,dc=nl'), $password)) {
            $err = $this->error('Aanmelden bij de directory mislukt');
            $this->conn = null;
            return $err;
        }
        return $conn;
    }

    /**
     * One-level search with paging (OpenLDAP's default size limit is 500,
     * close to the number of members).
     * @return array<int, array<string, mixed>>|\WP_Error ldap_get_entries-style entries
     */
    private function search(string $base, string $filter, array $attrs): array|\WP_Error {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        $entries = [];
        $cookie  = '';
        do {
            $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 200, 'cookie' => $cookie]]];
            $result = @ldap_search($conn, $base, $filter, $attrs, 0, -1, -1, LDAP_DEREF_NEVER, $controls);
            if ($result === false) {
                if (ldap_errno($conn) === self::NO_SUCH_OBJECT) {
                    return [];
                }
                return $this->error('Zoeken in de directory mislukt');
            }
            $errcode = $dn = $errmsg = $refs = null;
            $resp_controls = [];
            ldap_parse_result($conn, $result, $errcode, $dn, $errmsg, $refs, $resp_controls);
            $page = ldap_get_entries($conn, $result);
            for ($i = 0; $i < ($page['count'] ?? 0); $i++) {
                $entries[] = $page[$i];
            }
            $cookie = $resp_controls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
        } while ($cookie !== '' && $cookie !== null);
        return $entries;
    }

    private static function first(array $entry, string $attr): string {
        $attr = strtolower($attr);
        return isset($entry[$attr][0]) ? (string) $entry[$attr][0] : '';
    }

    private static function user_from_entry(array $entry): array {
        $display = self::first($entry, 'displayName') ?: self::first($entry, 'cn');
        $aliases = [];
        for ($i = 0; $i < ($entry['maillocaladdress']['count'] ?? 0); $i++) {
            $aliases[] = strtolower(trim((string) $entry['maillocaladdress'][$i]));
        }
        return ['uid' => strtolower(self::first($entry, 'uid')), 'mail' => self::first($entry, 'mail'), 'display_name' => $display, 'login_aliases' => $aliases];
    }

    public function get_user(string $uid): ?array {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return null;
        }
        $result = @ldap_read($conn, $this->user_dn($uid), self::USER_FILTER, ['uid', 'mail', 'displayName', 'cn', 'mailLocalAddress']);
        if ($result === false) {
            return null;
        }
        $entries = ldap_get_entries($conn, $result);
        return ($entries['count'] ?? 0) > 0 ? self::user_from_entry($entries[0]) : null;
    }

    public function create_user(string $uid, string $mail, string $display_name): true|\WP_Error {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        $display_name = trim($display_name) !== '' ? trim($display_name) : $uid;
        $parts = preg_split('/\s+/', $display_name);
        $entry = [
            'objectClass' => ['inetOrgPerson'],
            'uid'         => strtolower($uid),
            'cn'          => $display_name,
            'sn'          => (string) end($parts),
            'displayName' => $display_name,
        ];
        if ($mail !== '') {
            $entry['mail'] = $mail;
        }
        if (!@ldap_add($conn, $this->user_dn($uid), $entry)) {
            return $this->error(ldap_errno($conn) === self::ALREADY_EXISTS ? 'Account bestaat al' : 'Account aanmaken mislukt');
        }
        return true;
    }

    /** @param string[] $aliases */
    private function update_login_aliases(\LDAP\Connection $conn, string $uid, array $aliases): true|\WP_Error {
        // A separate attribute keeps mail single-valued for mailings and
        // Authelia's reset/2FA messages. Add the auxiliary object class and
        // replace/remove its aliases in one atomic LDAP modification.
        $aliases = array_values(array_unique(array_map(
            static fn($mail) => strtolower(trim((string) $mail)), $aliases
        )));
        foreach ($aliases as $alias) {
            if (!is_email($alias)) {
                return new \WP_Error('avpvh_alias', 'Ongeldig inlog-e-mailadres.');
            }
        }
        $result = @ldap_read($conn, $this->user_dn($uid), self::USER_FILTER, ['objectClass', 'mailLocalAddress']);
        if ($result === false) {
            return $this->error('Inlogadressen lezen mislukt');
        }
        $entry = ldap_get_entries($conn, $result)[0] ?? [];
        $classes = array_map('strtolower', array_filter($entry['objectclass'] ?? [], 'is_string'));
        $batch = [];
        if ($aliases && !in_array('inetlocalmailrecipient', $classes, true)) {
            $batch[] = ['attrib' => 'objectClass', 'modtype' => LDAP_MODIFY_BATCH_ADD, 'values' => ['inetLocalMailRecipient']];
        }
        if ($aliases) {
            $batch[] = ['attrib' => 'mailLocalAddress', 'modtype' => LDAP_MODIFY_BATCH_REPLACE, 'values' => $aliases];
        } elseif (!empty($entry['maillocaladdress']['count'])) {
            $batch[] = ['attrib' => 'mailLocalAddress', 'modtype' => LDAP_MODIFY_BATCH_REMOVE_ALL];
        }
        return $batch && !@ldap_modify_batch($conn, $this->user_dn($uid), $batch)
            ? $this->error('Inlogadressen bijwerken mislukt') : true;
    }

    public function update_user(string $uid, array $fields): true|\WP_Error {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        $aliases_result = array_key_exists('login_aliases', $fields)
            ? $this->update_login_aliases($conn, $uid, (array) $fields['login_aliases']) : true;
        if (is_wp_error($aliases_result)) {
            return $aliases_result;
        }
        $mods = [];
        if (array_key_exists('display_name', $fields) && trim((string) $fields['display_name']) !== '') {
            $mods['displayName'] = trim((string) $fields['display_name']);
            $mods['cn'] = $mods['displayName'];
        }
        if (array_key_exists('mail', $fields)) {
            if ((string) $fields['mail'] === '') {
                $user = $this->get_user($uid);
                if ($user && $user['mail'] !== '' && !@ldap_mod_del($conn, $this->user_dn($uid), ['mail' => []])) {
                    return $this->error('E-mailadres wissen mislukt');
                }
            } else {
                $mods['mail'] = (string) $fields['mail'];
            }
        }
        if ($mods && !@ldap_mod_replace($conn, $this->user_dn($uid), $mods)) {
            return $this->error('Account bijwerken mislukt');
        }
        return true;
    }

    public function delete_user(string $uid): true|\WP_Error {
        $groups = $this->get_user_groups($uid);
        if (is_wp_error($groups)) {
            return $groups;
        }
        foreach ($groups as $group) {
            $removed = $this->remove_from_group($uid, $group);
            if (is_wp_error($removed)) {
                return $removed;
            }
        }
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        if (!@ldap_delete($conn, $this->user_dn($uid)) && ldap_errno($conn) !== self::NO_SUCH_OBJECT) {
            return $this->error('Account verwijderen mislukt');
        }
        return true;
    }

    public function list_groups(): array|\WP_Error {
        $entries = $this->search($this->groups_dn(), '(objectClass=groupOfNames)', ['cn']);
        if (is_wp_error($entries)) {
            return $entries;
        }
        $names = array_map(static fn($e) => strtolower(self::first($e, 'cn')), $entries);
        sort($names);
        return $names;
    }

    public function get_user_groups(string $uid): array|\WP_Error {
        $filter = '(&(objectClass=groupOfNames)(member=' . $this->escape($this->user_dn($uid), true) . '))';
        $entries = $this->search($this->groups_dn(), $filter, ['cn']);
        if (is_wp_error($entries)) {
            return $entries;
        }
        $names = array_map(static fn($e) => strtolower(self::first($e, 'cn')), $entries);
        sort($names);
        return $names;
    }

    public function get_all_group_memberships(): array|\WP_Error {
        $entries = $this->search($this->groups_dn(), '(objectClass=groupOfNames)', ['cn', 'member']);
        if (is_wp_error($entries)) {
            return $entries;
        }
        $map = [];
        foreach ($entries as $entry) {
            $group = strtolower(self::first($entry, 'cn'));
            for ($i = 0; $i < ($entry['member']['count'] ?? 0); $i++) {
                $uid = $this->uid_from_dn((string) $entry['member'][$i]);
                if ($uid !== null) {
                    $map[$uid][] = $group;
                }
            }
        }
        ksort($map);
        return $map;
    }

    /** @return string[]|\WP_Error lowercase member DNs */
    private function group_members(string $group): array|\WP_Error {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        $result = @ldap_read($conn, $this->group_dn($group), '(objectClass=groupOfNames)', ['member']);
        if ($result === false) {
            return ldap_errno($conn) === self::NO_SUCH_OBJECT
                ? new \WP_Error('avpvh_no_group', "Groep \"{$group}\" niet gevonden.")
                : $this->error('Groep lezen mislukt');
        }
        $entries = ldap_get_entries($conn, $result);
        $members = [];
        for ($i = 0; $i < ($entries[0]['member']['count'] ?? 0); $i++) {
            $members[] = strtolower((string) $entries[0]['member'][$i]);
        }
        return $members;
    }

    public function add_to_group(string $uid, string $group): true|\WP_Error {
        $members = $this->group_members($group);
        if (is_wp_error($members)) {
            return $members;
        }
        $conn    = $this->connection();
        $user_dn = strtolower($this->user_dn($uid));
        $vacant  = strtolower($this->vacant_dn());
        $batch   = [];
        if (!in_array($user_dn, $members, true)) {
            $batch[] = ['attrib' => 'member', 'modtype' => LDAP_MODIFY_BATCH_ADD, 'values' => [$this->user_dn($uid)]];
        }
        if (in_array($vacant, $members, true)) {
            $batch[] = ['attrib' => 'member', 'modtype' => LDAP_MODIFY_BATCH_REMOVE, 'values' => [$this->vacant_dn()]];
        }
        if ($batch && !@ldap_modify_batch($conn, $this->group_dn($group), $batch) && ldap_errno($conn) !== self::VALUE_EXISTS) {
            return $this->error('Toevoegen aan groep mislukt');
        }
        return true;
    }

    public function remove_from_group(string $uid, string $group): true|\WP_Error {
        $members = $this->group_members($group);
        if (is_wp_error($members)) {
            return $members;
        }
        $user_dn = strtolower($this->user_dn($uid));
        if (!in_array($user_dn, $members, true)) {
            return true;
        }
        $conn  = $this->connection();
        $batch = [];
        // groupOfNames needs at least one member: the last one out leaves
        // the placeholder behind (vacant bestuursfunctie).
        if (count($members) === 1) {
            $batch[] = ['attrib' => 'member', 'modtype' => LDAP_MODIFY_BATCH_ADD, 'values' => [$this->vacant_dn()]];
        }
        $batch[] = ['attrib' => 'member', 'modtype' => LDAP_MODIFY_BATCH_REMOVE, 'values' => [$this->user_dn($uid)]];
        if (!@ldap_modify_batch($conn, $this->group_dn($group), $batch) && ldap_errno($conn) !== self::NO_SUCH_ATTRIBUTE) {
            return $this->error('Verwijderen uit groep mislukt');
        }
        return true;
    }

    public function list_users(): array|\WP_Error {
        $entries = $this->search($this->people_dn(), self::USER_FILTER, ['uid', 'mail', 'displayName', 'cn', 'mailLocalAddress']);
        if (is_wp_error($entries)) {
            return $entries;
        }
        return array_values(array_filter(array_map([self::class, 'user_from_entry'], $entries), static fn($u) => $u['uid'] !== ''));
    }

    public function test_connection(): true|\WP_Error {
        $conn = $this->connection();
        if (is_wp_error($conn)) {
            return $conn;
        }
        $result = @ldap_read($conn, $this->base(), '(objectClass=*)', ['ou']);
        return $result === false ? $this->error('Directory niet leesbaar') : true;
    }
}
