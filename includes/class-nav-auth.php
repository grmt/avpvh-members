<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_Nav_Auth {

    const AUTHELIA_SESSION_COOKIE = 'avpvh_session';
    // Short-lived, read once by nav-auth.js to show "Uitgelogd als ...".
    const SIGNED_OUT_COOKIE = 'avpvh_signed_out';
    // Non-secret hint on the shared parent domain so Authelia prefills and
    // locks the active WordPress account during 2FA step-up.
    const WP_IDENTITY_COOKIE = 'avpvh_wp_identity';

    // Page IDs whose nav items require active membership.
    const MEMBERS_PAGE_IDS = [647, 36];

    // "Zoeken in documenten" — gated by Authelia (one_factor, group:boek) at
    // the nginx layer, independent of the WordPress login. A member who
    // isn't in that OpenLDAP group can never open it, so the link is hidden
    // rather than sending them into a second login they can't complete.
    const DOC_SEARCH_PAGE_ID = 1920;

    /** Query argument of the logout link; its value is a nonce. */
    const LOGOUT_ACTION = 'avpvh_logout';

    public function __construct() {
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
        add_action('rest_api_init',      [$this, 'register_logout_route']);
        // After auto_login_from_proxy_header() (priority 1), so a session
        // that came from Authelia is the user the nonce was made for.
        add_action('init',               [$this, 'handle_logout'], 2);
        add_action('set_logged_in_cookie', [$this, 'on_logged_in_cookie'], 10, 6);
        add_action('clear_auth_cookie',    [$this, 'clear_wp_identity_cookie']);
        add_action('init',                 [$this, 'sync_wp_identity_cookie'], 20);
        add_filter('allowed_redirect_hosts', [$this, 'allow_authelia_host']);
    }

    /** Authelia's base URL (AVPVH_Site_Settings), without a trailing slash; '' when the site has no SSO. */
    public static function authelia_url(): string {
        return AVPVH_Site_Settings::authelia_url();
    }

    // Lets wp_safe_redirect() send the user on to Authelia's own logout
    // endpoint instead of treating it as an unsafe external target —
    // the address is an administrator's setting, never request input.
    public function allow_authelia_host(array $hosts): array {
        $host = wp_parse_url(self::authelia_url(), PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $hosts[] = $host;
        }
        return $hosts;
    }

    public function enqueue(): void {
        $member = is_user_logged_in()
            ? avpvh_get_member_by_wp_user(get_current_user_id())
            : null;
        $user   = wp_get_current_user();

        $is_active = $member && $member->status === 'active';
        $is_visitor = $member && $member->status === 'visitor';
        $member_status_label = match ($member->status ?? '') {
            'active'   => __('Lid', 'avpvh-members'),
            'inactive' => __('Oud lid', 'avpvh-members'),
            'visitor'  => __('Bezoeker', 'avpvh-members'),
            default    => __('Geen lid', 'avpvh-members'),
        };
        $role_label = $this->role_label($user);
        $member_role_label = $this->member_role_label($user);
        $identity_label = $member
            ? avpvh_format_name($member)
            : ($user && $user->display_name ? $user->display_name : $user->user_login);
        $has_doc_search_access = $this->has_boek_access($member);

        wp_enqueue_script(
            'avpvh-nav-auth',
            plugin_dir_url(dirname(__FILE__)) . 'assets/nav-auth.js',
            [], avpvh_asset_version('assets/nav-auth.js'), ['strategy' => 'defer', 'in_footer' => true]
        );

        add_action('wp_footer', function () use ($is_active, $is_visitor, $member_status_label, $identity_label, $role_label, $member_role_label, $has_doc_search_access) {
            echo '<script type="application/json" id="avpvh-auth-config">'
                . wp_json_encode([
                    'isLoggedIn'         => is_user_logged_in(),
                    'isActiveMember'     => $is_active,
                    'memberStatusLabel'  => $member_status_label,
                    'userLabel'          => $identity_label,
                    'roleLabel'          => $role_label,
                    'memberRoleLabel'    => $member_role_label,
                    'membersPageIds'     => self::MEMBERS_PAGE_IDS,
                    'hasDocSearchAccess' => $has_doc_search_access,
                    'docSearchPageId'    => self::DOC_SEARCH_PAGE_ID,
                    'logoutUrl'          => self::logout_url(),
                    'signedOutCookie'    => self::SIGNED_OUT_COOKIE,
                    'loginUrl'           => home_url('/avpvh-login/'),
                    'profileUrl'         => self::profile_url(),
                    'addBlogUrl'         => is_user_logged_in() && current_user_can('edit_posts') ? admin_url('post-new.php') : '',
                    'paymentsUrl'        => shortcode_exists('avpvh_bk_balance') ? self::profile_url() . '#bijdrage' : '',
                    'membershipApplicationUrl' => $is_visitor ? self::profile_url() . '#lidmaatschap' : '',
                    'labels'             => [
                        'member'      => __('Lid', 'avpvh-members'),
                        'nonMember'   => __('Geen lid', 'avpvh-members'),
                        'myProfile'   => __('Mijn profiel', 'avpvh-members'),
                        'addBlog'     => __('Blog toevoegen', 'avpvh-members'),
                        'myPayments'  => __('Mijn betalingen', 'avpvh-members'),
                        'applyMembership' => __('Lidmaatschap aanvragen', 'avpvh-members'),
                        'logout'      => __('Uitloggen', 'avpvh-members'),
                        'login'       => __('Inloggen', 'avpvh-members'),
                        'loggedIn'    => __('Ingelogd', 'avpvh-members'),
                        'account'     => __('Account', 'avpvh-members'),
                        'accountMenu' => __('Account submenu', 'avpvh-members'),
                        /* translators: %s: e-mail address of the account that was signed out */
                        'signedOutAs' => __('Uitgelogd als %s.', 'avpvh-members'),
                        /* translators: %s: e-mail address of the account whose Authelia (2FA) session was ended */
                        'signedOutSso' => __('Ook de beveiligde sessie (2FA) van %s is beëindigd.', 'avpvh-members'),
                        'close'       => __('Sluiten', 'avpvh-members'),
                    ],
                ])
                . '</script>';
        });
    }

    public static function profile_url(): string {
        $page = get_page_by_path('leden/beheer/member-profile') ?? get_page_by_path('member-profile');
        return $page ? get_permalink($page) : home_url('/member-profile/');
    }

    // Mirrors the Authelia rule `resources: ['^/leden/zoeken-in-documenten/?$'],
    // subject: 'group:boek'` in config/authelia-configuration.yml — OpenLDAP group
    // membership is the actual authorization boundary, checked live via
    // AVPVH_Directory (same call the profile page's "Groepen:" row uses), cached
    // briefly so this doesn't add a directory round-trip to every page load.
    private function has_boek_access(?object $member): bool {
        if (!$member || empty($member->user_id)) {
            return false;
        }

        return in_array('boek', AVPVH_Directory::cached_user_groups($member->user_id), true);
    }

    public function register_logout_route(): void {
        register_rest_route('avpvh/v1', '/logout', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_logout'],
            'permission_callback' => '__return_true',
        ]);
    }

    private function role_label(\WP_User $user): string {
        if (empty($user->roles)) {
            return __('Gebruiker', 'avpvh-members');
        }

        return match ($user->roles[0]) {
            'administrator' => __('Beheerder', 'avpvh-members'),
            'editor'        => __('Redacteur', 'avpvh-members'),
            'author'        => __('Auteur', 'avpvh-members'),
            'contributor'   => __('Medewerker', 'avpvh-members'),
            'subscriber'    => __('Lid', 'avpvh-members'),
            default         => ucfirst(str_replace('_', ' ', $user->roles[0])),
        };
    }

    private function member_role_label(\WP_User $user): string {
        $role = (string) get_user_meta($user->ID, 'avpvh_member_role', true);
        if ($role === '') {
            return '';
        }

        return match (strtolower($role)) {
            'bestuur'      => __('Bestuur', 'avpvh-members'),
            'feest'        => __('Feest', 'avpvh-members'),
            'boek'         => __('Boek', 'avpvh-members'),
            'fiscus'       => __('Fiscus', 'avpvh-members'),
            'secretariaat' => __('Secretariaat', 'avpvh-members'),
            default        => ucfirst($role),
        };
    }

    /**
     * The logout link: home with a nonce, so another site can't log a
     * member out by embedding or linking to it (logout CSRF).
     */
    public static function logout_url(string $redirect_to = ''): string {
        $url = add_query_arg(self::LOGOUT_ACTION, wp_create_nonce(self::LOGOUT_ACTION), home_url('/'));
        if ($redirect_to !== '') {
            $safe = self::safe_logout_redirect($redirect_to);
            if ($safe !== home_url('/')) {
                $url = add_query_arg('redirect_to', $safe, $url);
            }
        }
        return $url;
    }

    /**
     * ?avpvh_logout=<nonce>: ends the WordPress and the Authelia session.
     * Without a valid nonce (a stale page, or a link from elsewhere) it asks
     * first, as WordPress' own wp-login.php?action=logout does.
     */
    public function handle_logout(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified right below
        $nonce = sanitize_text_field(wp_unslash($_GET[self::LOGOUT_ACTION] ?? ''));
        if ($nonce === '') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated to same-site URL below
        $redirect_to = sanitize_text_field(wp_unslash($_GET['redirect_to'] ?? ''));
        $target = self::safe_logout_redirect($redirect_to);
        if (!is_user_logged_in()) {
            self::clear_wp_identity_cookie();
            wp_safe_redirect($target);
            exit;
        }
        if (!wp_verify_nonce($nonce, self::LOGOUT_ACTION)) {
            wp_die(
                '<p>' . esc_html__('Wil je uitloggen?', 'avpvh-members') . '</p><p><a class="button" href="' . esc_url(self::logout_url($target)) . '">'
                    . esc_html__('Uitloggen', 'avpvh-members') . '</a> <a href="' . esc_url(home_url('/')) . '">' . esc_html__('Nee, terug', 'avpvh-members') . '</a></p>',
                esc_html__('Uitloggen', 'avpvh-members'),
                ['response' => 200]
            );
        }
        self::remember_signed_out_identities();
        wp_logout();
        self::invalidate_authelia_session();
        wp_safe_redirect(self::authelia_logout_url($target));
        exit;
    }

    /** Validates an optional post-logout redirect target to stay on this site. */
    public static function safe_logout_redirect(string $redirect_to): string {
        $fallback = home_url('/');
        if ($redirect_to === '') {
            return $fallback;
        }
        if (class_exists('AVPVH_Access') && method_exists('AVPVH_Access', 'safe_same_site_redirect')) {
            return AVPVH_Access::safe_same_site_redirect($redirect_to);
        }
        $parsed = wp_parse_url($redirect_to);
        $home   = wp_parse_url($fallback);
        if (!is_array($parsed) || !is_array($home)) {
            return $fallback;
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host   = strtolower((string) ($parsed['host'] ?? ''));
        if (($scheme !== 'https' && $scheme !== 'http') || $host === '' || $host !== strtolower((string) ($home['host'] ?? ''))) {
            return $fallback;
        }
        return $redirect_to;
    }

    /**
     * Common parent cookie domain shared between WordPress and Authelia
     * (e.g. ".example.org"), or '' when the hosts share no parent
     * domain of at least two labels (such as localhost dev environments).
     */
    public static function shared_cookie_domain(?string $site_host = null, ?string $authelia_host = null): string {
        $a = strtolower(rtrim((string) ($site_host ?? wp_parse_url(home_url('/'), PHP_URL_HOST) ?? ''), '.'));
        $b = strtolower(rtrim((string) ($authelia_host ?? wp_parse_url(self::authelia_url(), PHP_URL_HOST) ?? ''), '.'));
        if ($a === '' || $b === '' || filter_var($a, FILTER_VALIDATE_IP) || filter_var($b, FILTER_VALIDATE_IP)) {
            return '';
        }
        $parts_a = array_reverse(explode('.', $a));
        $parts_b = array_reverse(explode('.', $b));
        $common  = [];
        $limit   = min(count($parts_a), count($parts_b));
        for ($i = 0; $i < $limit; $i++) {
            if ($parts_a[$i] === '' || $parts_a[$i] !== $parts_b[$i]) {
                break;
            }
            $common[] = $parts_a[$i];
        }
        if (count($common) < 2) {
            return '';
        }
        return '.' . implode('.', array_reverse($common));
    }

    /**
     * Directory e-mail for a WordPress user so Authelia's LDAP users_filter
     * (matching uid OR mail) resolves the exact same account on 2FA step-up.
     */
    public static function identity_email_for_user(int $user_id): string {
        if ($user_id <= 0) {
            return '';
        }
        if (function_exists('avpvh_get_member_by_wp_user')) {
            $member = avpvh_get_member_by_wp_user($user_id);
            if ($member && !empty($member->email)) {
                $email = sanitize_email((string) $member->email);
                if ($email !== '') {
                    return $email;
                }
            }
        }
        if (function_exists('get_user_by')) {
            $user = get_user_by('id', $user_id);
            if ($user && !empty($user->user_email)) {
                return sanitize_email((string) $user->user_email);
            }
        }
        return '';
    }

    public function on_logged_in_cookie(
        string $logged_in_cookie,
        int $expire,
        int $expiration,
        int $user_id,
        string $scheme,
        string $token
    ): void {
        unset($logged_in_cookie, $expiration, $scheme, $token);
        $email = self::identity_email_for_user($user_id);
        if ($email === '') {
            self::clear_wp_identity_cookie();
            return;
        }
        self::set_wp_identity_cookie($email, $expire === 0 ? 0 : time() + DAY_IN_SECONDS);
    }

    /**
     * Keeps the non-secret parent-domain hint cookie aligned with the active
     * WordPress session so already-logged-in sessions pick it up and expired
     * or signed-out sessions clear it.
     */
    public function sync_wp_identity_cookie(): void {
        if ((function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        if (!is_user_logged_in()) {
            self::clear_wp_identity_cookie();
            return;
        }
        $expected = self::identity_email_for_user(get_current_user_id());
        if ($expected === '') {
            self::clear_wp_identity_cookie();
            return;
        }
        $current = sanitize_email(wp_unslash((string) ($_COOKIE[self::WP_IDENTITY_COOKIE] ?? '')));
        if ($current !== $expected) {
            self::set_wp_identity_cookie($expected, time() + DAY_IN_SECONDS);
        }
    }

    public static function set_wp_identity_cookie(string $email, int $expires): void {
        $email  = sanitize_email($email);
        $domain = self::shared_cookie_domain();
        if ($email === '' || $domain === '' || headers_sent()) {
            return;
        }
        setcookie(self::WP_IDENTITY_COOKIE, $email, [
            'expires'  => $expires,
            'path'     => '/',
            'domain'   => $domain,
            'secure'   => is_ssl(),
            'httponly' => false, // Read by authelia-custom.js on auth.<domain>.
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::WP_IDENTITY_COOKIE] = $email;
    }

    public static function clear_wp_identity_cookie(): void {
        $had_cookie = isset($_COOKIE[self::WP_IDENTITY_COOKIE]);
        unset($_COOKIE[self::WP_IDENTITY_COOKIE]);
        $domain = self::shared_cookie_domain();
        if (!$had_cookie || $domain === '' || headers_sent()) {
            return;
        }
        setcookie(self::WP_IDENTITY_COOKIE, '', [
            'expires'  => time() - YEAR_IN_SECONDS,
            'path'     => '/',
            'domain'   => $domain,
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * The old logout address (/wp-json/avpvh/v1/logout), still on cached
     * pages and bookmarks: no longer logs out by itself, but leads to the
     * confirmation above.
     */
    public function rest_logout(): void {
        wp_safe_redirect(add_query_arg(self::LOGOUT_ACTION, 'confirm', home_url('/')));
        exit;
    }

    /**
     * Call before ending the sessions: notes which account the WP session
     * and which the Authelia session belonged to (they can differ), so the
     * next page can show who was signed out. The addresses travel in a
     * 5-minute cookie rather than in a redirect URL, which would put them
     * in server logs.
     */
    public static function remember_signed_out_identities(): void {
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        $identities = array_filter([
            'wp'  => $member && !empty($member->email) ? sanitize_email((string) $member->email) : '',
            'sso' => self::authelia_session_identity_email(),
        ]);
        if (!$identities || headers_sent()) {
            return;
        }
        setcookie(self::SIGNED_OUT_COOKIE, (string) wp_json_encode($identities), [
            'expires'  => time() + 5 * MINUTE_IN_SECONDS,
            'path'     => COOKIEPATH ?: '/',
            'domain'   => COOKIE_DOMAIN ?: '',
            'secure'   => is_ssl(),
            'httponly' => false, // nav-auth.js reads and then deletes it
            'samesite' => 'Lax',
        ]);
    }

    /** E-mail of the member the current Authelia browser session belongs to, or ''. */
    public static function authelia_session_identity_email(): string {
        $session = self::authelia_session_cookie();
        if ($session === '' || self::authelia_url() === '') {
            return '';
        }
        $response = wp_remote_get(self::authelia_url() . '/api/state', [
            'timeout'     => 5,
            'redirection' => 0,
            'headers'     => [
                'Accept' => 'application/json',
                'Cookie' => self::AUTHELIA_SESSION_COOKIE . '=' . $session,
            ],
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }
        $state = json_decode(wp_remote_retrieve_body($response), true);
        // Authelia wraps the payload as {"status":"OK","data":{"username":...}}.
        $username = sanitize_text_field((string) ($state['data']['username'] ?? $state['username'] ?? ''));
        if ($username === '') {
            return '';
        }
        $member = AVPVH_DB::get_member_by_lldap_uid($username);
        return $member && !empty($member->email) ? sanitize_email((string) $member->email) : '';
    }

    private static function authelia_session_cookie(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- replayed to Authelia byte for byte; sanitize_text_field() would drop %xx octets, unsafe bytes are rejected below
        $session = wp_unslash($_COOKIE[self::AUTHELIA_SESSION_COOKIE] ?? '');
        // RFC cookie-octets may contain characters such as '%' and '|'. Only
        // reject bytes that could terminate or inject a Cookie header.
        if ($session === '' || preg_match('/[\x00-\x20\x22\x2c\x3b\x5c\x7f]/', $session)) {
            return '';
        }
        return $session;
    }

    public static function has_authelia_session_cookie(): bool {
        return !empty($_COOKIE[self::AUTHELIA_SESSION_COOKIE]);
    }

    /** Authelia's logout, then on to $redirect_url; without SSO straight to $redirect_url. */
    public static function authelia_logout_url(string $redirect_url): string {
        if (self::authelia_url() === '') {
            return $redirect_url;
        }
        return add_query_arg('rd', rawurlencode($redirect_url), self::authelia_url() . '/logout');
    }

    /**
     * Destroy the shared SSO session at Authelia as a server-side guarantee.
     * The browser still has to visit /logout afterwards to drop the
     * now-invalid cookie itself.
     */
    public static function invalidate_authelia_session(): bool {
        $session = self::authelia_session_cookie();
        if ($session === '' || self::authelia_url() === '') {
            return false;
        }

        $response = wp_remote_post(self::authelia_url() . '/api/logout', [
            'timeout'     => 5,
            'redirection' => 0,
            'headers'     => [
                'Content-Type' => 'application/json',
                'Cookie'       => self::AUTHELIA_SESSION_COOKIE . '=' . $session,
            ],
            'body'        => wp_json_encode(['targetURL' => home_url('/')]),
        ]);
        $ok = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200;
        if (!$ok) {
            // No cookie value or member data is logged.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('AVPVH_Nav_Auth: server-side Authelia logout failed.');
        }
        return $ok;
    }
}
