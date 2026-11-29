<?php
defined('ABSPATH') || exit;

/**
 * Mailing lists (Verzendlijsten): a named selection of people from the
 * member administration. Nobody is typed in: a list is the union of its
 * sources (a directory group, a kenmerk, a status, an activity's
 * participants, a book-order choice, or one picked person), narrowed by the
 * statuses it allows, minus the people its owners excluded.
 *
 * Rights: whoever has the Paginarechten page 'mailing_lists' (default the
 * bestuur) manages every list. Per list, owner groups may change it and
 * sender groups may send to it and see who is on it.
 *
 * A newsletter list (kind 'newsletter') only reaches people who ticked the
 * newsletter box on their profile (kenmerk 'nieuwsbrief'), whatever its
 * sources say.
 */
class AVPVH_Mailing_Lists {

    const KINDS = ['newsletter', 'practical'];
    const SOURCE_TYPES = ['group', 'flag', 'status', 'activity', 'book_order', 'member'];
    const STATUSES = ['active', 'inactive', 'visitor'];
    const NEWSLETTER_FLAG = 'nieuwsbrief';
    const PAGE = 'mailing_lists';

    /** Book-order columns (avpvh-bookkeeping) a list can draw from. */
    const BOOK_CHOICES = ['attend_presentation', 'keep_updated'];

    /** Why someone a source names gets no mail. */
    const SKIP_EXCLUDED = 'excluded';
    const SKIP_NO_CONSENT = 'no_consent';
    const SKIP_NO_EMAIL = 'no_email';
    const SKIP_DECEASED = 'deceased';
    const SKIP_SAME_EMAIL = 'same_email';

    // ------------------------------------------------------------------
    // Storage

