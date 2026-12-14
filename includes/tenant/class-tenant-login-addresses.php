<?php
/**
 * Extra login addresses on a tenant site: an e-mail address that a member
 * proved to own (confirmation link) and that a site administrator added
 * to the member's directory account. Google or Microsoft login with that
 * address then finds the account, as if the address were its LDAP mail.
 *
 * Only the address points at the account; access still comes from the
 * account's groups in the directory, so a person removed from the member
 * group no longer gets in with an extra address either.
 *
 * The addresses of one site are a handful, kept in one option (not
 * autoloaded), keyed by the lowercase address so each is used once.
 * Pending confirmations are transients keyed by a hash of the token.
 * Nothing here touches the directory or another site's data.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_Tenant_Login_Addresses {

    const OPTION       = 'avpvh_tenant_login_addresses';
    const TOKEN_PREFIX = 'avpvh_tenant_address_';
    const TOKEN_TTL    = 7 * 86400;

    public static function normalize(string $email): string {
        return strtolower(trim($email));
    }

    /** @return array<string, array{uid: string, added_by: string, added_at: int}> by address */
    public static function all(): array {
        $stored = get_option(self::OPTION, []);
        return is_array($stored) ? $stored : [];
    }

    /** The uid whose extra address this is, or null. */
    public static function uid_for(string $email): ?string {
        $uid = self::all()[self::normalize($email)]['uid'] ?? null;
        return is_string($uid) && $uid !== '' ? $uid : null;
    }

    /**
     * Adds a confirmed address; false when the address is already in use.
     * The caller has checked that the directory does not have it.
     */
    public static function add(string $uid, string $email, string $added_by): bool {
        $email = self::normalize($email);
        $all = self::all();
        if ($email === '' || isset($all[$email])) {
            return false;
        }
        $all[$email] = ['uid' => strtolower($uid), 'added_by' => $added_by, 'added_at' => time()];
        ksort($all);
        return update_option(self::OPTION, $all, false);
    }

    /** @return array{uid: string, added_by: string, added_at: int}|null the removed entry */
    public static function remove(string $email): ?array {
        $email = self::normalize($email);
        $all = self::all();
        if (!isset($all[$email])) {
            return null;
        }
        $entry = $all[$email];
        unset($all[$email]);
        update_option(self::OPTION, $all, false);
        return $entry;
    }

    /** A confirmation token for adding $payload (uid, email, added_by). */
    public static function request(array $payload): string {
        $token = bin2hex(random_bytes(32));
        set_transient(self::token_key($token), $payload, self::TOKEN_TTL);
        return $token;
    }

    /** The pending addition of a token, without using it up. */
    public static function pending(string $token): ?array {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $payload = get_transient(self::token_key($token));
        return is_array($payload) && isset($payload['uid'], $payload['email']) ? $payload : null;
    }

    /** Uses a token up; false when it was already used (or expired). */
    public static function consume(string $token): bool {
        return self::pending($token) !== null && delete_transient(self::token_key($token));
    }

    /** Hashed, so raw tokens stay out of wp_options. */
    private static function token_key(string $token): string {
        return self::TOKEN_PREFIX . hash('sha256', $token);
    }

    /**
     * The account behind an address a provider verified: the directory's
     * own mail first; only when no account has it, an extra address. An
     * ambiguous or failed lookup is not overruled by an extra address.
     *
     * @return array{status: string, uid?: string, dn?: string, email?: string, name?: string, groups?: string[]}
     */
    public static function resolve(AVPVH_Tenant_Directory $directory, string $email): array {
        $identity = $directory->find_by_email($email);
        if ($identity['status'] !== AVPVH_Tenant_Directory::NONE) {
            return $identity;
        }
        $uid = self::uid_for($email);
        return $uid !== null ? $directory->find_by_uid($uid) : $identity;
    }
}
