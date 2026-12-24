<?php
declare(strict_types=1);

/** Exercise the real e-mail confirmation handlers with fictional accounts and in-memory storage. */
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

final class Email_Flow_Exit extends Error {
    public function __construct(public string $kind, public int $status = 0, public string $body = '') {}
}
class WP_REST_Request {
    public function __construct(private string $method, private array $params) {}
    public function get_method(): string { return $this->method; }
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}
class WP_User { public function __construct(public int $ID) {} }
function __(string $text, string $domain = ''): string { return ($GLOBALS['test_translation'] ?? '') . $text; }
function esc_html__(string $text, string $domain = ''): string { return esc_html($text); }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $text): string { return esc_html($text); }
function esc_url(string $url): string { return esc_attr($url); }
function absint(mixed $value): int { return abs((int) $value); }
function wp_unslash(mixed $value): mixed { return $value; }
function sanitize_email(string $value): string { return filter_var(trim($value), FILTER_VALIDATE_EMAIL) ? trim($value) : ''; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function is_email(string $value): bool { return filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
function is_user_logged_in(): bool { return $GLOBALS['actor'] > 0; }
function get_current_user_id(): int { return $GLOBALS['actor']; }
function get_userdata(int $id): ?WP_User { return $id > 0 ? new WP_User($id) : null; }
function home_url(string $path): string { return 'https://club.example.invalid' . $path; }
function rest_url(string $path): string { return home_url('/wp-json/' . $path); }
function add_query_arg(array $args, string $url): string { return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args); }
function remove_query_arg(array $keys, string $url): string { return $url; }
function wp_get_referer(): string|false { return $GLOBALS['referer'] ?? false; }
function admin_url(string $path = ''): string { return home_url('/wp-admin/' . $path); }
function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['caps'] ?? [], true); }
class AVPVH_Roles {
    public static function can_manage_members(): bool { return $GLOBALS['member_admin'] ?? false; }
    public static function member_has_elevated_access(int $id): bool { return $id === 45; }
}
function add_action(string $hook, mixed ...$args): void {}
function check_admin_referer(string $action): void { $GLOBALS['nonces'][] = $action; }
function register_rest_route(string $namespace, string $path, array $args): void { $GLOBALS['route'] = [$namespace, $path, $args]; }
function nocache_headers(): void { $GLOBALS['no_cache'] = true; }
function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
function get_transient(string $key): mixed { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, mixed $value, int $ttl): bool {
    $GLOBALS['transients'][$key] = $value;
    $GLOBALS['ttls'][$key] = $ttl;
    return true;
}
function delete_transient(string $key): bool { unset($GLOBALS['transients'][$key]); return true; }
function wp_mail(string $to, string $subject, string $body): bool { $GLOBALS['mail'][] = compact('to', 'subject', 'body'); return true; }
function wp_safe_redirect(string $url): void { throw new Email_Flow_Exit('redirect', 302, $url); }
function wp_die(string $message, string $title = '', array $args = []): void { throw new Email_Flow_Exit('die', $args['response'] ?? 500, $message); }

function wp_schedule_single_event(int $time, string $hook, array $args): bool {
    $GLOBALS['jobs'][] = $args[0];
    return true;
}
class AVPVH_Login_Aliases {
    public static function valid_parent(int $id, int $parent): bool { return $id === 10 && $parent === 7; }
    public static function directory_available(string $email): bool { return true; }
    public static function add_confirmed_alias(int $id, int $parent, string $email): bool {
        $GLOBALS['saved'][] = compact('id', 'parent', 'email');
        return self::valid_parent($id, $parent);
    }
}
class AVPVH_DB {
    public static function get_member_by_wp_user(int $id): ?object {
        foreach ($GLOBALS['members'] as $member) {
            if ($member->wp_user_id === $id) { return $member; }
        }
        return null;
    }
    public static function get_member(int $id): ?object { return $GLOBALS['members'][$id] ?? null; }
    public static function normalize_identity_email(string $email): string { return strtolower(trim($email)); }
    public static function get_member_identity_count(int $id): int { return $GLOBALS['identity_count']; }
    public static function get_identity_by_email(string $email): ?object { return $GLOBALS['identity_owner']; }
    public static function get_member_identities(int $id): array { return $GLOBALS['identities'][$id] ?? []; }
    public static function get_member_by_email(string $email): ?object { return $GLOBALS['directory_owner']; }
    public static function set_identity_incorrect(int $member, int $identity, bool $incorrect, string $reason = ''): bool {
        $GLOBALS['marks'][] = compact('member', 'identity', 'incorrect', 'reason');
        return $GLOBALS['mark_result'] ?? true;
    }
    public static function log_member_change(int $member, string $field, ?string $old, ?string $new): void { $GLOBALS['changes'][] = compact('member', 'field', 'old', 'new'); }
    public static function ensure_identity(int $id, string $provider, string $email, bool $primary, bool $verified): bool {
        $GLOBALS['saved'][] = compact('id', 'provider', 'email', 'primary', 'verified');
        return $GLOBALS['ensure_result'];
    }
}
class AVPVH_Member_Profile_Form {
    public static function notify_identity_change(mixed ...$args): void { $GLOBALS['notifications'][] = $args; }
}
require_once dirname(__DIR__) . '/includes/class-email-identity.php';