    public static function lists_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'avm_mailing_lists';
    }

    public static function sources_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'avm_mailing_list_sources';
    }

    public static function exclusions_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'avm_mailing_list_exclusions';
    }

    /** @return list<object> every list, by name, with decoded group and status arrays */
    public static function get_lists(): array {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::lists_table() . ' ORDER BY name') ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
        return array_map([self::class, 'decode'], $rows);
    }

    public static function get_list(int $id): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::lists_table() . ' WHERE id = %d', $id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
        return $row ? self::decode($row) : null;
    }

    public static function decode(object $row): object {
        foreach (['owner_groups', 'sender_groups', 'statuses'] as $field) {
            $value = json_decode((string) ($row->$field ?? ''), true);
            $row->$field = is_array($value) ? array_values(array_map('strval', $value)) : [];
        }
        $row->id = (int) $row->id;
        return $row;
    }

    /**
     * Cleans what the list form posted.
     *
     * @return array{name: string, description: string, kind: string, owner_groups: string[], sender_groups: string[], statuses: string[]}|\WP_Error
     */
    public static function clean_list_data(array $data, array $known_groups): array|\WP_Error {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return new \WP_Error('name', __('Geef de verzendlijst een naam.', 'avpvh-members'));
        }
        $groups = static fn($value): array => array_values(array_intersect(
            $known_groups,
            array_map('strtolower', array_map('strval', (array) $value))
        ));
        $kind = in_array($data['kind'] ?? '', self::KINDS, true) ? $data['kind'] : 'practical';
        return [
            'name'          => mb_substr($name, 0, 100),
            'description'   => mb_substr(trim((string) ($data['description'] ?? '')), 0, 255),
            'kind'          => $kind,
            'owner_groups'  => $groups($data['owner_groups'] ?? []),
            'sender_groups' => $groups($data['sender_groups'] ?? []),
            'statuses'      => array_values(array_intersect(self::STATUSES, array_map('strval', (array) ($data['statuses'] ?? [])))),
        ];
    }

    /** Creates ($id 0) or updates a list from clean_list_data(); returns its id. */
    public static function save_list(array $clean, int $id = 0): int {
        global $wpdb;
        $row = [
            'name'          => $clean['name'],
            'description'   => $clean['description'],
            'kind'          => $clean['kind'],
            'owner_groups'  => wp_json_encode($clean['owner_groups']),
            'sender_groups' => wp_json_encode($clean['sender_groups']),
            'statuses'      => wp_json_encode($clean['statuses']),
        ];
        if ($id > 0) {
            $wpdb->update(self::lists_table(), $row, ['id' => $id]);
            return $id;
        }
        $wpdb->insert(self::lists_table(), $row + ['created_by' => get_current_user_id() ?: null]);
        return (int) $wpdb->insert_id;
    }

    public static function delete_list(int $id): void {
        global $wpdb;
        $wpdb->delete(self::sources_table(), ['list_id' => $id]);
        $wpdb->delete(self::exclusions_table(), ['list_id' => $id]);
        $wpdb->delete(self::lists_table(), ['id' => $id]);
    }

    /** @return list<object> */
    public static function get_sources(int $list_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::sources_table() . ' WHERE list_id = %d ORDER BY source_type, id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
            $list_id
        )) ?: [];
    }

    /** True when added, false for an unknown type, an empty value or a duplicate. */
    public static function add_source(int $list_id, string $type, string $value): bool {
        global $wpdb;
        $value = trim($value);
        if (!in_array($type, self::SOURCE_TYPES, true) || $value === '') {
            return false;
        }
        foreach (self::get_sources($list_id) as $source) {
            if ($source->source_type === $type && (string) $source->source_value === $value) {
                return false;
            }
        }
        return (bool) $wpdb->insert(self::sources_table(), [
            'list_id'      => $list_id,
            'source_type'  => $type,
            'source_value' => mb_substr($value, 0, 100),
            'created_by'   => get_current_user_id() ?: null,
        ]);
    }

    public static function remove_source(int $list_id, int $source_id): void {
        global $wpdb;
        $wpdb->delete(self::sources_table(), ['id' => $source_id, 'list_id' => $list_id]);
    }

    /** @return array<int, object> member id => exclusion row */
    public static function get_exclusions(int $list_id): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::exclusions_table() . ' WHERE list_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name
            $list_id
        )) ?: [];
        $by_member = [];
        foreach ($rows as $row) {
            $by_member[(int) $row->member_id] = $row;
        }
        return $by_member;
    }

    public static function exclude(int $list_id, int $member_id, string $reason): void {
        global $wpdb;
        if (isset(self::get_exclusions($list_id)[$member_id])) {
            return;
        }
        $wpdb->insert(self::exclusions_table(), [
            'list_id'    => $list_id,
            'member_id'  => $member_id,
            'reason'     => mb_substr(trim($reason), 0, 255),
            'created_by' => get_current_user_id() ?: null,
        ]);
    }

    public static function unexclude(int $list_id, int $member_id): void {
        global $wpdb;
        $wpdb->delete(self::exclusions_table(), ['list_id' => $list_id, 'member_id' => $member_id]);
    }

    // ------------------------------------------------------------------
    // Who is on a list

    /**
     * Everyone the list reaches and everyone a source names but who gets no
     * mail, with the reason.
     *
     * @return array{recipients: list<object>, skipped: list<array{member: object, reason: string}>}
     */
    public static function resolve(object $list): array {
        $candidates = [];
        foreach (self::get_sources((int) $list->id) as $source) {
            array_push($candidates, ...self::source_member_ids($source));
        }
        $members = [];
        foreach (AVPVH_DB::get_members() as $member) {
            $members[(int) $member->id] = $member;
        }
        $consented = $list->kind === 'newsletter' ? self::flag_member_ids(self::NEWSLETTER_FLAG) : [];
        return self::combine(
            $candidates,
            $members,
            array_keys(self::get_exclusions((int) $list->id)),
            $list->statuses,
            $list->kind === 'newsletter',
            $consented
        );
    }

    /**
     * The rules of resolve() without the database: candidates in source
     * order, each person once, only allowed statuses (all when empty);
     * then exclusions, newsletter consent, death, a real address and one
     * mail per address.
     *
     * @param int[] $candidate_ids
     * @param array<int, object> $members member id => member (with email)
     * @param int[] $excluded_ids
     * @param string[] $statuses
     * @param int[] $consented_ids
     * @return array{recipients: list<object>, skipped: list<array{member: object, reason: string}>}
     */
    public static function combine(array $candidate_ids, array $members, array $excluded_ids, array $statuses, bool $needs_consent, array $consented_ids): array {
        $recipients = [];
        $skipped = [];
        $seen = [];
        $emails = [];
        $excluded = array_flip(array_map('intval', $excluded_ids));
        $consented = array_flip(array_map('intval', $consented_ids));
        foreach ($candidate_ids as $id) {
            $id = (int) $id;
            $member = $members[$id] ?? null;
            if (isset($seen[$id]) || !$member || ($statuses && !in_array($member->status, $statuses, true))) {
                continue;
            }
            $seen[$id] = true;
            $email = strtolower(self::real_email((string) ($member->email ?? '')));
            $reason = match (true) {
                isset($excluded[$id])                    => self::SKIP_EXCLUDED,
                $needs_consent && !isset($consented[$id]) => self::SKIP_NO_CONSENT,
                !empty($member->death_date)              => self::SKIP_DECEASED,
                $email === ''                            => self::SKIP_NO_EMAIL,
                isset($emails[$email])                   => self::SKIP_SAME_EMAIL,
                default                                  => '',
            };
            if ($reason !== '') {
                $skipped[] = ['member' => $member, 'reason' => $reason];
                continue;
            }
            $emails[$email] = true;
            $recipients[] = $member;
        }
        return ['recipients' => $recipients, 'skipped' => $skipped];
    }

    /** '' for an empty or @avpvh.local placeholder address. */
    public static function real_email(string $email): string {
        $email = trim($email);
        return $email === '' || str_ends_with(strtolower($email), '@avpvh.local') || !is_email($email) ? '' : $email;
    }

    /** @return int[] member ids a source names, in a stable order */
    public static function source_member_ids(object $source): array {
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
        $placeholders = implode(',', array_fill(0, count($uids), '%s'));
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avm_members WHERE LOWER(lldap_user_id) IN ($placeholders) ORDER BY last_name, first_name", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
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
        if (!in_array($status, self::STATUSES, true)) {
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
        if (!in_array($choice, self::BOOK_CHOICES, true) || !self::book_orders_available()) {
            return [];
        }
        return array_map('intval', $wpdb->get_col(
            "SELECT DISTINCT member_id FROM {$wpdb->prefix}avb_orders WHERE {$choice} = 1 AND member_id IS NOT NULL ORDER BY member_id" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $choice is one of BOOK_CHOICES
        ) ?: []);
    }

    // ------------------------------------------------------------------
    // Rights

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
        return AVPVH_Roles::current_user_can_access_page(self::PAGE);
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
        foreach (self::get_lists() as $list) {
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

    // ------------------------------------------------------------------
    // Labels

    /** @return array<string, string> */
    public static function skip_labels(): array {
        return [
            self::SKIP_EXCLUDED   => __('uitgesloten van deze lijst', 'avpvh-members'),
            self::SKIP_NO_CONSENT => __('geen nieuwsbrief aangevinkt', 'avpvh-members'),
            self::SKIP_NO_EMAIL   => __('geen e-mailadres', 'avpvh-members'),
            self::SKIP_DECEASED   => __('overleden', 'avpvh-members'),
            self::SKIP_SAME_EMAIL => __('zelfde e-mailadres als een ander op de lijst', 'avpvh-members'),
        ];
    }

    /** @return array<string, string> */
    public static function book_choice_labels(): array {
        return [
            'attend_presentation' => __('Boekbestelling: aanwezig bij de boekpresentatie', 'avpvh-members'),
            'keep_updated'        => __('Boekbestelling: op de hoogte houden', 'avpvh-members'),
        ];
    }

    public static function source_label(object $source): string {
        $value = (string) $source->source_value;
        switch ($source->source_type) {
            case 'group':
                /* translators: %s: directory group */
                return sprintf(__('Groep: %s', 'avpvh-members'), $value);
            case 'flag':
                /* translators: %s: kenmerk */
                return sprintf(__('Kenmerk: %s', 'avpvh-members'), $value);
            case 'status':
                /* translators: %s: status label */
                return sprintf(__('Status: %s', 'avpvh-members'), AVPVH_Roles::STATUS_LABELS[$value] ?? $value);
            case 'activity':
                $activity = AVPVH_DB::get_activity((int) $value);
                $name = $activity ? trim($activity->name . ' ' . substr((string) $activity->start_date, 0, 4)) : '#' . $value;
                /* translators: %s: activity name and year */
                return sprintf(__('Activiteit: %s', 'avpvh-members'), $name);
            case 'book_order':
                return self::book_choice_labels()[$value] ?? $value;
            case 'member':
                $member = AVPVH_DB::get_member((int) $value);
                /* translators: %s: person name */
                return sprintf(__('Persoon: %s', 'avpvh-members'), $member ? avpvh_format_name($member) : '#' . $value);
        }
        return $value;
    }
}
