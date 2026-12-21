<?php
/**
 * Asks Authelia, server to server, who the visitor is.
 *
 * The visitor's Authelia session cookie is replayed against Authelia's
 * auth-request endpoint for the identity probe URL (an Authelia one_factor
 * rule without group restriction). Authelia answers 200 with Remote-User,
 * Remote-Groups, Remote-Email and Remote-Name, or 401/403. Nothing is
 * taken from headers the client sent, so a spoofed Remote-User or
 * Remote-Groups header has no effect, and the site needs no LDAP access.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_Tenant_Identity {

    const OK        = 'ok';
    const ANONYMOUS = 'anonymous';
    const ERROR     = 'error';

    /**
     * @return array{status: string, uid?: string, groups?: string[], email?: string, name?: string}
     */
    public static function probe(AVPVH_Tenant_Config $config, ?string $target_url = null): array {
        $cookie_name = (string) $config->get('authelia_session_cookie');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- replayed to Authelia byte for byte; sanitize_text_field() would drop %xx octets, unsafe bytes are rejected below
        $session = (string) wp_unslash($_COOKIE[$cookie_name] ?? '');
        if ($session === '' || preg_match('/[\x00-\x20\x22\x2c\x3b\x5c\x7f]/', $session)) {
            return ['status' => self::ANONYMOUS, 'http' => 0]; // Authelia not asked
        }

        $response = wp_remote_get((string) $config->get('authelia_authz_url'), [
            'timeout'     => 5,
            'redirection' => 0,
            'headers'     => [
                'X-Original-Method' => 'GET',
                'X-Original-URL'    => $target_url ?? $config->identity_probe_url(),
                'X-Forwarded-For'   => sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')),
                'Cookie'            => $cookie_name . '=' . $session,
            ],
        ]);
        return self::interpret($response);
    }

    /**
     * For the log when a login arrives without a session: how many cookies
     * named $name the browser sent and how long each value is, from the raw
     * Cookie header (PHP's $_COOKIE keeps only one of duplicates). Never the
     * values. "2:32,0" = two cookies, of 32 and 0 characters; "0" = none.
     */
    public static function cookie_shape(string $name): string {
        $lengths = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only split to count lengths for the log; no value is used
        foreach (explode(';', (string) wp_unslash($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
            $parts = explode('=', $pair, 2);
            if (trim($parts[0]) === $name) {
                $lengths[] = strlen(trim($parts[1] ?? ''));
            }
        }
        return $lengths ? count($lengths) . ':' . implode(',', $lengths) : '0';
    }

    /**
     * Verifies against Authelia's two_factor-gated /wp-admin/ URL that the
     * current Authelia session has completed 2FA before granting administrator.
     *
     * @return array{status: string, uid?: string, groups?: string[], email?: string, name?: string}
     */
    public static function probe_admin_2fa(AVPVH_Tenant_Config $config): array {
        $admin_url = 'https://' . $config->get('canonical_host') . '/wp-admin/';
        return self::probe($config, $admin_url);
    }

    /** Turns an auth-request response (or WP_Error) into an identity. */
    public static function interpret(mixed $response): array {
        if (is_wp_error($response)) {
            return ['status' => self::ERROR];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        // 302 is what Authelia answers when it would redirect to its portal.
        if (in_array($code, [401, 302, 403], true)) {
            return ['status' => self::ANONYMOUS, 'http' => $code];
        }
        if ($code !== 200) {
            return ['status' => self::ERROR];
        }

        $uid = strtolower(trim((string) wp_remote_retrieve_header($response, 'remote-user')));
        if (!preg_match('/^[a-z0-9][a-z0-9._@-]{0,99}$/', $uid)) {
            // 200 without a user means the probe URL is not protected by a
            // one_factor rule: a configuration error, never "logged in".
            return ['status' => self::ERROR];
        }
        $groups = array_values(array_filter(array_map(
            static fn(string $group): string => strtolower(trim($group)),
            explode(',', (string) wp_remote_retrieve_header($response, 'remote-groups'))
        )));
        $email = sanitize_email((string) wp_remote_retrieve_header($response, 'remote-email'));
        $name  = sanitize_text_field((string) wp_remote_retrieve_header($response, 'remote-name'));

        return [
            'status' => self::OK,
            'uid'    => $uid,
            'groups' => $groups,
            'email'  => $email,
            'name'   => $name,
        ];
    }

    /** A stable, non-identifying label for logs. */
    public static function log_subject(string $uid): string {
        return substr(hash('sha256', $uid), 0, 12);
    }
}