$results = [];
function check(string $label, bool $ok): void { $GLOBALS['results'][] = [$label, $ok]; }
function reset_flow(): void {
    $GLOBALS['actor'] = 101;
    $GLOBALS['members'] = [10 => (object) ['id' => 10, 'wp_user_id' => 101]];
    foreach (['jobs', 'transients', 'ttls', 'mail', 'saved', 'notifications', 'nonces', 'marks', 'changes'] as $key) { $GLOBALS[$key] = []; }
    unset($GLOBALS['mark_result']);
    $GLOBALS['identity_count'] = 0;
    $GLOBALS['identity_owner'] = $GLOBALS['directory_owner'] = null;
    $GLOBALS['ensure_result'] = true;
    $GLOBALS['no_cache'] = false;
    $GLOBALS['member_admin'] = false;
    $GLOBALS['referer'] = false;
    $GLOBALS['identities'] = [];
    $_POST = ['member_id' => 10, 'email' => 'NEW@example.invalid'];
}
function run_flow(callable $callback): Email_Flow_Exit {
    try { $callback(); } catch (Email_Flow_Exit $exit) { return $exit; }
    throw new RuntimeException('Handler did not terminate as expected.');
}
function token_from_mail(): string {
    preg_match('/[?]token=([a-f0-9]{64})/', $GLOBALS['mail'][0]['body'], $matches);
    return $matches[1] ?? '';
}

function request_address(AVPVH_Email_Identity $flow): Email_Flow_Exit {
    $GLOBALS['test_translation'] = 'visitor-language ';
    $exit = run_flow([$flow, 'handle_start_add']);
    unset($GLOBALS['test_translation']);
    if ($GLOBALS['jobs']) {
        $job = array_shift($GLOBALS['jobs']);
        check('redirect precedes all delivery work', !$GLOBALS['mail'] && strlen($job) === 64);
        $flow->deliver($job);
        $flow->deliver($job);
    }
    return $exit;
}
$flow = new AVPVH_Email_Identity();
$flow->register_routes();
check('confirmation route supports GET and POST', $GLOBALS['route'][2]['methods'] === ['GET', 'POST']);
reset_flow();
$exit = request_address($flow);
$generic = $exit->body;
$token = token_from_mail();
$key = AVPVH_Email_Identity::token_key($token);
check('request mails the normalized address and returns to the profile', $GLOBALS['mail'][0]['to'] === 'new@example.invalid' && str_contains($exit->body, 'identity_email_sent=1'));
check('deferred confirmation mail keeps the requesting visitor language',
    str_starts_with($GLOBALS['mail'][0]['subject'], 'visitor-language ') && str_starts_with($GLOBALS['mail'][0]['body'], 'visitor-language '));
