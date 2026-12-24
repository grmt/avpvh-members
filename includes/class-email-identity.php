<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once __DIR__ . '/redirect.php';
require_once __DIR__ . '/class-deferred-mail.php';

/**
 * Self-service e-mail-link verification: lets a member add a plain e-mail
 * address (no Google/Microsoft account needed, e.g. an ISP address) as a
 * login identity, proven by clicking a one-time confirmation link sent to
 * that address. There used to be a matching "log in via e-mail link" mode
 * here too, but it was redundant with Authelia's own reset-password/step1
 * page (which also doubles as a passwordless login for anyone without a
 * password yet) and has been removed — that page now also prefills the
 * username from a ?username= param, see nginx-config's authelia-custom.js.
 */
class AVPVH_Email_Identity {

    private const DELIVERY_HOOK = 'avpvh_email_identity_deliver';
    private const JOB_PREFIX = 'avpvh_email_identity_job_';
    const TOKEN_TTL_ADD = HOUR_IN_SECONDS;
    /** A link the board asked for may wait in someone's inbox for a while. */
    const TOKEN_TTL_REQUEST = 7 * DAY_IN_SECONDS;
    /** Confirmation mails a member can have sent per hour (handle_start_add()). */
    const MAILS_PER_HOUR = 5;

    public function __construct() {
        add_action(self::DELIVERY_HOOK, [$this, 'deliver']);
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('admin_post_avpvh_start_email_identity', [$this, 'handle_start_add']);
        add_action('admin_post_avpvh_request_email_confirmation', [$this, 'handle_request_confirmation']);
        add_action('admin_post_avpvh_mark_identity_incorrect', [$this, 'handle_mark_incorrect']);
    }

