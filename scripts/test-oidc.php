<?php
declare(strict_types=1);
ob_start();

/**
 * Ad-hoc checks for AVPVH_OIDC, the OAuth/OIDC checks shared by the main
 * site and tenant sites: which ID tokens give an address, and the state
 * cookie that binds a login to the browser that started it.
 *
 * Run:
 *   php scripts/test-oidc.php
 */

define('ABSPATH', __DIR__ . '/');

function is_email(string $email): bool {
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}
function is_ssl(): bool {
    return true;
}
function sanitize_text_field(string $text): string {
    return trim($text);
}
function wp_unslash(string $text): string {
    return $text;
}

require_once dirname(__DIR__) . '/includes/class-avpvh-oidc.php';

function check(string $label, mixed $actual, mixed $expected): void {
    echo ($actual === $expected ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if ($actual !== $expected) {
        echo '  expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL;
        exit(1);
    }
}

$google = [
    'iss' => 'https://accounts.google.com', 'aud' => 'client-1', 'exp' => time() + 300,
    'nonce' => 'n1', 'email' => 'Lid@Example.org', 'email_verified' => true,
];
$verify = fn(string $p, ?array $c, string $nonce = 'n1') => AVPVH_OIDC::verified_email($p, $c, 'client-1', $nonce);

check('google, verified: lower-cased address', $verify('google', $google), 'lid@example.org');
check('google, email_verified false: refused', $verify('google', ['email_verified' => false] + $google), null);
check('google, email_verified missing: refused', $verify('google', array_diff_key($google, ['email_verified' => 1])), null);
check('google, email_verified "true" string: refused', $verify('google', ['email_verified' => 'true'] + $google), null);
check('other audience: refused', $verify('google', ['aud' => 'client-2'] + $google), null);
check('audience as list: accepted', $verify('google', ['aud' => ['client-2', 'client-1'], 'azp' => 'client-1'] + $google), 'lid@example.org');
check('other issuer: refused', $verify('google', ['iss' => 'https://evil.example'] + $google), null);
check('expired: refused', $verify('google', ['exp' => time() - 1] + $google), null);
check('wrong nonce: refused', $verify('google', $google, 'n2'), null);
check('empty nonce on both sides: refused', $verify('google', ['nonce' => ''] + $google, ''), null);
check('no claims: refused', $verify('google', null), null);

$microsoft = [
    'iss' => 'https://login.microsoftonline.com/' . AVPVH_OIDC::MICROSOFT_CONSUMERS . '/v2.0', 'aud' => 'client-1',
    'exp' => time() + 300, 'nonce' => 'n1', 'email' => 'lid@example.org', 'tid' => AVPVH_OIDC::MICROSOFT_CONSUMERS,
];
check('microsoft personal account: accepted', $verify('microsoft', $microsoft), 'lid@example.org');
check('microsoft work/school tenant: refused', $verify('microsoft', ['tid' => '11111111-2222-3333-4444-555555555555'] + $microsoft), null);
check('microsoft, no email claim: refused', $verify('microsoft', array_diff_key($microsoft, ['email' => 1])), null);

$account = fn(array $claims) => AVPVH_OIDC::account('google', $claims + $google, 'client-1', 'n1');
$key = $account(['sub' => 'Stable'])['subject'];
check('Google issuer variants agree', $account(['iss' => 'accounts.google.com', 'sub' => 'Stable'])['subject'], $key);
check('subject comparison is case sensitive', $account(['sub' => 'stable'])['subject'] !== $key, true);
check('different issuers do not collide', AVPVH_OIDC::account('microsoft', ['sub' => 'Stable'] + $microsoft, 'client-1', 'n1')['subject'] !== $key, true);
check('unverified Google email is never suggested', $account(['sub' => 'Stable', 'email_verified' => false]), ['subject' => $key, 'email' => '']);
foreach (['', 123, ['a'], false, ' ', str_repeat('x', 256)] as $bad) {
    check('invalid subject rejected', $account(['sub' => $bad]), null);
}
check('subject cannot bypass nonce', $account(['sub' => 'Stable', 'nonce' => 'other']), null);
check('subject cannot bypass tenant', AVPVH_OIDC::account('microsoft', ['sub' => 'Stable', 'tid' => 'other'] + $microsoft, 'client-1', 'n1'), null);

$jwt = 'h.' . AVPVH_OIDC::base64url((string) json_encode($google)) . '.s';
check('claims read from a JWT payload', AVPVH_OIDC::claims($jwt)['email'] ?? null, 'Lid@Example.org');
check('not a JWT: no claims', AVPVH_OIDC::claims('abc'), null);

$flow = AVPVH_OIDC::begin();
$params = AVPVH_OIDC::authorize_params($flow);
check('PKCE challenge is S256 of the verifier', $params['code_challenge'], AVPVH_OIDC::base64url(hash('sha256', $flow['verifier'], true)));
check('state and nonce sent along', [$params['state'], $params['nonce']], [$flow['state'], $flow['nonce']]);

$_COOKIE[AVPVH_OIDC::state_cookie_name()] = $flow['state'];
check('state from this browser: accepted', AVPVH_OIDC::state_matches_browser($flow['state']), true);
$_COOKIE[AVPVH_OIDC::state_cookie_name()] = 'someone-else';
check('state started in another browser: refused', AVPVH_OIDC::state_matches_browser($flow['state']), false);
unset($_COOKIE[AVPVH_OIDC::state_cookie_name()]);
check('no state cookie: refused', AVPVH_OIDC::state_matches_browser($flow['state']), false);
check('empty state: refused', AVPVH_OIDC::state_matches_browser(''), false);

check('multi-audience ID token without azp is rejected', $verify('google', ['aud' => ['client-1', 'client-2']] + $google), null);
check('ID token with another authorized party is rejected', $verify('google', ['azp' => 'client-2'] + $google), null);
check('HTTPS state cookie uses the host-only cookie prefix', AVPVH_OIDC::state_cookie_name(), '__Host-avpvh_oauth_state');
class WP_Session_Tokens {
    public function __construct(private int $id) {}
    public static function get_instance(int $id): self { return new self($id); }
    public function destroy(string $token): void { $GLOBALS['destroyed'][] = [$this->id, $token]; }
}
function wp_parse_auth_cookie(string $cookie, string $scheme): array|false { return $GLOBALS['incoming_cookie']; }
function wp_validate_auth_cookie(string $cookie, string $scheme): int|false { return $GLOBALS['cookie_user']; }
function is_user_logged_in(): bool { return ($GLOBALS['current_user'] ?? 0) > 0; } // nonce-less REST has reset the user
function wp_clear_auth_cookie(): void { $GLOBALS['cookies_cleared'] = true; }
function wp_logout(): void { $GLOBALS['logouts'] = ($GLOBALS['logouts'] ?? 0) + 1; $GLOBALS['current_user'] = 0; }
function wp_set_current_user(int $id): void { $GLOBALS['current_user'] = $id; }
$GLOBALS['incoming_cookie'] = ['username' => 'fixture.previous', 'token' => 'previous-session'];
$GLOBALS['cookie_user'] = 123;
$GLOBALS['destroyed'] = [];
AVPVH_OIDC::retire_browser_session();
check('OAuth retires the prior cookie session even with REST current user zero', $GLOBALS['destroyed'], [[123, 'previous-session']]);
check('OAuth clears the incoming browser cookies', $GLOBALS['cookies_cleared'], true);
$GLOBALS['cookie_user'] = false;
AVPVH_OIDC::retire_browser_session();
check('invalid cookies cannot revoke a server-side session', count($GLOBALS['destroyed']), 1);

$GLOBALS['cookie_user'] = 123;
$GLOBALS['current_user'] = 123;
AVPVH_OIDC::retire_browser_session();
check('replacing an authenticated session invokes WordPress logout', $GLOBALS['logouts'], 1);
check('incoming cookie token is retired independently of current-user state', count($GLOBALS['destroyed']), 2);
echo "OIDC tests: OK\n";
