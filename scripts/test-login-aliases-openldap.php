<?php
declare(strict_types=1);

/**
 * Disposable LDAP only: creates/deletes fixture.alias under ou=avpvh,dc=nl.
 * Requires TEST_ALIAS_LDAP_URL, TEST_ALIAS_LDAP_PASSWORD_FILE, php-ldap,
 * an ou=people,ou=avpvh,dc=nl and a bind with permission there. Load the
 * server's misc.ldif first, or set TEST_ALIAS_SCHEMA_MISSING=1 to check
 * that an unprepared server rejects the change without partial writes.
 */
if (!extension_loaded('ldap') || !getenv('TEST_ALIAS_LDAP_URL')) {
    echo "SKIP: needs php-ldap and explicit disposable TEST_ALIAS_LDAP_URL.\n";
    exit(0);
}
define('ABSPATH', __DIR__ . '/');
define('AVPVH_LDAP_URL', getenv('TEST_ALIAS_LDAP_URL'));
define('AVPVH_LDAP_BIND_DN', getenv('TEST_ALIAS_LDAP_BIND_DN') ?: 'cn=admin,dc=nl');
define('AVPVH_LDAP_PASSWORD_FILE', getenv('TEST_ALIAS_LDAP_PASSWORD_FILE'));
class WP_Error {
    public function __construct(public string $code = '', public string $message = '', public mixed $data = null) {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($v): bool { return $v instanceof WP_Error; }
function is_email($v): bool { return filter_var($v, FILTER_VALIDATE_EMAIL) !== false; }
require dirname(__DIR__) . '/includes/class-directory.php';
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { throw new RuntimeException($label); }
}
$conn = ldap_connect(AVPVH_LDAP_URL);
ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
ldap_bind($conn, AVPVH_LDAP_BIND_DN, trim(file_get_contents(AVPVH_LDAP_PASSWORD_FILE)));
$d = new AVPVH_Directory_OpenLDAP();
check('create fixture account', $d->create_user('fixture.alias', 'primary@example.test', 'Fixture Alias') === true);
try {
    $result = $d->update_user('fixture.alias', ['login_aliases' => ['extra@example.test', 'second@example.test']]);
    if (getenv('TEST_ALIAS_SCHEMA_MISSING')) {
        check('missing schema rejects alias change', is_wp_error($result));
        $user = $d->get_user('fixture.alias');
        check('failed atomic write preserves primary and leaves no aliases', $user['mail'] === 'primary@example.test' && $user['login_aliases'] === []);
    } else {
        check('add aliases and auxiliary class atomically', $result === true);
        check('listing exposes the separate alias values', in_array('extra@example.test', $d->list_users()[0]['login_aliases'], true));
        $lookup = static function (string $input) use ($conn): array {
            // Same filter as the documented Authelia configuration. The
            // mail attribute used for reset messages remains primary only.
            $input = ldap_escape($input, '', LDAP_ESCAPE_FILTER);
            $r = ldap_search($conn, 'ou=people,ou=avpvh,dc=nl', "(&(|(uid=$input)(mail=$input)(mailLocalAddress=$input))(objectClass=person))", ['uid', 'mail']);
            return ldap_get_entries($conn, $r);
        };
        foreach (['fixture.alias', 'PRIMARY@example.test', 'extra@example.test', 'SECOND@example.test'] as $input) {
            $found = $lookup($input);
            check('username/primary/aliases resolve to the canonical account: ' . $input,
                $found['count'] === 1 && $found[0]['uid'][0] === 'fixture.alias'
                && $found[0]['mail']['count'] === 1 && $found[0]['mail'][0] === 'primary@example.test');
        }
        check('unknown address does not match', $lookup('unknown@example.test')['count'] === 0);
        check('missing account returns a directory-read error', is_wp_error($d->update_user('fixture.missing', ['login_aliases' => ['extra@example.test']])));
        check('replacing aliases is idempotent', $d->update_user('fixture.alias', ['login_aliases' => ['extra@example.test', 'second@example.test']]) === true);
        check('malformed address refused', is_wp_error($d->update_user('fixture.alias', ['login_aliases' => ['not an address']])));
        // A real bound connection with read permission but no write access
        // verifies LDAP's rejection path, without stubbing native functions.
        $dn = 'uid=fixture.alias,ou=people,ou=avpvh,dc=nl';
        ldap_mod_replace($conn, $dn, ['userPassword' => 'fixture-reader-only']);
        $reader = ldap_connect(AVPVH_LDAP_URL);
        ldap_set_option($reader, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_bind($reader, $dn, 'fixture-reader-only');
        $restricted = new AVPVH_Directory_OpenLDAP();
        (new ReflectionProperty($restricted, 'conn'))->setValue($restricted, $reader);
        $denied = $restricted->update_user('fixture.alias', ['login_aliases' => ['denied@example.test']]);
        check('read-only LDAP bind cannot replace aliases', is_wp_error($denied) && $denied->data['ldap_errno'] === 50);
        check('denied write preserves working aliases and primary', $lookup('extra@example.test')['count'] === 1 && $lookup('denied@example.test')['count'] === 0 && $d->get_user('fixture.alias')['mail'] === 'primary@example.test');
        check('remove one alias', $d->update_user('fixture.alias', ['login_aliases' => ['second@example.test']]) === true && $lookup('extra@example.test')['count'] === 0 && $lookup('second@example.test')['count'] === 1);
        check('clear all aliases', $d->update_user('fixture.alias', ['login_aliases' => []]) === true && $lookup('second@example.test')['count'] === 0);
        check('clearing again succeeds', $d->update_user('fixture.alias', ['login_aliases' => []]) === true);
        check('primary remains usable after all removals', $lookup('primary@example.test')['count'] === 1 && $d->get_user('fixture.alias')['mail'] === 'primary@example.test');
    }
} finally {
    $d->delete_user('fixture.alias');
}
echo "LDAP alias integration tests: OK\n";
