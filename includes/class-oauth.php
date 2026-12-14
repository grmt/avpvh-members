<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
require_once __DIR__ . '/class-oauth-links.php';
require_once __DIR__ . '/class-oauth-verification.php';

/**
 * "Inloggen met Google/Microsoft" on the main site, and "add this account
 * to my profile". State bound to the browser, PKCE and an issuer-scoped
 * subject from the ID token: see AVPVH_OIDC.
 */
class AVPVH_OAuth {

    /** REST namespace of the OAuth start and callback routes. */
    const REST_NAMESPACE = 'avpvh/v1';

    const PROVIDERS = [
        'google' => [
            'label'        => 'Google',
            'auth_url'     => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url'    => 'https://oauth2.googleapis.com/token',
            'scope'        => 'openid email',
        ],
        'microsoft' => [
            'label'        => 'Microsoft',
            'auth_url'     => 'https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize',
            'token_url'    => 'https://login.microsoftonline.com/consumers/oauth2/v2.0/token',
            'scope'        => 'openid email',
        ],
    ];

    public function __construct() {
        add_action(AVPVH_OAuth_Verification::DELIVERY_HOOK, [AVPVH_OAuth_Verification::class, 'deliver']);
        add_action('admin_post_avpvh_unlink_oauth', [$this, 'unlink']);
        add_action('rest_api_init', [$this, 'register_routes']);
        add_filter('allowed_redirect_hosts', [$this, 'allow_provider_hosts']);
    }

    // Lets wp_safe_redirect() send the user on to Google/Microsoft's own
    // OAuth authorize endpoint instead of treating it as an unsafe external
    // target — the hosts come from self::PROVIDERS, a fixed constant, never
    // user input.
    public function allow_provider_hosts(array $hosts): array {
        foreach (self::PROVIDERS as $config) {
            $hosts[] = wp_parse_url($config['auth_url'], PHP_URL_HOST);
        }
        return $hosts;
    }

    public function register_routes(): void {
        register_rest_route(self::REST_NAMESPACE, '/oauth/verify', [
            'methods' => 'POST',
            'callback' => [$this, 'verify'],
            'permission_callback' => '__return_true', // Browser secret and one-time proof checked in submit().
        ]);
        foreach (array_keys(self::PROVIDERS) as $provider) {
            register_rest_route(self::REST_NAMESPACE, '/oauth/' . $provider . '/start', [
                'methods'             => 'GET',
                'callback'            => fn($r) => $this->start($provider, $r),
                'permission_callback' => '__return_true',
            ]);
            register_rest_route(self::REST_NAMESPACE, '/oauth/' . $provider . '/callback', [
                'methods'             => 'GET',
                'callback'            => fn($r) => $this->handle_callback($provider, $r),
                'permission_callback' => '__return_true',
            ]);
        }
    }

