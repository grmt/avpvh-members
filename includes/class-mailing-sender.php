<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore -- only runs when the file is opened directly

/**
 * Sending a mailing (AVPVH_Mailings): fixing its recipients, then one mail
 * per person in batches. The first batch goes in the request itself, the
 * rest through WP-Cron, and again whenever the Mailings page is opened while
 * one is unfinished. Each recipient row is claimed (pending -> sending)
 * before its mail goes out, so two runs at once never send a mail twice.
 */
class AVPVH_Mailing_Sender {

    const BATCH_HOOK = 'avpvh_mailing_batch';
    const BATCH_SIZE = 20;
    const BATCH_DELAY = 30;

    public static function init(): void {
        add_action(self::BATCH_HOOK, [self::class, 'process_batch']);
    }

    /**
     * Fixes the recipients of a draft and starts sending. Returns the number
     * of recipients, or a WP_Error when there is nothing to send.
     */
    public static function queue(int $mailing_id): int|\WP_Error {
        global $wpdb;
        $mailing = AVPVH_Mailings::get_mailing($mailing_id);
        $recipients = $mailing ? self::recipients_to_queue($mailing) : self::refusal('state');
        // Claim the draft first, so a double click can't queue it twice.
        if (!is_wp_error($recipients) && !$wpdb->update(
            AVPVH_Mailings::table(),
            ['status' => 'sending', 'sent_by' => get_current_user_id() ?: null, 'sent_at' => current_time('mysql'), 'recipient_count' => count($recipients)],
            ['id' => $mailing_id, 'status' => 'draft']
        )) {
            $recipients = self::refusal('state');
        }
        if (is_wp_error($recipients)) {
            return $recipients;
        }
        foreach ($recipients as $member) {
            $wpdb->insert(AVPVH_Mailings::recipients_table(), [
                'mailing_id' => $mailing_id,
                'member_id'  => (int) $member->id,
                'email'      => AVPVH_Mailing_Lists::real_email((string) $member->email),
                'status'     => 'pending',
            ]);
        }
        self::send_copies($mailing, count($recipients));
        self::process_batch($mailing_id);
        return count($recipients);
    }

    /**
     * One copy of the mailing to each list's group, so the group's mailbox
     * shows what went out. The addresses that took one are kept on the mailing.
     */
    private static function send_copies(object $mailing, int $count): void {
        global $wpdb;
        $lists = AVPVH_Mailings::lists_of($mailing);
        $user = wp_get_current_user();
        $sender = $user && !empty($user->display_name) ? (string) $user->display_name : __('onbekend', 'avpvh-members');
        $html = AVPVH_Mailing_Mail::render_copy($mailing, $lists, $count, $sender);
        $copy = clone $mailing;
        $copy->subject = '[Kopie] ' . $mailing->subject;
        $sent = [];
        foreach (AVPVH_Mailing_Mail::copy_addresses($lists) as $address) {
            if (AVPVH_Mailing_Mail::send($address, $copy, $html, $lists)) {
                $sent[] = $address;
            }
        }
        $wpdb->update(AVPVH_Mailings::table(), ['copies' => mb_substr(implode(', ', $sent), 0, 255)], ['id' => (int) $mailing->id]);
    }

    /** @return list<object>|\WP_Error who a draft would reach, or why it can't be sent */
    private static function recipients_to_queue(object $mailing): array|\WP_Error {
        $lists = $mailing->status === 'draft' ? AVPVH_Mailings::lists_of($mailing) : [];
        $recipients = $lists ? AVPVH_Mailings::recipients($lists)['recipients'] : [];
        $code = match (true) {
            $mailing->status !== 'draft' => 'state',
            trim($mailing->subject) === '' || trim(wp_strip_all_tags($mailing->body)) === '' => 'empty',
            !$recipients => 'nobody',
            default => '',
        };
        return $code === '' ? $recipients : self::refusal($code);
    }

