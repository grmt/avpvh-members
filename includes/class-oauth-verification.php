<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/**
 * An unbound provider account needs a one-time proof of a registered
 * mailbox. The proof stays in the initiating browser. No bearer links,
 * provider tokens, subjects or email addresses go into redirect URLs.
 */
final class AVPVH_OAuth_Verification {
    private const PREFIX = 'avpvh_oauth_state_verify_';
    private const PAGE = '/avpvh-login/?oauth_link=1';

    public static function begin(string $provider, array $account, string $redirect_to): never {
        self::next([
            'provider' => $provider, 'subject' => $account['subject'],
            'hint' => $account['email'], 'redirect_to' => $redirect_to,
        ]);
    }

    private static function next(array $payload): never {
        $flow = AVPVH_OIDC::begin();
        $payload['csrf'] = $flow['nonce'];
        $key = AVPVH_OIDC::state_key(self::PREFIX, $flow['state']);
        if (!set_transient($key, wp_json_encode($payload), AVPVH_OIDC::STATE_TTL)) {
            self::fail();
        }
        wp_safe_redirect(home_url(self::PAGE));
        exit;
    }

    private static function key(): string {
        $state = sanitize_text_field(wp_unslash($_COOKIE[AVPVH_OIDC::state_cookie_name()] ?? ''));
        return AVPVH_OIDC::state_key(self::PREFIX, $state);
    }

    private static function fail(): never {
        wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_link_failed'));
        exit;
    }

    /** Called only on the login page, with caching disabled. */
    public static function form(): string {
        $payload = json_decode((string) get_transient(self::key()), true);
        $provider = AVPVH_OAuth::PROVIDERS[$payload['provider'] ?? '']['label'] ?? '';
        if (!$provider) {
            return '<p>' . esc_html__('Deze verificatie is verlopen.', 'avpvh-members') . ' <a href="'
                . esc_url(home_url('/avpvh-login/')) . '">' . esc_html__('Opnieuw inloggen', 'avpvh-members') . '</a></p>';
        }
        $confirm = isset($payload['proof']);
        ob_start();
        ?>
        <div class="avpvh-login-page">
            <h2><?php printf(/* translators: %s: provider */ esc_html__('Koppel je %s-account', 'avpvh-members'), esc_html($provider)); ?></h2>
            <?php if (is_user_logged_in()) : ?>
                <p><?php esc_html_e('Je bent op de website nog ingelogd met je eerdere account. Na bevestiging log je in met het account dat je nu koppelt.', 'avpvh-members'); ?></p>
            <?php endif; ?>
            <form class="avpvh-oauth-link" method="post" action="<?php echo esc_url(rest_url('avpvh/v1/oauth/verify')); ?>">
                <input type="hidden" name="flow" value="<?php echo esc_attr($payload['csrf']); ?>">
                <?php if ($confirm) : ?>
                    <p><?php esc_html_e('Als dit adres bij de vereniging bekend is, ontvang je een code. Vul die binnen 10 minuten in. Deel de code met niemand.', 'avpvh-members'); ?></p>
                    <label for="avpvh-link-code"><?php esc_html_e('Eenmalige code', 'avpvh-members'); ?></label>
                    <input id="avpvh-link-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{8}" maxlength="8" required>
                    <button type="submit"><?php esc_html_e('Koppelen en inloggen', 'avpvh-members'); ?></button>
                <?php else : ?>
                    <p><?php esc_html_e('Bevestig eenmalig een e-mailadres dat bij de vereniging bekend is. Je kunt ook een ander adres invullen dan het adres dat je bij het inloggen hebt gebruikt. Je contactadres blijft hetzelfde.', 'avpvh-members'); ?></p>
                    <label for="avpvh-link-email"><?php esc_html_e('E-mailadres bij de vereniging', 'avpvh-members'); ?></label>
                    <input id="avpvh-link-email" name="email" type="email" autocomplete="email" value="<?php echo esc_attr($payload['hint']); ?>" required>
                    <button type="submit"><?php esc_html_e('Stuur mij een code', 'avpvh-members'); ?></button>
                <?php endif; ?>
                <a href="<?php echo esc_url(home_url('/avpvh-login/')); ?>"><?php esc_html_e('Annuleren', 'avpvh-members'); ?></a>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Every transition consumes its browser-bound state, even on a wrong code. */
    public static function submit(\WP_REST_Request $request): array {
        $key = self::key();
        $payload = json_decode((string) get_transient($key), true);
        $body = $request->get_body_params();
        if (!is_array($payload) || !is_string($body['flow'] ?? null)
            || !hash_equals($payload['csrf'], $body['flow']) || !delete_transient($key)) {
            self::fail();
        }
        if (!isset($payload['proof'])) {
            self::send_code($payload, is_string($body['email'] ?? null) ? $body['email'] : '');
        }
        $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
        if (empty($payload['member_id']) || !preg_match('/\A[0-9]{8}\z/', $code)
            || !hash_equals($payload['proof'], wp_hash($code))
            || !AVPVH_OAuth_Links::bind($payload['provider'], $payload['subject'], $payload['member_id'],
                $payload['identity_id'], $payload['email'], true)) {
            self::fail();
        }
        return $payload;
    }

    private static function send_code(array $payload, string $email): never {
        $email = strtolower(trim($email));
        $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
        foreach (['ip:' . $ip, 'address:' . $email, 'account:' . $payload['subject']] as $bucket) {
            $key = 'avpvh_oauth_limit_' . hash('sha256', $bucket);
            $count = (int) get_transient($key);
            if ($count >= 5 || !set_transient($key, $count + 1, 15 * MINUTE_IN_SECONDS)) {
                self::fail();
            }
        }

        $row = AVPVH_OAuth_Links::target($email);
        $code = (string) random_int(10000000, 99999999);
        $payload['proof'] = wp_hash($code);
        unset($payload['hint']);
        if ($row) {
            $provider = AVPVH_OAuth::PROVIDERS[$payload['provider']]['label'];
            $message = sprintf(
                /* translators: 1: provider, 2: one-time code */
                __("Je code om je %1\$s-account aan je profiel bij AV Philips van Horne te koppelen is %2\$s.\n\nVul de code binnen 10 minuten in op de website waar je de koppeling zelf hebt gestart. Deel de code met niemand. Heb je dit niet aangevraagd? Negeer deze e-mail.", 'avpvh-members'),
                $provider, $code
            );
            if (wp_mail($row->email, __('Je eenmalige code voor AV Philips van Horne', 'avpvh-members'), $message)) {
                $payload['member_id'] = (int) $row->member_id;
                $payload['identity_id'] = (int) $row->id;
                $payload['email'] = $row->email;
            }
        }
        // Unknown addresses and delivery failures show the same form.
        self::next($payload);
    }
}
