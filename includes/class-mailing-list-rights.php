<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore -- only runs when the file is opened directly

/**
 * Who may do what with a mailing list: whoever has the Paginarechten page
 * 'mailing_lists' (default the bestuur) manages every list; per list,
 * owner groups change it and sender groups send to it and see who is on it.
 */
class AVPVH_Mailing_List_Rights {

    /**
     * What a user may do with a list: own (change it) and send (send to it,
     * see who is on it). Managers may do both on every list; an owner may
     * also send.
     *
     * @param string[] $user_groups
     * @return array{own: bool, send: bool}
     */
    public static function rights(object $list, array $user_groups, bool $manager): array {
        $own = $manager || (bool) array_intersect($list->owner_groups, $user_groups);
        return ['own' => $own, 'send' => $own || (bool) array_intersect($list->sender_groups, $user_groups)];
    }

    public static function current_user_is_manager(): bool {
        return AVPVH_Roles::current_user_can_access_page(AVPVH_Mailing_Lists::PAGE);
    }

    /** The current user's effective groups (directory groups, delegations, implied bestuur). */
    public static function current_user_groups(): array {
        return is_user_logged_in() ? AVPVH_Roles::user_filelist_groups([], get_current_user_id()) : [];
    }

    /** @return array{own: bool, send: bool} */
    public static function current_user_rights(object $list): array {
        return self::rights($list, self::current_user_groups(), self::current_user_is_manager());
    }

    /** @return list<object> lists the current user may send to or own, each with ->rights */
    public static function lists_for_current_user(): array {
        $groups = self::current_user_groups();
        $manager = self::current_user_is_manager();
        $lists = [];
        foreach (AVPVH_Mailing_Lists::get_lists() as $list) {
            $list->rights = self::rights($list, $groups, $manager);
            if ($list->rights['send']) {
                $lists[] = $list;
            }
        }
        return $lists;
    }

    /** Whether the Mailings page is for the current user at all. */
    public static function current_user_has_access(): bool {
        return self::current_user_is_manager() || (bool) self::lists_for_current_user();
    }
}