    private static function refusal(string $code): \WP_Error {
        $messages = [
            'state'  => __('Deze mailing is al verzonden.', 'avpvh-members'),
            'empty'  => __('Vul onderwerp en tekst in.', 'avpvh-members'),
            'nobody' => __('Deze mailing bereikt niemand: kies een verzendlijst met ontvangers.', 'avpvh-members'),
        ];
        return new \WP_Error($code, $messages[$code]);
    }

    /** Sends the next batch of a mailing that is being sent. */
    public static function process_batch(int $mailing_id): void {
        global $wpdb;
        $mailing = AVPVH_Mailings::get_mailing($mailing_id);
        if (!$mailing || $mailing->status !== 'sending') {
            return;
        }
        $lists = AVPVH_Mailings::lists_of($mailing);
        $html = AVPVH_Mailing_Mail::render($mailing, $lists);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, email FROM {$wpdb->prefix}avm_mailing_recipients WHERE mailing_id = %d AND status = 'pending' ORDER BY id LIMIT %d",
            $mailing_id,
            self::BATCH_SIZE
        )) ?: [];
        foreach ($rows as $row) {
            self::send_row($row, $mailing, $html, $lists);
        }
        self::finish_or_continue($mailing_id);
    }

    /** Claims one recipient row, sends its mail and records the outcome. */
    /** @param list<object> $lists */
    private static function send_row(object $row, object $mailing, string $html, array $lists): void {
        global $wpdb;
        $table = AVPVH_Mailings::recipients_table();
        if (!$wpdb->update($table, ['status' => 'sending'], ['id' => (int) $row->id, 'status' => 'pending'])) {
            return;
        }
        $error = __('Versturen mislukt.', 'avpvh-members');
        $capture = static function ($wp_error) use (&$error): void {
            if ($wp_error instanceof \WP_Error && $wp_error->get_error_message() !== '') {
                $error = $wp_error->get_error_message();
            }
        };
        add_action('wp_mail_failed', $capture);
        $ok = AVPVH_Mailing_Mail::send((string) $row->email, $mailing, $html, $lists);
        remove_action('wp_mail_failed', $capture);
        $wpdb->update($table, [
            'status'  => $ok ? 'sent' : 'failed',
            'error'   => $ok ? '' : mb_substr($error, 0, 255),
            'sent_at' => current_time('mysql'),
        ], ['id' => (int) $row->id]);
    }

    /** Marks the mailing sent when nothing is pending, otherwise schedules the next batch. */
    private static function finish_or_continue(int $mailing_id): void {
        global $wpdb;
        $counts = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}avm_mailing_recipients WHERE mailing_id = %d GROUP BY status",
            $mailing_id
        )) ?: [];
        $by_status = [];
        foreach ($counts as $count) {
            $by_status[$count->status] = (int) $count->n;
        }
        $failed = $by_status['failed'] ?? 0;
        if (($by_status['pending'] ?? 0) > 0) {
            $wpdb->update(AVPVH_Mailings::table(), ['failed_count' => $failed], ['id' => $mailing_id]);
            if (!wp_next_scheduled(self::BATCH_HOOK, [$mailing_id])) {
                wp_schedule_single_event(time() + self::BATCH_DELAY, self::BATCH_HOOK, [$mailing_id]);
            }
            return;
        }
        $wpdb->update(AVPVH_Mailings::table(), ['status' => 'sent', 'failed_count' => $failed, 'finished_at' => current_time('mysql')], ['id' => $mailing_id]);
    }

    /** Sends a batch of every unfinished mailing whose cron event went missing. */
    public static function resume_unfinished(): void {
        foreach (AVPVH_Mailings::get_mailings() as $mailing) {
            if ($mailing->status === 'sending' && !wp_next_scheduled(self::BATCH_HOOK, [$mailing->id])) {
                self::process_batch($mailing->id);
            }
        }
    }
}
