<?php
declare(strict_types=1);

/**
 * The OpenLDAP backend on a site without the PHP ldap extension (a test
 * site): every call returns a WP_Error (get_user null), never a fatal
 * error, and cached_user_groups() gives [] so pages still load.
 * The backend is built with has_ldap false, so this also runs where the
 * extension is loaded (CI).
 */
define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public $data = null) {}
        public function get_error_message(): string { return $this->message; }
    }
}
function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
function apply_filters(string $hook, $value) { return $value; }
function get_transient(string $key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; return true; }
function is_email(string $mail): bool { return str_contains($mail, '@'); }

require __DIR__ . '/../includes/class-directory.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}
function missing_ldap($result): bool {
    return is_wp_error($result) && $result->get_error_message() === 'De PHP ldap-extensie ontbreekt.';
}

$d = new AVPVH_Directory_OpenLDAP(false);
check('get_user: null', $d->get_user('fictief.voorbeeld') === null);
check('create_user: error', is_wp_error($d->create_user('fictief.voorbeeld', 'lid@example.test', 'Fictief Voorbeeld')));
check('update_user: error', is_wp_error($d->update_user('fictief.voorbeeld', ['display_name' => 'Fictief'])));
check('delete_user: error', is_wp_error($d->delete_user('fictief.voorbeeld')));
check('list_groups: missing extension', missing_ldap($d->list_groups()));
check('get_user_groups: missing extension', missing_ldap($d->get_user_groups('fictief.voorbeeld')));
check('get_all_group_memberships: missing extension', missing_ldap($d->get_all_group_memberships()));
check('add_to_group: missing extension', missing_ldap($d->add_to_group('fictief.voorbeeld', 'leden')));
check('remove_from_group: missing extension', missing_ldap($d->remove_from_group('fictief.voorbeeld', 'leden')));
check('list_users: missing extension', missing_ldap($d->list_users()));
check('test_connection: missing extension', missing_ldap($d->test_connection()));

// Where the extension is loaded (CI), the DNs and the filter value are
// still escaped. No server is needed: these are built before connecting.
if (extension_loaded('ldap')) {
    $with = new AVPVH_Directory_OpenLDAP();
    $dn = static fn(string $method, string $value): string => (new ReflectionMethod($with, $method))->invoke($with, $value);
    check('with ldap: a user DN is escaped', $dn('user_dn', 'A,b') === 'uid=a\\2cb,ou=people,ou=avpvh,dc=nl');
    check('with ldap: a group DN is escaped', $dn('group_dn', 'x+y') === 'cn=x\\2by,ou=groups,ou=avpvh,dc=nl');
    check('with ldap: a filter value is escaped', (new ReflectionMethod($with, 'escape'))->invoke($with, 'a*b', true) === 'a\\2ab');
}

AVPVH_Directory::set_backend($d);
check('cached_user_groups: no groups, a page still loads', AVPVH_Directory::cached_user_groups('fictief.voorbeeld') === []);
check('the empty result is cached', ($GLOBALS['transients']['avpvh_dir_groups_fictief.voorbeeld'] ?? null) === []);

echo $failures ? "FAIL: {$failures}\n" : "Directory without ldap tests: OK\n";
exit($failures ? 1 : 0);