check('stored confirmation token holds no mail text', !str_contains($GLOBALS['transients'][$key] ?? '', 'visitor-language'));
check('only a hash of the confirmation token is stored', strlen($token) === 64 && isset($GLOBALS['transients'][$key]) && !isset($GLOBALS['transients']['avpvh_email_identity_' . $token]));
check('confirmation expires after one hour', $GLOBALS['ttls'][$key] === HOUR_IN_SECONDS);
$payload = json_decode($GLOBALS['transients'][$key], true);
check('stored request binds the member and requested address', $payload === ['mode' => 'add', 'member_id' => 10, 'email' => 'new@example.invalid']);
$exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('GET', ['token' => $token])));
check('GET renders a confirmation button without saving or consuming the token', $exit->status === 200 && str_contains($exit->body, '<form method="post"') && isset($GLOBALS['transients'][$key]) && !$GLOBALS['saved'] && $GLOBALS['no_cache']);
$exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('POST saves a verified non-primary identity for the requested member', $GLOBALS['saved'] === [['id' => 10, 'provider' => 'email', 'email' => 'new@example.invalid', 'primary' => false, 'verified' => true]]);
check('successful confirmation consumes the token and notifies the member', !isset($GLOBALS['transients'][$key]) && count($GLOBALS['notifications']) === 1 && str_contains($exit->body, 'identity_added=1'));
$exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('replaying a consumed token is rejected without another write', $exit->status === 400 && count($GLOBALS['saved']) === 1);

foreach (['anonymous', 'different_member', 'invalid_email', 'identity_claimed', 'directory_claimed', 'limit', 'rate'] as $case) {
    reset_flow();
    switch ($case) {
        case 'anonymous': $GLOBALS['actor'] = 0; break;
        case 'different_member': $_POST['member_id'] = 20; break;
        case 'invalid_email': $_POST['email'] = 'invalid'; break;
        case 'identity_claimed': $GLOBALS['identity_owner'] = (object) ['member_id' => 20]; break;
        case 'directory_claimed': $GLOBALS['directory_owner'] = (object) ['id' => 20]; break;
        case 'limit': $GLOBALS['identity_count'] = 3; break;
        case 'rate': $GLOBALS['transients']['avpvh_email_identity_sent_10'] = 5; break;
    }
    $exit = request_address($flow);
    if (in_array($case, ['identity_claimed', 'directory_claimed', 'limit'], true)) {
        check($case . ' gets the same response without delivery', $exit->body === $generic && !$GLOBALS['mail'] && !$GLOBALS['saved']
            && $GLOBALS['transients']['avpvh_email_identity_sent_10'] === 1);
        continue;
    }
    $errors = ['invalid_email' => 'invalid_email', 'rate' => 'too_many_mails'];
    check($case . ' request is rejected without sending mail', !$GLOBALS['mail'] && !$GLOBALS['saved'] && (isset($errors[$case]) ? str_contains($exit->body, 'identity_error=' . $errors[$case]) : $exit->status === 403));
}
reset_flow();
$_POST['alias_of'] = 7;
$GLOBALS['identity_count'] = 3;
check('alias confirmation is available with three addresses', request_address($flow)->body === $generic && count($GLOBALS['mail']) === 1 && !$GLOBALS['saved']);
$token = token_from_mail();
run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => $token, 'alias_of' => 999])));
check('only the confirmed alias is stored under the original parent', $GLOBALS['saved'] === [['id' => 10, 'parent' => 7, 'email' => 'new@example.invalid']]);
reset_flow();
$_POST['alias_of'] = 99;
check('invalid parent rejected', request_address($flow)->status === 302 && !$GLOBALS['mail']);
reset_flow();
$GLOBALS['identity_count'] = 3;
$GLOBALS['identity_owner'] = (object) ['member_id' => 10];
request_address($flow);
check('an existing identity of the same member can be reverified at the limit', count($GLOBALS['mail']) === 1);

foreach (['claimed_later', 'save_refused', 'member_deleted', 'no_wp_account'] as $case) {
    reset_flow();
    request_address($flow);
    $token = token_from_mail();
    switch ($case) {
        case 'claimed_later': $GLOBALS['identity_owner'] = (object) ['member_id' => 20]; break;
        case 'save_refused': $GLOBALS['ensure_result'] = false; break;
        case 'member_deleted': $GLOBALS['members'] = []; break;
        case 'no_wp_account': $GLOBALS['members'][10]->wp_user_id = 0; break;
    }
    $exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
    $expected = match ($case) {
        'member_deleted' => $exit->status === 404 && !$GLOBALS['saved'],
        'no_wp_account' => str_contains($exit->body, 'identity_added=1') && count($GLOBALS['saved']) === 1,
        default => str_contains($exit->body, 'identity_error=in_use'),
    };
    check($case . ' is handled at confirmation time', $expected && !$GLOBALS['notifications'] && !isset($GLOBALS['transients'][AVPVH_Email_Identity::token_key($token)]));
}
reset_flow();
$GLOBALS['transients'][AVPVH_Email_Identity::token_key('wrong-mode')] = wp_json_encode(['mode' => 'login']);
check('tokens with the wrong purpose are rejected', run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('GET', ['token' => 'wrong-mode'])))->status === 400);

