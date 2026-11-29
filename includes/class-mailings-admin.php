<?php
defined('ABSPATH') || exit;

/**
 * The Mailings admin page (AV-PvH Leden → Mailings): drafts, preview, test,
 * sending and the archive, plus the Verzendlijsten tab. Every handler checks
 * the rights itself (AVPVH_Mailing_Lists::rights()), not just the menu.
 * Templates: admin/mailings.php and admin/mailing-lists.php.
 */
class AVPVH_Mailings_Admin {

    const SLUG = 'avpvh-mailings';

    public static function init(): void {
        add_action('admin_menu', [self::class, 'register_menu'], 20);
        add_action('admin_init', [self::class, 'redirect_old_page']);
        foreach ([
            'avpvh_mailing_save'          => 'handle_save',
            'avpvh_mailing_test'          => 'handle_test',
            'avpvh_mailing_send'          => 'handle_send',
            'avpvh_mailing_delete'        => 'handle_delete',
            'avpvh_mailing_list_save'     => 'handle_list_save',
            'avpvh_mailing_list_delete'   => 'handle_list_delete',
            'avpvh_mailing_list_source'   => 'handle_list_source',
            'avpvh_mailing_list_unsource' => 'handle_list_unsource',
            'avpvh_mailing_list_exclude'  => 'handle_list_exclude',
            'avpvh_mailing_list_include'  => 'handle_list_include',
        ] as $action => $method) {
            add_action('admin_post_' . $action, [self::class, $method]);
        }
    }

    public static function register_menu(): void {
        add_submenu_page(
            'avpvh-members', __('Mailings', 'avpvh-members'), __('Mailings', 'avpvh-members'),
            AVPVH_Mailing_Lists::current_user_has_access() ? 'read' : 'manage_options',
            self::SLUG, [self::class, 'render']
        );
    }

