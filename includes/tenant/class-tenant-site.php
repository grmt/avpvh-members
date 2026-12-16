<?php
/**
 * A members-only tenant site ('members_only_site' => true): nothing of the
 * site for anyone outside content_groups and the admin groups.
 *
 *   pages, feeds, sitemaps   login (logged out) or 403 (logged in)
 *   REST API                 401/403, except the plugin's own login routes
 *   admin-ajax, admin-post   401/403
 *
 * Left open, because they run before this gate and check access
 * themselves: the login chooser, the Authelia callback, the file check
 * for nginx, shares (?delen=) and wp-login.php. Files under uploads/ are
 * nginx's: it asks /avpvh-file-auth/ for every one of them, which applies
 * this rule outside uploads/private/ (AVPVH_Tenant_Files).
 *
 * Local accounts without a directory account (emergency accounts with
 * local_login) are let in: only an administrator creates those.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore
require_once dirname(__DIR__) . '/redirect.php';

class AVPVH_Tenant_Site {

    /** REST routes the login itself needs (Google/Microsoft start and callback). */
    const OPEN_REST_PREFIX = '/avpvh/v1/tenant-oauth/';

    private AVPVH_Tenant_Config $config;
    private AVPVH_Tenant_SSO $sso;

    public function __construct(AVPVH_Tenant_Config $config, AVPVH_Tenant_SSO $sso) {
        $this->config = $config;
        $this->sso    = $sso;
        add_action('template_redirect', [$this, 'guard_request'], 0);
        add_filter('rest_pre_dispatch', [$this, 'guard_rest'], 0, 3);
        add_action('admin_init',        [$this, 'guard_ajax'], 0);
        add_action('wp_head',           [$this, 'noindex']);
    }

    /** Whether the current user may see the site at all. */
    public function current_user_may_enter(): bool {
        if (!is_user_logged_in()) {
            return false;
        }
        $user_id = get_current_user_id();
        if ((string) get_user_meta($user_id, AVPVH_Tenant_SSO::SUBJECT_META, true) === '') {
            return true;
        }
        return (bool) array_intersect(AVPVH_Tenant_SSO::user_groups($user_id), $this->entry_groups());
    }

    /** @return string[] the groups that may see the site: content_groups and the admin groups */
    public function entry_groups(): array {
        return array_values(array_unique(array_merge($this->config->content_groups(), $this->config->admin_groups())));
    }

    public function guard_request(): void {
        if (is_robots() || $this->current_user_may_enter()) {
            return;
        }
        nocache_headers();
        if (!is_user_logged_in() && $this->sso->try_authelia_login() && $this->current_user_may_enter()) {
            return;
        }
        if (!is_user_logged_in()) {
            avpvh_safe_redirect_exit($this->sso->login_url($this->current_url()));
        }
        $this->forbidden();
    }

    /**
     * @param mixed $result
     * @return mixed
     */
    public function guard_rest($result, \WP_REST_Server $server, \WP_REST_Request $request) { // NOSONAR -- $server: WordPress passes it before $request
        if ($result !== null || $this->current_user_may_enter() || str_starts_with($request->get_route(), self::OPEN_REST_PREFIX)) {
            return $result;
        }
        return is_user_logged_in()
            ? new \WP_Error('avpvh_members_only', __('Geen toegang.', 'avpvh-members'), ['status' => 403])
            : new \WP_Error('avpvh_members_only', __('Log eerst in.', 'avpvh-members'), ['status' => 401]);
    }

    public function guard_ajax(): void {
        $admin_post = ($GLOBALS['pagenow'] ?? '') === 'admin-post.php';
        if ((!wp_doing_ajax() && !$admin_post) || $this->current_user_may_enter()) {
            return;
        }
        wp_die('0', '', ['response' => is_user_logged_in() ? 403 : 401]);
    }

    public function noindex(): void {
        echo "<meta name=\"robots\" content=\"noindex, nofollow\">\n";
    }

    private function forbidden(): void {
        wp_die(
            '<p>' . esc_html__('Je bent ingelogd, maar je account heeft geen toegang tot deze site.', 'avpvh-members') . '</p>',
            esc_html__('Geen toegang', 'avpvh-members'),
            ['response' => 403]
        );
    }

    private function current_url(): string {
        return home_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')));
    }
}
