<?php
declare(strict_types=1);

/**
 * [avpvh_contact]: renders the form, checks a posted form and sends it with
 * wp_mail(). All names and addresses below are fictional.
 *
 * Run:
 *   php scripts/test-contact-form.php
 */

define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);

// --- WordPress stubs -------------------------------------------------------
$GLOBALS['transients'] = [];
$GLOBALS['mails'] = [];
$GLOBALS['mail_ok'] = true;
$GLOBALS['logged_in'] = false;
$GLOBALS['privacy_url'] = '';
$GLOBALS['actions'] = [];
$GLOBALS['shortcodes'] = [];

final class Redirected extends RuntimeException {}

function __($s, $d = '') { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_textarea($s) { return esc_html($s); }
function esc_html__($s, $d = '') { return esc_html($s); }
function wp_kses($s, $allowed) { return $s; }
function wp_unslash($v) { return $v; }
function sanitize_text_field($s) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $s))); }
function sanitize_textarea_field($s) { return trim(strip_tags((string) $s)); }
function sanitize_email($s) { return preg_replace('/[^a-z0-9@._+\-]/i', '', (string) $s); }
function sanitize_key($s) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $s)); }
function is_email($s) { return (bool) filter_var($s, FILTER_VALIDATE_EMAIL); }
function wp_verify_nonce($n, $a) { return $n === 'nonce-' . $a; }
function wp_nonce_field($a, $n, $r, $e) { return '<input type="hidden" name="' . $n . '" value="nonce-' . $a . '">'; }
function wp_hash($d, $s = '') { return hash_hmac('sha256', $d, 'test-salt-' . $s); }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; return true; }
function wp_mail($to, $subject, $body, $headers = []) { $GLOBALS['mails'][] = compact('to', 'subject', 'body', 'headers'); return $GLOBALS['mail_ok']; }
function get_bloginfo($k) { return 'Voorbeeldvereniging'; }
function wp_trim_words($s, $n, $more) { $w = preg_split('/\s+/', trim($s)); return count($w) > $n ? implode(' ', array_slice($w, 0, $n)) . $more : implode(' ', $w); }
function add_query_arg($k, $v, $url) { return $url . (str_contains($url, '?') ? '&' : '?') . $k . '=' . $v; }
function home_url($p = '') { return 'https://example.test' . $p; }
function get_queried_object_id() { return $GLOBALS['queried'] ?? 0; }
function get_permalink($id) { return 'https://example.test/contact/'; }
function shortcode_atts($defaults, $atts, $tag) { return array_merge($defaults, array_intersect_key($atts, $defaults)); }
function add_shortcode($tag, $cb) { $GLOBALS['shortcodes'][$tag] = $cb; }
function add_action($hook, $cb) { $GLOBALS['actions'][$hook] = $cb; }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function wp_get_current_user() { return (object) ['display_name' => 'Ada Testpersoon', 'user_email' => 'ada@example.test']; }
function wp_safe_redirect($url) { throw new Redirected($url); }

// --- Plugin stubs -----------------------------------------------------------
class AVPVH_Role_Emails {
    const GENERAL = 'info';
    public static function catalog(): array { return ['info' => [], 'secretaris' => []]; }
    public static function clean_slug(string $s): string { return sanitize_key($s); }
}
class AVPVH_Roles {
    public static function role_email(string $slug): string {
        return ['info' => 'info@example.test', 'secretaris' => 'secretaris@example.test'][$slug] ?? '';
    }
}
class AVPVH_Site_Settings {
    public static function privacy_url(): string { return $GLOBALS['privacy_url']; }
}

require __DIR__ . '/../includes/class-contact-form.php';

