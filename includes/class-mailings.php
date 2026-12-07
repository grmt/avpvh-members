<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Mailings: an e-mail to one or more mailing lists (AVPVH_Mailing_Lists).
 * A mailing starts as a draft (subject, HTML body, lists); sending it
 * (AVPVH_Mailing_Sender) fixes its recipients in avm_mailing_recipients.
 * Each recipient row keeps the address used, sent or failed and the error,
 * so the archive shows who received what. No open or click tracking.
 */
class AVPVH_Mailings {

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
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avm_mailings WHERE id = %d", $id));
        return $row ? self::decode($row) : null;
    }

    /** @return list<object> newest first */
    public static function get_mailings(): array {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}avm_mailings ORDER BY COALESCE(sent_at, updated_at) DESC, id DESC") ?: [];
        return array_map([self::class, 'decode'], $rows);
    }

    public static function decode(object $row): object {
        $ids = json_decode((string) ($row->list_ids ?? ''), true);
        $row->list_ids = is_array($ids) ? array_values(array_map('intval', $ids)) : [];
        $groups = json_decode((string) ($row->group_names ?? ''), true);
        $row->group_names = is_array($groups) ? array_values(array_filter(array_map('strval', $groups))) : [];
        $row->from_name = (string) ($row->from_name ?? '');
        $row->from_email = (string) ($row->from_email ?? '');
        $row->reply_to = (string) ($row->reply_to ?? '');
        $row->cc_info = (int) ($row->cc_info ?? 0);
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
     * Cleans a posted draft. Only lists the user may send to are kept, and
     * only a sending address the user may choose (an admin-only one only for
     * an administrator, or when $keep_from_email already holds it).
     *
     * @param int[] $sendable_list_ids
     * @return array{subject: string, body: string, list_ids: int[], from_name: string, from_email: string, reply_to: string, cc_info: int}
     */
    public static function clean_draft(array $data, array $sendable_list_ids, string $keep_from_email = ''): array {
        $list_ids = array_values(array_intersect($sendable_list_ids, array_map('intval', (array) ($data['list_ids'] ?? []))));
        $from_name = str_replace(["\r", "\n", '<', '>', '"'], '', sanitize_text_field((string) ($data['from_name'] ?? '')));
        $from_email_raw = strtolower(trim((string) ($data['from_email'] ?? '')));
        $from_email = ($from_email_raw !== '' && in_array($from_email_raw, AVPVH_Mailing_Mail::choosable_sender_addresses($keep_from_email), true)) ? $from_email_raw : '';
        $reply_raw = trim((string) ($data['reply_to'] ?? ''));
        $reply_to = $reply_raw === AVPVH_Mailing_Lists::NOREPLY ? AVPVH_Mailing_Lists::NOREPLY : AVPVH_Mailing_Lists::real_email($reply_raw);
        return [
            'subject'    => mb_substr(sanitize_text_field((string) ($data['subject'] ?? '')), 0, 255),
            'body'       => wp_kses_post((string) ($data['body'] ?? '')),
            'list_ids'   => $list_ids,
            'from_name'  => mb_substr($from_name, 0, 255),
            'from_email' => $from_email,
            'reply_to'   => $reply_to,
            'cc_info'    => !empty($data['cc_info']) ? 1 : 0,
        ];
    }

    /**
     * Creates ($id 0) or updates a draft; returns its id, 0 when it is no
     * longer a draft. Besides lists, a mailing can go to directory groups
     * (group_names, with a reply_to address): AVPVH_Filelist_Send uses
     * that for files sent to a group.
     */
    public static function save_draft(array $clean, int $id = 0): int {
        global $wpdb;
        $row = [
            'subject'  => $clean['subject'],
            'body'     => $clean['body'],
            'list_ids' => wp_json_encode($clean['list_ids']),
        ];
        if (array_key_exists('from_name', $clean)) {
            $row['from_name'] = (string) $clean['from_name'];
        }
        if (array_key_exists('from_email', $clean)) {
            $row['from_email'] = (string) $clean['from_email'];
        }
        if (array_key_exists('reply_to', $clean)) {
            $raw_reply = trim((string) $clean['reply_to']);
            $row['reply_to'] = $raw_reply === AVPVH_Mailing_Lists::NOREPLY ? AVPVH_Mailing_Lists::NOREPLY : AVPVH_Mailing_Lists::real_email($raw_reply);
        }
        if (array_key_exists('cc_info', $clean)) {
            $row['cc_info'] = !empty($clean['cc_info']) ? 1 : 0;
        }
        if (isset($clean['group_names'])) {
            $row['group_names'] = wp_json_encode(array_values(array_map('strval', $clean['group_names'])));
        }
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
            "SELECT r.*, m.first_name, m.suffix, m.last_name FROM {$wpdb->prefix}avm_mailing_recipients r
             LEFT JOIN {$wpdb->prefix}avm_members m ON m.id = r.member_id
             WHERE r.mailing_id = %d ORDER BY m.last_name, m.first_name, r.id",
            $mailing_id
        )) ?: [];
    }

    /**
     * The mailing's lists that still exist, then one stand-in list per
     * directory group it goes to (AVPVH_Mailing_Lists::group_list()).
     *
     * @return list<object>
     */
    public static function lists_of(object $mailing): array {
        $lists = array_values(array_filter(array_map([AVPVH_Mailing_Lists::class, 'get_list'], $mailing->list_ids)));
        foreach ((array) ($mailing->group_names ?? []) as $group) {
            $lists[] = AVPVH_Mailing_Lists::group_list((string) $group, (string) ($mailing->reply_to ?? ''));
        }
        return $lists;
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
