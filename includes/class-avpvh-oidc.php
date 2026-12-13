<?php
/**
 * The checks shared by "Inloggen met Google/Microsoft" on the main site
 * (AVPVH_OAuth) and on tenant sites (AVPVH_Tenant_OAuth):
 *
 * - state, also bound to the browser by an HttpOnly cookie, so a callback
 *   URL started in someone else's browser is refused (login CSRF);
 * - PKCE, so an intercepted code is useless without our verifier;
 * - issuer, audience, expiry, nonce and personal Microsoft tenant.
 * Main-site authentication uses the issuer and subject. A provider email
 * is only a suggestion for the separate mailbox verification step.
 *
 * The ID token comes straight from the provider's token endpoint over TLS,
 * in exchange for our client secret and the PKCE verifier, so its signature
 * need not be checked (OpenID Connect Core 3.1.3.7).
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_OIDC {

    /** The Microsoft tenant of personal accounts (hotmail.com, outlook.com, live.com). */
    const MICROSOFT_CONSUMERS = '9188040d-6c67-4c5b-b112-36a304b66dad';

    const ISSUERS = [
        'google'    => ['https://accounts.google.com', 'accounts.google.com'],
        'microsoft' => ['https://login.microsoftonline.com/' . self::MICROSOFT_CONSUMERS . '/v2.0'],
    ];

    const STATE_COOKIE = 'avpvh_oauth_state';
    const STATE_TTL    = 600;

    public static function state_cookie_name(): string {
        return is_ssl() ? '__Host-' . self::STATE_COOKIE : self::STATE_COOKIE;
    }

    /** REST cookie authentication may have already reset the current user. */
    public static function retire_browser_session(): void {
        $cookie = wp_parse_auth_cookie('', 'logged_in');
        $user_id = $cookie ? wp_validate_auth_cookie('', 'logged_in') : false;
        if ($user_id && !empty($cookie['token'])) {
            \WP_Session_Tokens::get_instance((int) $user_id)->destroy($cookie['token']);
        }
        if (is_user_logged_in()) {
            wp_logout();
        } else {
            wp_clear_auth_cookie();
        }
        wp_set_current_user(0);
    }

    public static function base64url(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * A fresh state, PKCE verifier and nonce; the state also goes into the
     * browser's cookie. Keep verifier and nonce server-side (with the state)
     * and send authorize_params() to the provider.
     *
     * @return array{state: string, verifier: string, nonce: string}
     */
    public static function begin(): array {
        $flow = [
            'state'    => self::base64url(random_bytes(32)),
            'verifier' => self::base64url(random_bytes(48)),
            'nonce'    => self::base64url(random_bytes(24)),
        ];
        // SameSite=Lax: sent along on the provider's top-level redirect back.
        self::set_cookie($flow['state'], time() + self::STATE_TTL);
        return $flow;
    }

    /** @param array{state: string, verifier: string, nonce: string} $flow */
    public static function authorize_params(array $flow): array {
        return [
            'state'                 => $flow['state'],
            'nonce'                 => $flow['nonce'],
            'code_challenge'        => self::base64url(hash('sha256', $flow['verifier'], true)),
            'code_challenge_method' => 'S256',
        ];
    }

    /**
     * Whether the state that came back is the one this browser started
     * with. Clears the cookie either way: a state is used once.
     */
    public static function state_matches_browser(string $state): bool {
        $cookie = sanitize_text_field(wp_unslash($_COOKIE[self::state_cookie_name()] ?? ''));
        self::set_cookie('', time() - 3600);
        return $state !== '' && $cookie !== '' && hash_equals($cookie, $state);
    }

    /** Transient key for a state: hashed, so the raw state isn't stored. */
    public static function state_key(string $prefix, string $state): string {
        return $prefix . hash('sha256', $state);
    }

    /** The payload of a JWT, or null. */
    public static function claims(string $jwt): ?array {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json   = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $json !== false ? json_decode($json, true) : null;
        return is_array($claims) ? $claims : null;
    }

    private static function valid_token(string $provider, ?array $claims, string $client_id, string $nonce, ?array $issuers = null): bool {
        $issuers ??= self::ISSUERS[$provider] ?? [];
        if (!$claims || $client_id === '' || !isset(self::ISSUERS[$provider])
            || !in_array($claims['iss'] ?? '', $issuers, true)
            || !in_array($client_id, (array) ($claims['aud'] ?? []), true)
            || (count((array) ($claims['aud'] ?? [])) > 1 && ($claims['azp'] ?? '') !== $client_id)
            || (isset($claims['azp']) && $claims['azp'] !== $client_id)
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || $nonce === '' || !is_string($claims['nonce'] ?? null)
            || !hash_equals($nonce, $claims['nonce'])) {
            return false;
        }
        return $provider !== 'microsoft' || ($claims['tid'] ?? '') === self::MICROSOFT_CONSUMERS;
    }

    /** @return array{subject: string, email: string}|null */
    public static function account(string $provider, ?array $claims, string $client_id, string $nonce): ?array {
        $sub = $claims['sub'] ?? null;
        if (!self::valid_token($provider, $claims, $client_id, $nonce)
            || !is_string($sub) || !preg_match('/\A[\x21-\x7e]{1,255}\z/', $sub)) {
            return null;
        }
        // Google emits two equivalent spellings. Keep sub case-sensitive
        // even on sites with case-insensitive SQL collations.
        return [
            'subject' => hash('sha256', self::ISSUERS[$provider][0] . "\0" . $sub),
            'email'   => self::email_hint($provider, $claims) ?? '',
        ];
    }

    /** Existing tenant sites have their own directory and matching policy. */
    public static function verified_email(string $provider, ?array $claims, string $client_id, string $nonce, ?array $issuers = null): ?string {
        return self::valid_token($provider, $claims, $client_id, $nonce, $issuers)
            ? self::email_hint($provider, $claims) : null;
    }

    private static function email_hint(string $provider, array $claims): ?string {
        if (!is_string($claims['email'] ?? null) || ($provider === 'google' && ($claims['email_verified'] ?? false) !== true)) {
            return null;
        }
        $email = strtolower(trim($claims['email']));
        return is_email($email) ? $email : null;
    }

    private static function set_cookie(string $value, int $expires): void {
        if (headers_sent()) {
            return;
        }
        setcookie(self::state_cookie_name(), $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
