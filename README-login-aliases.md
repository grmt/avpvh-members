# Password login with verified extra addresses

Members can confirm up to three login addresses on their profile and add
confirmed aliases under each. An alias can be used to link Google or Microsoft
on the website independently of the password integration. With this
feature enabled, every verified registered address also works with the existing Authelia password. A pending confirmation or
an address merely entered by an administrator does not become an alias.
Google and Microsoft account links are separate. A provider alias alone is
never added to LDAP.

The LDAP attributes have separate purposes:

| Attribute | Purpose |
| --- | --- |
| `uid` | Canonical username; remains unchanged |
| `mail` | One primary address, used for mailing lists, correspondence and Authelia reset/2FA messages |
| `mailLocalAddress` | Verified extra addresses for finding the account at password login/reset |

Authelia returns the canonical uid after an alias lookup. Its configured
`attributes.mail` stays `mail`, so a reset requested with an extra address
still goes to the primary address. LDAP attribute order plays no role.
See [Authelia's LDAP configuration](https://www.authelia.com/configuration/first-factor/ldap/).

The plugin stores aliases through `AVPVH_Directory`, using the standard
`inetLocalMailRecipient` auxiliary object class from OpenLDAP's `misc`
schema. It never writes additional values to `mail`. The existing directory
cache and mailing-list queries continue to use only that primary value.

## Rollout after review and merge

This is opt-in. A plugin deployment alone does not change password login.
These are operational steps for the server; they are not run by activation,
CI or the plugin deploy script.

1. Back up the LDAP configuration/data and Authelia configuration using the
   host's existing backup procedure. Check whether `mailLocalAddress` and
   `inetLocalMailRecipient` are already loaded in `cn=schema,cn=config`.
   If missing, import the image's packaged `misc.ldif` with the config-admin
   bind. On the current osixia host, the file is
   `/etc/openldap/schema/misc.ldif`; some osixia versions use
   `/etc/ldap/schema/misc.ldif`. No ACL change is needed: the delegated
   avpvh-admin account already manages its own subtree and Authelia can read it.

   From `/opt/docker/scripts`, the import when the schema is absent is:

   ```sh
   docker compose exec -T openldap sh -ec '
     umask 077
     pw=$(mktemp)
     trap '\''rm -f "$pw"'\'' EXIT
     printf %s "$(cat /run/secrets/openldap_config_admin_password)" > "$pw"
     schema=/etc/openldap/schema/misc.ldif
     [ -f "$schema" ] || schema=/etc/ldap/schema/misc.ldif
     ldapadd -x -H ldap://127.0.0.1:1389 -D cn=admin,cn=config -y "$pw" -f "$schema"
   '
   ```

2. Deploy the reviewed plugin and add to the main members site's
   `wp-config.php`, before WordPress loads:

   ```php
   define('AVPVH_LDAP_LOGIN_ALIASES', true);
   ```

   This constant is for the main members site, not tenant sites.
   Backfill with WP-CLI in that site's context:

   ```sh
   wp eval '$r = AVPVH_Login_Aliases::sync_all(); echo wp_json_encode($r), PHP_EOL; if ($r["failed"]) { exit(1); }'
   ```

   Resolve any failed account before enabling lookup. The existing directory
   cron retries every 15 minutes; successful additions synchronize immediately.

3. Change only `authentication_backend.ldap.users_filter` in the host's
   Authelia configuration to:

   ```yaml
   users_filter: '(&(|({username_attribute}={input})({mail_attribute}={input})(mailLocalAddress={input}))(objectClass=person))'
   ```

   Keep `attributes.username: uid` and `attributes.mail: mail`. Validate
   the configuration with `authelia validate-config` in the Authelia
   container before restarting that service.

4. With a test account, check password login with username, primary and an
   extra verified address; an unverified/unknown address must fail. Check
   that a reset requested with an alias is delivered to the primary inbox.
   Remove an extra address and confirm it stops working. No test messages
   or member-record changes are sent/applied by the automated tests.

## Removal, failures and rollback

Removing an alias first revokes it in LDAP, then deletes the identity row.
If LDAP is unavailable or the member lock is busy, removal fails visibly
and the identity is retained. The cron read/write and removal share a
database lock, so a concurrent reconciliation cannot restore a removed
address from an old snapshot. A failed SQL deletion is reported as a
failure; the retained verified identity can be reconciled on the next run.

Choose a different primary address before removing the current primary.
That address is also LDAP's contact address and continues to be a password
login independently of the extra aliases. Choosing a new primary updates
`mail`; other verified addresses stay usable as login aliases until removed.

If LDAP is down during confirmation, ownership proof is kept and the error
is logged; password use becomes available after a successful retry. Existing
passwords, usernames and mailing addresses remain as before.

To roll back, first restore the original Authelia users filter (without
`mailLocalAddress`) and validate/restart Authelia. Then disable/remove the
constant. Do not disable alias maintenance while Authelia still accepts
aliases: later removals would leave stale LDAP aliases. The optional schema
and now-unused alias values can remain in place after lookup is disabled.

## Tests

`scripts/test-login-aliases.php` uses real identity SQL against an in-memory
SQLite database and a recording directory backend. It covers verification,
primary preservation, failed revocation, locking, retries and deletion.
Set `TEST_ALIASES_DISABLED=1` to exercise the disabled feature.
The regular PHPUnit suite also runs this disabled configuration.

`scripts/test-login-aliases-openldap.php` tests the real backend and the
Authelia lookup filter against an explicitly supplied disposable LDAP.
Set `TEST_ALIAS_LDAP_URL`, `TEST_ALIAS_LDAP_PASSWORD_FILE` and optionally
`TEST_ALIAS_LDAP_BIND_DN`. Seed `tests/fixtures/login-alias-ous.ldif`, using
`dc=nl` and a test admin bind. Before importing `misc.ldif`, run once with
`TEST_ALIAS_SCHEMA_MISSING=1` to verify atomic failure. After importing it,
run normally to check case-insensitive lookup, canonical uid/primary mail,
replacement and revocation. These tests never point at the live directory.
CI starts its own LDAP service for these checks, including a real read-only
bind whose alias write must fail. Its coverage is combined with the regular
PHPUnit report in Codecov and SonarQube Cloud.