// Confirming an address the member already has (the "Bevestigen" button).
reset_flow();
$GLOBALS['identity_owner'] = (object) ['member_id' => 10, 'provider' => 'google'];
request_address($flow);
$exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => token_from_mail()])));
check('confirming an own address keeps its login method', ($GLOBALS['saved'][0]['provider'] ?? '') === 'google' && $GLOBALS['saved'][0]['verified'] === true);
check('confirming an own address says so', str_contains($exit->body, 'identity_confirmed=1') && ($GLOBALS['notifications'][0][2] ?? '') === 'bevestigd');

// The board asks a member to confirm an address ("Vraag om bevestiging").
$unverified = (object) ['id' => 5, 'email' => 'typed@example.invalid', 'verified_at' => null, 'alias_of' => null];
function board_request(AVPVH_Email_Identity $flow, int $member_id = 10, int $identity_id = 5): Email_Flow_Exit {
    $_POST = ['member_id' => $member_id, 'identity_id' => $identity_id];
    $exit = run_flow([$flow, 'handle_request_confirmation']);
    if ($GLOBALS['jobs']) {
        $flow->deliver(array_shift($GLOBALS['jobs']));
    }
    return $exit;
}
reset_flow();
$GLOBALS['identities'][10] = [$unverified];
$exit = board_request($flow);
check('only member admins may ask for a confirmation', $exit->status === 403 && !$GLOBALS['mail']);
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][45] = [$unverified];
check('a member with elevated access needs a site admin', board_request($flow, 45)->status === 403 && !$GLOBALS['mail']);
$GLOBALS['caps'] = ['manage_options'];
check('a site admin may ask a member with elevated access', board_request($flow, 45)->status === 302 && count($GLOBALS['mail']) === 1);
$GLOBALS['caps'] = [];
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['referer'] = 'https://club.example.invalid/member-profile/?member_id=10';
$GLOBALS['identities'][10] = [$unverified];
$GLOBALS['identity_owner'] = (object) ['member_id' => 10, 'provider' => 'email'];
$exit = board_request($flow);
$token = token_from_mail();
$key = AVPVH_Email_Identity::token_key($token);
check('the request mails the address on file and returns to the page it came from',
    ($GLOBALS['mail'][0]['to'] ?? '') === 'typed@example.invalid' && $exit->body === 'https://club.example.invalid/member-profile/?member_id=10&identity_confirmation_requested=1');
check('the mail says the administration added the address', str_contains($GLOBALS['mail'][0]['body'], 'ledenadministratie'));
check('a requested link stays valid for seven days', ($GLOBALS['ttls'][$key] ?? 0) === 7 * DAY_IN_SECONDS);
check('the stored token holds no mail text or lifetime', json_decode($GLOBALS['transients'][$key], true) === ['mode' => 'add', 'member_id' => 10, 'email' => 'typed@example.invalid']);
$exit = run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => $token])));
check('clicking the requested link confirms the address', str_contains($exit->body, 'identity_confirmed=1') && $GLOBALS['saved'][0]['verified'] === true);
foreach ([
    'verified' => (object) ['id' => 5, 'email' => 'typed@example.invalid', 'verified_at' => '2026-01-01', 'alias_of' => null],
    'placeholder' => (object) ['id' => 5, 'email' => 'x@avpvh.local', 'verified_at' => null, 'alias_of' => null],
    'alias' => (object) ['id' => 5, 'email' => 'typed@example.invalid', 'verified_at' => null, 'alias_of' => 4],
] as $case => $identity) {
    reset_flow();
    $GLOBALS['member_admin'] = true;
    $GLOBALS['identities'][10] = [$identity];
    $exit = board_request($flow);
    check($case . ' address gets no confirmation link', str_contains($exit->body, 'identity_error=not_confirmable') && !$GLOBALS['mail']);
}
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][10] = [$unverified];
check('another member\'s identity id is refused', str_contains(board_request($flow, 10, 6)->body, 'identity_error=not_confirmable'));
$GLOBALS['transients']['avpvh_email_identity_sent_10'] = 5;
check('board requests share the hourly limit', str_contains(board_request($flow)->body, 'identity_error=too_many_mails') && !$GLOBALS['mail']);

