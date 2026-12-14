<?php
declare(strict_types=1);

defined('ABSPATH') || exit; // @codeCoverageIgnore
require_once __DIR__ . '/class-deferred-mail.php';

/**
 * An unbound provider account needs a one-time proof of a registered
 * mailbox. The proof stays in the initiating browser. No bearer links,
 * provider tokens, subjects or email addresses go into redirect URLs.
 */
final class AVPVH_OAuth_Verification {
    public const DELIVERY_HOOK = 'avpvh_oauth_deliver_code';
    private const JOB_PREFIX = 'avpvh_oauth_delivery_';
    private const PREFIX = 'avpvh_oauth_state_verify_';
    private const PAGE = '/avpvh-login/?oauth_link=1';

    public static function begin(string $provider, array $account, string $redirect_to): never {
        self::next([
            'provider' => $provider, 'subject' => $account['subject'],
            'hint' => $account['email'], 'redirect_to' => $redirect_to,
        ]);
    }

    private static function next(array $payload, ?string $email = null): never {
        $flow = AVPVH_OIDC::begin();
        $payload['csrf'] = $flow['nonce'];
        $key = AVPVH_OIDC::state_key(self::PREFIX, $flow['state']);
        if (!set_transient($key, wp_json_encode($payload), AVPVH_OIDC::STATE_TTL)) {
            self::fail();
        }
        if ($email !== null) {
            // The browser state has no delivery status or registration data.
            // Neither the scheduled hook nor its arguments contain the address.
            $job = hash('sha256', $flow['nonce']);
            // Translate before dispatch. WP-Cron has no visitor language cookie.
            $delivery = [
                'state' => $key, 'email' => $email, 'expires' => time() + AVPVH_OIDC::STATE_TTL,
                'subject' => __('Je eenmalige inlogcode voor AV Philips van Horne', 'avpvh-members'),
                /* translators: 1: provider, 2: one-time code */
                'message' => __("Je code om je %1\$s-account aan je profiel bij AV Philips van Horne te koppelen is %2\$s.\n\nVul de code binnen 10 minuten in op de website waar je de koppeling zelf hebt gestart. Deel de code met niemand. Heb je dit niet aangevraagd? Negeer deze e-mail.", 'avpvh-members'),
            ];
            if (!set_transient(self::JOB_PREFIX . $job, wp_json_encode($delivery), AVPVH_OIDC::STATE_TTL)) {
                self::fail();
            }
            AVPVH_Deferred_Mail::redirect(home_url(self::PAGE), self::DELIVERY_HOOK, $job, [self::class, 'deliver']);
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
        $confirm = !empty($payload['confirm']);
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
                    <p><?php esc_html_e('Als je adres bij AV Philips van Horne bekend is, stuurt de vereniging je een code. Vul die hier binnen 10 minuten in. Deel de code met niemand.', 'avpvh-members'); ?></p>
                    <label for="avpvh-link-code"><?php esc_html_e('Eenmalige code', 'avpvh-members'); ?></label>
                    <input id="avpvh-link-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{8}" maxlength="8" required>
                    <button type="submit"><?php esc_html_e('Koppelen en inloggen', 'avpvh-members'); ?></button>
                <?php else : ?>
                    <p><?php printf(/* translators: %s: login provider */ esc_html__('Je bent aangemeld bij %s. De website van AV Philips van Horne vraagt je eenmalig om je e-mailadres te bevestigen, ook als je hier al eerder met dit account hebt ingelogd.', 'avpvh-members'), esc_html($provider)); ?></p>
                    <p><?php printf(/* translators: %s: login provider */ esc_html__('Na de koppeling herkent de website je account ook als %s een ander e-mailadres doorgeeft.', 'avpvh-members'), esc_html($provider)); ?></p>
                    <p><?php esc_html_e('Vul een e-mailadres in waarmee je bij de vereniging geregistreerd staat. Pas het voorgestelde adres zo nodig aan.', 'avpvh-members'); ?></p>
                    <label for="avpvh-link-email"><?php esc_html_e('E-mailadres bij de vereniging', 'avpvh-members'); ?></label>
                    <input id="avpvh-link-email" name="email" type="email" autocomplete="email" value="<?php echo esc_attr($payload['hint']); ?>" required>
                    <small><?php esc_html_e('Het e-mailadres waarop je berichten van de vereniging ontvangt, blijft hetzelfde.', 'avpvh-members'); ?></small>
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
        if (empty($payload['confirm'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
            if (!self::allow('ip:' . $ip) || !self::allow('account:' . $payload['subject'])) {
                self::fail();
            }
            $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
            unset($payload['hint']);
            $payload['confirm'] = true;
            self::next($payload, $email);
        }

        // Every wrong code looks up an absent key. Do not fetch a delivery
        // result by browser alone: its presence would expose registration.
        $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
        $proof_key = self::proof_key($payload['csrf'], $code);
        $proof = json_decode((string) get_transient($proof_key), true);
        if (!$proof || !delete_transient($proof_key)
            || !AVPVH_OAuth_Links::bind($payload['provider'], $payload['subject'], $proof['member_id'],
                $proof['identity_id'], $proof['email'], true)) {
            self::fail();
        }
        return $payload + $proof;
    }

    private static function proof_key(string $nonce, string $code): string {
        return 'avpvh_oauth_state_proof_' . wp_hash($nonce . ':' . $code);
    }

    private static function allow(string $bucket): bool {
        $key = 'avpvh_oauth_limit_' . hash('sha256', $bucket);
        $count = (int) get_transient($key);
        return $count < 5 && set_transient($key, $count + 1, 15 * MINUTE_IN_SECONDS);
    }

    /** Consume an opaque job once. Never modify or recreate the browser state. */
    public static function deliver(string $job): void {
        $key = self::JOB_PREFIX . $job;
        $delivery = json_decode((string) get_transient($key), true);
        if (!$delivery || !delete_transient($key) || empty($delivery['message']) || empty($delivery['subject'])) {
            return;
        }
        $payload = json_decode((string) get_transient($delivery['state']), true);
        if (empty($payload['confirm']) || !hash_equals(hash('sha256', $payload['csrf']), $job)
            || $delivery['expires'] <= time()) {
            return;
        }
        $email = $delivery['email'];
        if (!self::allow('address:' . $email)) {
            return;
        }
        $row = AVPVH_OAuth_Links::target($email);
        $ttl = $delivery['expires'] - time();
        if (!$row || $ttl <= 0) {
            return;
        }
        $code = (string) random_int(10000000, 99999999);
        $proof_key = self::proof_key($payload['csrf'], $code);
        $proof = [
            'member_id' => (int) $row->member_id,
            'identity_id' => (int) $row->id,
            'email' => $row->email,
        ];
        if (!set_transient($proof_key, wp_json_encode($proof), $ttl)) {
            return;
        }
        $provider = AVPVH_OAuth::PROVIDERS[$payload['provider']]['label'];
        $message = sprintf($delivery['message'], $provider, $code);
        if (!wp_mail($row->email, $delivery['subject'], $message)) {
            delete_transient($proof_key);
        }
    }
}
