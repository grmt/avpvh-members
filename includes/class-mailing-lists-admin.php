<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * The Verzendlijsten handlers of the Mailings page (AVPVH_Mailings_Admin):
 * creating, changing and deleting lists, their sources and exclusions.
 * Each checks the rights itself (AVPVH_Mailing_List_Rights).
 */
class AVPVH_Mailing_Lists_Admin {

    public static function init(): void {
        foreach ([
            'avpvh_mailing_list_save'     => 'handle_list_save',
            'avpvh_mailing_list_delete'   => 'handle_list_delete',
            'avpvh_mailing_list_source'   => 'handle_list_source',
            'avpvh_mailing_list_unsource' => 'handle_list_unsource',
            'avpvh_mailing_list_exclude'  => 'handle_list_exclude',
            'avpvh_mailing_list_include'  => 'handle_list_include',
            'avpvh_mailing_list_export'   => 'handle_list_export',
        ] as $action => $method) {
            add_action('admin_post_' . $action, [self::class, $method]);
        }
    }

    /** The list and the current user's rights on it; dies without the right asked for. */
    public static function require_list(int $id, string $right): object {
        $list = AVPVH_Mailing_Lists::get_list($id);
        if (!$list) {
            wp_die(esc_html__('Deze verzendlijst bestaat niet.', 'avpvh-members'), '', ['response' => 404]);
        }
        $list->rights = AVPVH_Mailing_List_Rights::current_user_rights($list);
        if (empty($list->rights[$right])) {
            wp_die(esc_html__('Geen toegang tot deze verzendlijst.', 'avpvh-members'), '', ['response' => 403]);
        }
        return $list;
    }

    /** Directory groups a list's owners and senders can be chosen from. */
    public static function known_groups(): array {
        return array_values(array_map('strtolower', (array) apply_filters('avpvh_pvh_groups', AVPVH_Directory::PVH_GROUPS)));
    }

    public static function handle_list_save(): void {
        check_admin_referer('avpvh_mailing_list_save');
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        $manager = AVPVH_Mailing_List_Rights::current_user_is_manager();
        $list = $id ? self::require_list($id, 'own') : null;
        if (!$list && !$manager) {
            wp_die(esc_html__('Alleen het bestuur maakt verzendlijsten aan.', 'avpvh-members'), '', ['response' => 403]);
        }
        $clean = AVPVH_Mailing_Lists::clean_list_data(wp_unslash($_POST), self::known_groups(), AVPVH_Mailing_Mail::choosable_sender_addresses((string) ($list->from_email ?? '')));
        if (is_wp_error($clean)) {
            AVPVH_Mailings_Admin::back(['view' => $list ? 'list' : 'lists', 'id' => $id, 'list_error' => $clean->get_error_code()]);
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
        AVPVH_Mailings_Admin::back(['view' => 'list', 'id' => $saved, 'list_saved' => '1']);
    }

    public static function handle_list_delete(): void {
        check_admin_referer('avpvh_mailing_list_delete');
        if (!AVPVH_Mailing_List_Rights::current_user_is_manager()) {
            wp_die(esc_html__('Alleen het bestuur verwijdert verzendlijsten.', 'avpvh-members'), '', ['response' => 403]);
        }
        AVPVH_Mailing_Lists::delete_list(absint(wp_unslash($_POST['id'] ?? 0)));
        AVPVH_Mailings_Admin::back(['view' => 'lists', 'list_deleted' => '1']);
    }

    public static function handle_list_source(): void {
        check_admin_referer('avpvh_mailing_list_source');
        $list = self::require_list(absint(wp_unslash($_POST['id'] ?? 0)), 'own');
        $type = sanitize_key(wp_unslash($_POST['source_type'] ?? ''));
        $value = sanitize_text_field(wp_unslash($_POST['source_value_' . $type] ?? ($_POST['source_value'] ?? '')));
        $added = AVPVH_Mailing_Lists::add_source($list->id, $type, $value);
        AVPVH_Mailings_Admin::back(['view' => 'list', 'id' => $list->id, $added ? 'source_added' : 'list_error' => $added ? '1' : 'source']);
    }

    public static function handle_list_unsource(): void {
        check_admin_referer('avpvh_mailing_list_unsource');
        $list = self::require_list(absint(wp_unslash($_POST['id'] ?? 0)), 'own');
        AVPVH_Mailing_Lists::remove_source($list->id, absint(wp_unslash($_POST['source_id'] ?? 0)));
        AVPVH_Mailings_Admin::back(['view' => 'list', 'id' => $list->id, 'source_removed' => '1']);
    }

    public static function handle_list_exclude(): void {
        check_admin_referer('avpvh_mailing_list_exclude');
        $list = self::require_list(absint(wp_unslash($_POST['id'] ?? 0)), 'own');
        AVPVH_Mailing_Lists::exclude($list->id, absint(wp_unslash($_POST['member_id'] ?? 0)), sanitize_text_field(wp_unslash($_POST['reason'] ?? '')));
        AVPVH_Mailings_Admin::back(['view' => 'list', 'id' => $list->id, 'excluded' => '1']);
    }

    /**
     * The newsletter list's recipients as a CSV for Mailchimp, for its
     * owners. Only newsletter lists: their addresses are the newsletter
     * picks of people who asked for it.
     */
    public static function handle_list_export(): void {
        check_admin_referer('avpvh_mailing_list_export');
        $list = self::require_list(absint(wp_unslash($_POST['id'] ?? 0)), 'own');
        if ($list->kind !== 'newsletter') {
            wp_die(esc_html__('Alleen een nieuwsbrieflijst kan voor Mailchimp worden geëxporteerd.', 'avpvh-members'), '', ['response' => 400]);
        }
        $export = self::export($list);
        self::send_download($export['filename'], $export['body']); // @codeCoverageIgnore
    }

    /** @return array{filename: string, body: string} the Mailchimp CSV of $list */
    public static function export(object $list): array {
        return [
            'filename' => sanitize_file_name('mailchimp-' . $list->name . '-' . current_time('Y-m-d') . '.csv'),
            'body'     => AVPVH_Mailing_Lists::mailchimp_csv(AVPVH_Mailing_Lists::resolve($list)['recipients']),
        ];
    }

    /** @codeCoverageIgnore Sends a CSV download and ends the request. */
    private static function send_download(string $filename, string $body): never {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($body));
        /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes -- a text/csv attachment, never rendered as HTML; mailchimp_csv() guards formula cells */
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file download, not HTML
        echo $body;
        exit;
    }

    public static function handle_list_include(): void {
        check_admin_referer('avpvh_mailing_list_include');
        $list = self::require_list(absint(wp_unslash($_POST['id'] ?? 0)), 'own');
        AVPVH_Mailing_Lists::unexclude($list->id, absint(wp_unslash($_POST['member_id'] ?? 0)));
        AVPVH_Mailings_Admin::back(['view' => 'list', 'id' => $list->id, 'included' => '1']);
    }
}
