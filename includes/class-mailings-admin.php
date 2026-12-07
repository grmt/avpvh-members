<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * The Mailings admin page (AV-PvH Leden → Mailings): drafts, preview, test,
 * sending and the archive, plus the Verzendlijsten tab. Every handler checks
 * the rights itself (AVPVH_Mailing_List_Rights::rights()), not just the menu.
 * Templates: admin/mailings.php and admin/mailing-lists.php.
 */
class AVPVH_Mailings_Admin {

    const SLUG = 'avpvh-mailings';

    public static function init(): void {
        add_action('admin_menu', [self::class, 'register_menu'], 20);
        AVPVH_Mailing_Lists_Admin::init();
        foreach ([
            'avpvh_mailing_save'          => 'handle_save',
            'avpvh_mailing_test'          => 'handle_test',
            'avpvh_mailing_send'          => 'handle_send',
            'avpvh_mailing_delete'        => 'handle_delete',
        ] as $action => $method) {
            add_action('admin_post_' . $action, [self::class, $method]);
        }
    }

    public static function register_menu(): void {
        // The old Nieuwsbrief page's address leads to Mailings.
        $old = add_submenu_page(null, __('Mailings', 'avpvh-members'), '', 'read', 'avpvh-newsletter', '__return_null');
        if ($old) {
            add_action('load-' . $old, [self::class, 'redirect_old_page']);
        }
        add_submenu_page(
            'avpvh-members', __('Mailings', 'avpvh-members'), __('Mailings', 'avpvh-members'),
            AVPVH_Mailing_List_Rights::current_user_has_access() ? 'read' : 'manage_options',
            self::SLUG, [self::class, 'render']
        );
    }

    /** The old Nieuwsbrief page's address leads to Mailings. */
    public static function redirect_old_page(): void {
        wp_safe_redirect(self::url());
        // The tests' redirect stub throws before exit.
        exit; // @codeCoverageIgnore
    }

    public static function url(array $args = []): string {
        return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
    }

    public static function render(): void {
        if (!AVPVH_Mailing_List_Rights::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        AVPVH_Mailing_Sender::resume_unfinished();
        $view = sanitize_key(wp_unslash($_GET['view'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view selection only
        $template = in_array($view, ['lists', 'list'], true) ? 'mailing-lists.php' : 'mailings.php';
        require AVPVH_PLUGIN_DIR . 'admin/' . $template; // NOSONAR -- a template, rendered once per request (and several times in the tests)
    }

    // ------------------------------------------------------------------
    // Helpers shared by the handlers and templates

    /** @return int[] ids of the lists the current user may send to */
    public static function sendable_list_ids(): array {
        return array_map(static fn(object $l): int => $l->id, AVPVH_Mailing_List_Rights::lists_for_current_user());
    }

    /** The mailing, if the current user may see it; dies otherwise. */
    public static function require_mailing(int $id): object {
        $mailing = AVPVH_Mailings::get_mailing($id);
        $visible = $mailing && AVPVH_Mailings::visible(
            [$mailing],
            self::sendable_list_ids(),
            AVPVH_Mailing_List_Rights::current_user_is_manager(),
            get_current_user_id()
        );
        if (!$visible) {
            wp_die(esc_html__('Deze mailing bestaat niet of is niet voor jou.', 'avpvh-members'), '', ['response' => 403]);
        }
        return $mailing;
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


    public static function back(array $args): void {
        wp_safe_redirect(self::url($args));
        // The tests' redirect stub throws before exit.
        exit; // @codeCoverageIgnore
    }

    // ------------------------------------------------------------------
    // Mailing handlers

    public static function handle_save(): void {
        check_admin_referer('avpvh_mailing_save');
        if (!AVPVH_Mailing_List_Rights::current_user_has_access()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        $existing = $id ? self::require_mailing($id) : null;
        $data = wp_unslash($_POST);
        $upload = $_FILES['html_file'] ?? []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- name only compared, path checked by is_uploaded_file(), content cleaned by html_from_upload()
        $name = strtolower((string) ($upload['name'] ?? ''));
        if ($name !== '' && !preg_match('/\.html?$/', $name)) {
            self::back(['view' => 'edit', 'id' => $id, 'mailing_error' => 'html']);
        }
        if ($name !== '' && !empty($upload['tmp_name']) && is_uploaded_file((string) $upload['tmp_name'])) {
            // is_uploaded_file() is only true for a real HTTP upload.
            // @codeCoverageIgnoreStart
            $data['body'] = AVPVH_Mailings::html_from_upload((string) file_get_contents((string) $upload['tmp_name'])); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- an uploaded temp file
            // @codeCoverageIgnoreEnd
        }
        $saved = AVPVH_Mailings::save_draft(AVPVH_Mailings::clean_draft($data, self::sendable_list_ids(), (string) ($existing->from_email ?? '')), $id);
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
        $mailing = self::require_mailing(absint(wp_unslash($_POST['id'] ?? 0)));
        $to = self::test_address();
        $lists = AVPVH_Mailings::lists_of($mailing);
        $ok = $to !== '' && AVPVH_Mailing_Mail::send(
            $to,
            (object) (['subject' => '[TEST] ' . $mailing->subject] + (array) $mailing),
            AVPVH_Mailing_Mail::render($mailing, $lists),
            $lists
        );
        self::back(['view' => 'mailing', 'id' => $mailing->id, $ok ? 'test_sent' : 'mailing_error' => $ok ? '1' : 'test']);
    }

    public static function handle_send(): void {
        check_admin_referer('avpvh_mailing_send');
        $mailing = self::require_mailing(absint(wp_unslash($_POST['id'] ?? 0)));
        $sendable = self::sendable_list_ids();
        if (!$mailing->list_ids || array_diff($mailing->list_ids, $sendable)) {
            wp_die(esc_html__('Je mag niet naar al deze verzendlijsten versturen.', 'avpvh-members'), '', ['response' => 403]);
        }
        $result = AVPVH_Mailing_Sender::queue($mailing->id);
        self::back(is_wp_error($result)
            ? ['view' => 'mailing', 'id' => $mailing->id, 'mailing_error' => $result->get_error_code()]
            : ['view' => 'mailing', 'id' => $mailing->id, 'queued' => $result]);
    }

    public static function handle_delete(): void {
        check_admin_referer('avpvh_mailing_delete');
        $mailing = self::require_mailing(absint(wp_unslash($_POST['id'] ?? 0)));
        AVPVH_Mailings::delete_draft($mailing->id);
        self::back(['deleted' => '1']);
    }

}
