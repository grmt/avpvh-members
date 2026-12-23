<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once __DIR__ . '/redirect.php';

class AVPVH_Admin {

    public function __construct() {
        add_action('admin_menu', [$this, 'register_menus'], 5);
        add_filter('set_screen_option_avpvh_login_attempts_per_page', static function ($status, $option, $value) {
            return max(1, min(500, (int) $value));
        }, 10, 3);
        add_action('admin_post_avpvh_confirm_non_student', [AVPVH_Student_Review::class, 'confirm']);
        add_action('admin_post_avpvh_save_settings', [$this, 'handle_save_settings']);
        add_action('admin_post_avpvh_test_oauth',    [$this, 'handle_test_oauth']);
        add_action('admin_post_avpvh_add_identity',   [$this, 'handle_add_identity']);
        add_action('admin_post_avpvh_delete_identity',[$this, 'handle_delete_identity']);
        add_action('admin_post_avpvh_primary_identity',[$this, 'handle_primary_identity']);
        add_action('admin_post_avpvh_save_participation', [$this, 'handle_save_participation']);
        add_action('admin_post_avpvh_delete_participation', [$this, 'handle_delete_participation']);
        add_action('admin_post_avpvh_create_activity',    [$this, 'handle_create_activity']);
        add_action('admin_post_avpvh_save_activity',      [$this, 'handle_save_activity']);
        add_action('admin_post_avpvh_delete_activity',    [$this, 'handle_delete_activity']);
        add_action('admin_post_avpvh_activity_mail_invite', [$this, 'handle_activity_mail_invite']);
        add_action('admin_post_avpvh_activity_mail_participants', [$this, 'handle_activity_mail_participants']);
        add_action('admin_post_avpvh_save_activity_types',[$this, 'handle_save_activity_types']);
        add_action('admin_post_avpvh_export_activity_participation', [$this, 'handle_export_activity_participation']);
        add_action('admin_post_avpvh_delegate_role',      [$this, 'handle_delegate_role']);
        add_action('admin_post_avpvh_revoke_delegation',  [$this, 'handle_revoke_delegation']);
        add_action('admin_post_avpvh_appoint_officer',   [$this, 'handle_appoint_officer']);
        add_action('admin_post_avpvh_set_bestuur',       [$this, 'handle_set_bestuur']);
        add_action('admin_post_avpvh_step_down',         [$this, 'handle_step_down']);
        add_action('admin_post_avpvh_self_delegate_secretaris', [$this, 'handle_self_delegate_secretaris']);
        add_action('admin_post_avpvh_update_address',     [$this, 'handle_update_address']);
        add_action('admin_post_avpvh_update_email',       [$this, 'handle_update_email']);
        add_action('admin_post_avpvh_save_groups',        [$this, 'handle_save_groups']);
        add_action('admin_post_avpvh_delete_address',     [$this, 'handle_delete_address']);
        add_action('admin_post_avpvh_confirm_address',    [$this, 'handle_confirm_address']);
        add_action('admin_post_avpvh_archive_access',     [$this, 'handle_archive_access']);
        add_action('admin_post_avpvh_save_name_alias',    [$this, 'handle_save_name_alias']);
        add_action('admin_post_avpvh_delete_name_alias',  [$this, 'handle_delete_name_alias']);
        add_action('admin_post_avpvh_add_member',         [$this, 'handle_add_member']);
        add_action('admin_post_avpvh_save_member_flags',  [$this, 'handle_save_member_flags']);
        add_action('admin_post_avpvh_create_flag',        [$this, 'handle_create_flag']);
        add_action('admin_post_avpvh_delete_flag',        [$this, 'handle_delete_flag']);
        add_action('admin_post_avpvh_merge_members',      [$this, 'handle_merge_members']);
        add_action('admin_post_avpvh_set_death_date',     [$this, 'handle_set_death_date']);
        add_action('admin_post_avpvh_address_cleanup',    [$this, 'handle_address_cleanup']);
        add_action('admin_post_avpvh_address_cleanup_bulk', [$this, 'handle_address_cleanup_bulk']);
        add_action('admin_post_avpvh_address_close_older', [$this, 'handle_address_close_older']);
        add_action('admin_post_avpvh_address_merge_same_place', [$this, 'handle_address_merge_same_place']);
        add_action('admin_post_avpvh_delete_visitor',     [$this, 'handle_delete_visitor']);
        add_action('admin_post_avpvh_save_role_emails',   [$this, 'handle_save_role_emails']);
        add_action('admin_post_avpvh_save_page_permissions', [$this, 'handle_save_page_permissions']);
        add_action('admin_enqueue_scripts',               [$this, 'enqueue_admin_assets']);
    }

    public function enqueue_admin_assets(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which admin page gets the assets
        $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
        if (strpos($page, 'avpvh-') !== 0) {
            return;
        }

        $base = plugin_dir_url(dirname(__FILE__));
        wp_enqueue_script('avpvh-ui-actions', $base . 'assets/ui-actions.js', [], avpvh_asset_version('assets/ui-actions.js'), true);
        wp_enqueue_style(
            'avpvh-admin',
            $base . 'assets/admin.css',
            [],
            avpvh_asset_version('assets/admin.css')
        );

        if ($page === 'avpvh-members') {
            // Registered in avpvh-members.php (shared with avpvh-bookkeeping).
            wp_enqueue_style('avpvh-sortable-table');
            wp_enqueue_script('avpvh-sortable-table');
        } elseif ($page === 'avpvh-activity-participation') {
            wp_enqueue_script(
                'avpvh-activity-participation-list',
                $base . 'assets/activity-participation-list.js',
                [],
                avpvh_asset_version('assets/activity-participation-list.js'),
                true
            );
            wp_enqueue_script(
                'avpvh-activity-participation-table',
                $base . 'assets/activity-participation-table.js',
                [],
                avpvh_asset_version('assets/activity-participation-table.js'),
                true
            );
        } elseif ($page === 'avpvh-activity-participation-detail') {
            wp_enqueue_script(
                'avpvh-activity-participation-detail',
                $base . 'assets/activity-participation-detail.js',
                [],
                avpvh_asset_version('assets/activity-participation-detail.js'),
                true
            );
        } elseif ($page === 'avpvh-merge-members') {
            wp_enqueue_script(
                'avpvh-merge-members',
                $base . 'assets/merge-members.js',
                [],
                avpvh_asset_version('assets/merge-members.js'),
                true
            );
        }
    }

    // See AVPVH_Roles::can_manage_roles(): WP admins plus voorzitter.
    // Board members log in as plain 'contributor' WP users, so this is
    // checked by hand rather than through a WP capability.
    private function can_manage_roles(): bool {
        return AVPVH_Roles::can_manage_roles();
    }

    // Ledenbeheer (incl. Ledendetail, Nieuwe persoon), Activiteiten,
    // Nieuwsbrief, Loginpogingen, DMARC-rapporten and Leden samenvoegen
    // follow the Paginarechten matrix (see AVPVH_Roles::get_page_permissions());
    // Instellingen stays manage_options-only.
    private function can_manage_members(): bool {
        return AVPVH_Roles::can_manage_members();
    }

