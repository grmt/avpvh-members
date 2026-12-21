<?php
declare(strict_types=1);
ob_start();

/** Complete callback flows against fictional provider, directory and session boundaries. */
define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
ini_set('error_log', '/dev/null');
class WP_Error {
    public function __construct(public string $code) {}
    public function get_error_code(): string { return $this->code; }
}
class Callback_Exit extends Error {
    public function __construct(public string $url, public int $status = 302) {}
}
class WP_REST_Request {
    public function __construct(private array $params) {}
    public function get_body_params(): array { return $this->params; }
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}
class WP_User {
    public array $roles = ['subscriber'];
    public array $allcaps = ['read' => true, 'subscriber' => true];
    public string $user_login = 'fixture.member';
    public string $user_email = 'member@example.invalid';
    public string $display_name = 'Fictieve Gebruiker';
    public function __construct(public int $ID = 42) {}
}
function add_action(mixed ...$args): void {}
function add_filter(mixed ...$args): void {}
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function __(string $text, string $domain = ''): string { return ($GLOBALS['test_translation'] ?? '') . $text; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function sanitize_text_field(string $text): string { return trim($text); }
function esc_url_raw($url, $protocols = null): string { return (string) filter_var((string) $url, FILTER_SANITIZE_URL); }
function sanitize_email(string $text): string { return filter_var($text, FILTER_VALIDATE_EMAIL) ? $text : ''; }
function sanitize_key(string $text): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($text)); }
function wp_unslash(mixed $value): mixed { return $value; }
function is_page(string $slug): bool { return $slug === 'avpvh-login'; }
function nocache_headers(): void { $GLOBALS['no_cache'] = true; }
function is_ssl(): bool { return true; }
function is_email(string $email): bool { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function home_url(string $path = '/'): string { return 'https://fixture.example.invalid' . $path; }
function rest_url(string $path): string { return home_url('/wp-json/' . $path); }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function wp_validate_redirect(string $url, string $fallback): string { return $url; }
function untrailingslashit(string $url): string { return rtrim($url, '/'); }
function add_query_arg(array|string $key, mixed $value, ?string $url = null): string {
    return is_array($key) ? $value . '?' . http_build_query($key) : $url . '?' . http_build_query([$key => $value]);
}
function get_option(string $name, mixed $default = false): mixed {
    if (str_ends_with($name, '_client_id')) { return in_array($name, $GLOBALS['unconfigured'] ?? [], true) ? false : 'fixture-client'; }
    return 'fixture-secret';
}
function register_rest_route(string $namespace, string $route, array $args): void { $GLOBALS['routes'][$namespace . $route] = $args; }
function wp_create_nonce(string $action): string { return 'nonce-' . $action; }
function check_admin_referer(string $action): void { $GLOBALS['referer'] = $action; }
function absint(mixed $value): int { return abs((int) $value); }
function get_transient(string $key): mixed { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, mixed $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient(string $key): bool { $found = isset($GLOBALS['transients'][$key]); unset($GLOBALS['transients'][$key]); return $found; }
function wp_json_encode(mixed $value): string { return json_encode($value); }
function wp_get_session_token(): string { return 'prior-browser-token'; }
function wp_hash(string $value): string { return hash('sha256', $value); }
function wp_mail(string $address, string $title, string $body): bool { $GLOBALS['mail'] = [$address, $body, $title]; return $GLOBALS['mail_ok'] ?? true; }
function wp_schedule_single_event(int $when, string $hook, array $args): bool {
    $GLOBALS['jobs'][] = [$hook, $args];
    return true;
}
function deliver_code(): string {
    [$hook, $args] = array_shift($GLOBALS['jobs']);
    check('queue contains only a single opaque identifier', $hook === AVPVH_OAuth_Verification::DELIVERY_HOOK
        && count($args) === 1 && preg_match('/^[a-f0-9]{64}$/', $args[0]));
    AVPVH_OAuth_Verification::deliver($args[0]);
    return $args[0];
}
function esc_html__(string $text, string $domain): string { return esc_html($text); }
function esc_html_e(string $text, string $domain): void { echo esc_html($text); }
function esc_url(string $text): string { return esc_html($text); }
function esc_attr(string $text): string { return esc_html($text); }
function get_current_user_id(): int { return $GLOBALS['current_user']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function wp_set_current_user(int $id): void { $GLOBALS['current_user'] = $id; }
function wp_logout(): void { $GLOBALS['current_user'] = 0; $GLOBALS['events'][] = 'logout'; }
function wp_clear_auth_cookie(): void { $GLOBALS['events'][] = 'clear'; }
function wp_parse_auth_cookie(string $cookie, string $scheme): array { return ['token' => 'prior-browser-token']; }
function wp_validate_auth_cookie(string $cookie, string $scheme): int|false { return $GLOBALS['cookie_valid'] ? ($GLOBALS['browser_id'] ?? 7) : false; }
class WP_Session_Tokens {
    public function __construct(private int $id) {}
    public static function get_instance(int $id): self { return new self($id); }
    public function destroy(string $token): void { $GLOBALS['events'][] = ['retire', $this->id, $token]; }
}
function wp_set_auth_cookie(int $id, bool $remember = false): void {
    $access = (new ReflectionClass(AVPVH_Access::class))->newInstanceWithoutConstructor();
    $session = $GLOBALS['mode'] === 'main' ? $access->attach_session_auth_metadata([]) : $GLOBALS['sso']->attach_login_method([]);
    $GLOBALS['events'][] = ['login', $id, $session];
}
function do_action(string $hook, mixed ...$args): void { $GLOBALS['events'][] = $hook; }
function wp_safe_redirect(string $url): void { throw new Callback_Exit($url); }
function wp_die(string $message, string $title = '', array $args = []): void { throw new Callback_Exit($message, $args['response'] ?? 500); }
function wp_remote_post(string $url, array $args): array|WP_Error {
    $GLOBALS['exchange'] = $args['body'];
    if (!empty($GLOBALS['token_error'])) {
        return $GLOBALS['token_error'] === 'transport' ? new WP_Error('http_request_failed') : ['code' => 400, 'body' => '{}'];
    }
    $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'fixture-client', 'exp' => time() + 300,
        'nonce' => 'fixture-nonce', 'email' => 'member@example.invalid', 'email_verified' => true, 'sub' => 'member-id'];
    if (str_contains($url, 'microsoftonline')) {
        $claims['iss'] = AVPVH_OIDC::ISSUERS['microsoft'][0];
        $claims['tid'] = AVPVH_OIDC::MICROSOFT_CONSUMERS;
    }
    $claims = ($GLOBALS['claims'] ?? []) + $claims;
    return ['code' => 200, 'body' => json_encode(['id_token' => 'h.' . AVPVH_OIDC::base64url(json_encode($claims)) . '.s'])];
}
function wp_remote_retrieve_response_code(array $response): int { return $response['code']; }
function wp_remote_retrieve_body(array $response): string { return $response['body']; }
function get_user_by(string $field, int $id): WP_User { return $GLOBALS['user']; }
function get_userdata(int $id): WP_User|false { return $id === 42 ? $GLOBALS['user'] : false; }
function get_user_meta(int $id, string $key, bool $single): mixed { return $GLOBALS['meta'][$key] ?? ''; }
function update_user_meta(int $id, string $key, mixed $value): void { $GLOBALS['meta'][$key] = $value; }
function get_users(array $args): array { return $GLOBALS['linked_users']; }
class AVPVH_Member_Profile_Form {
    public static function notify_identity_change(...$args): void { $GLOBALS['notified'] = true; }
    public static function notify_login_linked_by_code(object $member, string $provider, string $email): void { $GLOBALS['code_link_notices'][] = [(int) $member->id, $provider, $email]; }
}
class AVPVH_DB {
    public static function get_member(int $id): ?object { return empty($GLOBALS['missing_member']) ? (object) ['id' => $id, 'email' => 'contact@example.invalid'] : null; }
    public static function get_member_identities(int $id): array { return $id === 42 ? [$GLOBALS['row']] : []; }
    public static function get_member_by_wp_user(int $id): ?object { return $id > 0 ? self::get_member($id) : null; }
    public static function get_identity_by_email(string $email): ?object { $GLOBALS['lookups'][] = $email; return $GLOBALS['row']->email === $email ? $GLOBALS['row'] : null; }
    public static function identity_table(): string { return 'wp_avm_directory_users'; }
    public static function get_or_create_wp_user(string $email, object $member): ?WP_User { $GLOBALS['provision'] = $email; return empty($GLOBALS['no_wp_user']) ? $GLOBALS['user'] : null; }
    public static function log_attempt(string ...$args): void { $GLOBALS['attempts'][] = $args; }
}
$wpdb = new class {
    public string $prefix = 'wp_';
    public function get_results(string $sql): array { return []; }
    public function prepare(string $sql, string $subject): string { return str_replace('%s', $subject, $sql); }
    public function get_row(string $sql): ?object {
        $key = str_contains($sql, 'google_subject') ? 'google_subject' : 'microsoft_subject';
        return !empty($GLOBALS['row']->$key) && str_contains($sql, $GLOBALS['row']->$key) ? $GLOBALS['row'] : null;
    }
    public function update(string $table, array $data, array $where): int {
        foreach ($where as $k => $v) if (($GLOBALS['row']->$k ?? null) !== $v) return 0;
        foreach ($data as $k => $v) $GLOBALS['row']->$k = $v;
        return 1;
    }
};
class AVPVH_Nav_Auth {
    const AUTHELIA_SESSION_COOKIE = 'avpvh_session';
    public static function has_authelia_session_cookie(): bool { return !empty($_COOKIE[self::AUTHELIA_SESSION_COOKIE]); }
    public static function invalidate_authelia_session(): void { $GLOBALS['events'][] = 'authelia'; }
    public static function authelia_logout_url(string $target): string { return 'https://auth.example.invalid/logout?rd=' . rawurlencode($target); }
    public static function profile_url(): string { return home_url('/leden/beheer/member-profile/'); }
}
class AVPVH_Tenant_Config {
    public function tenant_id(): string { return 'fixture'; }
    public function member_group(): string { return 'fixture-members'; }
    public function admin_groups(): array { return ['fixture-admins']; }
    public function oauth_clients(): array { return ['google' => ['client_id' => 'fixture-client', 'client_secret' => 'fixture-secret', 'client_secret_file' => '']]; }
    public function get(string $key): mixed { return ['canonical_host' => 'fixture.example.invalid', 'authelia_url' => 'https://auth.example.invalid', 'authelia_session_cookie' => 'fixture_authelia'][$key] ?? null; }
}
class AVPVH_Tenant_Directory {
    const OK = 'ok';
    const ERROR = 'error';
    public static function for_config(AVPVH_Tenant_Config $config): self { return new self(); }
    public function find_by_email(string $email): array { return ['status' => self::OK, 'uid' => 'fixture.member', 'groups' => ['fixture-members'], 'name' => 'Fictieve Gebruiker', 'email' => $email]; }
}
require_once dirname(__DIR__) . '/includes/class-avpvh-oidc.php';
require_once dirname(__DIR__) . '/includes/class-access.php';
require_once dirname(__DIR__) . '/includes/class-oauth.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-identity.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-sso.php';
require_once dirname(__DIR__) . '/includes/tenant/class-tenant-oauth.php';

function check(string $label, bool $ok): void { echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL; if (!$ok) { exit(1); } }
function callback_case(string $mode, bool $authelia = false, bool $elevated = false, bool $duplicate = false, string $provider = 'google'): Callback_Exit {
    $GLOBALS['mode'] = $mode;
    $GLOBALS['current_user'] = 0;
    $GLOBALS['cookie_valid'] = true;
    $GLOBALS['events'] = $GLOBALS['attempts'] = [];
    $GLOBALS['user'] = new WP_User();
    if ($elevated) { $GLOBALS['user']->allcaps['fixture_admin_capability'] = true; }
    $GLOBALS['meta'] = ['avpvh_directory_subject' => 'fixture/fixture.member'];
    $GLOBALS['linked_users'] = $duplicate ? [42, 43] : [42];
    $_COOKIE = [AVPVH_OIDC::state_cookie_name() => 'fixture-state'];
    if ($authelia) {
        $_COOKIE[$mode === 'main' ? AVPVH_Nav_Auth::AUTHELIA_SESSION_COOKIE : 'fixture_authelia'] = 'fixture-cookie';
    }
    $stored = ['provider' => $provider, 'verifier' => 'fixture-verifier', 'nonce' => 'fixture-nonce', 'redirect_to' => home_url('/members/')];
    $prefix = $mode === 'main' ? 'avpvh_oauth_state_' : 'avpvh_toauth_';
    $GLOBALS['transients'] = [AVPVH_OIDC::state_key($prefix, 'fixture-state') => $mode === 'main' ? json_encode($stored) : $stored];
    $request = new WP_REST_Request(['state' => 'fixture-state', 'code' => 'fixture-code']);
    $config = new AVPVH_Tenant_Config();
    $GLOBALS['sso'] = new AVPVH_Tenant_SSO($config);
    try {
        if ($mode === 'main') { (new AVPVH_OAuth())->handle_callback($provider, $request); }
        else { (new AVPVH_Tenant_OAuth($config, $GLOBALS['sso']))->callback('google', $request); }
    } catch (Callback_Exit $exit) { return $exit; }
    throw new RuntimeException('Callback did not redirect.');
}
$row = (object) ['id' => 17, 'member_id' => 42, 'verified_at' => '2026-01-01', 'email' => 'member@example.invalid',
    'google_subject' => hash('sha256', AVPVH_OIDC::ISSUERS['google'][0] . chr(0) . 'member-id')];
$exit = callback_case('main', false);
check('main callback retires the incoming browser session', in_array(['retire', 7, 'prior-browser-token'], $GLOBALS['events'], true) && get_current_user_id() === 42);
$login = array_values(array_filter($GLOBALS['events'], static fn($e): bool => is_array($e) && $e[0] === 'login'))[0];
check('main callback starts a fresh session with its own metadata', $login[2] === ['avpvh_auth_method' => 'oauth', 'avpvh_2fa' => false]);
check('provider exchange includes the stored verifier', $GLOBALS['exchange']['code_verifier'] === 'fixture-verifier');
check('main callback goes straight to target without an Authelia cookie', $exit->url === home_url('/members/') && !in_array('authelia', $GLOBALS['events'], true) && !$GLOBALS['transients']);
$exit = callback_case('main', true);
check('main callback returns through Authelia logout when an Authelia cookie is present', str_starts_with($exit->url, 'https://auth.example.invalid/logout?rd=') && in_array('authelia', $GLOBALS['events'], true) && !$GLOBALS['transients']);
foreach ([false, true] as $authelia) {
    $exit = callback_case('tenant', $authelia);
    check('tenant callback starts the linked reading session', get_current_user_id() === 42 && $GLOBALS['meta']['avpvh_directory_groups'] === ['fixture-members']);
    check('tenant callback retires its prior cookie session', in_array(['retire', 7, 'prior-browser-token'], $GLOBALS['events'], true));
    check('tenant callback chooses the appropriate return path', $authelia ? str_starts_with($exit->url, 'https://auth.example.invalid/logout?rd=') : $exit->url === home_url('/members/'));
}
foreach (['account' => [true, false, 'admin'], 'link' => [false, true, 'link']] as [$elevated, $duplicate, $reason]) {
    $exit = callback_case('tenant', false, $elevated, $duplicate);
    parse_str((string) parse_url($exit->url, PHP_URL_QUERY), $query);
    check('unavailable ' . $reason . ' flow selects the matching notice', ($query['fout'] ?? '') === $reason);
    check('unsuccessful callback preserves existing account metadata', $GLOBALS['events'] === [] && $GLOBALS['meta'] === ['avpvh_directory_subject' => 'fixture/fixture.member']);
}

$_COOKIE = [AVPVH_OIDC::state_cookie_name() => 'fixture-add-state'];
$add_stored = ['provider' => 'google', 'verifier' => 'fixture-verifier', 'nonce' => 'fixture-nonce', 'mode' => 'add', 'member_id' => 42, 'requesting_user_id' => 0];
$GLOBALS['transients'] = [AVPVH_OIDC::state_key('avpvh_oauth_state_', 'fixture-add-state') => json_encode($add_stored)];
try {
    (new AVPVH_OAuth())->handle_callback('google', new WP_REST_Request(['state' => 'fixture-add-state', 'code' => 'fixture-code']));
    throw new RuntimeException('Add-identity callback did not redirect.');
} catch (Callback_Exit $exit) {
    check('add-identity callback redirects to AVPVH_Nav_Auth::profile_url()',
        $exit->url === home_url('/leden/beheer/member-profile/') . '?member_id=42&identity_error=not_you');
}

// Simulate the opaque Set-Cookie round trip (CLI PHP doesn't expose headers).
function browser_step(): array {
    $prefix = 'avpvh_oauth_state_verify_';
    $keys = array_filter(array_keys($GLOBALS['transients']), fn($k) => str_starts_with($k, $prefix));
    if (count($keys) !== 1) throw new RuntimeException('Expected exactly one pending verification');
    $key = array_values($keys)[0];
    $value = get_transient($key);
    delete_transient($key);
    $cookie = bin2hex(random_bytes(16));
    $_COOKIE[AVPVH_OIDC::state_cookie_name()] = $cookie;
    set_transient(AVPVH_OIDC::state_key($prefix, $cookie), $value, 600);
    return json_decode($value, true);
}
function submit_step(array $payload, array $fields): Callback_Exit {
    try {
        (new AVPVH_OAuth())->verify(new WP_REST_Request($fields + ['flow' => $payload['csrf']]));
    } catch (Callback_Exit $exit) { return $exit; }
    throw new RuntimeException('No verification redirect');
}

$claims = ['sub' => 'different-account'];
$exit = callback_case('main');
check('matching provider email alone never grants access', str_contains($exit->url, 'oauth_link=1') && !$events && $attempts[0][2] === 'oauth_pending');
$claims = ['sub' => 'member-id', 'email' => null];
$exit = callback_case('main');
check('linked account works without an email claim', get_current_user_id() === 42 && $provision === 'contact@example.invalid');
$claims = ['sub' => null];
$exit = callback_case('main');
check('missing subject fails closed', str_contains($exit->url, 'oauth_failed') && !$events);
$claims = ['sub' => 'Msa-1', 'email' => 'alias@example.invalid'];
$exit = callback_case('main', provider: 'microsoft');
$pick = browser_step();
$access = new AVPVH_Access();
$_GET = ['oauth_link' => '1'];
$current_user = 7;
$access->handle_login_bridge();
check('prior session sees an uncached confirmation form without a silent redirect',
    $no_cache && str_contains($access->inject_login_form(''), 'eerdere account'));
$current_user = 0;
$_GET = [];
check('different alias needs one-time verification', !$events && str_contains(AVPVH_OAuth_Verification::form(), 'alias@example.invalid'));
$explanation = AVPVH_OAuth_Verification::form();
check('returning members see why the website asks again and which address stays unchanged',
    str_contains($explanation, 'al eerder met dit account')
    && str_contains($explanation, 'Microsoft een ander e-mailadres doorgeeft')
    && str_contains($explanation, 'berichten van de vereniging ontvangt')
    && !str_contains($explanation, $row->email));
$real_cookie = $_COOKIE;
$_COOKIE = [];
check('wrong browser cannot request a code', str_contains(submit_step($pick, ['email' => $row->email])->url, 'oauth_link_failed') && empty($mail));
$_COOKIE = $real_cookie;
check('wrong CSRF token cannot request a code', str_contains(submit_step($pick, ['flow' => 'other', 'email' => $row->email])->url, 'oauth_link_failed') && empty($mail));
$lookups = [];
$test_translation = 'visitor-language ';
$known = submit_step($pick, ['email' => $row->email]);
unset($test_translation);
check('registered address has no lookup or mail on the request path', !$lookups && empty($mail) && count($jobs) === 1);
$sent_job = deliver_code();
AVPVH_OAuth_Verification::deliver($sent_job);
check('deferred mail retains the requesting browser language for body and subject',
    str_starts_with($mail[1], 'visitor-language ') && str_starts_with($mail[2], 'visitor-language '));
check('job is single use', $lookups === [$row->email]);
$confirm = browser_step();
$known_form = str_replace($confirm['csrf'], 'csrf', AVPVH_OAuth_Verification::form());
check('send only to the independently selected registration', $mail[0] === $row->email && str_contains(AVPVH_OAuth_Verification::form(), 'one-time-code'));
preg_match('/[0-9]{8}/', $mail[1], $match);
check('no clear code stored', $match && !str_contains(json_encode($confirm), $match[0]));
$code_link_notices = [];
check('wrong code grants no session or link', str_contains(submit_step($confirm, ['code' => '00000000'])->url, 'oauth_link_failed') && !$events && empty($row->microsoft_subject) && !$code_link_notices);
check('wrong code consumes the challenge', str_contains(submit_step($confirm, ['code' => $match[0]])->url, 'oauth_link_failed') && !$events);
callback_case('main', provider: 'microsoft');
submit_step(browser_step(), ['email' => $row->email]);
deliver_code();
$confirm = browser_step();
preg_match('/[0-9]{8}/', $mail[1], $match);
$exit = submit_step($confirm, ['code' => $match[0]]);
check('code links Microsoft alongside Google and resumes the login', $exit->url === home_url('/members/') && get_current_user_id() === 42 && $row->microsoft_subject && $row->google_subject);
check('login logged against registered address', end($attempts) === [$row->email, 'microsoft', 'success']);
check('linking by e-mail code tells the member once, naming the address the code went to',
    $code_link_notices === [[(int) $row->member_id, 'microsoft', $row->email]]);
$claims['email'] = 'another-alias@example.invalid';
$exit = callback_case('main', provider: 'microsoft');
check('a new alias on the linked Microsoft account needs no new verification', get_current_user_id() === 42 && !$transients && $provision === 'contact@example.invalid');
$claims['sub'] = 'msa-1';
callback_case('main', provider: 'microsoft');
check('subject remains case sensitive', !$events && get_current_user_id() === 0);
$mail = [];
foreach (['unknown', 'rate_limited', 'mail_failure'] as $case) {
    callback_case('main', provider: 'microsoft');
    $pick = browser_step();
    $lookups = $mail = [];
    $mail_ok = $case !== 'mail_failure';
    if ($case === 'rate_limited') {
        $transients['avpvh_oauth_limit_' . hash('sha256', 'address:' . $row->email)] = 5;
    }
    $exit = submit_step($pick, ['email' => $case === 'unknown' ? 'unknown@example.invalid' : $row->email]);
    check($case . ': same redirect without lookup or mail', $exit->url === $known->url && !$mail && !$lookups);
    deliver_code();
    $confirm = browser_step();
    check($case . ': identical browser state and visible form',
        !isset($confirm['member_id']) && str_replace($confirm['csrf'], 'csrf', AVPVH_OAuth_Verification::form()) === $known_form);
    $code = '00000000';
    if ($case === 'mail_failure') {
        preg_match('/[0-9]{8}/', $mail[1], $match);
        $code = $match[0];
        check('mail failure leaves no usable proof', !array_filter(array_keys($transients), fn($k) => str_starts_with($k, 'avpvh_oauth_state_proof_')));
    } else {
        check($case . ': no delivery', !$mail);
    }
    $lookups = [];
    check($case . ': failed proof has no member lookup', str_contains(submit_step($confirm, ['code' => $code])->url, 'oauth_link_failed') && !$events && !$lookups);
}
$mail_ok = true;
callback_case('main', provider: 'microsoft');
submit_step(browser_step(), ['email' => $row->email]);
$confirm = browser_step();
$transients = $lookups = $mail = [];
deliver_code();
check('expired job skips lookup and delivery', !$mail && !$lookups);
check('expired verification cannot issue a session', str_contains(submit_step($confirm, ['code' => '12345678'])->url, 'oauth_link_failed') && !$events);
$claims = ['sub' => 'second-google', 'email' => null];
$browser_id = 42;
$row->google_subject = null;
foreach (['stale-session', 'prior-browser-token'] as $token) {
    $stored = ['session' => hash('sha256', $token), 'identity_id' => 17, 'email' => $row->email, 'requesting_user_id' => 42] + $add_stored;
    $_COOKIE = [AVPVH_OIDC::state_cookie_name() => 'fixture-add-state'];
    $transients = [AVPVH_OIDC::state_key('avpvh_oauth_state_', 'fixture-add-state') => json_encode($stored)];
    try {
        (new AVPVH_OAuth())->handle_callback('google', new WP_REST_Request(['state' => 'fixture-add-state', 'code' => 'fixture-code']));
        throw new RuntimeException('Missing profile redirect');
    } catch (Callback_Exit $exit) {
        if ($token === 'stale-session') {
            check('profile link requires original session', str_contains($exit->url, 'not_you') && !$row->google_subject);
        } else {
            check('owner can link account without a returned address', str_contains($exit->url, 'oauth_linked') && $row->google_subject && $notified);
        }
    }
}

// --- Routes, start, unlink and failure paths --------------------------------
function oauth_exit(callable $callback): Callback_Exit {
    try { $callback(); } catch (Callback_Exit $exit) { return $exit; }
    throw new RuntimeException('Expected a redirect or wp_die().');
}
$oauth = new AVPVH_OAuth();
check('provider authorize hosts are allowed as redirect targets',
    $oauth->allow_provider_hosts(['fixture.example.invalid']) === ['fixture.example.invalid', 'accounts.google.com', 'login.microsoftonline.com']);
$routes = [];
$oauth->register_routes();
check('verify, start and callback routes are registered for each provider',
    array_keys($routes) === ['avpvh/v1/oauth/verify', 'avpvh/v1/oauth/google/start', 'avpvh/v1/oauth/google/callback', 'avpvh/v1/oauth/microsoft/start', 'avpvh/v1/oauth/microsoft/callback']
    && $routes['avpvh/v1/oauth/verify']['methods'] === 'POST' && $routes['avpvh/v1/oauth/google/start']['methods'] === 'GET');
$unconfigured = ['avpvh_oauth_microsoft_client_id'];
check('only providers with a client ID are offered', array_keys(AVPVH_OAuth::configured_providers()) === ['google']);
check('starting an unconfigured provider stops with 503', oauth_exit(fn() => $oauth->start('microsoft', new WP_REST_Request([])))->status === 503);
$unconfigured = [];
check('login URL carries an encoded return path only when given',
    AVPVH_OAuth::login_url('google') === home_url('/wp-json/avpvh/v1/oauth/google/start')
    && str_contains(AVPVH_OAuth::login_url('google', '/leden/?a=1'), 'redirect_to=%252Fleden%252F%253Fa%253D1'));
check('profile link URL carries member, identity and REST nonce',
    str_contains(AVPVH_OAuth::add_identity_url('google', 42, 17), 'add_member_id=42&identity_id=17&_wpnonce=nonce-wp_rest'));

$transients = [];
$current_user = 0;
$exit = oauth_exit(fn() => $oauth->start('google', new WP_REST_Request(['redirect_to' => '/members/'])));
parse_str((string) parse_url($exit->url, PHP_URL_QUERY), $query);
$started = json_decode((string) array_values($transients)[0], true);
check('sign-in start sends the browser to the provider with PKCE and an account picker',
    str_starts_with($exit->url, 'https://accounts.google.com/o/oauth2/v2/auth?') && $query['prompt'] === 'select_account'
    && $query['code_challenge_method'] === 'S256' && $query['redirect_uri'] === home_url('/wp-json/avpvh/v1/oauth/google/callback')
    && $started['redirect_to'] === '/members/' && !isset($started['mode']) && $query['nonce'] === $started['nonce']);
$transients = [];
check('profile link start needs a logged-in user', oauth_exit(fn() => $oauth->start('google', new WP_REST_Request(['add_member_id' => 42])))->status === 403 && !$transients);
$current_user = 7;
check('profile link start is limited to your own member', oauth_exit(fn() => $oauth->start('google', new WP_REST_Request(['add_member_id' => 42])))->status === 403 && !$transients);
$current_user = 42;
check('profile link start needs one of your own confirmed addresses',
    oauth_exit(fn() => $oauth->start('google', new WP_REST_Request(['add_member_id' => 42, 'identity_id' => 99])))->status === 403 && !$transients);
$exit = oauth_exit(fn() => $oauth->start('google', new WP_REST_Request(['add_member_id' => 42, 'identity_id' => 17])));
$started = json_decode((string) array_values($transients)[0], true);
check('profile link start binds the flow to member, address and session',
    str_starts_with($exit->url, 'https://accounts.google.com/') && $started['mode'] === 'add' && $started['member_id'] === 42
    && $started['identity_id'] === 17 && $started['email'] === $row->email && $started['session'] === hash('sha256', 'prior-browser-token'));

$throttle_key = 'avpvh_oauth_fail_' . hash('sha256', '');
$transients = [$throttle_key => 3];
check('three failures from one IP block further callbacks', str_contains(oauth_exit(fn() => $oauth->handle_callback('google', new WP_REST_Request(['state' => 's', 'code' => 'c'])))->url, 'login_error=no_member'));
$transients = [];
check('a callback without code or state fails', str_contains(oauth_exit(fn() => $oauth->handle_callback('google', new WP_REST_Request(['state' => 's'])))->url, 'oauth_failed'));
$_COOKIE = [];
check('a callback from another browser is treated as expired', str_contains(oauth_exit(fn() => $oauth->handle_callback('google', new WP_REST_Request(['state' => 's', 'code' => 'c'])))->url, 'oauth_expired'));
// A refused callback spends its state too, so the URL is no good for a retry
// from the browser that started the flow.
foreach (['main' => 'avpvh_oauth_state_', 'tenant' => 'avpvh_toauth_'] as $mode => $prefix) {
    $stored = ['provider' => 'google', 'verifier' => 'v', 'nonce' => 'n', 'redirect_to' => home_url('/members/')];
    $GLOBALS['transients'] = [AVPVH_OIDC::state_key($prefix, 'stolen-state') => $mode === 'main' ? json_encode($stored) : $stored];
    $_COOKIE = [];
    $request = new WP_REST_Request(['state' => 'stolen-state', 'code' => 'c']);
    $config  = new AVPVH_Tenant_Config();
    $exit = oauth_exit(fn() => $mode === 'main'
        ? $oauth->handle_callback('google', $request)
        : (new AVPVH_Tenant_OAuth($config, new AVPVH_Tenant_SSO($config)))->callback('google', $request));
    check($mode . ': a callback without the state cookie spends the state', str_contains($exit->url, 'expired') && $GLOBALS['transients'] === []);
}
foreach (['transport', 'status'] as $token_error) {
    $exit = callback_case('main');
    check('token exchange failure (' . $token_error . ') ends in oauth_failed without a session', str_contains($exit->url, 'oauth_failed') && get_current_user_id() === 0);
}
$token_error = null;

$row->google_subject = hash('sha256', AVPVH_OIDC::ISSUERS['google'][0] . chr(0) . 'member-id');
$claims = ['sub' => 'member-id'];
$missing_member = true;
$exit = callback_case('main');
check('a link to a removed member fails, counts against the IP and is logged',
    str_contains($exit->url, 'login_error=google_no_member') && $transients[$throttle_key] === 1 && end($attempts)[2] === 'no_member');
$missing_member = false;
$no_wp_user = true;
check('no WordPress account means no session', callback_case('main')->status === 500 && end($attempts)[2] === 'no_account' && get_current_user_id() === 0);
$no_wp_user = false;

$stored = ['session' => hash('sha256', 'prior-browser-token'), 'identity_id' => 17, 'email' => $row->email, 'requesting_user_id' => 42] + $add_stored;
$_COOKIE = [AVPVH_OIDC::state_cookie_name() => 'fixture-add-state'];
$transients = [AVPVH_OIDC::state_key('avpvh_oauth_state_', 'fixture-add-state') => json_encode($stored)];
$claims = ['sub' => 'someone-else'];
$exit = oauth_exit(fn() => $oauth->handle_callback('google', new WP_REST_Request(['state' => 'fixture-add-state', 'code' => 'fixture-code'])));
check('a second Google account on an already linked address is a conflict', str_contains($exit->url, 'identity_error=oauth_conflict'));

$current_user = 42;
$notified = false;
$_POST = ['provider' => 'google', 'identity_id' => 17];
$exit = oauth_exit(fn() => $oauth->unlink());
check('unlinking your own account clears it, checks the nonce and notifies',
    str_contains($exit->url, 'oauth_unlinked=1') && empty($row->google_subject) && $notified && $referer === 'avpvh_unlink_oauth_google_17');
$notified = false;
check('unlinking an account that is no longer linked reports a conflict', str_contains(oauth_exit(fn() => $oauth->unlink())->url, 'identity_error=oauth_conflict') && !$notified);
$_POST = ['provider' => 'yahoo', 'identity_id' => 17];
check('unlinking an unknown provider is refused', oauth_exit(fn() => $oauth->unlink())->status === 403);
$_POST = ['provider' => 'google', 'identity_id' => 99];
check('unlinking an address that is not yours is refused', oauth_exit(fn() => $oauth->unlink())->status === 403);
$current_user = 0;
$_POST = [];