    /** The old Nieuwsbrief page's address leads to Mailings. */
    public static function redirect_old_page(): void {
        if (($_GET['page'] ?? '') === 'avpvh-newsletter') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect, no state change
            wp_safe_redirect(self::url());
            exit;
        }
    }

    public static function url(array $args = []): string {
        return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
    }

    public static function render(): void {
        if (!AVPVH_Mailing_Lists::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        AVPVH_Mailings::resume_unfinished();
        $view = sanitize_key(wp_unslash($_GET['view'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view selection only
        $template = in_array($view, ['lists', 'list'], true) ? 'mailing-lists.php' : 'mailings.php';
        require AVPVH_PLUGIN_DIR . 'admin/' . $template;
    }

    // ------------------------------------------------------------------
    // Helpers shared by the handlers and templates

    /** @return int[] ids of the lists the current user may send to */
    public static function sendable_list_ids(): array {
        return array_map(static fn(object $l): int => $l->id, AVPVH_Mailing_Lists::lists_for_current_user());
    }

    /** The mailing, if the current user may see it; dies otherwise. */
    public static function require_mailing(int $id): object {
        $mailing = AVPVH_Mailings::get_mailing($id);
        $visible = $mailing && AVPVH_Mailings::visible(
            [$mailing],
            self::sendable_list_ids(),
            AVPVH_Mailing_Lists::current_user_is_manager(),
            get_current_user_id()
        );
        if (!$visible) {
            wp_die(esc_html__('Deze mailing bestaat niet of is niet voor jou.', 'avpvh-members'), '', ['response' => 403]);
        }
        return $mailing;
    }

    /** The list and the current user's rights on it; dies without the right asked for. */
    public static function require_list(int $id, string $right): object {
        $list = AVPVH_Mailing_Lists::get_list($id);
        if (!$list) {
            wp_die(esc_html__('Deze verzendlijst bestaat niet.', 'avpvh-members'), '', ['response' => 404]);
        }
        $list->rights = AVPVH_Mailing_Lists::current_user_rights($list);
        if (empty($list->rights[$right])) {
            wp_die(esc_html__('Geen toegang tot deze verzendlijst.', 'avpvh-members'), '', ['response' => 403]);
        }
        return $list;
    }

    /** Directory groups a list's owners and senders can be chosen from. */
    public static function known_groups(): array {
        return array_values(array_map('strtolower', (array) apply_filters('avpvh_pvh_groups', AVPVH_Directory::PVH_GROUPS)));
    }

    /** The current user's own address for a test mail, '' when unknown. */
    public static function test_address(): string {
        $member = avpvh_get_member_by_wp_user(get_current_user_id());
        $email = $member ? AVPVH_Mailing_Lists::real_email((string) ($member->email ?? '')) : '';
        if ($email === '') {
            $email = AVPVH_Mailing_Lists::real_email((string) wp_get_current_user()->user_email);
        }
        return $email;
    }

    private static function id_from_post(string $key = 'id'): int {
        return absint(wp_unslash($_POST[$key] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller checks the nonce first
    }

    private static function back(array $args): void {
        wp_safe_redirect(self::url($args));
        exit;
    }

    // ------------------------------------------------------------------
    // Mailing handlers

    public static function handle_save(): void {
        check_admin_referer('avpvh_mailing_save');
        if (!AVPVH_Mailing_Lists::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        $id = self::id_from_post();
        if ($id) {
            self::require_mailing($id);
        }
        $data = wp_unslash($_POST);
        $upload = $_FILES['html_file'] ?? []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- name only compared, path checked by is_uploaded_file(), content cleaned by html_from_upload()
        $name = strtolower((string) ($upload['name'] ?? ''));
        if ($name !== '' && !preg_match('/\.html?$/', $name)) {
            self::back(['view' => 'edit', 'id' => $id, 'mailing_error' => 'html']);
        }
        if ($name !== '' && !empty($upload['tmp_name']) && is_uploaded_file((string) $upload['tmp_name'])) {
            $data['body'] = AVPVH_Mailings::html_from_upload((string) file_get_contents((string) $upload['tmp_name'])); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- an uploaded temp file
        }
        $saved = AVPVH_Mailings::save_draft(AVPVH_Mailings::clean_draft($data, self::sendable_list_ids()), $id);
        if (!$saved) {
            self::back(['view' => 'mailing', 'id' => $id, 'mailing_error' => 'state']);
        }
        $next = sanitize_key((string) ($data['next'] ?? ''));
        self::back($next === 'preview'
            ? ['view' => 'mailing', 'id' => $saved, 'mailing_saved' => '1']
            : ['view' => 'edit', 'id' => $saved, 'mailing_saved' => '1']);
    }

    public static function handle_test(): void {
        check_admin_referer('avpvh_mailing_test');
        $mailing = self::require_mailing(self::id_from_post());
        $to = self::test_address();
        $ok = $to !== '' && AVPVH_Mailings::send_one(
            $to,
            (object) (['subject' => '[TEST] ' . $mailing->subject] + (array) $mailing),
            AVPVH_Mailings::render_email($mailing, AVPVH_Mailings::lists_of($mailing))
        );
        self::back(['view' => 'mailing', 'id' => $mailing->id, $ok ? 'test_sent' : 'mailing_error' => $ok ? '1' : 'test']);
    }

    public static function handle_send(): void {
        check_admin_referer('avpvh_mailing_send');
        $mailing = self::require_mailing(self::id_from_post());
        $sendable = self::sendable_list_ids();
        if (!$mailing->list_ids || array_diff($mailing->list_ids, $sendable)) {
            wp_die(esc_html__('Je mag niet naar al deze verzendlijsten versturen.', 'avpvh-members'), '', ['response' => 403]);
        }
        $result = AVPVH_Mailings::queue($mailing->id);
        self::back(is_wp_error($result)
            ? ['view' => 'mailing', 'id' => $mailing->id, 'mailing_error' => $result->get_error_code()]
            : ['view' => 'mailing', 'id' => $mailing->id, 'queued' => $result]);
    }

    public static function handle_delete(): void {
        check_admin_referer('avpvh_mailing_delete');
        $mailing = self::require_mailing(self::id_from_post());
        AVPVH_Mailings::delete_draft($mailing->id);
        self::back(['deleted' => '1']);
    }

    // ------------------------------------------------------------------
    // List handlers

    public static function handle_list_save(): void {
        check_admin_referer('avpvh_mailing_list_save');
        $id = self::id_from_post();
        $manager = AVPVH_Mailing_Lists::current_user_is_manager();
        $list = $id ? self::require_list($id, 'own') : null;
        if (!$list && !$manager) {
            wp_die(esc_html__('Alleen het bestuur maakt verzendlijsten aan.', 'avpvh-members'), '', ['response' => 403]);
        }
        $clean = AVPVH_Mailing_Lists::clean_list_data(wp_unslash($_POST), self::known_groups());
        if (is_wp_error($clean)) {
            self::back(['view' => $list ? 'list' : 'lists', 'id' => $id, 'list_error' => 'name']);
        }
        // Owners may change the description and the senders; who owns the
        // list, its kind and the statuses it allows are the bestuur's.
        if ($list && !$manager) {
            $clean['kind'] = $list->kind;
            $clean['owner_groups'] = $list->owner_groups;
            $clean['statuses'] = $list->statuses;
            $clean['name'] = $list->name;
        }
        $saved = AVPVH_Mailing_Lists::save_list($clean, $id);
        self::back(['view' => 'list', 'id' => $saved, 'list_saved' => '1']);
    }

    public static function handle_list_delete(): void {
        check_admin_referer('avpvh_mailing_list_delete');
        if (!AVPVH_Mailing_Lists::current_user_is_manager()) {
            wp_die(esc_html__('Alleen het bestuur verwijdert verzendlijsten.', 'avpvh-members'), '', ['response' => 403]);
        }
        AVPVH_Mailing_Lists::delete_list(self::id_from_post());
        self::back(['view' => 'lists', 'list_deleted' => '1']);
    }

    public static function handle_list_source(): void {
        check_admin_referer('avpvh_mailing_list_source');
        $list = self::require_list(self::id_from_post(), 'own');
        $type = sanitize_key(wp_unslash($_POST['source_type'] ?? ''));
        $value = sanitize_text_field(wp_unslash($_POST['source_value_' . $type] ?? ($_POST['source_value'] ?? '')));
        $added = AVPVH_Mailing_Lists::add_source($list->id, $type, $value);
        self::back(['view' => 'list', 'id' => $list->id, $added ? 'source_added' : 'list_error' => $added ? '1' : 'source']);
    }

    public static function handle_list_unsource(): void {
        check_admin_referer('avpvh_mailing_list_unsource');
        $list = self::require_list(self::id_from_post(), 'own');
        AVPVH_Mailing_Lists::remove_source($list->id, self::id_from_post('source_id'));
        self::back(['view' => 'list', 'id' => $list->id, 'source_removed' => '1']);
    }

    public static function handle_list_exclude(): void {
        check_admin_referer('avpvh_mailing_list_exclude');
        $list = self::require_list(self::id_from_post(), 'own');
        AVPVH_Mailing_Lists::exclude($list->id, self::id_from_post('member_id'), sanitize_text_field(wp_unslash($_POST['reason'] ?? '')));
        self::back(['view' => 'list', 'id' => $list->id, 'excluded' => '1']);
    }

    public static function handle_list_include(): void {
        check_admin_referer('avpvh_mailing_list_include');
        $list = self::require_list(self::id_from_post(), 'own');
        AVPVH_Mailing_Lists::unexclude($list->id, self::id_from_post('member_id'));
        self::back(['view' => 'list', 'id' => $list->id, 'included' => '1']);
    }
}