    public function register_menus(): void {
        add_submenu_page(
            null, __('Bezoeker definitief verwijderen', 'avpvh-members'), __('Bezoeker definitief verwijderen', 'avpvh-members'), 'manage_options',
            'avpvh-delete-visitor', [$this, 'render_delete_visitor']
        );
        // add_menu_page()/add_submenu_page()'s capability must be a real WP
        // capability string, not a club role — 'read' (every logged-in user
        // has it) stands in for "yes" here, since register_menus() itself
        // re-runs per admin pageview for whoever's viewing, same trick
        // already used below for can_manage_roles()/'Rollen & delegatie'.
        $members_cap = $this->can_manage_members() ? 'read' : 'manage_options';
        $activities_cap = AVPVH_Roles::can_manage_activities() ? 'read' : 'manage_options';
        $login_attempts_cap = AVPVH_Roles::can_view_login_attempts() ? 'read' : 'manage_options';
        $dmarc_cap = AVPVH_Roles::can_view_dmarc() ? 'read' : 'manage_options';
        $email_log_cap = AVPVH_Roles::can_view_email_log() ? 'read' : 'manage_options';
        $merge_cap = AVPVH_Roles::can_merge_members() ? 'read' : 'manage_options';
        $address_review_cap = $this->can_manage_members() && AVPVH_Roles::can_view_address_history() ? 'read' : 'manage_options';

        add_menu_page(
            __('AV-PvH Leden', 'avpvh-members'), __('AV-PvH Leden', 'avpvh-members'), $members_cap,
            'avpvh-members', [$this, 'render_members_list'],
            'dashicons-groups', 30
        );
        add_submenu_page(
            'avpvh-members', __('Ledenbeheer', 'avpvh-members'), __('Ledenbeheer', 'avpvh-members'), $members_cap,
            'avpvh-members', [$this, 'render_members_list']
        );

        add_submenu_page(
            'avpvh-members', __('Ledendetail', 'avpvh-members'), __('Ledendetail', 'avpvh-members'), $members_cap,
            'avpvh-member-detail', [$this, 'render_member_detail']
        );
        // Reached from an e-mail on Loginpogingen that no member has yet.
        add_submenu_page(
            null, __('E-mailadres koppelen', 'avpvh-members'), __('E-mailadres koppelen', 'avpvh-members'), $members_cap,
            'avpvh-link-email', [$this, 'render_link_email']
        );
        add_submenu_page(
            'avpvh-members', __('Nieuwe persoon', 'avpvh-members'), __('Nieuwe persoon', 'avpvh-members'), $members_cap,
            'avpvh-add-member', [$this, 'render_add_member']
        );
        add_submenu_page(
            'avpvh-members', __('Adresvragen', 'avpvh-members'), __('Adresvragen', 'avpvh-members'), $address_review_cap,
            'avpvh-address-review', [$this, 'render_address_review']
        );
        // A merge deletes an account and can't be undone: nobody but WP
        // admins until the Paginarechten matrix grants it.
        add_submenu_page(
            'avpvh-members', __('Leden samenvoegen', 'avpvh-members'), __('Leden samenvoegen', 'avpvh-members'), $merge_cap,
            'avpvh-merge-members', [$this, 'render_merge_members']
        );
        add_submenu_page(
            'avpvh-members', __('Activiteiten', 'avpvh-members'), __('Activiteiten', 'avpvh-members'), $activities_cap,
            'avpvh-activity-participation', [$this, 'render_activity_participation_list']
        );
        // Not shown in the sidebar — only reachable via the "Nieuwe
        // deelname"/"Bewerken" links on the Activiteiten list page, which
        // always pass an activity_id (and usually an id). Landed on cold
        // (no params), it can only ever offer "create new" — not useful as
        // its own standalone menu entry. Registering with a null parent
        // (rather than add_submenu_page() + remove_submenu_page()) keeps
        // the page itself reachable by URL — remove_submenu_page() strips
        // the page from the $submenu registry that admin.php uses to
        // dispatch the request, so a direct link 404s/"not allowed"s
        // instead of just being hidden from the menu.
        add_submenu_page(
            null, __('Deelname bewerken', 'avpvh-members'), __('Deelname bewerken', 'avpvh-members'), $activities_cap,
            'avpvh-activity-participation-detail', [$this, 'render_activity_participation_detail']
        );
        $login_attempts_hook = add_submenu_page(
            'avpvh-members', __('Loginpogingen', 'avpvh-members'), __('Loginpogingen', 'avpvh-members'), $login_attempts_cap,
            'avpvh-login-attempts', [$this, 'render_login_attempts']
        );
        // Sortable/filterable WP_List_Table: Screen Options give per-page
        // count and column toggles (WordPress remembers both per user).
        add_action('load-' . $login_attempts_hook, function () {
            require_once AVPVH_PLUGIN_DIR . 'admin/class-login-attempts-list-table.php';
            wp_enqueue_style(
                'avpvh-login-attempts-admin',
                plugin_dir_url(dirname(__FILE__)) . 'assets/login-attempts.css',
                [], avpvh_asset_version('assets/login-attempts.css')
            );
            wp_enqueue_script(
                'avpvh-login-attempts-admin',
                plugin_dir_url(dirname(__FILE__)) . 'assets/login-attempts.js',
                ['jquery-ui-datepicker'], avpvh_asset_version('assets/login-attempts.js'), true
            );
            add_screen_option('per_page', [
                'label'   => __('Loginpogingen per pagina', 'avpvh-members'),
                'default' => 50,
                'option'  => 'avpvh_login_attempts_per_page',
            ]);
            add_filter('manage_' . get_current_screen()->id . '_columns', static function () {
                return (new AVPVH_Login_Attempts_List_Table())->get_columns();
            });
            add_filter('default_hidden_columns', static function (array $hidden, $screen): array {
                if ($screen && $screen->id === get_current_screen()->id) {
                    $hidden[] = 'id';
                }
                return array_values(array_unique($hidden));
            }, 10, 2);
        });
        add_submenu_page(
            'avpvh-members', __('DMARC-rapporten', 'avpvh-members'), __('DMARC-rapporten', 'avpvh-members'), $dmarc_cap,
            'avpvh-dmarc', [$this, 'render_dmarc']
        );
        add_submenu_page(
            'avpvh-members', __('E-mail log', 'avpvh-members'), __('E-mail log', 'avpvh-members'), $email_log_cap,
            'avpvh-email-log', [$this, 'render_email_log']
        );
        add_submenu_page(
            'avpvh-members', __('Instellingen', 'avpvh-members'), __('Instellingen', 'avpvh-members'), 'manage_options',
            'avpvh-settings', [$this, 'render_settings']
        );

        // Only registered at all when the viewer qualifies — 'read' is the
        // only WP capability every logged-in member has, so gating on the
        // real rule here (rather than in add_submenu_page's capability
        // argument) is what keeps this out of the menu for everyone else.
        if (AVPVH_Roles::can_view_roles_page()) {
            add_submenu_page(
                'avpvh-members', __('Rollen & delegatie', 'avpvh-members'), __('Rollen & delegatie', 'avpvh-members'), 'read',
                'avpvh-roles', [$this, 'render_roles']
            );
        }
        if (AVPVH_Roles::can_manage_page_permissions()) {
            add_submenu_page(
                'avpvh-members', __('Paginarechten', 'avpvh-members'), __('Paginarechten', 'avpvh-members'), 'read',
                'avpvh-page-permissions', [$this, 'render_page_permissions']
            );
        }
    }

    public function render_members_list(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the sub-view to render
        if (!empty($_GET['student_review'])) {
            require_once AVPVH_PLUGIN_DIR . 'admin/student-review.php';
            return;
        }
        require_once AVPVH_PLUGIN_DIR . 'admin/members-list.php';
    }

    public function render_member_detail(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/member-detail.php';
    }

    public function render_link_email(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/link-email.php';
    }

    public function render_add_member(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/add-member.php';
    }

    public function render_address_review(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/address-review.php';
    }

