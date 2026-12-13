<?php
if (!defined('ABSPATH')) {
    exit; // @codeCoverageIgnore
}

/**
 * Files sent from AV-PvH File List to a directory group or a mailing list
 * (its filters avpvh_flst_send_targets and avpvh_flst_send_to_target).
 * Each goes out as a mailing (AVPVH_Mailings): one e-mail per person, in
 * batches, kept in the Mailings archive.
 *
 * Who may send to what:
 *  - a group: its own members (a bestuur member mails the bestuur). The
 *    membership groups (leden, ex-leden, ere-leden) are left out: a whole
 *    membership is reached through a mailing list, which has sender rights.
 *  - a mailing list: whoever may send to it (AVPVH_Mailing_List_Rights).
 */
class AVPVH_Filelist_Send {

    /** Groups too broad to mail just by belonging to them. */
    const MEMBERSHIP_GROUPS = ['leden', 'ex-leden', 'ere-leden'];

    public static function init(): void {
        add_filter('avpvh_flst_send_targets', [self::class, 'targets'], 10, 2);
        add_filter('avpvh_flst_send_to_target', [self::class, 'send'], 10, 3);
    }

    /**
     * The groups and mailing lists the current user may send files to.
     *
     * @param array<int, array{id: string, label: string, kind: string}> $targets
     * @return array<int, array{id: string, label: string, kind: string}>
     */
    public static function targets(array $targets, int $user_id): array {
        if ($user_id <= 0 || $user_id !== get_current_user_id()) {
            return $targets; // The rights below are the current user's
        }
        foreach (self::groups($user_id) as $group) {
            $targets[] = ['id' => 'group:' . $group, 'label' => self::group_label($group), 'kind' => 'group'];
        }
        foreach (AVPVH_Mailing_List_Rights::lists_for_current_user() as $list) {
            $targets[] = ['id' => 'list:' . (int) $list->id, 'label' => (string) $list->name, 'kind' => 'list'];
        }
        return $targets;
    }

    /**
     * Sends the files as a mailing. File List has already checked that the
     * target was offered to this user; it is checked again here.
     *
     * @param mixed $result null, or what another plugin returned
     * @param array{subject: string, message: string, links: list<array{name: string, url: string}>, list_id: int, user_id: int} $mail
     * @return mixed number of recipients, or a WP_Error
     */
    public static function send($result, string $target, array $mail) {
        if ($result !== null) {
            return $result;
        }
        $user_id = get_current_user_id();
        $offered = array_column(self::targets([], $user_id), 'id');
        if ($user_id <= 0 || (int) ($mail['user_id'] ?? 0) !== $user_id || !in_array($target, $offered, true)) {
            return new \WP_Error('not_allowed', __('Je kunt niet naar deze groep of verzendlijst versturen.', 'avpvh-members'));
        }

        $user = wp_get_current_user();
        $draft = [
            'subject'  => mb_substr(sanitize_text_field((string) ($mail['subject'] ?? '')), 0, 255),
            'body'     => self::body((string) ($mail['message'] ?? ''), (array) ($mail['links'] ?? []), (string) ($user->display_name ?? '')),
            'list_ids' => [],
        ];
        if (str_starts_with($target, 'list:')) {
            $draft['list_ids'] = [(int) substr($target, 5)];
        } else {
            $draft['group_names'] = [substr($target, 6)];
            $draft['reply_to'] = (string) ($user->user_email ?? '');
        }

        $id = AVPVH_Mailings::save_draft($draft);
        $queued = $id > 0 ? AVPVH_Mailing_Sender::queue($id) : new \WP_Error('state', __('Versturen mislukt.', 'avpvh-members'));
        if (is_wp_error($queued) && $id > 0) {
            AVPVH_Mailings::delete_draft($id); // Nothing went out: no empty draft left behind
        }
        return $queued;
    }

    /** @return string[] the user's own groups that may be mailed, sorted */
    public static function groups(int $user_id): array {
        $groups = array_map('strtolower', AVPVH_Roles::user_filelist_groups([], $user_id));
        $groups = array_diff(array_intersect($groups, AVPVH_Directory::PVH_GROUPS), self::MEMBERSHIP_GROUPS);
        sort($groups);
        return array_values(array_unique($groups));
    }

    public static function group_label(string $group): string {
        return ucfirst(str_replace('-', ' ', $group));
    }

    /**
     * The mailing's HTML: the message, the file links and who sent them.
     *
     * @param list<array{name: string, url: string}> $links
     */
    public static function body(string $message, array $links, string $sender): string {
        $html = '';
        $message = trim($message);
        if ($message !== '') {
            $html .= '<p>' . nl2br(esc_html($message)) . '</p>';
        }
        $items = '';
        foreach ($links as $link) {
            $url = (string) ($link['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $items .= '<li><a href="' . esc_url($url) . '">' . esc_html((string) ($link['name'] ?? $url)) . '</a></li>';
        }
        if ($items !== '') {
            $html .= '<p>' . esc_html__('Bestanden:', 'avpvh-members') . '</p><ul>' . $items . '</ul>';
        }
        if ($sender !== '') {
            $html .= '<p style="font-size:13px;color:#666;">' . esc_html(sprintf(
                /* translators: %s: name of the sender */
                __('Verstuurd door %s via de bestandenlijst op de website.', 'avpvh-members'),
                $sender
            )) . '</p>';
        }
        return $html;
    }
}
