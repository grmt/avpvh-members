<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once __DIR__ . '/redirect.php';

/**
 * A contact form on the site itself, so visitors load nothing from a third
 * party. Usage: [avpvh_contact] or [avpvh_contact to="secretaris"], where
 * "to" is a function address slug (AVPVH_Role_Emails), "info" by default.
 *
 * The form posts to its own page, not to admin-post.php: on a site behind a
 * login proxy /wp-admin/ may ask visitors to log in. The message is sent by
 * e-mail with the visitor as Reply-To and is not stored by this plugin.
 *
 * Spam brakes, none of which send anything to a third party:
 * - a hidden field people leave empty (a filled one is dropped silently);
 * - a signed form token: too fast after loading is dropped silently, an
 *   old or altered token asks to try again;
 * - at most MAX_PER_HOUR messages per IP address (hashed) per hour.
 */
class AVPVH_Contact_Form {
    const SHORTCODE = 'avpvh_contact';
    const NONCE = 'avpvh_contact_send';
    const SENT_ARG = 'contact';
    const MAX_PER_HOUR = 5;
    const MIN_SECONDS = 3;
    const MAX_AGE = 86400;
    const LIMITS = ['name' => 100, 'email' => 254, 'subject' => 150, 'message' => 5000];

    /** @var array{errors: array<string, string>, values: array<string, string>}|null Result of a post that is shown again. */
    private static ?array $result = null;

    public function __construct() {
        add_shortcode(self::SHORTCODE, [$this, 'render']);
        add_action('template_redirect', [$this, 'maybe_handle']);
    }

    /** Handles a posted form; a sent message redirects back with ?contact=verzonden. */
    public function maybe_handle(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in process()
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || !isset($_POST['avpvh_contact'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in process()
        $post = wp_unslash($_POST);
        $result = self::process(is_array($post) ? $post : []);
        if ($result['errors'] !== []) {
            self::$result = $result;
            return;
        }
        avpvh_safe_redirect_exit(add_query_arg(self::SENT_ARG, 'verzonden', self::page_url()));
    }

    /**
     * Checks and sends one posted form.
     *
     * @param array<string, mixed> $post Unslashed $_POST.
     * @return array{errors: array<string, string>, values: array<string, string>}
     */
    public static function process(array $post): array {
        $values = self::clean_values($post);
        $to = '';
        $errors = self::check_post($post, $values, $to);
        if ($errors === []) {
            $errors = self::deliver($to, $values);
        }
        // null: a bot, which gets the same answer as a sent message.
        return $errors ? ['errors' => $errors, 'values' => $values] : ['errors' => [], 'values' => []];
    }

    /**
     * Everything checked before sending: [] when the post may be sent, null
     * when it comes from a bot (dropped silently), else field => message.
     * Sets $to to the recipient slug from the form token.
     *
     * @param array<string, mixed> $post
     * @param array{name: string, email: string, subject: string, message: string} $values
     * @return array<string, string>|null
     */
    private static function check_post(array $post, array $values, string &$to): ?array {
        $token = wp_verify_nonce((string) ($post['_wpnonce'] ?? ''), self::NONCE)
            ? self::read_token((string) ($post['avpvh_contact_token'] ?? ''))
            : null;
        if ($token === null || time() - $token['time'] > self::MAX_AGE) {
            return ['form' => __('Het formulier is verlopen. Verstuur je bericht opnieuw.', 'avpvh-members')];
        }
        $to = $token['to'];
        if (trim((string) ($post['website'] ?? '')) !== '' || time() - $token['time'] < self::MIN_SECONDS) {
            return null;
        }
        return self::validate($values);
    }

    /**
     * Sends a checked message, within the hourly limit per IP address.
     *
     * @param array{name: string, email: string, subject: string, message: string} $values
     * @return array<string, string> [] when sent, else ['form' => message].
     */
    private static function deliver(string $to, array $values): array {
        $rate_key = 'avpvh_contact_rate_' . substr(hash('sha256', sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''))), 0, 32);
        $sent = (int) get_transient($rate_key);
        $error = '';
        if ($sent >= self::MAX_PER_HOUR) {
            $error = __('Je hebt het afgelopen uur al een paar berichten gestuurd. Probeer het later opnieuw.', 'avpvh-members');
        } elseif (!self::send($to, $values)) {
            $error = __('Je bericht kon niet worden verstuurd. Probeer het later opnieuw.', 'avpvh-members');
        } else {
            set_transient($rate_key, $sent + 1, HOUR_IN_SECONDS);
        }
        return $error === '' ? [] : ['form' => $error];
    }