    public function render_merge_members(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? ''));
        if ($tab === 'addresses') {
            require_once AVPVH_PLUGIN_DIR . 'admin/address-cleanup.php';
        } else {
            require_once AVPVH_PLUGIN_DIR . 'admin/merge-members.php';
        }
    }

    public function render_page_permissions(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/page-permissions.php';
    }

    public function handle_save_role_emails(): void {
        check_admin_referer('avpvh_save_role_emails');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        AVPVH_Role_Emails::save(wp_unslash($_POST));
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-roles', 'role_emails_ok' => '1'], admin_url('admin.php')));
    }

    public function handle_save_page_permissions(): void {
        if (!AVPVH_Roles::can_manage_page_permissions()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        check_admin_referer('avpvh_save_page_permissions');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each role is sanitize_key()'d and whitelisted in save_page_permissions()
        $submitted = isset($_POST['permissions']) && is_array($_POST['permissions']) ? wp_unslash($_POST['permissions']) : [];
        AVPVH_Roles::save_page_permissions($submitted);
        wp_safe_redirect(admin_url('admin.php?page=avpvh-page-permissions&updated=1'));
        exit;
    }

    public function render_delete_visitor(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/delete-visitor.php';
    }

    public function handle_delete_visitor(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            wp_die(esc_html__('Gebruik het bevestigingsformulier.', 'avpvh-members'), '', ['response' => 405]);
        }
        $id = absint(wp_unslash($_POST['member_id'] ?? 0));
        check_admin_referer('avpvh_delete_visitor_' . $id);
        $result = AVPVH_Visitor_Delete::execute(
            $id,
            sanitize_text_field(wp_unslash($_POST['fingerprint'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['confirmation'] ?? '')),
            !empty($_POST['is_test'])
        );
        if (is_wp_error($result)) {
            set_transient('avpvh_visitor_delete_result_' . get_current_user_id(), $result->get_error_message(), 10 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-delete-visitor', 'id' => $id], admin_url('admin.php')));
        } else {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-members', 'visitor_deleted' => 1, 'f_status' => rawurlencode(__('Bezoeker', 'avpvh-members'))], admin_url('admin.php')));
        }
        exit;
    }

    public function render_login_attempts(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/login-attempts.php';
    }

    public function render_email_log(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/email-log.php';
    }

    public function render_dmarc(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/dmarc.php';
    }

    public function render_activity_participation_list(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/activity-participation-list.php';
    }

    public function render_activity_participation_detail(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/activity-participation-detail.php';
    }

    public function render_roles(): void {
        require_once AVPVH_PLUGIN_DIR . 'admin/roles.php';
    }

    public function render_settings(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $oauth_test = isset($_GET['oauth_test']) ? sanitize_text_field(wp_unslash($_GET['oauth_test'])) : null;
        $oauth_test_provider = isset($_GET['oauth_provider']) ? sanitize_text_field(wp_unslash($_GET['oauth_provider'])) : null;

        $directory_test = null;
        $directory_sync = null;
        if (isset($_POST['test_directory'])) {
            check_admin_referer('avpvh_directory_tools');
            $directory_test = AVPVH_Directory::test_connection();
        }
        if (isset($_POST['sync_directory'])) {
            check_admin_referer('avpvh_directory_tools');
            $directory_sync = AVPVH_Directory_Cache::full_sync();
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('AVP-PvH Instellingen', 'avpvh-members'); ?></h1>
            <?php if ($directory_test === true) : ?>
                <div class="notice notice-success"><p><?php esc_html_e('Directory-verbinding OK.', 'avpvh-members'); ?></p></div>
            <?php elseif (is_wp_error($directory_test)) : ?>
                <div class="notice notice-error"><p><?php echo esc_html(sprintf(/* translators: %s: error message */ __('Directory-fout: %s', 'avpvh-members'), $directory_test->get_error_message())); ?></p></div>
            <?php endif; ?>
            <?php if (is_array($directory_sync)) : ?>
                <div class="notice notice-<?php echo $directory_sync['ok'] ? 'success' : 'error'; ?>"><p>
                    <?php echo $directory_sync['ok']
                        ? esc_html(sprintf(/* translators: 1: accounts synchronised, 2: accounts removed */ __('Gesynchroniseerd: %1$d accounts, %2$d verwijderd.', 'avpvh-members'), $directory_sync['upserted'], $directory_sync['deleted']))
                        : esc_html(sprintf(/* translators: %s: error message */ __('Synchroniseren mislukt: %s', 'avpvh-members'), $directory_sync['error'])); ?>
                </p></div>
            <?php endif; ?>
            <?php if ($oauth_test === 'ok') : ?>
                <div class="notice notice-success"><p><?php echo esc_html(sprintf(/* translators: %s: login provider, e.g. Google */ __('%s credentials OK — client ID en secret zijn geldig.', 'avpvh-members'), ucfirst($oauth_test_provider))); ?></p></div>
            <?php elseif ($oauth_test === 'fail') : ?>
                <div class="notice notice-error"><p>
                    <?php if ($oauth_test_provider === 'google') : ?>
                        <?php esc_html_e('Google credentials ongeldig — controleer de client ID en secret in de Google Cloud Console.', 'avpvh-members'); ?>
                    <?php else : ?>
                        <?php esc_html_e('Microsoft credentials ongeldig — controleer de client ID en secret in de Azure portal.', 'avpvh-members'); ?>
                    <?php endif; ?>
                    <?php if (!empty($_GET['oauth_error'])) : ?>
                        <br><small><?php echo esc_html(sprintf(/* translators: %s: error message */ __('Fout: %s', 'avpvh-members'), sanitize_text_field(wp_unslash($_GET['oauth_error'])))); ?></small>
                    <?php endif; ?>
                </p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('avpvh_save_settings'); ?>
                <input type="hidden" name="action" value="avpvh_save_settings">
                <table class="form-table">
                    <?php AVPVH_Site_Settings::render_rows(); ?>
                    <tr><th colspan="2"><h2 style="margin:0">Google OAuth</h2></th></tr>
                    <tr>
                        <th><label for="oauth_google_client_id"><?php esc_html_e('Client ID', 'avpvh-members'); ?></label></th>
                        <td><input type="text" id="oauth_google_client_id" name="oauth_google_client_id" class="regular-text"
                                   value="<?php echo esc_attr(get_option('avpvh_oauth_google_client_id', '')); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="oauth_google_client_secret"><?php esc_html_e('Client Secret', 'avpvh-members'); ?></label></th>
                        <td><input type="password" id="oauth_google_client_secret" name="oauth_google_client_secret" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo esc_attr(get_option('avpvh_oauth_google_client_secret', '') !== '' ? __('Ingesteld; leeg laten om te houden', 'avpvh-members') : ''); ?>">
                            <p class="description"><?php esc_html_e('Redirect URI voor Google Console:', 'avpvh-members'); ?> <code><?php echo esc_html(rest_url('avpvh/v1/oauth/google/callback')); ?></code></p>
                        </td>
                    </tr>
                    <tr>
                        <th></th>
                        <td>
                            <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'avpvh_test_oauth', 'provider' => 'google'], admin_url('admin-post.php')), 'avpvh_test_oauth_google')); ?>"
                               class="button"><?php esc_html_e('Google credentials testen', 'avpvh-members'); ?></a>
                        </td>
                    </tr>
                    <tr><th colspan="2"><h2 style="margin:0">Microsoft OAuth</h2></th></tr>
                    <tr>
                        <th><label for="oauth_microsoft_client_id"><?php esc_html_e('Client ID', 'avpvh-members'); ?></label></th>
                        <td><input type="text" id="oauth_microsoft_client_id" name="oauth_microsoft_client_id" class="regular-text"
                                   value="<?php echo esc_attr(get_option('avpvh_oauth_microsoft_client_id', '')); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="oauth_microsoft_client_secret"><?php esc_html_e('Client Secret', 'avpvh-members'); ?></label></th>
                        <td><input type="password" id="oauth_microsoft_client_secret" name="oauth_microsoft_client_secret" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo esc_attr(get_option('avpvh_oauth_microsoft_client_secret', '') !== '' ? __('Ingesteld; leeg laten om te houden', 'avpvh-members') : ''); ?>">
                            <p class="description"><?php esc_html_e('Redirect URI voor Azure:', 'avpvh-members'); ?> <code><?php echo esc_html(rest_url('avpvh/v1/oauth/microsoft/callback')); ?></code></p>
                        </td>
                    </tr>
                    <tr>
                        <th></th>
                        <td>
                            <a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'avpvh_test_oauth', 'provider' => 'microsoft'], admin_url('admin-post.php')), 'avpvh_test_oauth_microsoft')); ?>"
                               class="button"><?php esc_html_e('Microsoft credentials testen', 'avpvh-members'); ?></a>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Opslaan', 'avpvh-members')); ?>
            </form>

            <hr>
            <h2><?php esc_html_e('Kenmerken', 'avpvh-members'); ?></h2>
            <p class="description"><?php esc_html_e('Vrij uitbreidbare lijst met kenmerken die aan een lid toegekend kunnen worden (Ledendetail → Kenmerken), en waarop de ledenlijst gefilterd kan worden. "Vrijgesteld van contributie" (bijv. ere-lid) zorgt dat er nooit een contributie-item voor dat lid wordt aangemaakt. "Zet lid op inactief" (bijv. geroyeerd) zet de status van een lid automatisch op inactief zodra dit kenmerk wordt toegekend (nooit andersom bij het weghalen).', 'avpvh-members'); ?></p>
            <?php if (!empty($_GET['flag_created'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Kenmerk aangemaakt.', 'avpvh-members'); ?></p></div>
            <?php elseif (!empty($_GET['flag_error'])) : ?>
                <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Kon kenmerk niet aanmaken (naam al in gebruik?).', 'avpvh-members'); ?></p></div>
            <?php elseif (!empty($_GET['flag_deleted'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Kenmerk verwijderd.', 'avpvh-members'); ?></p></div>
            <?php endif; ?>
            <table class="wp-list-table widefat striped" style="max-width:600px">
                <thead><tr><th><?php esc_html_e('Label', 'avpvh-members'); ?></th><th><?php esc_html_e('Vrijgesteld van contributie', 'avpvh-members'); ?></th><th><?php esc_html_e('Zet op inactief', 'avpvh-members'); ?></th><th></th></tr></thead>
                <tbody>
                <?php $flags = AVPVH_DB::get_all_flags(); ?>
                <?php if (!$flags) : ?>
                    <tr><td colspan="4"><?php esc_html_e('Nog geen kenmerken.', 'avpvh-members'); ?></td></tr>
                <?php else : foreach ($flags as $flag) : ?>
                    <tr>
                        <td><?php echo esc_html($flag->label); ?></td>
                        <td><?php echo $flag->affects_fees ? esc_html__('Ja', 'avpvh-members') : esc_html__('Nee', 'avpvh-members'); ?></td>
                        <td><?php echo $flag->sets_inactive ? esc_html__('Ja', 'avpvh-members') : esc_html__('Nee', 'avpvh-members'); ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                                data-avpvh-confirm="<?php echo esc_attr(sprintf(/* translators: %s: flag name */ __('Kenmerk "%s" verwijderen? Dit haalt het ook weg bij alle leden die het hebben.', 'avpvh-members'), $flag->label)); ?>">
                                <?php wp_nonce_field('avpvh_delete_flag'); ?>
                                <input type="hidden" name="action" value="avpvh_delete_flag">
                                <input type="hidden" name="flag_id" value="<?php echo esc_attr($flag->id); ?>">
                                <button type="submit" class="button button-small"><?php esc_html_e('Verwijder', 'avpvh-members'); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <h3 style="margin-top:1rem"><?php esc_html_e('Nieuw kenmerk', 'avpvh-members'); ?></h3>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('avpvh_create_flag'); ?>
                <input type="hidden" name="action" value="avpvh_create_flag">
                <table class="form-table">
                    <tr>
                        <th><label for="flag_label"><?php esc_html_e('Naam', 'avpvh-members'); ?></label></th>
                        <td><input type="text" id="flag_label" name="label" class="regular-text" placeholder="<?php echo esc_attr__('bv. Belangrijk voor opgraving X', 'avpvh-members'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="flag_affects_fees"><?php esc_html_e('Vrijgesteld van contributie', 'avpvh-members'); ?></label></th>
                        <td><input type="checkbox" id="flag_affects_fees" name="affects_fees" value="1"></td>
                    </tr>
                    <tr>
                        <th><label for="flag_sets_inactive"><?php esc_html_e('Zet lid op inactief', 'avpvh-members'); ?></label></th>
                        <td><input type="checkbox" id="flag_sets_inactive" name="sets_inactive" value="1"></td>
                    </tr>
                </table>
                <?php submit_button(__('Kenmerk aanmaken', 'avpvh-members'), 'secondary'); ?>
            </form>

            <hr>
            <h2><?php esc_html_e('Directory (accounts en groepen)', 'avpvh-members'); ?></h2>
            <?php global $wpdb; ?>
            <table class="form-table">
                <tr><th><?php esc_html_e('Backend', 'avpvh-members'); ?></th><td><code>openldap</code></td></tr>
                <tr><th><?php esc_html_e('Cache', 'avpvh-members'); ?></th><td>
                    <?php echo esc_html(sprintf(
                        /* translators: 1: number of accounts, 2: date and time of the last full sync */ __('%1$d accounts, laatst volledig gesynchroniseerd: %2$s', 'avpvh-members'),
                        (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . AVPVH_Directory_Cache::table()), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                        get_option('avpvh_directory_synced_at') ?: __('nog nooit', 'avpvh-members')
                    )); ?>
                </td></tr>
            </table>
            <form method="post">
                <?php wp_nonce_field('avpvh_directory_tools'); ?>
                <?php submit_button(__('Verbinding testen', 'avpvh-members'), 'secondary', 'test_directory', false); ?>
                <?php submit_button(__('Nu synchroniseren', 'avpvh-members'), 'secondary', 'sync_directory', false); ?>
            </form>
        </div>
        <?php
    }

    public function handle_save_settings(): void {
        check_admin_referer('avpvh_save_settings');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        AVPVH_Site_Settings::save(wp_unslash($_POST));
        update_option('avpvh_oauth_google_client_id',         sanitize_text_field(wp_unslash($_POST['oauth_google_client_id'] ?? '')));
        update_option('avpvh_oauth_microsoft_client_id',      sanitize_text_field(wp_unslash($_POST['oauth_microsoft_client_id'] ?? '')));
        // The secrets aren't shown on the page (so not in its HTML either):
        // an empty field keeps the stored one, a typed value replaces it.
        foreach (['google', 'microsoft'] as $provider) {
            $secret = sanitize_text_field(wp_unslash($_POST['oauth_' . $provider . '_client_secret'] ?? ''));
            if ($secret !== '') {
                update_option('avpvh_oauth_' . $provider . '_client_secret', $secret);
            }
        }
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-settings', 'updated' => '1'], admin_url('admin.php')));
    }

    public function handle_test_oauth(): void {
        $provider = sanitize_text_field(wp_unslash($_GET['provider'] ?? ''));
        if (!in_array($provider, ['google', 'microsoft'], true)) {
            wp_die(esc_html__('Onbekende provider.', 'avpvh-members'), 400);
        }
        check_admin_referer('avpvh_test_oauth_' . $provider);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $client_id     = get_option('avpvh_oauth_' . $provider . '_client_id');
        $client_secret = get_option('avpvh_oauth_' . $provider . '_client_secret');

        if (!$client_id || !$client_secret) {
            wp_safe_redirect(add_query_arg([
                'page'          => 'avpvh-settings',
                'oauth_test'    => 'fail',
                'oauth_provider' => $provider,
                'oauth_error'   => __('Client ID of secret is niet ingevuld.', 'avpvh-members'),
            ], admin_url('admin.php')));
            exit;
        }

        $config    = AVPVH_OAuth::PROVIDERS[$provider];
        $response  = wp_remote_post($config['token_url'], [
            'body' => [
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
                'code'          => 'test_dummy_code',
                'redirect_uri'  => rest_url('avpvh/v1/oauth/' . $provider . '/callback'),
                'grant_type'    => 'authorization_code',
            ],
            'timeout' => 10,
        ]);

        $redirect_args = ['page' => 'avpvh-settings', 'oauth_provider' => $provider];

        if (is_wp_error($response)) {
            $redirect_args['oauth_test']  = 'fail';
            $redirect_args['oauth_error'] = $response->get_error_message();
        } else {
            $body  = json_decode(wp_remote_retrieve_body($response), true);
            $error = $body['error'] ?? '';
            // invalid_grant = credentials OK, dummy code rejected (expected)
            // invalid_client = credentials wrong
            if ($error === 'invalid_grant' || $error === 'invalid_request') {
                $redirect_args['oauth_test'] = 'ok';
            } else {
                $redirect_args['oauth_test']  = 'fail';
                $redirect_args['oauth_error'] = $body['error_description'] ?? $error ?: __('Onbekende fout.', 'avpvh-members');
            }
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php')));
        exit;
    }

    /**
     * Deliberately doesn't pass $verified=true to ensure_identity() below —
     * an admin typing an address in has no proof the member actually
     * controls it, unlike the self-service OAuth/e-mail-link flows.
     */
    /**
     * Prevents non-WP-admin officers (secretaris, penningmeester, it-beheer,
     * delegated officers) from modifying login identities, OpenLDAP e-mail, or
     * inactivating flags/death dates of an elevated account (WP admin, board
     * member, it-beheer, blogger, boek, or active delegation holder).
     */
    private function require_elevated_target_admin(int $member_id): void {
        if ($member_id > 0 && !current_user_can('manage_options') && AVPVH_Roles::member_has_elevated_access($member_id)) {
            wp_die(
                esc_html__('Alleen een beheerder mag het e-mailadres, de inlogadressen of de status van een beheerder of bestuurslid wijzigen.', 'avpvh-members'),
                esc_html__('Geen toegang', 'avpvh-members'),
                ['response' => 403]
            );
        }
    }

    public function handle_add_identity(): void {
        check_admin_referer('avpvh_add_identity');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $email     = sanitize_email(wp_unslash($_POST['email'] ?? ''));

        if ($member_id <= 0 || !$email) {
            $this->redirect_after_member_action($member_id, ['identity_error' => 'onvolledig'], ['identity_error' => 'invalid_email']);
        }

        // Stored as a placeholder 'email' provider — an admin has no way to
        // know which method (Google/Microsoft/e-maillink) the member will
        // actually verify with. AVPVH_OAuth::handle_callback() and
        // AVPVH_DB::get_identity_by_email() upgrade this to the real
        // provider once the member does.
        if (!AVPVH_DB::ensure_identity($member_id, 'email', $email)) {
            $this->redirect_after_member_action($member_id, ['identity_error' => 'limiet'], ['identity_error' => 'limit']);
        }

        $this->redirect_after_member_action($member_id, ['identity_ok' => '1'], ['identity_added' => '1']);
    }

    /**
     * Ledendetail, or the member-profile page when the form was posted from
     * there (hidden field avpvh_return=profile, the admin's e-mail block in
     * AVPVH_Member_Profile_Form). The two pages name their notices
     * differently, hence the two argument lists.
     *
     * @param array<string, string> $detail_args
     * @param array<string, string> $profile_args
     */
    private function redirect_after_member_action(int $member_id, array $detail_args, array $profile_args): never {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only called from admin-post handlers after check_admin_referer()
        if (sanitize_key(wp_unslash($_POST['avpvh_return'] ?? '')) === 'profile') {
            wp_safe_redirect(add_query_arg(['member_id' => $member_id] + $profile_args, AVPVH_Member_Profile_Form::back_url()) . '#avpvh-admin-emails');
        } else {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id] + $detail_args, admin_url('admin.php')));
        }
        exit;
    }

    public function handle_delete_identity(): void {
        check_admin_referer('avpvh_delete_identity');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));

        // A member administrator may remove any address, the primary one
        // included; only an alias must go before its parent (see
        // AVPVH_DB::can_delete_identity()).
        $identities = AVPVH_DB::get_member_identities($member_id);
        $target = current(array_filter($identities, fn($i) => (int) $i->id === $identity_id));
        $member = AVPVH_DB::get_member($member_id);
        if (!$target || !$member || !AVPVH_DB::can_delete_identity($identities, $identity_id, true)) {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'identity_error' => 'laatste'], admin_url('admin.php')));
            exit;
        }

        if (!AVPVH_Member_Profile_Form::remove_identity_as_admin($member, $target)) {
            wp_die(esc_html__('Verwijderen is niet gelukt. Kies een ander primair adres als je dit adres als primair gebruikt. Probeer het anders later opnieuw.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 503]);
        }

        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'identity_deleted' => '1'], admin_url('admin.php')));
    }

    public function handle_primary_identity(): void {
        check_admin_referer('avpvh_primary_identity');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        if (!AVPVH_DB::set_primary_identity($member_id, $identity_id)) {
            wp_die(esc_html__('Dit adres kan niet als primair adres worden ingesteld.', 'avpvh-members'), '', ['response' => 400]);
        }

        // The OpenLDAP contact e-mail (this page's "E-mail" field, used for
        // correspondence, separate from login) should follow whichever
        // identity is now primary, replacing whatever was there before.
        $member = AVPVH_DB::get_member($member_id);
        foreach (AVPVH_DB::get_member_identities($member_id) as $identity) {
            if ($member && (int) $identity->id === $identity_id) {
                $result = AVPVH_Directory::update_user($member->lldap_user_id, ['mail' => $identity->email]);
                if (is_wp_error($result)) {
                    error_log("AVPVH_Admin: failed to sync primary identity to the directory for member {$member_id}: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
                }
                break;
            }
        }

        wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'identity_primary' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_save_member_flags(): void {
        check_admin_referer('avpvh_save_member_flags');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $flag_ids  = array_map('intval', (array) wp_unslash($_POST['flag_ids'] ?? []));
        if ($member_id && AVPVH_DB::flag_ids_include_inactivating($flag_ids)) {
            $this->require_elevated_target_admin($member_id);
        }
        $stripped = false;
        if ($member_id) {
            AVPVH_DB::set_member_flags($member_id, $flag_ids);
            // Geroyeerd (or another kenmerk that makes a member inactive):
            // they can't stay in the bestuur or hold an officer role.
            if (AVPVH_DB::member_has_inactivating_flag($member_id)) {
                $stripped = AVPVH_Roles::strip_bestuur_roles($member_id);
            }
            // A kenmerk like Overleden may just have made them inactive:
            // keep leden / ex-leden in step with the status.
            AVPVH_Roles::sync_status_group($member_id);
        }

        avpvh_safe_redirect_exit(add_query_arg(array_filter(['page' => 'avpvh-member-detail', 'id' => $member_id, 'flags_saved' => '1', 'bestuur_stripped' => $stripped ? '1' : null]), admin_url('admin.php')));
    }

    public function handle_create_flag(): void {
        check_admin_referer('avpvh_create_flag');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $label         = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        $affects_fees  = !empty($_POST['affects_fees']);
        $sets_inactive = !empty($_POST['sets_inactive']);
        $ok = $label && AVPVH_DB::create_flag($label, $label, $affects_fees, $sets_inactive);

        wp_safe_redirect(add_query_arg(['page' => 'avpvh-settings', $ok ? 'flag_created' : 'flag_error' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_flag(): void {
        check_admin_referer('avpvh_delete_flag');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $flag_id = absint(wp_unslash($_POST['flag_id'] ?? 0));
        if ($flag_id) {
            AVPVH_DB::delete_flag($flag_id);
        }

        wp_safe_redirect(add_query_arg(['page' => 'avpvh-settings', 'flag_deleted' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_update_address(): void {
        check_admin_referer('avpvh_update_address');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $this->require_old_address_right($member_id, $id);
        foreach (AVPVH_DB::get_addresses($member_id) as $address) {
            if ((int) $address->id === $id) {
                AVPVH_Roles::require_address_household_admin($member_id, $address);
            }
        }
        $valid_from = sanitize_text_field(wp_unslash($_POST['valid_from'] ?? '')) ?: null;
        $valid_until = sanitize_text_field(wp_unslash($_POST['valid_until'] ?? '')) ?: null;
        $is_incorrect = isset($_POST['address_quality_present']) ? !empty($_POST['is_incorrect']) : null;
        $incorrect_reason = sanitize_text_field(wp_unslash($_POST['incorrect_reason'] ?? ''));
        $saved = $id && $member_id && AVPVH_DB::update_address($id, $member_id, $valid_from, $valid_until, $is_incorrect, $incorrect_reason);
        $outcome = $saved ? ['address_updated' => '1'] : ['address_error' => 'open'];
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact'] + $outcome, admin_url('admin.php')));
    }

    // This edits the OpenLDAP account's own 'email' attribute directly — the
    // "E-mail" contact field shown in Ledendetail (class-db.php's
    // member_select() reads it straight from OpenLDAP via `u.email`, not from
    // avm_members). It's unrelated to Inlogadressen (avm_member_identities):
    // that table only reflects logins that have actually happened, while
    // this is OpenLDAP's own contact record, and only this plugin's WP-admin
    // side had no UI to change or clear it — the field itself always
    // existed and was editable directly in OpenLDAP.
    public function handle_update_email(): void {
        check_admin_referer('avpvh_update_email');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $email     = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $member    = $member_id ? AVPVH_DB::get_member($member_id) : null;

        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        if ($email !== '' && !is_email($email)) {
            $this->redirect_after_member_action($member_id, ['tab' => 'contact', 'email_error' => '1'], ['email_error' => '1']);
        }

        // Clearing the field means "remove it" — same placeholder convention
        // handle_add_member() already uses for members with no real e-mail
        // (e.g. under-16s), rather than relying on OpenLDAP accepting a blank
        // 'mail' attribute, which its schema may not allow at all.
        if ($email === '') {
            $email = $member->lldap_user_id . '@avpvh.local';
        }

        $result = AVPVH_Directory::update_user($member->lldap_user_id, ['mail' => $email]);
        if (is_wp_error($result)) {
            $this->redirect_after_member_action($member_id, ['tab' => 'contact', 'email_error' => '1'], ['email_error' => '1']);
        }
        // Show a typed-in address on the member's own page right away, as
        // unconfirmed, instead of only after their first login.
        if (!str_ends_with(strtolower($email), '@avpvh.local')) {
            AVPVH_DB::sync_primary_email_identity($member_id, $email, false);
        }

        $this->redirect_after_member_action($member_id, ['tab' => 'contact', 'email_updated' => '1'], ['email_updated' => '1']);
    }

    // manage_options only, not secretaris — unlike identities/address/flags,
    // OpenLDAP groups can grant real elevated access (secretaris, bestuur, the
    // boek-group), so letting a secretaris hand those out themselves would
    // be a privilege-escalation path. Was previously only possible via
    // scripts/manage-lldap-group.sh run on the server by hand.
    public function handle_save_groups(): void {
        check_admin_referer('avpvh_save_groups');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $member    = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        $all_groups     = AVPVH_Directory::list_groups();
        $current_groups = AVPVH_Directory::get_user_groups($member->lldap_user_id);
        if (is_wp_error($all_groups) || is_wp_error($current_groups)) {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact', 'groups_error' => '1'], admin_url('admin.php')));
            exit;
        }

        // Only PvH groups are on the form, so only those may change: a
        // member's groups of other tenants (or lldap_* system groups) must
        // survive a save untouched, and a forged POST can't add them.
        // leden/ex-leden follow the status and aren't changed here either.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- group_changes() sanitizes each value and keeps only choosable groups
        [$to_add, $to_remove] = AVPVH_Member_Status::group_changes($all_groups, $current_groups, (array) wp_unslash($_POST['groups'] ?? []));

        $had_error = false;
        foreach ($to_add as $group) {
            $result = AVPVH_Directory::add_to_group($member->lldap_user_id, $group);
            if (is_wp_error($result)) {
                $had_error = true;
                error_log("AVPVH_Admin: failed to add member {$member_id} to group {$group}: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
            }
        }
        foreach ($to_remove as $group) {
            $result = AVPVH_Directory::remove_from_group($member->lldap_user_id, $group);
            if (is_wp_error($result)) {
                $had_error = true;
                error_log("AVPVH_Admin: failed to remove member {$member_id} from group {$group}: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
            }
        }

        // Otherwise role checks, the ledenlijst, and the member's own
        // "Groepen:" display wouldn't reflect this for up to 15 minutes.
        AVPVH_Directory::forget_groups($member->lldap_user_id);

        $notice_key = $had_error ? 'groups_error' : 'groups_saved';
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact', $notice_key => '1'], admin_url('admin.php')));
    }

    /**
     * Back to Adressen opschonen at the item after the one just handled
     * (next_anchor from the form), or at $fallback.
     */
    private static function cleanup_return_url(string $fallback = ''): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller checked its own nonce first
        $anchor = sanitize_key(wp_unslash($_POST['next_anchor'] ?? ''));
        $anchor = str_starts_with($anchor, 'avpvh-') ? $anchor : $fallback;
        return add_query_arg(['page' => 'avpvh-merge-members', 'tab' => 'addresses'], admin_url('admin.php')) . ($anchor !== '' ? '#' . $anchor : '');
    }

    public function handle_address_cleanup(): void {
        check_admin_referer('avpvh_address_cleanup');
        if (!AVPVH_Roles::can_merge_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $key = sanitize_text_field(wp_unslash($_POST['group_key'] ?? ''));
        $fields = [];
        foreach (AVPVH_Address_Cleanup::FIELDS as $field) {
            $fields[$field] = sanitize_text_field(wp_unslash($_POST[$field] ?? ''));
        }
        $result = AVPVH_Address_Cleanup::apply(
            $key,
            $fields,
            !empty($_POST['merge_runs']),
            sanitize_text_field(wp_unslash($_POST['fingerprint'] ?? ''))
        );
        set_transient(
            'avpvh_address_cleanup_result_' . get_current_user_id(),
            is_wp_error($result) ? ['error' => $result->get_error_message(), 'key' => $key] : $result + ['address' => AVPVH_Address_Cleanup::format($fields)],
            10 * MINUTE_IN_SECONDS
        );
        wp_safe_redirect(self::cleanup_return_url());
        exit;
    }

    /**
     * "Alle dubbele regels samenvoegen": only groups without spelling
     * differences, each checked against the fingerprint the page showed.
     */
    public function handle_address_cleanup_bulk(): void {
        check_admin_referer('avpvh_address_cleanup_bulk');
        if (!AVPVH_Roles::can_merge_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- keys are matched against find_groups(), each fingerprint is sanitized where used
        $shown = (array) wp_unslash($_POST['fingerprints'] ?? []);
        $groups = AVPVH_Address_Cleanup::find_groups();
        $done = ['updated' => 0, 'removed' => 0, 'groups' => 0, 'skipped' => 0];
        foreach ($shown as $key => $fingerprint) {
            $group = $groups[(string) $key] ?? null;
            if (!$group || count($group['variants']) !== 1 || !$group['clusters']) {
                $done['skipped']++;
                continue;
            }
            $result = AVPVH_Address_Cleanup::apply((string) $key, $group['default'], true, sanitize_text_field((string) $fingerprint));
            if (is_wp_error($result)) {
                $done['skipped']++;
                continue;
            }
            $done['updated'] += $result['updated'];
            $done['removed'] += $result['removed'];
            $done['groups']++;
        }
        set_transient('avpvh_address_cleanup_result_' . get_current_user_id(), ['bulk' => true] + $done, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-merge-members', 'tab' => 'addresses'], admin_url('admin.php')));
        exit;
    }

    /**
     * Ends older open addresses so one runs on per member: one member
     * ("Afsluiten") or every member with a proposal, each checked against
     * the fingerprint the page showed.
     */
    public function handle_address_close_older(): void {
        check_admin_referer('avpvh_address_close_older');
        if (!AVPVH_Roles::can_merge_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $done = ['members' => 0, 'closed' => 0, 'skipped' => 0];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key is cast to int and each fingerprint sanitized in the loop
        foreach ((array) wp_unslash($_POST['fingerprints'] ?? []) as $member_id => $fingerprint) {
            $result = AVPVH_Address_Cleanup::close_older((int) $member_id, sanitize_text_field((string) $fingerprint));
            if (is_wp_error($result)) {
                $done['skipped']++;
                continue;
            }
            $done['members']++;
            $done['closed'] += $result['closed'];
        }
        set_transient('avpvh_address_cleanup_result_' . get_current_user_id(), ['open' => true] + $done, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::cleanup_return_url('avpvh-open-addresses'));
        exit;
    }

    /** "Samenvoegen tot één adres": open rows that differ only by a typo. */
    public function handle_address_merge_same_place(): void {
        check_admin_referer('avpvh_address_merge_same_place');
        if (!AVPVH_Roles::can_merge_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $fields = [];
        foreach (AVPVH_Address_Cleanup::FIELDS as $field) {
            $fields[$field] = sanitize_text_field(wp_unslash($_POST[$field] ?? ''));
        }
        $result = AVPVH_Address_Cleanup::merge_same_place(
            absint(wp_unslash($_POST['member_id'] ?? 0)),
            $fields,
            sanitize_text_field(wp_unslash($_POST['fingerprint'] ?? ''))
        );
        set_transient(
            'avpvh_address_cleanup_result_' . get_current_user_id(),
            is_wp_error($result) ? ['error' => $result->get_error_message()] : ['bulk' => false, 'updated' => 1, 'removed' => $result['merged'] - 1, 'address' => AVPVH_Address_Cleanup::format($fields)],
            10 * MINUTE_IN_SECONDS
        );
        wp_safe_redirect(self::cleanup_return_url('avpvh-open-addresses'));
        exit;
    }

    public function handle_merge_members(): void {
        check_admin_referer('avpvh_merge_members');
        if (!AVPVH_Roles::can_merge_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $keep_id     = absint(wp_unslash($_POST['keep'] ?? 0));
        $remove_id   = absint(wp_unslash($_POST['remove'] ?? 0));
        $fingerprint = sanitize_text_field(wp_unslash($_POST['fingerprint'] ?? ''));
        $choices = [
            'fields'    => array_filter(
                array_map('sanitize_key', (array) wp_unslash($_POST['fields'] ?? [])),
                fn($choice) => in_array($choice, ['keep', 'remove', 'custom'], true)
            ),
            'name_custom' => array_map('sanitize_text_field', array_intersect_key(
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array_map('sanitize_text_field') on the line above
                (array) wp_unslash($_POST['name_custom'] ?? []),
                array_flip(['first_name', 'suffix', 'last_name'])
            )),
            'address_groups' => [],
        ];
        // Per address group: chosen spelling, "niet overnemen", own end date.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key and field is sanitized in the loop
        foreach ((array) wp_unslash($_POST['address_groups'] ?? []) as $group_id => $group) {
            $group = (array) $group;
            $choices['address_groups'][sanitize_key((string) $group_id)] = [
                'fields' => array_map('sanitize_text_field', array_intersect_key((array) ($group['fields'] ?? []), array_flip(AVPVH_Address_Cleanup::FIELDS))),
                'drop'   => !empty($group['drop']),
                'until'  => sanitize_text_field((string) ($group['until'] ?? '')),
            ];
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is whitelisted or sanitized below
        $email_post = (array) wp_unslash($_POST['email'] ?? []);
        $choices['email'] = [
            'choice'    => in_array($email_post['choice'] ?? '', ['keep', 'remove', 'custom'], true) ? $email_post['choice'] : 'keep',
            'custom'    => sanitize_email((string) ($email_post['custom'] ?? '')),
            'add_other' => !empty($email_post['add_other']),
        ];

        $result = empty($_POST['confirm'])
            ? new \WP_Error('unconfirmed', 'Bevestig eerst dat het om dezelfde persoon gaat.')
            : AVPVH_Member_Merge::execute($keep_id, $remove_id, $choices, $fingerprint);

        $transient = 'avpvh_merge_result_' . get_current_user_id();
        if (is_wp_error($result)) {
            set_transient($transient, ['error' => $result->get_error_message()], 10 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-merge-members', 'keep' => $keep_id, 'remove' => $remove_id], admin_url('admin.php')));
            exit;
        }

        $keep = AVPVH_Member_Merge::get_raw_member($keep_id);
        set_transient($transient, [
            'keep_id'   => $keep_id,
            'keep_name' => $keep ? avpvh_format_name($keep) : '#' . $keep_id,
            'warnings'  => $result['warnings'],
            'notes'     => $result['notes'],
        ], 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-merge-members'], admin_url('admin.php')));
        exit;
    }

    /** An address a member entered gives household rights once confirmed here. */
    public function handle_confirm_address(): void {
        check_admin_referer('avpvh_confirm_address');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $this->require_old_address_right($member_id, $id);
        foreach (AVPVH_DB::get_addresses($member_id) as $address) {
            if ((int) $address->id === $id) {
                AVPVH_Roles::require_address_household_admin($member_id, $address);
            }
        }
        if ($id && $member_id) {
            AVPVH_DB::confirm_address($id, $member_id);
        }
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact', 'address_confirmed' => '1'], admin_url('admin.php')));
    }

    /** The board's permission for an ex-member: AVPVH_Archive_Access. */
    public function handle_archive_access(): void {
        check_admin_referer('avpvh_archive_access');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $on   = !empty($_POST['archive_access']);
        $from = absint(wp_unslash($_POST['from_year'] ?? 0));
        $to   = absint(wp_unslash($_POST['to_year'] ?? 0));
        $year_ok = static fn(int $y): bool => $y === 0 || ($y >= 1950 && $y <= (int) wp_date('Y'));
        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        // Only for ex-members; switching off is always allowed.
        $ok = $member && (!$on || $member->status === 'inactive')
            && $year_ok($from) && $year_ok($to) && (!$from || !$to || $from <= $to)
            && AVPVH_DB::set_archive_access($member_id, $on, $from, $to);
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'archive_access' => $ok ? 'saved' : 'error'], admin_url('admin.php')));
        exit;
    }

    /** An ended address is changed or removed only with "Ledenbeheer: oude adressen". */
    private function require_old_address_right(int $member_id, int $id): void {
        if (AVPVH_Roles::can_view_address_history()) {
            return;
        }
        $today = current_time('Y-m-d');
        foreach (AVPVH_DB::get_addresses($member_id) as $address) {
            if ((int) $address->id === $id && AVPVH_Roles::address_is_old($address, $today)) {
                wp_die(esc_html__('Geen toegang tot oude adressen.', 'avpvh-members'), '', ['response' => 403]);
            }
        }
    }

    public function handle_delete_address(): void {
        check_admin_referer('avpvh_delete_address');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $this->require_elevated_target_admin($member_id);
        $this->require_old_address_right($member_id, $id);
        if ($id && $member_id) {
            AVPVH_DB::delete_address($id, $member_id);
        }
        avpvh_safe_redirect_exit(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact', 'address_deleted' => '1'], admin_url('admin.php')));
    }

    public function handle_save_name_alias(): void {
        check_admin_referer('avpvh_save_name_alias');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $fields = [];
        foreach (['first_name', 'suffix', 'last_name', 'alias_type', 'valid_from', 'valid_until', 'source'] as $field) {
            $fields[$field] = sanitize_text_field(wp_unslash($_POST[$field] ?? ''));
        }
        $fields['note'] = sanitize_textarea_field(wp_unslash($_POST['note'] ?? ''));
        $error = AVPVH_DB::save_name_alias($member_id, $fields);
        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact',
            $error === '' ? 'alias_saved' : 'alias_error' => $error === '' ? '1' : $error,
        ], admin_url('admin.php')) . '#avpvh-name-aliases');
        exit;
    }

    public function handle_delete_name_alias(): void {
        check_admin_referer('avpvh_delete_name_alias');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        AVPVH_DB::delete_name_alias(absint(wp_unslash($_POST['id'] ?? 0)), $member_id);
        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-member-detail', 'id' => $member_id, 'tab' => 'contact', 'alias_deleted' => '1',
        ], admin_url('admin.php')) . '#avpvh-name-aliases');
        exit;
    }

    /**
     * Creates a member the same way the one-off avpvh-ops-scripts have
     * always done it by hand: a placeholder OpenLDAP account under a local
     * @avpvh.local address (club policy — under-16 members never get a
     * real login, and this form doesn't ask for a real email at all) plus
     * the matching avm_members row. Warns on a same-name match rather than
     * silently blocking it — two real people can share a name — and
     * requires an explicit "add anyway" resubmit to proceed past that.
     */
    public function handle_add_member(): void {
        check_admin_referer('avpvh_add_member');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $first_name = sanitize_text_field(wp_unslash($_POST['first_name'] ?? ''));
        $suffix     = sanitize_text_field(wp_unslash($_POST['suffix'] ?? ''));
        $last_name  = sanitize_text_field(wp_unslash($_POST['last_name'] ?? ''));
        $birth_raw  = trim(sanitize_text_field(wp_unslash($_POST['birth_date'] ?? '')));
        [$birth_date, $birth_year] = AVPVH_Member_Profile_Form::parse_birth_date($birth_raw);
        $status     = sanitize_key(wp_unslash($_POST['status'] ?? ''));
        $confirmed  = !empty($_POST['confirmed']);

        // Kenmerken: only ids that exist in the catalog. One that makes a
        // member inactive (Overleden, Geroyeerd) makes them an ex-lid.
        $all_flags = AVPVH_DB::get_all_flags();
        $flag_ids  = array_values(array_intersect(
            array_map('intval', (array) wp_unslash($_POST['flag_ids'] ?? [])),
            array_map(static fn($f) => (int) $f->id, $all_flags)
        ));
        foreach ($all_flags as $flag) {
            if (!empty($flag->sets_inactive) && in_array((int) $flag->id, $flag_ids, true)) {
                $status = 'inactive';
            }
        }
        if (!isset(AVPVH_Roles::STATUS_GROUPS[$status])) {
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-add-member', 'add_member_error' => 'soort',
            ], admin_url('admin.php')));
            exit;
        }

        if ($first_name === '' || $last_name === '') {
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-add-member', 'add_member_error' => 'onvolledig',
            ], admin_url('admin.php')));
            exit;
        }

        if ($birth_raw !== '' && $birth_date === null && $birth_year === null) {
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-add-member', 'add_member_error' => 'geboortedatum',
            ], admin_url('admin.php')));
            exit;
        }

        if (!$confirmed) {
            $matches = AVPVH_DB::find_members_by_name_or_alias($first_name, $suffix, $last_name);
            if ($matches) {
                set_transient('avpvh_add_member_pending_' . get_current_user_id(), [
                    'first_name' => $first_name, 'suffix' => $suffix, 'last_name' => $last_name,
                    'birth_date' => $birth_raw, 'status' => $status, 'flag_ids' => $flag_ids,
                    'matches'    => wp_list_pluck($matches, 'matched_via', 'id'),
                ], 10 * MINUTE_IN_SECONDS);
                wp_safe_redirect(add_query_arg(['page' => 'avpvh-add-member', 'add_member_duplicate' => '1'], admin_url('admin.php')));
                exit;
            }
        }

        $member_id = self::create_person($first_name, $suffix, $last_name, $birth_date, $birth_year, $status, $flag_ids);
        if (is_wp_error($member_id)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-add-member', 'add_member_error' => 'lldap',
                'add_member_error_message' => rawurlencode($member_id->get_error_message()),
            ], admin_url('admin.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id, 'created' => '1'], admin_url('admin.php')));
        exit;
    }

    /**
     * A new person: a directory account with a placeholder e-mail (no
     * login until a real address is added), the member row, kenmerken and
     * the matching membership group. Shared by Nieuwe persoon and operator
     * scripts. Returns the member id.
     */
    public static function create_person(string $first_name, string $suffix, string $last_name, ?string $birth_date, ?int $birth_year, string $status, array $flag_ids): int|\WP_Error {
        // uid: first.last, lowercased, non [a-z0-9._-] characters folded to
        // "." — same slug shape the ops-scripts already use, so a later
        // hand-run script never collides with one created here.
        $base_uid = preg_replace('/[^a-z0-9._-]/', '.', strtolower("{$first_name}.{$last_name}"));
        $uid = $base_uid;
        $n = 1;
        while (AVPVH_Directory::user_exists($uid)) {
            $n++;
            $uid = "{$base_uid}{$n}";
        }
        $display_name = trim(preg_replace('/\s+/', ' ', "{$first_name} {$suffix} {$last_name}"));

        $created = AVPVH_Directory::create_user($uid, "{$uid}@avpvh.local", $display_name);
        if (is_wp_error($created)) {
            return $created;
        }

        $member_id = AVPVH_DB::create_member($uid, $first_name, $suffix, $last_name, $birth_date, $status, $birth_year);
        if ($flag_ids) {
            AVPVH_DB::set_member_flags($member_id, $flag_ids);
        }
        // leden / ex-leden / neither, matching the chosen soort.
        $synced = AVPVH_Roles::sync_status_group($member_id);
        if (is_wp_error($synced)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log of a failed directory action, for the server log; not debug output
            error_log("AVPVH_Admin: new person {$uid} not put in the matching membership group: " . $synced->get_error_message());
        }
        return $member_id;
    }

    /** Ledendetail "Overleden": date of death, ends the addresses on it. */
    public function handle_set_death_date(): void {
        check_admin_referer('avpvh_set_death_date');
        if (!$this->can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $raw = sanitize_text_field(wp_unslash($_POST['death_date'] ?? ''));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) && checkdate((int) substr($raw, 5, 2), (int) substr($raw, 8, 2), (int) substr($raw, 0, 4)) ? $raw : null;
        if ($date !== null) {
            $this->require_elevated_target_admin($member_id);
        }
        $result = AVPVH_DB::set_death_date($member_id, $date);
        if ($date && AVPVH_DB::member_has_inactivating_flag($member_id)) {
            AVPVH_Roles::strip_bestuur_roles($member_id);
            AVPVH_Roles::sync_status_group($member_id);
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-member-detail', 'id' => $member_id, 'death_saved' => '1',
            'addresses_closed' => $result['closed'], 'addresses_later' => $result['later'],
        ], admin_url('admin.php')));
        exit;
    }

    /**
     * Deelname bewerken, "Deelname verwijderen": removes a registration,
     * e.g. someone who signed up but did not come. Another plugin may refuse
     * (bookkeeping, when money was already paid for it); its message is
     * shown on the participation page. See AVPVH_Participation_Deletion.
     */
    public function handle_delete_participation(): void {
        $participation_id = absint(wp_unslash($_POST['participation_id'] ?? 0));
        check_admin_referer('avpvh_delete_participation_' . $participation_id);
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $participation = AVPVH_DB::get_participation_by_id($participation_id);
        $result = AVPVH_Participation_Deletion::delete($participation_id);
        if (is_wp_error($result)) {
            set_transient('avpvh_participation_delete_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-activity-participation-detail', 'id' => $participation_id, 'delete_failed' => '1',
            ], admin_url('admin.php')));
            exit;
        }
        $member = AVPVH_DB::get_member((int) $participation->member_id);
        wp_safe_redirect(add_query_arg([
            'page'                  => 'avpvh-activity-participation',
            'activity_id'           => (int) $participation->activity_id,
            'participation_deleted' => rawurlencode($member ? avpvh_format_name($member, 'list') : '#' . (int) $participation->member_id),
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_save_participation(): void {
        check_admin_referer('avpvh_save_participation');
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        if (!$activity_id || !$member_id) {
            wp_die(esc_html__('Activiteit of lid ontbreekt.', 'avpvh-members'), 400);
        }

        $days = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each date and status is sanitized in the loop
        foreach ((array) wp_unslash($_POST['day'] ?? []) as $date => $status) {
            $date = sanitize_text_field($date);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $days[$date] = sanitize_text_field($status);
            }
        }

        // Nachten is derived from the dagen grid (count of 'n' days), not a
        // separately typed number — the two used to drift apart (a day
        // corrected without the treasurer noticing the total needed
        // updating too, or vice versa) and only the day grid is the real
        // record of who was actually there. Only an activity with no
        // start/end date (so no day grid to derive from at all — see
        // admin/activity-participation-detail.php) falls back to a manual
        // 'nights' field.
        $nights = isset($_POST['day'])
            ? count(array_filter($days, fn($status) => $status === 'n'))
            : (isset($_POST['nights']) && $_POST['nights'] !== '' ? absint(wp_unslash($_POST['nights'])) : '');

        $fields = [
            'nights'  => $nights,
            'nawacht' => !empty($_POST['nawacht']),
            'diet'    => sanitize_text_field(wp_unslash($_POST['diet'] ?? '')),
            'notes'   => sanitize_textarea_field(wp_unslash($_POST['notes'] ?? '')),
        ];
        $participation_id = AVPVH_DB::save_participation($member_id, $activity_id, $fields);
        AVPVH_DB::save_participation_days($participation_id, $days);

        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-activity-participation-detail', 'id' => $participation_id, 'activity_id' => $activity_id, 'updated' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    /**
     * The "Instellingen" form on the Activiteiten page only ever edits
     * whichever activity is currently selected in the page's own dropdown
     * — there was no way to create a new one at all, so someone trying to
     * make e.g. a new "Contributie 2025" activity would silently overwrite
     * whatever activity happened to be selected instead (discovered when
     * this exact thing corrupted the live "Goeblange" kamp activity's type
     * and dates). This is the missing "actually create a new row" path,
     * a thin wrapper around the existing AVPVH_DB::get_or_create_activity()
     * (already idempotent on name+year, so resubmitting is harmless).
     */
    public function handle_create_activity(): void {
        check_admin_referer('avpvh_create_activity');
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $year = absint(wp_unslash($_POST['year'] ?? 0));
        if ($name === '' || !$year) {
            wp_die(esc_html__('Naam en jaar zijn verplicht.', 'avpvh-members'), 400);
        }

        $type_id = absint(wp_unslash($_POST['type_id'] ?? 0));
        $show_on_site = !empty($_POST['show_on_site_submitted'])
            ? (isset($_POST['show_on_site']) ? 1 : 0)
            : (AVPVH_DB::default_show_on_site($type_id) ? 1 : 0);
        $registration_open = isset($_POST['registration_open']) ? 1 : 0;
        $registration_deadline = sanitize_text_field(wp_unslash($_POST['registration_deadline'] ?? '')) ?: null;

        $activity_id = AVPVH_DB::get_or_create_activity(
            $name,
            $year,
            sanitize_text_field(wp_unslash($_POST['kenmerk'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['start_date'] ?? '')) ?: null,
            sanitize_text_field(wp_unslash($_POST['end_date'] ?? '')) ?: null,
            $type_id,
            [
                'show_on_site'          => $show_on_site,
                'registration_open'     => $registration_open,
                'registration_deadline' => $registration_deadline,
                'description'           => wp_kses_post(wp_unslash($_POST['description'] ?? '')),
            ]
        );

        if ($registration_open && class_exists('AVPVH_Activity_Mailings')) {
            $created = AVPVH_DB::get_activity($activity_id);
            if ($created) {
                AVPVH_Activity_Mailings::ensure_participants_list($created);
            }
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-activity-participation', 'activity_id' => $activity_id, 'activity_created' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_save_activity(): void {
        check_admin_referer('avpvh_save_activity');
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        $type_id = absint(wp_unslash($_POST['type_id'] ?? 0));
        $registration_open = isset($_POST['registration_open']) ? 1 : 0;
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avm_activities", [
            'kenmerk'               => sanitize_text_field(wp_unslash($_POST['kenmerk'] ?? '')),
            'type_id'               => $type_id ?: null,
            'gallery_taggable'      => isset($_POST['gallery_taggable']) ? 1 : 0,
            'start_date'            => sanitize_text_field(wp_unslash($_POST['start_date'] ?? '')) ?: null,
            'end_date'              => sanitize_text_field(wp_unslash($_POST['end_date'] ?? '')) ?: null,
            'show_on_site'          => isset($_POST['show_on_site']) ? 1 : 0,
            'registration_open'     => $registration_open,
            'registration_deadline' => sanitize_text_field(wp_unslash($_POST['registration_deadline'] ?? '')) ?: null,
            'location'              => wp_kses_post(wp_unslash($_POST['location'] ?? '')),
            'description'           => wp_kses_post(wp_unslash($_POST['description'] ?? '')),
            'details'               => wp_kses_post(wp_unslash($_POST['details'] ?? '')),
        ], ['id' => $activity_id]);

        if ($registration_open && class_exists('AVPVH_Activity_Mailings')) {
            $saved = AVPVH_DB::get_activity($activity_id);
            if ($saved) {
                AVPVH_Activity_Mailings::ensure_participants_list($saved);
            }
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-activity-participation', 'activity_id' => $activity_id, 'activity_saved' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    /** Creates a prefilled invitation draft for an activity and opens it in Mailings. */
    public function handle_activity_mail_invite(): void {
        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        check_admin_referer('avpvh_activity_mail_invite_' . $activity_id);
        if (!AVPVH_Roles::can_manage_activities() || !AVPVH_Mailing_List_Rights::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $activity = AVPVH_DB::get_activity($activity_id);
        if (!$activity) {
            wp_die(esc_html__('Activiteit niet gevonden.', 'avpvh-members'), 404);
        }
        $draft_id = AVPVH_Activity_Mailings::create_invitation_draft($activity);
        avpvh_safe_redirect_exit(AVPVH_Mailings_Admin::url(['view' => 'edit', 'id' => $draft_id]));
    }

    /** Ensures the activity's participants list exists, creates a draft to it, and opens Mailings. */
    public function handle_activity_mail_participants(): void {
        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        check_admin_referer('avpvh_activity_mail_participants_' . $activity_id);
        if (!AVPVH_Roles::can_manage_activities() || !AVPVH_Mailing_List_Rights::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $activity = AVPVH_DB::get_activity($activity_id);
        if (!$activity) {
            wp_die(esc_html__('Activiteit niet gevonden.', 'avpvh-members'), 404);
        }
        $draft_id = AVPVH_Activity_Mailings::create_participants_draft($activity);
        avpvh_safe_redirect_exit(AVPVH_Mailings_Admin::url(['view' => 'edit', 'id' => $draft_id]));
    }

    /**
     * Deletes an activity that nothing refers to (no participants, nothing
     * in avpvh-bookkeeping) — e.g. one created by mistake. Anything still
     * using it blocks the delete; see AVPVH_DB::get_activity_delete_blockers().
     */
    public function handle_delete_activity(): void {
        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        check_admin_referer('avpvh_delete_activity_' . $activity_id);
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        if (empty($_POST['confirm_delete'])) {
            wp_die(esc_html__('Vink eerst aan dat je deze activiteit definitief wilt verwijderen.', 'avpvh-members'), 400);
        }

        $activity = AVPVH_DB::get_activity($activity_id);
        $blockers = AVPVH_DB::delete_activity_if_unused($activity_id);
        if ($blockers) {
            wp_safe_redirect(add_query_arg([
                'page' => 'avpvh-activity-participation', 'activity_id' => $activity_id, 'delete_blocked' => '1',
            ], admin_url('admin.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg([
            'page'             => 'avpvh-activity-participation',
            'activity_year'    => (int) $activity->year,
            'activity_deleted' => rawurlencode($activity->name . ' (' . $activity->year . ')'),
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_save_activity_types(): void {
        check_admin_referer('avpvh_save_activity_types');
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is cast to int and each name sanitized in the loop
        foreach ((array) wp_unslash($_POST['type_name'] ?? []) as $id => $name) {
            AVPVH_DB::rename_activity_type((int) $id, sanitize_text_field($name));
        }

        $new_name = sanitize_text_field(wp_unslash($_POST['new_type_name'] ?? ''));
        if ($new_name !== '') {
            AVPVH_DB::add_activity_type($new_name);
        }

        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        wp_safe_redirect(add_query_arg([
            'page' => 'avpvh-activity-participation', 'activity_id' => $activity_id, 'types_saved' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_export_activity_participation(): void {
        check_admin_referer('avpvh_export_activity_participation');
        if (!AVPVH_Roles::can_manage_activities()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $activity_id = absint(wp_unslash($_GET['activity_id'] ?? 0));
        $activity = AVPVH_DB::get_activity($activity_id);
        if (!$activity) {
            wp_die(esc_html__('Activiteit niet gevonden.', 'avpvh-members'), 404);
        }

        require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-participation-export.php';
        $bytes = AVPVH_Activity_Participation_Export::build($activity);

        $filename = sanitize_file_name('deelname-' . $activity->name . '-' . $activity->year . '-' . current_time('Y-m-d') . '.xlsx');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($bytes));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw .xlsx binary file download, not HTML
        echo $bytes;
        exit;
    }

    public function handle_delegate_role(): void {
        check_admin_referer('avpvh_delegate_role');
        if (!$this->can_manage_roles()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $by_member = avpvh_get_member_by_wp_user(get_current_user_id());
        $role      = sanitize_key(wp_unslash($_POST['role'] ?? ''));
        $to_member_id = absint(wp_unslash($_POST['delegated_to_member_id'] ?? 0));
        $ends_at_raw  = sanitize_text_field(wp_unslash($_POST['ends_at'] ?? ''));
        // Datetime-local input ("2026-08-20T18:00") -> MySQL DATETIME; a bare
        // date means the end of that day. Blank = indefinite.
        $ends_at = null;
        if ($ends_at_raw !== '') {
            // Round-trip check: createFromFormat() silently rolls "2026-13-01"
            // or "25:00" over into another date instead of failing.
            $format = strlen($ends_at_raw) === 10 ? 'Y-m-d' : 'Y-m-d\TH:i';
            $parsed = \DateTime::createFromFormat('!' . $format, $ends_at_raw);
            if (!$parsed || $parsed->format($format) !== $ends_at_raw) {
                $this->roles_redirect('delegate_error');
            }
            $ends_at = $parsed->format(strlen($ends_at_raw) === 10 ? 'Y-m-d 23:59:59' : 'Y-m-d H:i:s');
            if ($ends_at <= current_time('mysql')) {
                $this->roles_redirect('delegate_past');
            }
        }

        $candidate_ids = array_map(static fn($m) => (int) $m->id, AVPVH_Roles::get_officer_candidates());
        // WP admins may delegate without a member record of their own (or
        // without a club role); everyone else must be a member.
        $is_admin = current_user_can('manage_options');
        if ((!$by_member && !$is_admin) || !in_array($to_member_id, $candidate_ids, true) || !in_array($role, AVPVH_Roles::OFFICER_ROLES, true)) {
            $this->roles_redirect('delegate_error');
        }

        // A non-bestuurslid may stand in for an officer role, but only
        // temporarily: the end date is required, so it can never quietly
        // turn into a permanent role outside the bestuur.
        if ($ends_at === null && !in_array('bestuur', AVPVH_Roles::get_member_roles($to_member_id), true)) {
            $this->roles_redirect('delegate_needs_end');
        }

        $ok = AVPVH_Roles::create_delegation($role, $to_member_id, $by_member ? (int) $by_member->id : 0, $ends_at, $is_admin);
        wp_safe_redirect(add_query_arg(
            ['page' => 'avpvh-roles', $ok ? 'delegate_ok' : 'delegate_error' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    private function roles_redirect(string $key): never {
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-roles', $key => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_appoint_officer(): void {
        check_admin_referer('avpvh_appoint_officer');
        if (!AVPVH_Roles::can_appoint_officers()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $role          = sanitize_key(wp_unslash($_POST['role'] ?? ''));
        $to_member_id  = absint(wp_unslash($_POST['new_holder_id'] ?? 0));
        $candidate_ids = array_map(static fn($m) => (int) $m->id, AVPVH_Roles::get_officer_candidates());
        if (!in_array($role, AVPVH_Roles::OFFICER_ROLES, true) || !in_array($to_member_id, $candidate_ids, true)) {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-roles', 'appoint_error' => '1'], admin_url('admin.php')));
            exit;
        }
        // Normally only bestuursleden become rolhouder; appointing anyone
        // else needs the explicit "geen bestuurslid (uitzondering)" box.
        if (empty($_POST['allow_non_bestuur']) && !in_array('bestuur', AVPVH_Roles::get_member_roles($to_member_id), true)) {
            wp_safe_redirect(add_query_arg(['page' => 'avpvh-roles', 'appoint_needs_exception' => '1'], admin_url('admin.php')));
            exit;
        }

        $result = AVPVH_Roles::appoint_officer($role, $to_member_id);
        if (is_wp_error($result)) {
            error_log("AVPVH_Admin: appointing {$role} failed: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avpvh-roles', is_wp_error($result) ? 'appoint_error' : 'appoint_ok' => $role],
            admin_url('admin.php')
        ));
        exit;
    }

    public function handle_self_delegate_secretaris(): void {
        check_admin_referer('avpvh_self_delegate_secretaris');
        if (!AVPVH_Roles::can_self_delegate_secretaris()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $me  = avpvh_get_member_by_wp_user(get_current_user_id());
        $raw = sanitize_text_field(wp_unslash($_POST['ends_at'] ?? ''));
        $parsed = \DateTime::createFromFormat('!Y-m-d\TH:i', $raw);
        if (!$parsed || $parsed->format('Y-m-d\TH:i') !== $raw) {
            $this->roles_redirect('self_delegate_error');
        }
        $ends_at = $parsed->format('Y-m-d H:i:s');
        $max     = wp_date('Y-m-d H:i:s', time() + AVPVH_Roles::SELF_DELEGATION_MAX_HOURS * HOUR_IN_SECONDS);
        if ($ends_at <= current_time('mysql') || $ends_at > $max) {
            $this->roles_redirect('self_delegate_error');
        }
        $ok = AVPVH_Roles::create_delegation('secretaris', (int) $me->id, (int) $me->id, $ends_at);
        $this->roles_redirect($ok ? 'self_delegate_ok' : 'self_delegate_error');
    }

    public function handle_step_down(): void {
        check_admin_referer('avpvh_step_down');
        $role      = sanitize_key(wp_unslash($_POST['role'] ?? ''));
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        if (!AVPVH_Roles::can_step_down($role, $member_id)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }
        $result = AVPVH_Roles::step_down($role, $member_id);
        if (is_wp_error($result)) {
            error_log("AVPVH_Admin: stepping down as {$role} failed: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avpvh-roles', is_wp_error($result) ? 'step_down_error' : 'step_down_ok' => $role],
            admin_url('admin.php')
        ));
        exit;
    }

    public function handle_set_bestuur(): void {
        check_admin_referer('avpvh_set_bestuur');
        if (!AVPVH_Roles::can_appoint_officers()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        $add       = sanitize_key(wp_unslash($_POST['op'] ?? '')) === 'add';
        $result    = $member_id ? AVPVH_Roles::set_bestuur_member($member_id, $add) : new \WP_Error('avpvh_no_member', 'Geen lid gekozen.');
        if (is_wp_error($result)) {
            error_log('AVPVH_Admin: changing bestuur failed: ' . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avpvh-roles', is_wp_error($result) ? 'bestuur_error' : ($add ? 'bestuur_added' : 'bestuur_removed') => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    public function handle_revoke_delegation(): void {
        check_admin_referer('avpvh_revoke_delegation');
        if (!$this->can_manage_roles()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), 403);
        }

        AVPVH_Roles::revoke_delegation(absint(wp_unslash($_POST['delegation_id'] ?? 0)));
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-roles', 'revoke_ok' => '1'], admin_url('admin.php')));
        exit;
    }
}
