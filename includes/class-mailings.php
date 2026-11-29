<?php
defined('ABSPATH') || exit;

/**
 * Mailings: an e-mail to one or more mailing lists (AVPVH_Mailing_Lists).
 * A mailing starts as a draft (subject, HTML body, lists); sending it fixes
 * its recipients in avm_mailing_recipients and sends one mail per person in
 * batches: the first batch in the request itself, the rest through WP-Cron
 * (and again whenever the Mailings page is opened while one is unfinished).
 * Each recipient row keeps the address used, sent or failed and the error,
 * so the archive shows who received what. No open or click tracking.
 */
class AVPVH_Mailings {

    const BATCH_HOOK = 'avpvh_mailing_batch';
    const BATCH_SIZE = 20;
    const BATCH_DELAY = 30;

    public static function init(): void {
        add_action(self::BATCH_HOOK, [self::class, 'process_batch']);
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'avm_mailings';
    }

    public static function recipients_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'avm_mailing_recipients';
    }

    // ------------------------------------------------------------------
    // Drafts

    public static function get_mailing(int $id): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
        return $row ? self::decode($row) : null;
    }

    /** @return list<object> newest first */
    public static function get_mailings(): array {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::table() . ' ORDER BY COALESCE(sent_at, updated_at) DESC, id DESC') ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
        return array_map([self::class, 'decode'], $rows);
    }

    public static function decode(object $row): object {
        $ids = json_decode((string) ($row->list_ids ?? ''), true);
        $row->list_ids = is_array($ids) ? array_values(array_map('intval', $ids)) : [];
        $row->id = (int) $row->id;
        return $row;
    }

    /**
     * Mailings the current user may see: all for a manager, otherwise those
     * sent to a list they may send to, and their own drafts.
     *
     * @param list<object> $mailings
     * @param int[] $sendable_list_ids
     * @return list<object>
     */
    public static function visible(array $mailings, array $sendable_list_ids, bool $manager, int $user_id): array {
        return array_values(array_filter($mailings, static fn(object $m): bool => $manager
            || (int) $m->created_by === $user_id
            || ($m->list_ids && !array_diff($m->list_ids, $sendable_list_ids))));
    }

    /**
     * Cleans a posted draft. Only lists the user may send to are kept.
     *
     * @param int[] $sendable_list_ids
     * @return array{subject: string, body: string, list_ids: int[]}
     */
    public static function clean_draft(array $data, array $sendable_list_ids): array {
        $list_ids = array_values(array_intersect($sendable_list_ids, array_map('intval', (array) ($data['list_ids'] ?? []))));
        return [
            'subject'  => mb_substr(sanitize_text_field((string) ($data['subject'] ?? '')), 0, 255),
            'body'     => wp_kses_post((string) ($data['body'] ?? '')),
            'list_ids' => $list_ids,
        ];
    }

    /** Creates ($id 0) or updates a draft; returns its id, 0 when it is no longer a draft. */
    public static function save_draft(array $clean, int $id = 0): int {
        global $wpdb;
        $row = [
            'subject'  => $clean['subject'],
            'body'     => $clean['body'],
            'list_ids' => wp_json_encode($clean['list_ids']),
        ];
        if ($id > 0) {
            $mailing = self::get_mailing($id);
            if (!$mailing || $mailing->status !== 'draft') {
                return 0;
            }
            $wpdb->update(self::table(), $row, ['id' => $id]);
            return $id;
        }
        $wpdb->insert(self::table(), $row + ['status' => 'draft', 'created_by' => get_current_user_id() ?: null]);
        return (int) $wpdb->insert_id;
    }

    public static function delete_draft(int $id): bool {
        global $wpdb;
        return (bool) $wpdb->delete(self::table(), ['id' => $id, 'status' => 'draft']);
    }

    /**
     * The body of an uploaded .html file: what is inside <body> (or the whole
     * file), cleaned like a post.
     */
    public static function html_from_upload(string $html): string {
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
            $html = $m[1];
        }
        return trim(wp_kses_post($html));
    }

    // ------------------------------------------------------------------
    // Recipients

    /**
     * Who a mailing reaches: the union of its lists, each person once and
     * one mail per address. Skipped people are reported per list.
     *
     * @param list<object> $lists
     * @return array{recipients: list<object>, skipped: list<array{member: object, reason: string, list: string}>}
     */
    public static function recipients(array $lists): array {
        $recipients = [];
        $skipped = [];
        $ids = [];
        $emails = [];
        foreach ($lists as $list) {
            $resolved = AVPVH_Mailing_Lists::resolve($list);
            foreach ($resolved['recipients'] as $member) {
                $email = strtolower(AVPVH_Mailing_Lists::real_email((string) $member->email));
                if (isset($ids[(int) $member->id]) || isset($emails[$email])) {
                    continue;
                }
                $ids[(int) $member->id] = true;
                $emails[$email] = true;
                $recipients[] = $member;
            }
            foreach ($resolved['skipped'] as $skip) {
                $skipped[] = $skip + ['list' => (string) $list->name];
            }
        }
        return ['recipients' => $recipients, 'skipped' => $skipped];
    }

    /** @return list<object> recipient rows with the member's name, by name */
    public static function get_recipients(int $mailing_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT r.*, m.first_name, m.suffix, m.last_name FROM ' . self::recipients_table() . " r
             LEFT JOIN {$wpdb->prefix}avm_members m ON m.id = r.member_id
             WHERE r.mailing_id = %d ORDER BY m.last_name, m.first_name, r.id", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table names
            $mailing_id
        )) ?: [];
    }

    // ------------------------------------------------------------------
    // The mail

    /**
     * The HTML mail as every recipient gets it: the body in a plain frame,
     * with a footer saying why they get it (and, for a newsletter, how to
     * stop it).
     *
     * @param list<object> $lists
     */
    public static function render_email(object $mailing, array $lists): string {
        $names = implode(', ', array_map(static fn(object $l): string => '“' . $l->name . '”', $lists));
        $footer = sprintf(
            /* translators: %s: names of the mailing lists */
            esc_html__('Je ontvangt deze e-mail van de Archeologische Vereniging Philips van Horne omdat je op de verzendlijst %s staat.', 'avpvh-members'),
            esc_html($names)
        );
        if (array_filter($lists, static fn(object $l): bool => $l->kind === 'newsletter')) {
            $footer .= ' ' . sprintf(
                /* translators: %s: link to the profile page */
                __('Geen nieuwsbrief meer ontvangen? Zet het vinkje uit op %s.', 'avpvh-members'),
                '<a href="' . esc_url(AVPVH_Nav_Auth::profile_url()) . '">' . esc_html__('je profiel', 'avpvh-members') . '</a>'
            );
        }
        return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . esc_html($mailing->subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f4f4;">'
            . '<div style="max-width:640px;margin:0 auto;padding:24px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#222;">'
            . wp_kses_post($mailing->body)
            . '<hr style="border:0;border-top:1px solid #ddd;margin:32px 0 12px;">'
            . '<p style="font-size:12px;color:#666;">' . $footer . '</p>'
            . '</div></body></html>';
    }

    /** @return list<object> the mailing's lists that still exist */
    public static function lists_of(object $mailing): array {
        return array_values(array_filter(array_map([AVPVH_Mailing_Lists::class, 'get_list'], $mailing->list_ids)));
    }

    public static function send_one(string $to, object $mailing, string $html): bool {
        return wp_mail($to, $mailing->subject, $html, ['Content-Type: text/html; charset=UTF-8']);
    }

    // ------------------------------------------------------------------
    // Sending

    /**
     * Fixes the recipients of a draft and starts sending. Returns the number
     * of recipients, or a WP_Error when there is nothing to send.
     */
    public static function queue(int $mailing_id): int|\WP_Error {
        global $wpdb;
        $mailing = self::get_mailing($mailing_id);
        if (!$mailing || $mailing->status !== 'draft') {
            return new \WP_Error('state', __('Deze mailing is al verzonden.', 'avpvh-members'));
        }
        if (trim($mailing->subject) === '' || trim(wp_strip_all_tags($mailing->body)) === '') {
            return new \WP_Error('empty', __('Vul onderwerp en tekst in.', 'avpvh-members'));
        }
        $lists = self::lists_of($mailing);
        $recipients = $lists ? self::recipients($lists)['recipients'] : [];
        if (!$recipients) {
            return new \WP_Error('nobody', __('Deze mailing bereikt niemand: kies een verzendlijst met ontvangers.', 'avpvh-members'));
        }
        // Claim the draft first, so a double click can't queue it twice.
        $claimed = $wpdb->update(
            self::table(),
            ['status' => 'sending', 'sent_by' => get_current_user_id() ?: null, 'sent_at' => current_time('mysql'), 'recipient_count' => count($recipients)],
            ['id' => $mailing_id, 'status' => 'draft']
        );
        if (!$claimed) {
            return new \WP_Error('state', __('Deze mailing is al verzonden.', 'avpvh-members'));
        }
        foreach ($recipients as $member) {
            $wpdb->insert(self::recipients_table(), [
                'mailing_id' => $mailing_id,
                'member_id'  => (int) $member->id,
                'email'      => AVPVH_Mailing_Lists::real_email((string) $member->email),
                'status'     => 'pending',
            ]);
        }
        self::process_batch($mailing_id);
        return count($recipients);
    }

    /**
     * Sends the next batch of a mailing. Each recipient row is claimed
     * (pending -> sending) before its mail goes out, so two runs at once
     * never send the same mail twice.
     */
    public static function process_batch(int $mailing_id): void {
        global $wpdb;
        $mailing = self::get_mailing($mailing_id);
        if (!$mailing || $mailing->status !== 'sending') {
            return;
        }
        $html = self::render_email($mailing, self::lists_of($mailing));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, email FROM ' . self::recipients_table() . " WHERE mailing_id = %d AND status = 'pending' ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
            $mailing_id,
            self::BATCH_SIZE
        )) ?: [];
        foreach ($rows as $row) {
            if (!$wpdb->update(self::recipients_table(), ['status' => 'sending'], ['id' => (int) $row->id, 'status' => 'pending'])) {
                continue;
            }
            $error = '';
            $capture = static function ($wp_error) use (&$error): void {
                $error = $wp_error instanceof \WP_Error ? $wp_error->get_error_message() : 'wp_mail_failed';
            };
            add_action('wp_mail_failed', $capture);
            $ok = self::send_one((string) $row->email, $mailing, $html);
            remove_action('wp_mail_failed', $capture);
            $wpdb->update(self::recipients_table(), [
                'status'  => $ok ? 'sent' : 'failed',
                'error'   => $ok ? '' : mb_substr($error !== '' ? $error : __('Versturen mislukt.', 'avpvh-members'), 0, 255),
                'sent_at' => current_time('mysql'),
            ], ['id' => (int) $row->id]);
        }
        self::finish_or_continue($mailing_id);
    }

    /** Marks the mailing sent when nothing is pending, otherwise schedules the next batch. */
    private static function finish_or_continue(int $mailing_id): void {
        global $wpdb;
        $counts = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) AS n FROM ' . self::recipients_table() . ' WHERE mailing_id = %d GROUP BY status', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
            $mailing_id
        )) ?: [];
        $by_status = [];
        foreach ($counts as $count) {
            $by_status[$count->status] = (int) $count->n;
        }
        $failed = $by_status['failed'] ?? 0;
        if (($by_status['pending'] ?? 0) > 0) {
            $wpdb->update(self::table(), ['failed_count' => $failed], ['id' => $mailing_id]);
            if (!wp_next_scheduled(self::BATCH_HOOK, [$mailing_id])) {
                wp_schedule_single_event(time() + self::BATCH_DELAY, self::BATCH_HOOK, [$mailing_id]);
            }
            return;
        }
        $wpdb->update(self::table(), ['status' => 'sent', 'failed_count' => $failed, 'finished_at' => current_time('mysql')], ['id' => $mailing_id]);
    }

    /** Sends a batch of every unfinished mailing whose cron event went missing. */
    public static function resume_unfinished(): void {
        foreach (self::get_mailings() as $mailing) {
            if ($mailing->status === 'sending' && !wp_next_scheduled(self::BATCH_HOOK, [$mailing->id])) {
                self::process_batch($mailing->id);
            }
        }
    }

    /** @return array{sent: int, failed: int, pending: int} */
    public static function progress(array $recipients): array {
        $progress = ['sent' => 0, 'failed' => 0, 'pending' => 0];
        foreach ($recipients as $row) {
            $key = $row->status === 'sent' || $row->status === 'failed' ? $row->status : 'pending';
            $progress[$key]++;
        }
        return $progress;
    }
}
