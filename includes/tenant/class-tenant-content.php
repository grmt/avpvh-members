<?php
/**
 * Members-only pages and the login/logout menu item on a tenant site.
 *
 * The pages named in members_only_pages (by slug) and all their
 * descendants are readable only for users whose directory groups include
 * one of that page's groups (by default content_groups, which default to
 * the member group). A page below several listed pages needs a group of
 * each. For everyone else they are absent from menus, search, feeds, the
 * REST API and sitemaps, and a direct visit leads to the login (or a 403
 * when logged in).
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore
require_once dirname(__DIR__) . '/class-content-guard.php';

class AVPVH_Tenant_Content {

    private AVPVH_Tenant_Config $config;
    private AVPVH_Tenant_SSO $sso;
    /** @var array<int, list<string[]>>|null see page_rules() */
    private ?array $rules = null;

    public function __construct(AVPVH_Tenant_Config $config, AVPVH_Tenant_SSO $sso) {
        $this->config = $config;
        $this->sso    = $sso;
        add_action('template_redirect',          [$this, 'guard_request'], 1);
        add_action('pre_get_posts',              [$this, 'exclude_from_queries']);
        add_filter('wp_nav_menu_objects',        [$this, 'filter_menu_objects']);
        add_filter('wp_nav_menu_items',          [$this, 'add_account_item'], 10, 2);
        add_filter('get_pages',                  [$this, 'filter_page_list']);
        add_filter('render_block_core/navigation-link',    [$this, 'filter_navigation_link'], 10, 2);
        add_filter('render_block_core/navigation-submenu', [$this, 'filter_navigation_link'], 10, 2);
        add_filter('render_block_core/navigation',         [$this, 'add_account_block_item'], 10, 2);
        add_filter('render_block_core/template-part',      [$this, 'add_account_header_item'], 10, 2);
        add_filter('rest_page_query',            [$this, 'exclude_from_rest_query']);
        add_filter('rest_post_search_query',     [$this, 'exclude_from_rest_query']);
        add_filter('rest_comment_query',         [$this, 'exclude_comments_from_rest_query']);
        add_filter('comments_clauses',           [$this, 'exclude_comments_from_clauses']);
        add_filter('rest_request_before_callbacks', [$this, 'hide_from_rest_item'], 10, 3);
        add_filter('oembed_request_post_id',     [$this, 'hide_from_oembed']);
        add_filter('wp_sitemaps_posts_query_args', [$this, 'exclude_from_rest_query']);
        AVPVH_Content_Guard::register(fn(int $id): bool => in_array($id, $this->hidden_ids(), true));
        add_action('wp_head',                    [$this, 'noindex']);
        add_action('wp_head',                    [$this, 'account_menu_styles']);
    }

    /**
     * Per protected page ID (the listed pages and all their descendants),
     * the group lists that apply to it: one per listed page above it.
     *
     * @return array<int, list<string[]>>
     */
    private function page_rules(): array {
        if ($this->rules !== null) {
            return $this->rules;
        }
        // The lookups below run pre_get_posts again; they see an empty list
        // instead of recursing.
        $this->rules = [];
        $found = [];
        foreach ($this->config->page_groups() as $slug => $groups) {
            $roots = get_posts([
                'name'             => sanitize_title((string) $slug),
                'post_type'        => 'page',
                'post_status'      => ['publish', 'private', 'draft', 'pending', 'future'],
                'numberposts'      => -1,
                'fields'           => 'ids',
            ]);
            foreach ($roots as $root_id) {
                $children = get_pages(['child_of' => $root_id, 'post_status' => 'publish,private,draft,pending,future']);
                foreach (array_merge([(int) $root_id], array_map('intval', wp_list_pluck($children, 'ID'))) as $id) {
                    $found[$id][$slug] = $groups;
                }
            }
        }
        $this->rules = array_map('array_values', $found);
        return $this->rules;
    }

    /** Page IDs of the members-only pages and all their descendants. */
    public function protected_ids(): array {
        return array_keys($this->page_rules());
    }

    /** The protected pages the current user may not read: all of them when logged out. */
    public function hidden_ids(): array {
        $groups = is_user_logged_in() ? AVPVH_Tenant_SSO::user_groups(get_current_user_id()) : [];
        $hidden = [];
        foreach ($this->page_rules() as $id => $rules) {
            foreach ($rules as $allowed) {
                if (!array_intersect($groups, $allowed)) {
                    $hidden[] = $id;
                    break;
                }
            }
        }
        return $hidden;
    }

    /** Whether the user belongs to content_groups: the members-only files and shares. */
    public function current_user_may_read(): bool {
        if (!is_user_logged_in()) {
            return false;
        }
        $groups = AVPVH_Tenant_SSO::user_groups(get_current_user_id());
        return (bool) array_intersect($groups, $this->config->content_groups());
    }

    public function guard_request(): void {
        if (!is_page() || !in_array((int) get_queried_object_id(), $this->protected_ids(), true)) {
            return;
        }
        nocache_headers();
        if (!is_user_logged_in()) {
            $this->sso->try_authelia_login();
        }
        if (!in_array((int) get_queried_object_id(), $this->hidden_ids(), true)) {
            return;
        }
        if (!is_user_logged_in()) {
            wp_safe_redirect($this->sso->login_url($this->current_url()));
            exit;
        }
        wp_die(
            '<p>' . esc_html__('Je bent ingelogd, maar je account heeft geen toegang tot deze pagina. Deze pagina is alleen beschikbaar voor leden.', 'avpvh-members') . '</p>',
            esc_html__('Geen toegang', 'avpvh-members'),
            ['response' => 403]
        );
    }

    public function exclude_from_queries(\WP_Query $query): void {
        if (is_admin() && !wp_doing_ajax()) {
            return;
        }
        // A direct page request is handled by guard_request(), which sends
        // the visitor to the login; every listing leaves the pages out.
        if ($query->is_main_query() && $query->is_page() && !$query->is_search()) {
            return;
        }
        $ids = $this->hidden_ids();
        if (!$ids) {
            return;
        }
        $in = array_values(array_filter(array_map('intval', (array) $query->get('post__in'))));
        if ($in) {
            // WP_Query ignores post__not_in whenever post__in is set.
            $remaining = array_values(array_diff($in, $ids));
            $query->set('post__in', $remaining ?: [0]);
            return;
        }
        $query->set('post__not_in', array_merge((array) $query->get('post__not_in'), $ids));
    }

    public function exclude_from_rest_query(array $args): array {
        $ids = $this->hidden_ids();
        if (!$ids) {
            return $args;
        }
        $in = array_values(array_filter(array_map('intval', (array) ($args['post__in'] ?? []))));
        if ($in) {
            $remaining = array_values(array_diff($in, $ids));
            $args['post__in'] = $remaining ?: [0];
            return $args;
        }
        $args['post__not_in'] = array_merge((array) ($args['post__not_in'] ?? []), $ids);
        return $args;
    }

    /** Hides comments on protected pages over /wp/v2/comments. */
    public function exclude_comments_from_rest_query(array $args): array {
        $ids = $this->hidden_ids();
        if (!$ids) {
            return $args;
        }
        if (!empty($args['post_id']) && in_array((int) $args['post_id'], $ids, true)) {
            unset($args['post_id']);
            $args['post__in'] = [0];
            return $args;
        }
        return $this->exclude_from_rest_query($args);
    }

    /** Hides comments on protected pages in comment feeds and front-end queries. */
    public function exclude_comments_from_clauses(array $clauses): array {
        if ((is_admin() && !wp_doing_ajax()) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return $clauses;
        }
        global $wpdb;
        $ids = $this->hidden_ids();
        if ($ids && $wpdb) {
            $id_list = implode(',', array_map('intval', $ids));
            $clauses['where'] = trim($clauses['where'] ?? '') ?: '1=1';
            $clauses['where'] .= " AND {$wpdb->comments}.comment_post_ID NOT IN ({$id_list})";
        }
        return $clauses;
    }

    /** oEmbed would otherwise give away a protected page's title and existence. */
    public function hide_from_oembed($post_id) {
        if (in_array((int) $post_id, $this->hidden_ids(), true)) {
            return 0;
        }
        return $post_id;
    }

    /**
     * A single protected page over REST (/wp/v2/pages/<id> and its
     * sub-routes) answers 404, as if it did not exist. Checked before the
     * callback runs: a WP_Error from rest_prepare_page breaks the controller.
     *
     * @return mixed the unchanged response, or a WP_Error
     */
    public function hide_from_rest_item($response, array $handler, \WP_REST_Request $request) {
        $route = strtolower($request->get_route());
        if (!preg_match('#^/wp/v2/pages/(\d+)(?:/|$)#i', $route, $match)) {
            return $response;
        }
        if (in_array((int) $match[1], $this->hidden_ids(), true)) {
            return new \WP_Error('rest_post_invalid_id', __('Ongeldige bericht-ID.', 'avpvh-members'), ['status' => 404]);
        }
        return $response;
    }

    public function filter_menu_objects(array $items): array {
        $ids = $this->hidden_ids();
        $hidden = [];
        foreach ($items as $item) {
            if (($item->object === 'page' && in_array((int) $item->object_id, $ids, true))
                || in_array((int) $item->menu_item_parent, $hidden, true)) {
                $hidden[] = (int) $item->ID;
            }
        }
        return array_values(array_filter($items, static fn($item): bool => !in_array((int) $item->ID, $hidden, true)));
    }

    /** Page lists (wp_list_pages(), the Page List block) skip protected pages. */
    public function filter_page_list(array $pages): array {
        $ids = $this->hidden_ids();
        return array_values(array_filter($pages, static fn($page): bool => !in_array((int) $page->ID, $ids, true)));
    }

    /** Navigation block links (and submenus) to protected pages. */
    public function filter_navigation_link(string $html, array $block): string {
        $id = (int) ($block['attrs']['id'] ?? 0);
        if ($id && ($block['attrs']['kind'] ?? '') === 'post-type' && in_array($id, $this->hidden_ids(), true)) {
            return '';
        }
        return $html;
    }

    /**
     * Block themes: the account link goes at the end of the Navigation
     * blocks whose wp_navigation post is listed in navigation_refs, or of
     * every Navigation block when that setting is 'all'.
     */
    public function add_account_block_item(string $html, array $block): string {
        $refs = $this->config->get('navigation_refs');
        $ref  = (int) ($block['attrs']['ref'] ?? 0);
        if ($refs === 'all' || (is_array($refs) && $ref && in_array($ref, $refs, true))) {
            return $this->append_block_item($html);
        }
        return $html;
    }

    /**
     * navigation_refs 'header': the Navigation block of the header template
     * part, which in block themes often has no ref of its own.
     */
    public function add_account_header_item(string $html, array $block): string {
        $is_header = ($block['attrs']['slug'] ?? '') === 'header' || ($block['attrs']['area'] ?? '') === 'header';
        if ($this->config->get('navigation_refs') !== 'header' || !$is_header || !str_contains($html, 'wp-block-navigation__container')) {
            return $html;
        }
        return $this->append_block_item($html);
    }

    private function append_block_item(string $html): string {
        $close = strrpos($html, '</ul>');
        if ($close === false) {
            return $html;
        }
        $item = '<li class="wp-block-navigation-item wp-block-navigation-link avpvh-account-item">'
            . $this->account_markup(true) . '</li>';
        return substr_replace($html, $item, $close, 0);
    }

    /** "Inloggen" / account dropdown at the end of the configured classic menus. */
    public function add_account_item(string $items, \stdClass $args): string {
        $location = (string) ($args->theme_location ?? '');
        if ($location === '' || !in_array($location, $this->config->get('menu_locations'), true)) {
            return $items;
        }
        return $items . '<li class="menu-item avpvh-account-item">' . $this->account_markup(false) . '</li>';
    }

    /**
     * The account item looks as on avpvh.nl (assets/nav-auth.js): the person
     * silhouette with a badge, a green check when logged in and a soft-red
     * "go in" arrow when not. When logged in it opens a small dropdown with
     * the user's name, "Beheer" (for administrators — including a 1FA session
     * that still needs to step up to 2FA on /wp-admin/) and "Uitloggen".
     */
    const ACCOUNT_ICON = '<path fill="currentColor" d="M12 12c2.7 0 4.9-2.2 4.9-4.9S14.7 2.2 12 2.2 7.1 4.4 7.1 7.1 9.3 12 12 12zm0 2.5c-3.3 0-9.8 1.6-9.8 4.9v2.4h19.6v-2.4c0-3.3-6.5-4.9-9.8-4.9z"/>';
    const BADGE_LOGGED_IN = '<circle cx="6" cy="6" r="6" fill="#1e8e3e"/><path d="M3.2 6.2l1.9 1.9 3.7-3.9" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>';
    const BADGE_LOGGED_OUT = '<circle cx="6" cy="6" r="6" fill="#d9534f"/><path d="M3.4 6h5M6.2 3.8L8.4 6 6.2 8.2" fill="none" stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>';

    private static function account_icon(bool $logged_in, string $label): string {
        return '<span style="position:relative;display:inline-flex;vertical-align:middle">'
            . '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">' . self::ACCOUNT_ICON . '</svg>'
            . '<svg viewBox="0 0 12 12" width="12" height="12" aria-hidden="true" focusable="false" style="position:absolute;right:-4px;bottom:-3px;border-radius:50%;box-shadow:0 0 0 1.5px #fff">'
            . ($logged_in ? self::BADGE_LOGGED_IN : self::BADGE_LOGGED_OUT) . '</svg></span>'
            . '<span style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap">' . esc_html($label) . '</span>';
    }

    private function account_markup(bool $block_theme): string {
        if (is_user_logged_in()) {
            return $this->logged_in_account_menu($block_theme);
        }
        $label = __('Inloggen', 'avpvh-members');
        $class = $block_theme ? ' class="wp-block-navigation-item__content"' : '';
        return '<a' . $class . ' href="' . esc_url($this->sso->login_url($this->current_url())) . '" title="' . esc_attr($label) . '">'
            . self::account_icon(false, $label) . '</a>';
    }

    private function logged_in_account_menu(bool $block_theme): string {
        $name = wp_get_current_user()->display_name;
        $label = $name !== ''
            ? __('Ingelogd', 'avpvh-members') . ' · ' . $name
            : __('Ingelogd', 'avpvh-members');
        $summary_class = $block_theme ? ' class="wp-block-navigation-item__content"' : '';
        $items = '';
        if ($name !== '') {
            $items .= '<span class="avpvh-account-name">' . esc_html($name) . '</span>';
        }
        if ($this->current_user_has_admin_access()) {
            $items .= '<a href="' . esc_url(admin_url()) . '" role="menuitem">' . esc_html__('Beheer', 'avpvh-members') . '</a>';
        }
        $items .= '<a href="' . esc_url(wp_logout_url()) . '" role="menuitem">' . esc_html__('Uitloggen', 'avpvh-members') . '</a>';

        return '<details class="avpvh-account-menu">'
            . '<summary' . $summary_class . ' title="' . esc_attr($label) . '" aria-label="' . esc_attr($label) . '">'
            . self::account_icon(true, $label) . '</summary>'
            . '<div class="avpvh-account-dropdown" role="menu">' . $items . '</div>'
            . '</details>';
    }

    /**
     * Whether the account menu should offer "Beheer" (/wp-admin/).
     * Checks both WordPress capabilities and the user's directory admin groups,
     * so an admin who signed in on the front end with 1FA (temporarily
     * downgraded to subscriber) still gets a direct link to /wp-admin/ to
     * trigger Authelia's 2FA step-up.
     */
    private function current_user_has_admin_access(): bool {
        if (current_user_can('edit_pages')) {
            return true;
        }
        $groups = AVPVH_Tenant_SSO::user_groups(get_current_user_id());
        return AVPVH_Tenant_SSO::role_for_groups($groups, $this->config) === 'administrator';
    }

    /** Inline CSS for the logged-in account dropdown (tenants load no plugin stylesheet). */
    public function account_menu_styles(): void {
        if (!is_user_logged_in()) {
            return;
        }
        echo "<style id=\"avpvh-tenant-account-menu\">\n"
            . ".avpvh-account-menu{position:relative;display:inline-block}\n"
            . ".avpvh-account-menu>summary{list-style:none;cursor:pointer;display:inline-flex;align-items:center}\n"
            . ".avpvh-account-menu>summary::-webkit-details-marker{display:none}\n"
            . ".avpvh-account-dropdown{position:absolute;right:0;top:calc(100% + .4rem);z-index:9999;display:flex;flex-direction:column;min-width:11rem;padding:.35rem 0;background:#fff;color:#1f2328;border:1px solid #d0d7de;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.14);font-size:.9375rem;line-height:1.4;text-align:left}\n"
            . ".avpvh-account-name{display:block;padding:.4rem .9rem;color:#57606a;font-size:.85rem;border-bottom:1px solid #eaeef2;margin-bottom:.2rem;white-space:nowrap}\n"
            . ".avpvh-account-dropdown a{display:block;padding:.4rem .9rem;color:#1f2328;text-decoration:none;white-space:nowrap}\n"
            . ".avpvh-account-dropdown a:hover,.avpvh-account-dropdown a:focus-visible{background:#f3f4f6}\n"
            . ".wp-block-navigation__responsive-container.is-menu-open .avpvh-account-dropdown{position:static;box-shadow:none;margin-top:.4rem}\n"
            . "</style>\n";
    }

    private function current_url(): string {
        return home_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')));
    }

    public function noindex(): void {
        if (is_page() && in_array((int) get_queried_object_id(), $this->protected_ids(), true)) {
            echo '<meta name="robots" content="noindex, nofollow">' . "\n";
        }
    }
}