    public function start(string $provider, \WP_REST_Request $request): void {
        $client_id = get_option('avpvh_oauth_' . $provider . '_client_id');
        if (!$client_id) {
            wp_die(esc_html($provider) . ' login is niet geconfigureerd.', 'Fout', ['response' => 503]);
        }

        $add_member_id = (int) $request->get_param('add_member_id');
        $flow = AVPVH_OIDC::begin();
        $state_key = AVPVH_OIDC::state_key('avpvh_oauth_state_', $flow['state']);

        if ($add_member_id > 0) {
            if (!is_user_logged_in()) {
                wp_die('Je moet ingelogd zijn.', 'Fout', ['response' => 403]);
            }
            // Self only — a household member must not be able to start this
            // flow on someone else's behalf (see handle_add_identity_callback()
            // for why the completing check is also self-only, not household-wide).
            $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
            if (!$own_member || (int) $own_member->id !== $add_member_id) {
                wp_die('Geen toegang.', 'Fout', ['response' => 403]);
            }
            $identity_id = (int) $request->get_param('identity_id');
            $identity = self::own_identity($add_member_id, $identity_id);
            if (!$identity || empty($identity->verified_at) || wp_get_session_token() === '') {
                wp_die('Kies een bevestigd inlogadres op je eigen profiel.', 'Fout', ['response' => 403]);
            }
            // JSON, not a serialized array: AVPVH_Visitor_Delete_Accounts::tokens()
            // finds a member's pending flows by decoding these.
            set_transient($state_key, wp_json_encode([
                'provider'           => $provider,
                'mode'               => 'add',
                'member_id'          => $add_member_id,
                'requesting_user_id' => get_current_user_id(),
                'session'            => hash('sha256', wp_get_session_token()),
                'identity_id'        => $identity_id,
                'email'              => $identity->email,
                'verifier'           => $flow['verifier'],
                'nonce'              => $flow['nonce'],
            ]), AVPVH_OIDC::STATE_TTL);
        } else {
            $redirect_to = sanitize_text_field(wp_unslash($request->get_param('redirect_to') ?? ''));
            set_transient($state_key, wp_json_encode([
                'provider'    => $provider,
                'redirect_to' => $redirect_to,
                'verifier'    => $flow['verifier'],
                'nonce'       => $flow['nonce'],
            ]), AVPVH_OIDC::STATE_TTL);
        }

        $config = self::PROVIDERS[$provider];
        $params = [
            'client_id'     => $client_id,
            'redirect_uri'  => $this->callback_url($provider),
            'response_type' => 'code',
            'scope'         => $config['scope'],
            // Always show the provider's account picker, so a browser that
            // is signed in to someone else's Google/Microsoft account does
            // not log in as that person without asking.
            'prompt'        => 'select_account',
        ] + AVPVH_OIDC::authorize_params($flow);

        wp_safe_redirect($config['auth_url'] . '?' . http_build_query($params));
        exit;
    }

    private function get_client_ip(): string {
        // nginx talks FastCGI to PHP and sets REMOTE_ADDR to the real client
        // address. X-Forwarded-For reaches PHP unchanged from the client, so
        // trusting it would let anyone pick a new "IP" per request and skip
        // the failure throttle below.
        return sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    private function check_ip_throttle(): bool {
        $key = 'avpvh_oauth_fail_' . hash('sha256', $this->get_client_ip());
        return (int) get_transient($key) >= 3;
    }

    private function record_ip_failure(): void {
        $key   = 'avpvh_oauth_fail_' . hash('sha256', $this->get_client_ip());
        $count = (int) get_transient($key);
        set_transient($key, $count + 1, 15 * MINUTE_IN_SECONDS);
    }

    public function handle_callback(string $provider, \WP_REST_Request $request): void {
        if ($this->check_ip_throttle()) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=no_member'));
            exit;
        }

        $code  = sanitize_text_field($request->get_param('code')  ?? '');
        $state = sanitize_text_field($request->get_param('state') ?? '');

        if (!$code || !$state) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_failed'));
            exit;
        }

        $key    = AVPVH_OIDC::state_key('avpvh_oauth_state_', $state);
        $stored = json_decode((string) get_transient($key), true);