    /**
     * @param array<string, mixed> $post
     * @return array{name: string, email: string, subject: string, message: string}
     */
    private static function clean_values(array $post): array {
        return [
            'name'    => sanitize_text_field((string) ($post['name'] ?? '')),
            'email'   => sanitize_email((string) ($post['email'] ?? '')),
            'subject' => sanitize_text_field((string) ($post['subject'] ?? '')),
            'message' => sanitize_textarea_field((string) ($post['message'] ?? '')),
        ];
    }

    /**
     * @param array{name: string, email: string, subject: string, message: string} $values
     * @return array<string, string> Field => message.
     */
    private static function validate(array $values): array {
        $errors = [];
        if ($values['name'] === '') {
            $errors['name'] = __('Vul je naam in.', 'avpvh-members');
        }
        if ($values['email'] === '' || !is_email($values['email'])) {
            $errors['email'] = __('Vul een geldig e-mailadres in.', 'avpvh-members');
        }
        if ($values['message'] === '') {
            $errors['message'] = __('Schrijf je bericht.', 'avpvh-members');
        }
        foreach (self::LIMITS as $field => $max) {
            if (!isset($errors[$field]) && mb_strlen($values[$field]) > $max) {
                /* translators: %d: maximum number of characters */
                $errors[$field] = sprintf(__('Gebruik hier hoogstens %d tekens.', 'avpvh-members'), $max);
            }
        }
        return $errors;
    }

    /** @param array{name: string, email: string, subject: string, message: string} $values */
    private static function send(string $to_slug, array $values): bool {
        $to = AVPVH_Roles::role_email($to_slug);
        if ($to === '') {
            return false;
        }
        $topic = $values['subject'] !== '' ? $values['subject'] : wp_trim_words($values['message'], 8, '…');
        /* translators: %s: subject the visitor gave, or the start of the message */
        $subject = sprintf(__('[Contactformulier] %s', 'avpvh-members'), $topic);
        $body = sprintf(
            /* translators: 1: site name, 2: name, 3: e-mail address, 4: subject, 5: message */
            __("Bericht via het contactformulier van %1\$s.\n\nNaam: %2\$s\nE-mail: %3\$s\nOnderwerp: %4\$s\n\n%5\$s\n\n-- \nMet Beantwoorden gaat je antwoord naar de afzender.", 'avpvh-members'),
            get_bloginfo('name'),
            $values['name'],
            $values['email'],
            $values['subject'] !== '' ? $values['subject'] : '-',
            $values['message']
        );
        return (bool) wp_mail($to, $subject, $body, ['Reply-To: ' . $values['email']]);
    }

    /** A form token: when the form was shown and where it sends to, signed. */
    private static function make_token(string $to_slug, ?int $time = null): string {
        $time = $time ?? time();
        return $time . '.' . $to_slug . '.' . wp_hash($time . '|' . $to_slug, 'nonce');
    }