// --- Helpers ----------------------------------------------------------------
$fail = 0;
function check(string $label, bool $ok): void {
    global $fail;
    echo ($ok ? '[ok]   ' : '[FAIL] ') . $label . "\n";
    if (!$ok) { $fail++; }
}
function token(string $to = 'info', int $age = 60): string {
    $t = time() - $age;
    return $t . '.' . $to . '.' . wp_hash($t . '|' . $to, 'nonce');
}
function post(array $over = []): array {
    return array_merge([
        'avpvh_contact' => '1',
        '_wpnonce' => 'nonce-' . AVPVH_Contact_Form::NONCE,
        'avpvh_contact_token' => token(),
        'website' => '',
        'name' => 'Bert Proef',
        'email' => 'bert@example.test',
        'subject' => 'Meegraven',
        'message' => "Mag ik een keer meegraven?\nGroet, Bert",
    ], $over);
}
function reset_state(): void {
    $GLOBALS['mails'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['mail_ok'] = true;
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
}
function set_result(?array $r): void {
    $p = new ReflectionProperty(AVPVH_Contact_Form::class, 'result');
    $p->setValue(null, $r);
}

$form = new AVPVH_Contact_Form();
check('registers the shortcode', isset($GLOBALS['shortcodes']['avpvh_contact']));
check('handles posts on template_redirect', isset($GLOBALS['actions']['template_redirect']));

// --- Render -----------------------------------------------------------------
$html = $form->render([]);
check('form posts to its own page', str_contains($html, 'method="post" action="https://example.test/"'));
foreach (['name', 'email', 'subject', 'message'] as $f) {
    check("has a labelled $f field", str_contains($html, 'for="avpvh-contact-' . $f . '"') && str_contains($html, 'id="avpvh-contact-' . $f . '"'));
}
check('subject is optional', str_contains($html, '(niet verplicht)') && !str_contains($html, 'name="subject" maxlength="150" autocomplete="off" required'));
check('has the hidden honeypot', str_contains($html, 'name="website"') && str_contains($html, 'aria-hidden="true"'));
check('has a nonce', str_contains($html, 'value="nonce-avpvh_contact_send"'));
preg_match('/name="avpvh_contact_token" value="([^"]+)"/', $html, $m);
check('token sends to info by default', isset($m[1]) && explode('.', $m[1])[1] === 'info');
check('no privacy link without a setting', !str_contains($html, 'privacyverklaring') && str_contains($html, 'alleen om je bericht te beantwoorden'));
check('nothing from Google', !str_contains($html, 'google'));

$GLOBALS['privacy_url'] = 'https://example.test/privacy/';
$html = $form->render(['to' => 'secretaris']);
check('privacy link with a setting', str_contains($html, 'href="https://example.test/privacy/"'));
preg_match('/name="avpvh_contact_token" value="([^"]+)"/', $html, $m);
check('to="secretaris" goes into the token', explode('.', $m[1])[1] === 'secretaris');
$html = $form->render(['to' => 'nobody']);
preg_match('/name="avpvh_contact_token" value="([^"]+)"/', $html, $m);
check('unknown to falls back to info', explode('.', $m[1])[1] === 'info');
check('non-array atts work', str_contains($form->render(''), '<form'));

$GLOBALS['logged_in'] = true;
$html = $form->render([]);
check('prefills a logged-in visitor', str_contains($html, 'value="Ada Testpersoon"') && str_contains($html, 'value="ada@example.test"'));
$GLOBALS['logged_in'] = false;

$_GET['contact'] = 'verzonden';
$html = $form->render([]);
check('thank-you after sending', str_contains($html, 'je bericht is verstuurd') && !str_contains($html, '<form'));
unset($_GET['contact']);

$GLOBALS['queried'] = 25;
check('action uses the page permalink', str_contains($form->render([]), 'action="https://example.test/contact/"'));

// --- Process ----------------------------------------------------------------
reset_state();
$r = AVPVH_Contact_Form::process(post());
check('valid post sends', $r['errors'] === [] && count($GLOBALS['mails']) === 1);
$mail = $GLOBALS['mails'][0];
check('mail goes to the function address', $mail['to'] === 'info@example.test');
check('subject carries the given subject', $mail['subject'] === '[Contactformulier] Meegraven');
check('Reply-To is the visitor', $mail['headers'] === ['Reply-To: bert@example.test']);
check('body has name, address and message', str_contains($mail['body'], 'Naam: Bert Proef') && str_contains($mail['body'], 'E-mail: bert@example.test') && str_contains($mail['body'], "Mag ik een keer meegraven?\nGroet, Bert"));
check('body names the site', str_contains($mail['body'], 'contactformulier van Voorbeeldvereniging'));
check('counts towards the hourly limit', array_values($GLOBALS['transients']) === [1]);

reset_state();
AVPVH_Contact_Form::process(post(['subject' => '', 'message' => 'een twee drie vier vijf zes zeven acht negen tien']));
check('no subject: start of the message', $GLOBALS['mails'][0]['subject'] === '[Contactformulier] een twee drie vier vijf zes zeven acht…' && str_contains($GLOBALS['mails'][0]['body'], 'Onderwerp: -'));

reset_state();
AVPVH_Contact_Form::process(post(['avpvh_contact_token' => token('secretaris')]));
check('token picks the recipient', $GLOBALS['mails'][0]['to'] === 'secretaris@example.test');

reset_state();
$r = AVPVH_Contact_Form::process(post(['_wpnonce' => 'wrong']));
check('bad nonce: expired, nothing sent', isset($r['errors']['form']) && $GLOBALS['mails'] === [] && $r['values']['name'] === 'Bert Proef');

$r = AVPVH_Contact_Form::process(post(['avpvh_contact_token' => 'x.y']));
check('malformed token: expired', isset($r['errors']['form']) && $GLOBALS['mails'] === []);
$t = token();
$r = AVPVH_Contact_Form::process(post(['avpvh_contact_token' => str_replace('.info.', '.secretaris.', $t)]));
check('altered recipient: expired', isset($r['errors']['form']) && $GLOBALS['mails'] === []);
$r = AVPVH_Contact_Form::process(post(['avpvh_contact_token' => token('info', 2 * 86400)]));
check('old token: expired', isset($r['errors']['form']) && $GLOBALS['mails'] === []);

$r = AVPVH_Contact_Form::process(post(['website' => 'https://spam.example']));
check('honeypot: silent success, nothing sent', $r['errors'] === [] && $GLOBALS['mails'] === []);
$r = AVPVH_Contact_Form::process(post(['avpvh_contact_token' => token('info', 1)]));
check('too fast: silent success, nothing sent', $r['errors'] === [] && $GLOBALS['mails'] === []);

$r = AVPVH_Contact_Form::process(post(['name' => '', 'email' => 'geen-adres', 'message' => '  ']));
check('missing fields: one error each', array_keys($r['errors']) === ['name', 'email', 'message'] && $GLOBALS['mails'] === []);
check('values kept for the next try', $r['values']['subject'] === 'Meegraven');
$r = AVPVH_Contact_Form::process(post(['message' => str_repeat('a', 5001), 'subject' => str_repeat('b', 151)]));
check('too long: errors', isset($r['errors']['message'], $r['errors']['subject']) && $GLOBALS['mails'] === []);
check('length error names the limit', str_contains($r['errors']['message'], '5000'));
$r = AVPVH_Contact_Form::process(post(['name' => "Bert\r\nBcc: x@example.test"]));
check('no header injection via the name', !str_contains($GLOBALS['mails'][0]['body'] ?? '', "\r\nBcc") && $GLOBALS['mails'][0]['headers'] === ['Reply-To: bert@example.test']);

reset_state();
for ($i = 0; $i < AVPVH_Contact_Form::MAX_PER_HOUR; $i++) { AVPVH_Contact_Form::process(post()); }
$r = AVPVH_Contact_Form::process(post());
check('hourly limit per address', isset($r['errors']['form']) && count($GLOBALS['mails']) === AVPVH_Contact_Form::MAX_PER_HOUR);
$_SERVER['REMOTE_ADDR'] = '192.0.2.11';
$r = AVPVH_Contact_Form::process(post());
check('other address may still send', $r['errors'] === []);

reset_state();
$GLOBALS['mail_ok'] = false;
$r = AVPVH_Contact_Form::process(post());
check('mail failure: error, not counted', isset($r['errors']['form']) && $GLOBALS['transients'] === []);

reset_state();
$r = AVPVH_Contact_Form::process(post(['avpvh_contact_token' => token('kapot')]));
check('recipient without address: error', isset($r['errors']['form']) && $GLOBALS['mails'] === []);

// --- maybe_handle -----------------------------------------------------------
reset_state();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = post();
$form->maybe_handle();
check('GET is ignored', $GLOBALS['mails'] === []);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['other' => '1'];
$form->maybe_handle();
check('other POSTs are ignored', $GLOBALS['mails'] === []);

$_POST = post();
try {
    $form->maybe_handle();
    check('success redirects', false);
} catch (Redirected $e) {
    check('success redirects with ?contact=verzonden', $e->getMessage() === 'https://example.test/contact/?contact=verzonden' && count($GLOBALS['mails']) === 1);
}

$_POST = post(['email' => 'fout']);
$form->maybe_handle();
$html = $form->render([]);
check('errors shown in the form', str_contains($html, 'Vul een geldig e-mailadres in.') && str_contains($html, 'aria-invalid="true"') && str_contains($html, 'value="Bert Proef"'));
$_GET['contact'] = 'verzonden';
check('errors win over the thank-you', str_contains($form->render([]), '<form'));
unset($_GET['contact']);

$_POST = post(['_wpnonce' => 'oud']);
$form->maybe_handle();
check('form error shown on top', str_contains($form->render([]), 'role="alert">Het formulier is verlopen'));
set_result(null);

echo $fail === 0 ? "\nAll contact form tests passed.\n" : "\n$fail FAIL\n";
exit($fail === 0 ? 0 : 1);
