<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * The sources of a mailing list (AVPVH_Mailing_Lists): who a directory
 * group, kenmerk, status, activity, book-order choice or picked person
 * stands for, and how a source is shown.
 */
class AVPVH_Mailing_List_Sources {

    /** @return int[] member ids a source names, in a stable order */
    public static function member_ids(object $source): array {
        $value = (string) $source->source_value;
        return match ($source->source_type) {
            'group'      => self::group_member_ids($value),
            'flag'       => self::flag_member_ids($value),
            'status'     => self::status_member_ids($value),
            'activity'   => self::activity_member_ids((int) $value),
            'book_order' => self::book_order_member_ids($value),
            'member'     => [(int) $value],
            default      => [],
        };
    }

    /**
     * Members of a directory group. 'bestuur' includes the officers, whose
     * board membership is implied by their own group.
     *
     * @return int[]
     */
    public static function group_member_ids(string $group): array {
        global $wpdb;
        $wanted = $group === 'bestuur' ? array_merge(['bestuur'], AVPVH_Roles::OFFICER_ROLES) : [$group];
        $uids = [];
        foreach (AVPVH_Directory::cached_all_group_memberships() as $uid => $groups) {
            if (array_intersect($wanted, array_map('strtolower', (array) $groups))) {
                $uids[] = strtolower((string) $uid);
            }
        }
        if (!$uids) {
            return [];
        }
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avm_members WHERE LOWER(lldap_user_id) IN (" . implode(',', array_fill(0, count($uids), '%s')) . ') ORDER BY last_name, first_name',
            $uids
        )) ?: []);
    }

    /** @return int[] */
    public static function flag_member_ids(string $slug): array {
        foreach (AVPVH_DB::get_all_flags() as $flag) {
            if ($flag->slug === $slug) {
                return array_map(static fn($m): int => (int) $m->id, AVPVH_DB::get_members(['flag_id' => (int) $flag->id]));
            }
        }
        return [];
    }

    /** @return int[] */
    public static function status_member_ids(string $status): array {
        if (!in_array($status, AVPVH_Mailing_Lists::STATUSES, true)) {
            return [];
        }
        return array_map(static fn($m): int => (int) $m->id, AVPVH_DB::get_members(['status' => $status]));
    }

    /** @return int[] */
    public static function activity_member_ids(int $activity_id): array {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.member_id FROM {$wpdb->prefix}avm_activity_participation p
             JOIN {$wpdb->prefix}avm_members m ON m.id = p.member_id
             WHERE p.activity_id = %d ORDER BY m.last_name, m.first_name",
            $activity_id
        )) ?: []);
    }

    /** Whether avpvh-bookkeeping's order table is there (it is optional). */
    public static function book_orders_available(): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'avb_orders';
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    /** @return int[] members whose book order has the choice ticked */
    public static function book_order_member_ids(string $choice): array {
        global $wpdb;
        if (!in_array($choice, AVPVH_Mailing_Lists::BOOK_CHOICES, true) || !self::book_orders_available()) {
            return [];
        }
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT member_id FROM {$wpdb->prefix}avb_orders WHERE %i = 1 AND member_id IS NOT NULL ORDER BY member_id",
            $choice
        )) ?: []);
    }

    /**
     * The address each buyer typed into the order form, for people whose
     * member record has none: an order is linked to an existing person,
     * whose record may only hold a placeholder. The newest order wins.
     *
     * @return array<int, string> member id => e-mail address
     */
    public static function book_order_emails(string $choice): array {
        global $wpdb;
        if (!in_array($choice, AVPVH_Mailing_Lists::BOOK_CHOICES, true) || !self::book_orders_available()) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT member_id, email FROM {$wpdb->prefix}avb_orders WHERE %i = 1 AND member_id IS NOT NULL ORDER BY id",
            $choice
        )) ?: [];
        $emails = [];
        foreach ($rows as $row) {
            $email = AVPVH_Mailing_Lists::real_email((string) $row->email);
            if ($email !== '') {
                $emails[(int) $row->member_id] = $email;
            }
        }
        return $emails;
    }

    /** @return array<string, string> */
    public static function book_choice_labels(): array {
        return [
            'attend_presentation' => __('Boekbestelling: aanwezig bij de boekpresentatie', 'avpvh-members'),
            'keep_updated'        => __('Boekbestelling: op de hoogte houden', 'avpvh-members'),
        ];
    }

    public static function label(object $source): string {
        $value = (string) $source->source_value;
        /* translators: 1: kind of source, 2: which one */
        $label = static fn(string $kind, string $what): string => sprintf(__('%1$s: %2$s', 'avpvh-members'), $kind, $what);
        return match ($source->source_type) {
            'group'      => $label(__('Groep', 'avpvh-members'), $value),
            'flag'       => $label(__('Kenmerk', 'avpvh-members'), $value),
            'status'     => $label(__('Status', 'avpvh-members'), AVPVH_Roles::STATUS_LABELS[$value] ?? $value),
            'activity'   => $label(__('Activiteit', 'avpvh-members'), self::activity_name((int) $value)),
            'book_order' => self::book_choice_labels()[$value] ?? $value,
            'member'     => $label(__('Persoon', 'avpvh-members'), self::person_name((int) $value)),
            default      => $value,
        };
    }

    private static function activity_name(int $id): string {
        $activity = AVPVH_DB::get_activity($id);
        return $activity ? trim($activity->name . ' ' . substr((string) $activity->start_date, 0, 4)) : '#' . $id;
    }

    private static function person_name(int $id): string {
        $member = AVPVH_DB::get_member($id);
        return $member ? avpvh_format_name($member) : '#' . $id;
    }
}