// Confirming a wrong-marked address clears the mark.
reset_flow();
$GLOBALS['identity_owner'] = (object) ['id' => 8, 'member_id' => 10, 'provider' => 'email', 'is_incorrect' => 1];
request_address($flow);
run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => token_from_mail()])));
check('confirming a wrong-marked address clears the mark and logs it',
    $GLOBALS['marks'] === [['member' => 10, 'identity' => 8, 'incorrect' => false, 'reason' => '']]
    && $GLOBALS['changes'] === [['member' => 10, 'field' => 'email_incorrect', 'old' => 'new@example.invalid', 'new' => null]]);
check('a confirmed but wrong-marked address can be confirmed again',
    AVPVH_Email_Identity::is_confirmable((object) ['email' => 'a@example.invalid', 'verified_at' => '2026-01-01', 'alias_of' => null, 'is_incorrect' => 1])
    && !AVPVH_Email_Identity::is_confirmable((object) ['email' => 'a@example.invalid', 'verified_at' => '2026-01-01', 'alias_of' => null, 'is_incorrect' => 0]));
reset_flow();
$GLOBALS['identity_owner'] = (object) ['id' => 8, 'member_id' => 10, 'provider' => 'email', 'is_incorrect' => 0];
request_address($flow);
run_flow(fn() => $flow->handle_confirm(new WP_REST_Request('POST', ['token' => token_from_mail()])));
check('confirming a correct address leaves the mark alone', !$GLOBALS['marks'] && !$GLOBALS['changes']);

// The board marks an address as wrong ("Markeer als onjuist" / "Toch juist").
function board_mark(AVPVH_Email_Identity $flow, array $post): Email_Flow_Exit {
    $_POST = $post + ['member_id' => 10, 'identity_id' => 5];
    return run_flow([$flow, 'handle_mark_incorrect']);
}
reset_flow();
$GLOBALS['identities'][10] = [$unverified];
check('only member admins may mark an address', board_mark($flow, ['incorrect' => '1'])->status === 403 && !$GLOBALS['marks']);
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][45] = [$unverified];
check('marking for a member with elevated access needs a site admin', board_mark($flow, ['member_id' => 45, 'incorrect' => '1'])->status === 403 && !$GLOBALS['marks']);
$GLOBALS['referer'] = 'https://club.example.invalid/member-profile/?member_id=10';
$exit = board_mark($flow, ['incorrect' => '1', 'incorrect_reason' => ' <i>mail kwam terug</i> ']);
check('the board marks an address as wrong, with a reason, and it is logged',
    in_array('avpvh_mark_identity_incorrect', $GLOBALS['nonces'], true)
    && $GLOBALS['marks'] === [['member' => 10, 'identity' => 5, 'incorrect' => true, 'reason' => 'mail kwam terug']]
    && $GLOBALS['changes'] === [['member' => 10, 'field' => 'email_incorrect', 'old' => 'typed@example.invalid', 'new' => 'mail kwam terug']]
    && $exit->body === 'https://club.example.invalid/member-profile/?member_id=10&identity_marked_incorrect=1');
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][10] = [$unverified];
board_mark($flow, ['incorrect' => '1']);
check('without a reason the log says onjuist', ($GLOBALS['changes'][0]['new'] ?? '') === 'onjuist');
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][10] = [$unverified];
$exit = board_mark($flow, ['incorrect' => '0']);
check('"Toch juist" takes the mark away', $GLOBALS['marks'][0]['incorrect'] === false && $GLOBALS['changes'][0]['new'] === null
    && str_contains($exit->body, 'identity_marked_correct=1'));
reset_flow();
$GLOBALS['member_admin'] = true;
$GLOBALS['identities'][10] = [$unverified];
check('another member\'s identity cannot be marked', str_contains(board_mark($flow, ['identity_id' => 6, 'incorrect' => '1'])->body, 'identity_error=not_marked') && !$GLOBALS['marks']);
$GLOBALS['mark_result'] = false;
check('a failed write says so and logs nothing', str_contains(board_mark($flow, ['incorrect' => '1'])->body, 'identity_error=not_marked') && !$GLOBALS['changes']);

$failures = 0;
foreach ($results as [$label, $ok]) {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    $failures += $ok ? 0 : 1;
}
exit($failures ? 1 : 0);