        // The state must be one we issued (transient) AND the one this
        // browser started with (cookie): a callback URL from a flow started
        // in someone else's browser - say, an "add this account to my
        // profile" link an attacker sends round - is refused.
        // Most commonly a failure here is just an expired transient (10 min)
        // after a slow consent/2FA step, so send them back to try again
        // rather than dead-ending on a wp_die() page.
        if (!AVPVH_OIDC::state_matches_browser($state) || !is_array($stored) || ($stored['provider'] ?? '') !== $provider) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_expired'));
            exit;
        }
        if (!delete_transient($key)) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_expired'));
            exit;
        }

        $account = $this->fetch_account($provider, $code, (string) $stored['verifier'], (string) $stored['nonce']);
        if (!$account) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_failed'));
            exit;
        }
        if (($stored['mode'] ?? '') === 'add') {
            $this->handle_add_identity_callback($provider, $account['subject'], $stored);
        }

        $redirect_to = (string) ($stored['redirect_to'] ?? '');
        $identity = AVPVH_OAuth_Links::find($provider, $account['subject']);
        if (!$identity) {
            if ($account['email'] !== '') {
                AVPVH_DB::log_attempt($account['email'], $provider, 'oauth_pending');
            }
            AVPVH_OAuth_Verification::begin($provider, $account, $redirect_to);
        }
        $this->login($provider, $identity, $redirect_to);
    }

    public function verify(\WP_REST_Request $request): void {
        $payload = AVPVH_OAuth_Verification::submit($request);
        $identity = AVPVH_OAuth_Links::find($payload['provider'], $payload['subject']);
        if (!$identity || (int) $identity->member_id !== $payload['member_id']) {
            wp_safe_redirect(home_url('/avpvh-login/?login_error=oauth_link_failed'));
            exit;
        }
        // Linking from the profile notifies; so must this sign-in route,
        // which only needed a code sent to one (possibly alias) address.
        $member = AVPVH_DB::get_member((int) $payload['member_id']);
        if ($member) {
            AVPVH_Member_Profile_Form::notify_login_linked_by_code($member, $payload['provider'], (string) $payload['email']);
        }
        $this->login($payload['provider'], $identity, $payload['redirect_to']);
    }

    private function login(string $provider, object $identity, string $redirect_to): never {
        $member = AVPVH_DB::get_member((int) $identity->member_id);
        $email = $identity->email;
        if (!$member) {
            $this->record_ip_failure();
            AVPVH_DB::log_attempt($email, $provider, 'no_member');
            wp_safe_redirect(home_url('/avpvh-login/?login_error=' . $provider . '_no_member'));
            exit;
        }

        // Provision WordPress only from the registered directory account.
        $user = AVPVH_DB::get_or_create_wp_user((string) $member->email, $member);
        if (!$user) {
            AVPVH_DB::log_attempt($email, $provider, 'no_account');
            wp_die('Kon WordPress-gebruiker niet aanmaken.', 'Fout', ['response' => 500]);
        }

        // OAuth and Authelia keep separate browser sessions. End the old WP
        // session first; the Authelia session is ended below, so an Authelia
        // (2FA) session of another account can't outlive this login.
        AVPVH_OIDC::retire_browser_session();
        AVPVH_Access::mark_next_session_auth('oauth', false);
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, true);
        AVPVH_DB::log_attempt($email, $provider, 'success');
        do_action('wp_login', $user->user_login, $user); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- deliberately firing WP core's own wp_login hook (not a custom hook) so other code listening for a normal login still runs on this OAuth bridge

        $target = AVPVH_Access::safe_same_site_redirect($redirect_to);
        // Only the browser itself can drop a shared Authelia cookie, so route
        // through Authelia's /logout only when an Authelia cookie is present.
        if (AVPVH_Nav_Auth::has_authelia_session_cookie()) {
            AVPVH_Nav_Auth::invalidate_authelia_session();
            $target = AVPVH_Nav_Auth::authelia_logout_url($target);
        }
        wp_safe_redirect($target);
        exit;
    }

    private static function own_identity(int $member_id, int $identity_id): ?object {
        foreach (AVPVH_DB::get_member_identities($member_id) as $identity) {
            if ((int) $identity->id === $identity_id) {
                return $identity;
            }
        }
        return null;
    }

    private function handle_add_identity_callback(string $provider, string $subject, array $stored): never {
        $member_id = (int) $stored['member_id'];
        $user_id = (int) $stored['requesting_user_id'];
        $args = ['member_id' => $member_id];
        // A REST redirect has no wp_rest nonce. Validate the incoming cookie
        // directly, including the exact session that started this self-link.
        if (!$user_id || wp_validate_auth_cookie('', 'logged_in') !== $user_id
            || !hash_equals($stored['session'] ?? '', hash('sha256', wp_get_session_token()))
            || !($member = AVPVH_DB::get_member_by_wp_user($user_id)) || (int) $member->id !== $member_id) {
            $args['identity_error'] = 'not_you';
        } elseif (!AVPVH_OAuth_Links::bind($provider, $subject, $member_id, (int) $stored['identity_id'], $stored['email'], false)) {
            $args['identity_error'] = 'oauth_conflict';
        } else {
            AVPVH_Member_Profile_Form::notify_identity_change($member, $member, 'gekoppeld', $provider, $stored['email'], get_userdata($user_id));
            $args['oauth_linked'] = '1';
        }
        wp_safe_redirect(add_query_arg($args, AVPVH_Nav_Auth::profile_url()));
        exit;
    }

    public function unlink(): void {
        $provider = sanitize_key(wp_unslash($_POST['provider'] ?? ''));
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        check_admin_referer('avpvh_unlink_oauth_' . $provider . '_' . $identity_id);
        $member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        if (!$member || !isset(self::PROVIDERS[$provider]) || !($row = self::own_identity((int) $member->id, $identity_id))) {
            wp_die('Geen toegang.', 'Fout', ['response' => 403]);
        }
        $subject = $row->{$provider . '_subject'} ?? '';
        if (AVPVH_OAuth_Links::unlink($provider, (int) $member->id, $identity_id, $subject)) {
            AVPVH_Member_Profile_Form::notify_identity_change($member, $member, 'losgekoppeld', $provider, $row->email);
            $args = ['oauth_unlinked' => '1'];
        } else {
            $args = ['identity_error' => 'oauth_conflict'];
        }
        wp_safe_redirect(add_query_arg($args, AVPVH_Nav_Auth::profile_url()));
        exit;
    }

    private function fetch_account(string $provider, string $code, string $verifier, string $nonce): ?array {
        $config    = self::PROVIDERS[$provider];
        $client_id = (string) get_option('avpvh_oauth_' . $provider . '_client_id');

        $token = wp_remote_post($config['token_url'], [
            'timeout' => 10,
            'redirection' => 0,
            'body'    => [
                'client_id'     => $client_id,
                'client_secret' => get_option('avpvh_oauth_' . $provider . '_client_secret'),
                'code'          => $code,
                'code_verifier' => $verifier,
                'redirect_uri'  => $this->callback_url($provider),
                'grant_type'    => 'authorization_code',
            ],
        ]);

        if (is_wp_error($token) || (int) wp_remote_retrieve_response_code($token) !== 200) {
            return null;
        }

        $id_token = (string) (json_decode(wp_remote_retrieve_body($token), true)['id_token'] ?? '');
        return AVPVH_OIDC::account($provider, AVPVH_OIDC::claims($id_token), $client_id, $nonce);
    }

    private function callback_url(string $provider): string {
        return self::route_url($provider, 'callback');
    }

    public static function add_identity_url(string $provider, int $member_id, int $identity_id): string {
        // Cookie-authenticated REST requests need a valid wp_rest nonce or
        // WordPress ignores the logged-in cookie entirely (CSRF protection) —
        // without this, is_user_logged_in() would see a guest even though the
        // member is clearly logged in in their browser.
        return add_query_arg(
            ['add_member_id' => $member_id, 'identity_id' => $identity_id, '_wpnonce' => wp_create_nonce('wp_rest')],
            self::route_url($provider, 'start')
        );
    }

    public static function login_url(string $provider, string $redirect_to = ''): string {
        $url = self::route_url($provider, 'start');
        if (!empty($redirect_to)) {
            $url = add_query_arg('redirect_to', rawurlencode($redirect_to), $url);
        }
        return $url;
    }

    public static function configured_providers(): array {
        return array_filter(
            self::PROVIDERS,
            fn($key) => (bool) get_option('avpvh_oauth_' . $key . '_client_id'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** Full URL of an OAuth route: endpoint is 'start' or 'callback'. */
    private static function route_url(string $provider, string $endpoint): string {
        return rest_url(self::REST_NAMESPACE . '/oauth/' . $provider . '/' . $endpoint);
    }
}