    public function register_routes(): void {
        register_rest_route('avpvh/v1', '/email-identity/confirm', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [$this, 'handle_confirm'],
            'permission_callback' => '__return_true',
        ]);
    }

    // -------------------------------------------------------------------
    // Add — self-service, triggered from the member profile page
    // -------------------------------------------------------------------

    /**
     * Self only — same reasoning as AVPVH_OAuth's add flow: whoever clicks
     * the confirmation link ends up owning the identity, so a household
     * member must not be able to start this for someone else and then
     * receive/complete it themselves.
     */
    public function handle_start_add(): void {
        check_admin_referer('avpvh_start_email_identity');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $own_member  = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $email       = AVPVH_DB::normalize_identity_email(sanitize_email(wp_unslash($_POST['email'] ?? '')));
        $profile_url = method_exists('AVPVH_Nav_Auth', 'profile_url') ? AVPVH_Nav_Auth::profile_url() : home_url('/member-profile/');

        if (!$own_member || !$member_id || $member_id !== (int) $own_member->id) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $parent_id = absint(wp_unslash($_POST['alias_of'] ?? 0));
        if (!is_email($email) || str_ends_with($email, '@avpvh.local')
            || ($parent_id && !AVPVH_Login_Aliases::valid_parent($member_id, $parent_id))) {
            avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, 'identity_error' => 'invalid_email'], $profile_url));
        }

        // Apply the hourly limit before checking whether the address is in use
        // or at the identity limit, so repeated probes are throttled too.
        if (!self::count_mail($member_id)) {
            avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, 'identity_error' => 'too_many_mails'], $profile_url));
        }

        // Translate now, in the visitor's language: deliver() may run later
        // from WP-Cron, where no visitor language cookie is available.
        $payload = [
            'mode' => 'add', 'member_id' => $member_id, 'email' => $email,
            'subject' => __('AV Philips van Horne — bevestig je e-mailadres', 'avpvh-members'),
            /* translators: 1: e-mail address, 2: confirmation link */
            'message' => __("Klik op deze link om %1\$s te koppelen als inlog-e-mailadres bij AV Philips van Horne:\n\n%2\$s\n\nDeze link is een uur geldig. Was jij dit niet? Dan hoef je niets te doen.", 'avpvh-members'),
        ];
        if ($parent_id) {
            $payload['alias_of'] = $parent_id;
        }
        $job = bin2hex(random_bytes(32));
        set_transient(self::JOB_PREFIX . $job, wp_json_encode($payload), self::TOKEN_TTL_ADD);
        $url = add_query_arg(['member_id' => $member_id, 'identity_email_sent' => '1'], $profile_url);
        AVPVH_Deferred_Mail::redirect($url, self::DELIVERY_HOOK, $job, [$this, 'deliver']);
    }

    // -------------------------------------------------------------------
    // Request — the board asks a member to confirm an address it added
    // -------------------------------------------------------------------

    /**
     * Sends the confirmation link for an unverified address that is already
     * the member's (typically one the board typed in). Whoever clicks it
     * proves the address is theirs; it adds nothing new, so the same link a
     * member gets from "Bevestigen" is safe to send on the board's behalf.
     */
    public function handle_request_confirmation(): void {
        check_admin_referer('avpvh_request_email_confirmation');
        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        self::require_member_admin($member_id);

        $back = self::admin_back_url($member_id);
        $identity = self::confirmable_identity($member_id, $identity_id);
        if (!$identity) {
            avpvh_safe_redirect_exit(add_query_arg(['identity_error' => 'not_confirmable'], $back));
        }
        if (!self::count_mail($member_id)) {
            avpvh_safe_redirect_exit(add_query_arg(['identity_error' => 'too_many_mails'], $back));
        }

        $payload = [
            'mode' => 'add', 'member_id' => $member_id, 'email' => (string) $identity->email, 'ttl' => self::TOKEN_TTL_REQUEST,
            'subject' => __('AV Philips van Horne — bevestig je e-mailadres', 'avpvh-members'),
            /* translators: 1: e-mail address, 2: confirmation link */
            'message' => __("De ledenadministratie van AV Philips van Horne heeft %1\$s bij je gegevens gezet. Klik op deze link om te bevestigen dat dit adres van jou is:\n\n%2\$s\n\nDeze link is zeven dagen geldig. Klopt het niet? Dan hoef je niets te doen.", 'avpvh-members'),
        ];
        $job = bin2hex(random_bytes(32));
        set_transient(self::JOB_PREFIX . $job, wp_json_encode($payload), self::TOKEN_TTL_ADD);
        AVPVH_Deferred_Mail::redirect(add_query_arg(['identity_confirmation_requested' => '1'], $back), self::DELIVERY_HOOK, $job, [$this, 'deliver']);
    }

    /**
     * The board marks an address as wrong (a bounce, someone else's
     * address), with an optional reason, or clears the mark. No mail goes
     * to a wrong address; the member sees it struck through and can confirm
     * it again, which clears the mark.
     */
    public function handle_mark_incorrect(): void {
        check_admin_referer('avpvh_mark_identity_incorrect');
        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        $incorrect   = !empty($_POST['incorrect']);
        $reason      = sanitize_text_field(wp_unslash($_POST['incorrect_reason'] ?? ''));
        self::require_member_admin($member_id);

        $back = self::admin_back_url($member_id);
        $identity = null;
        foreach (AVPVH_DB::get_member_identities($member_id) as $row) {
            if ((int) $row->id === $identity_id) {
                $identity = $row;
            }
        }
        if (!$identity || !AVPVH_DB::set_identity_incorrect($member_id, $identity_id, $incorrect, $reason)) {
            avpvh_safe_redirect_exit(add_query_arg(['identity_error' => 'not_marked'], $back));
        }
        $logged = $reason !== '' ? $reason : __('onjuist', 'avpvh-members');
        AVPVH_DB::log_member_change($member_id, 'email_incorrect', (string) $identity->email, $incorrect ? $logged : null);
        avpvh_safe_redirect_exit(add_query_arg([$incorrect ? 'identity_marked_incorrect' : 'identity_marked_correct' => '1'], $back));
    }

    /** Member administrators only; a target with elevated access needs a site administrator. */
    private static function require_member_admin(int $member_id): void {
        if (!AVPVH_Roles::can_manage_members()
            || (AVPVH_Roles::member_has_elevated_access($member_id) && !current_user_can('manage_options'))) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }
    }

    /** Back where the board came from, without the notices of an earlier action. */
    private static function admin_back_url(int $member_id): string {
        return remove_query_arg(
            ['identity_error', 'identity_confirmation_requested', 'identity_email_sent', 'identity_marked_incorrect', 'identity_marked_correct'],
            wp_get_referer() ?: admin_url('admin.php?page=avpvh-member-detail&id=' . $member_id)
        );
    }

    /** The member's own unverified (or wrong-marked), non-alias identity with a real address, or null. */
    public static function confirmable_identity(int $member_id, int $identity_id): ?object {
        foreach (AVPVH_DB::get_member_identities($member_id) as $identity) {
            if ((int) $identity->id === $identity_id) {
                return self::is_confirmable($identity) ? $identity : null;
            }
        }
        return null;
    }

    /** Whether a confirmation link can be sent for this identity row. */
    public static function is_confirmable(object $identity): bool {
        $email = strtolower((string) ($identity->email ?? ''));
        return (empty($identity->verified_at) || !empty($identity->is_incorrect)) && empty($identity->alias_of)
            && is_email($email) && !str_ends_with($email, '@avpvh.local');
    }

    /** Counts one confirmation mail for this member; false once the hourly limit is reached. */
    private static function count_mail(int $member_id): bool {
        $sent_key = 'avpvh_email_identity_sent_' . $member_id;
        $sent     = (int) get_transient($sent_key);
        if ($sent >= self::MAILS_PER_HOUR) {
            return false;
        }
        set_transient($sent_key, $sent + 1, HOUR_IN_SECONDS);
        return true;
    }

    public function deliver(string $job): void {
        $key = self::JOB_PREFIX . $job;
        $payload = json_decode((string) get_transient($key), true);
        if (!$payload || !delete_transient($key)) {
            return;
        }
        $email = $payload['email'];
        if (!$this->may_send($payload)) {
            return;
        }
        $subject = (string) ($payload['subject'] ?? '');
        $message = (string) ($payload['message'] ?? '');
        $ttl     = (int) ($payload['ttl'] ?? self::TOKEN_TTL_ADD) === self::TOKEN_TTL_REQUEST ? self::TOKEN_TTL_REQUEST : self::TOKEN_TTL_ADD;
        unset($payload['subject'], $payload['message'], $payload['ttl']);
        if ($subject === '' || $message === '') {
            return;
        }
        $token = $this->store_token($payload, $ttl);
        $body = sprintf($message, $email, $this->confirm_url($token));
        if (!wp_mail($email, $subject, $body)) {
            delete_transient(self::token_key($token));
        }
    }

    /** Whether the address may still be offered to this member, as an address or alias. */
    private function may_send(array $payload): bool {
        $email = $payload['email'];
        $member_id = $payload['member_id'];
        if ($this->email_claimed_by_someone_else($email, $member_id)) {
            return false;
        }
        $existing = AVPVH_DB::get_identity_by_email($email);
        if (!empty($payload['alias_of'])) {
            return !$existing && AVPVH_Login_Aliases::directory_available($email)
                && AVPVH_Login_Aliases::valid_parent($member_id, $payload['alias_of']);
        }
        return empty($existing->alias_of) && ($existing || AVPVH_DB::get_member_identity_count($member_id) < 3);
    }

    // -------------------------------------------------------------------
    // Confirm endpoint (the clicked link from the add e-mail lands here)
    // -------------------------------------------------------------------

    public function handle_confirm(\WP_REST_Request $request): void {
        $token = sanitize_text_field((string) $request->get_param('token'));
        $key   = $token !== '' ? self::token_key($token) : '';
        $stored = $key !== '' ? get_transient($key) : false;

        $payload = $stored ? json_decode((string) $stored, true) : null;
        if (!is_array($payload) || ($payload['mode'] ?? '') !== 'add') {
            wp_die(esc_html__('Deze link is ongeldig of verlopen. Vraag een nieuwe aan.', 'avpvh-members'), esc_html__('Link verlopen', 'avpvh-members'), ['response' => 400]);
        }

        // GET only renders a confirmation button so mail-security scanners
        // and link prefetchers cannot consume the token or link an address.
        if (strtoupper((string) $request->get_method()) !== 'POST') {
            nocache_headers();
            header('Referrer-Policy: no-referrer');
            wp_die(
                '<p>' . sprintf(
                    /* translators: %s: e-mail address */
                    esc_html__('Wil je %s koppelen als inlog-e-mailadres bij AV Philips van Horne?', 'avpvh-members'),
                    '<strong>' . esc_html((string) ($payload['email'] ?? '')) . '</strong>'
                ) . '</p>'
                . '<form method="post" action="' . esc_url(rest_url('avpvh/v1/email-identity/confirm')) . '">'
                . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
                . '<p><button type="submit" class="button button-primary">' . esc_html__('Ja, e-mailadres bevestigen', 'avpvh-members') . '</button></p>'
                . '</form>',
                esc_html__('E-mailadres bevestigen', 'avpvh-members'),
                ['response' => 200]
            );
        }

        if (!delete_transient($key)) {
            wp_die(esc_html__('Deze link is verlopen.', 'avpvh-members'), '', ['response' => 400]);
        }
        $this->confirm_add($payload);
    }

    private function confirm_add(array $payload): void {
        $member_id   = (int) ($payload['member_id'] ?? 0);
        $email       = (string) ($payload['email'] ?? '');
        $profile_url = method_exists('AVPVH_Nav_Auth', 'profile_url') ? AVPVH_Nav_Auth::profile_url() : home_url('/member-profile/');

        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        // Re-check at click time too — the address could have been claimed
        // by someone else in the window between request and click. Confirming
        // an address the member already has keeps its login method.
        $existing = AVPVH_DB::get_identity_by_email($email);
        $own      = $existing && (int) $existing->member_id === $member_id && empty($payload['alias_of']);
        $provider = $own && !empty($existing->provider) ? (string) $existing->provider : 'email';
        $saved = !$this->email_claimed_by_someone_else($email, $member_id)
            && (!empty($payload['alias_of'])
                ? AVPVH_Login_Aliases::add_confirmed_alias($member_id, $payload['alias_of'], $email)
                : AVPVH_DB::ensure_identity($member_id, $provider, $email, false, true));
        if (!$saved) {
            avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, 'identity_error' => 'in_use'], $profile_url));
        }
        if ($own) {
            self::clear_incorrect_mark($member_id, $existing, $email);
        }

        $actor_user = !empty($member->wp_user_id) ? get_userdata((int) $member->wp_user_id) : null;
        if ($actor_user) {
            AVPVH_Member_Profile_Form::notify_identity_change($member, $member, $own ? 'bevestigd' : 'toegevoegd', 'email', $email, $actor_user);
        }

        avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, $own ? 'identity_confirmed' : 'identity_added' => '1'], $profile_url));
    }

    // -------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------

    /** Clicking the link proves the mailbox works: a wrong-mark on the member's own address goes. */
    private static function clear_incorrect_mark(int $member_id, object $identity, string $email): void {
        if (!empty($identity->is_incorrect)) {
            AVPVH_DB::set_identity_incorrect($member_id, (int) $identity->id, false);
            AVPVH_DB::log_member_change($member_id, 'email_incorrect', $email, null);
        }
    }

    private function email_claimed_by_someone_else(string $email, int $member_id): bool {
        $existing_identity = AVPVH_DB::get_identity_by_email($email);
        if ($existing_identity && (int) $existing_identity->member_id !== $member_id) {
            return true;
        }
        $existing_owner = AVPVH_DB::get_member_by_email($email);
        return $existing_owner && (int) $existing_owner->id !== $member_id;
    }

    /** Transient key for a confirmation token: hashed so raw tokens stay out of wp_options. */
    public static function token_key(string $token): string {
        return 'avpvh_email_identity_' . hash('sha256', $token);
    }

    private function store_token(array $payload, int $ttl): string {
        $token = bin2hex(random_bytes(32));
        set_transient(self::token_key($token), wp_json_encode($payload), $ttl);
        return $token;
    }

    private function confirm_url(string $token): string {
        return rest_url('avpvh/v1/email-identity/confirm') . '?token=' . $token;
    }
}