    /** @return array{time: int, to: string}|null */
    private static function read_token(string $token): ?array {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !hash_equals(wp_hash($parts[0] . '|' . $parts[1], 'nonce'), $parts[2])) {
            return null;
        }
        return ['time' => (int) $parts[0], 'to' => $parts[1]];
    }

    private static function page_url(): string {
        $id = function_exists('get_queried_object_id') ? (int) get_queried_object_id() : 0;
        $url = $id > 0 ? (string) get_permalink($id) : '';
        return $url !== '' ? $url : home_url('/');
    }

    /** @param array<string, string>|string $atts */
    public function render($atts = []): string {
        $atts = shortcode_atts(['to' => AVPVH_Role_Emails::GENERAL], is_array($atts) ? $atts : [], self::SHORTCODE);
        $to = AVPVH_Role_Emails::clean_slug((string) $atts['to']);
        if ($to === '' || !array_key_exists($to, AVPVH_Role_Emails::catalog())) {
            $to = AVPVH_Role_Emails::GENERAL;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the thank-you text
        if (self::$result === null && sanitize_key(wp_unslash($_GET[self::SENT_ARG] ?? '')) === 'verzonden') {
            return '<div class="avpvh-contact avpvh-contact-sent" role="status"><p>'
                . esc_html__('Bedankt, je bericht is verstuurd. We reageren zo snel mogelijk.', 'avpvh-members')
                . '</p></div>';
        }

        $result = self::$result ?? ['errors' => [], 'values' => self::prefill()];
        return self::form_html($to, $result['values'], $result['errors']);
    }

    /** @return array<string, string> Name and e-mail of a logged-in visitor. */
    private static function prefill(): array {
        if (!is_user_logged_in()) {
            return [];
        }
        $user = wp_get_current_user();
        return ['name' => (string) $user->display_name, 'email' => (string) $user->user_email];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private static function form_html(string $to, array $values, array $errors): string {
        $html = '<form class="avpvh-contact" method="post" action="' . esc_url(self::page_url()) . '" novalidate>';
        if (isset($errors['form'])) {
            $html .= '<p class="avpvh-contact-error" role="alert">' . esc_html($errors['form']) . '</p>';
        }
        $html .= self::field('name', __('Naam', 'avpvh-members'), 'text', $values, $errors, true, 'name');
        $html .= self::field('email', __('E-mailadres', 'avpvh-members'), 'email', $values, $errors, true, 'email');
        $html .= self::field('subject', __('Onderwerp', 'avpvh-members'), 'text', $values, $errors, false, 'off');
        $html .= self::field('message', __('Bericht', 'avpvh-members'), 'textarea', $values, $errors, true, 'off');

        // Hidden from people (and screen readers); bots fill it in.
        $html .= '<p class="avpvh-contact-hp" aria-hidden="true" style="position:absolute;left:-9999px;">'
            . '<label for="avpvh-contact-website">' . esc_html__('Laat dit veld leeg', 'avpvh-members') . '</label>'
            . '<input type="text" id="avpvh-contact-website" name="website" value="" tabindex="-1" autocomplete="off"></p>';
        $html .= '<input type="hidden" name="avpvh_contact" value="1">';
        $html .= '<input type="hidden" name="avpvh_contact_token" value="' . esc_attr(self::make_token($to)) . '">';
        $html .= wp_nonce_field(self::NONCE, '_wpnonce', false, false);

        $privacy = AVPVH_Site_Settings::privacy_url();
        $notice = __('We gebruiken je gegevens alleen om je bericht te beantwoorden.', 'avpvh-members');
        if ($privacy !== '') {
            $notice .= ' ' . sprintf(
                /* translators: %s: privacy statement URL */
                __('Lees meer in onze <a href="%s" target="_blank" rel="noopener">privacyverklaring</a>.', 'avpvh-members'),
                esc_url($privacy)
            );
        }
        $html .= '<p class="avpvh-contact-privacy">' . wp_kses($notice, ['a' => ['href' => [], 'target' => [], 'rel' => []]]) . '</p>';
        $html .= '<p><button type="submit" class="wp-element-button">' . esc_html__('Versturen', 'avpvh-members') . '</button></p>';
        return $html . '</form>';
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private static function field(string $name, string $label, string $type, array $values, array $errors, bool $required, string $autocomplete): string {
        $id = 'avpvh-contact-' . $name;
        $value = $values[$name] ?? '';
        $error = $errors[$name] ?? '';
        $attrs = ' id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" maxlength="' . (int) self::LIMITS[$name] . '"'
            . ' autocomplete="' . esc_attr($autocomplete) . '"'
            . ($required ? ' required aria-required="true"' : '')
            . ($error !== '' ? ' aria-invalid="true" aria-describedby="' . esc_attr($id . '-error') . '"' : '');
        $input = $type === 'textarea'
            ? '<textarea' . $attrs . ' rows="8">' . esc_textarea($value) . '</textarea>'
            : '<input type="' . esc_attr($type) . '"' . $attrs . ' value="' . esc_attr($value) . '">';
        $label_text = esc_html($label) . ($required ? '' : ' <span class="avpvh-contact-optional">' . esc_html__('(niet verplicht)', 'avpvh-members') . '</span>');
        return '<p class="avpvh-contact-field"><label for="' . esc_attr($id) . '">' . $label_text . '</label><br>' . $input
            . ($error !== '' ? '<span class="avpvh-contact-error" id="' . esc_attr($id . '-error') . '">' . esc_html($error) . '</span>' : '')
            . '</p>';
    }
}
