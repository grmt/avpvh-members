<?php
defined('ABSPATH') || exit;

/**
 * Verified login addresses in LDAP mailLocalAddress. mail remains the one
 * primary address used by the directory cache, mailing lists and Authelia
 * notifications. Enable only after loading misc.schema and extending
 * Authelia's users_filter (README-login-aliases.md).
 */
final class AVPVH_Login_Aliases {
    public static function enabled(): bool {
        return defined('AVPVH_LDAP_LOGIN_ALIASES') && AVPVH_LDAP_LOGIN_ALIASES === true;
    }

    public static function init(): void {
        add_action(AVPVH_Directory_Cache::CRON_HOOK, [self::class, 'sync_all'], 20);
    }

    /** @param object[] $identities @return string[] */
    public static function addresses(array $identities, string $primary): array {
        $aliases = [];
        $primary = strtolower(trim($primary));
        foreach ($identities as $identity) {
            $email = strtolower(trim((string) $identity->email));
            if (!empty($identity->verified_at) && is_email($email) && $email !== $primary) {
                $aliases[] = $email;
            }
        }
        $aliases = array_values(array_unique($aliases));
        sort($aliases, SORT_STRING);
        return $aliases;
    }

    /**
     * Serialize read + LDAP write with removals and the periodic retry. A
     * cron run must never restore an address from a snapshot taken before
     * a successful removal. The lock is scoped to this site's member.
     */
    private static function with_lock(int $member_id, callable $work): true|\WP_Error {
        global $wpdb;
        $key = hash('sha256', 'avpvh_alias:' . $wpdb->prefix . ':' . $member_id);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $key)) !== '1') {
            return new \WP_Error('avpvh_alias_lock', 'Inlogadressen zijn in gebruik. Probeer het opnieuw.');
        }
        try {
            return $work();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    /** Caller holds the member lock; identities are read inside that lock. */
    private static function write_aliases(int $member_id, ?int $omit_identity = null): true|\WP_Error {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || empty($member->lldap_user_id)) {
            return true; // No directory account yet (e.g. a visitor).
        }
        $user = AVPVH_Directory::get_user((string) $member->lldap_user_id);
        if (!$user) {
            return new \WP_Error('avpvh_alias_read', 'Kan de inlogadressen niet uit de directory lezen.');
        }
        $identities = AVPVH_DB::get_member_identities($member_id);
        if ($omit_identity !== null) {
            foreach ($identities as $identity) {
                if ((int) $identity->id === $omit_identity
                    && strtolower(trim((string) $identity->email)) === strtolower(trim($user['mail']))) {
                    // mail itself is always a password login. Removing only
                    // the identity row would falsely claim it was revoked.
                    return new \WP_Error('avpvh_alias_primary', 'Kies eerst een ander primair e-mailadres.');
                }
            }
            $identities = array_filter($identities, static fn($i) => (int) $i->id !== $omit_identity);
        }
        $wanted = self::addresses($identities, (string) $user['mail']);
        $current = $user['login_aliases'] ?? [];
        sort($current, SORT_STRING);
        return $current === $wanted ? true : AVPVH_Directory::update_user(
            (string) $member->lldap_user_id, ['login_aliases' => $wanted]
        );
    }

    public static function sync_member(int $member_id): true|\WP_Error {
        return self::enabled() ? self::with_lock($member_id, static fn() => self::write_aliases($member_id)) : true;
    }

    /** Additions remain verified if LDAP is down; cron retries the mirror. */
    public static function sync_after_change(int $member_id): void {
        $result = self::sync_member($member_id);
        if (is_wp_error($result)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational directory failure, no address or credentials
            error_log("AVPVH_Login_Aliases: member {$member_id}: " . $result->get_error_message());
        }
    }

    /** Revoke in LDAP before reporting deletion; leave SQL intact on failure. */
    public static function delete_identity(int $member_id, int $identity_id): bool {
        global $wpdb;
        $result = self::with_lock($member_id, static function () use ($member_id, $identity_id, $wpdb) {
            $result = self::write_aliases($member_id, $identity_id);
            if (is_wp_error($result)) {
                return $result;
            }
            return $wpdb->delete(
                "{$wpdb->prefix}avm_member_identities", ['id' => $identity_id, 'member_id' => $member_id], ['%d', '%d']
            ) !== false ? true : new \WP_Error('avpvh_alias_delete', 'Verwijderen is niet gelukt. Probeer het opnieuw.');
        });
        if (is_wp_error($result)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational directory failure, no address or credentials
            error_log("AVPVH_Login_Aliases: removal for member {$member_id}: " . $result->get_error_message());
        }
        return $result === true;
    }

    /** Backfill existing verified identities and retry failed additions every 15 minutes. */
    public static function sync_all(): array {
        global $wpdb;
        $result = ['synced' => 0, 'failed' => 0];
        if (!self::enabled()) {
            return $result;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name, no user input
        $ids = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}avm_members WHERE lldap_user_id IS NOT NULL AND lldap_user_id <> ''");
        foreach ($ids as $id) {
            $sync = self::sync_member((int) $id);
            $result[is_wp_error($sync) ? 'failed' : 'synced']++;
            if (is_wp_error($sync)) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational directory failure
                error_log("AVPVH_Login_Aliases: member {$id}: " . $sync->get_error_message());
            }
        }
        return $result;
    }
}
