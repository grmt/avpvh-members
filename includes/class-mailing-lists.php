<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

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
    /** Stored as reply_to: replies are not wanted. */
    const NOREPLY = 'noreply';

    /** Book-order columns (avpvh-bookkeeping) a list can draw from. */
    const BOOK_CHOICES = ['attend_presentation', 'keep_updated'];

    /** Why someone a source names gets no mail. */
    const SKIP_EXCLUDED = 'excluded';
    const SKIP_NO_CONSENT = 'no_consent';
    const SKIP_NO_EMAIL = 'no_email';
    const SKIP_DECEASED = 'deceased';
    const SKIP_SAME_EMAIL = 'same_email';
    const SKIP_INCORRECT_EMAIL = 'incorrect_email';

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
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}avm_mailing_lists ORDER BY name") ?: [];
        return array_map([self::class, 'decode'], $rows);
    }

    public static function get_list(int $id): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avm_mailing_lists WHERE id = %d", $id));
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
     * @return array{name: string, description: string, kind: string, owner_groups: string[], sender_groups: string[], statuses: string[], from_name: string, reply_to: string, from_email: string, group_copy: int}|\WP_Error
     */
    public static function clean_list_data(array $data, array $known_groups, array $sender_addresses = []): array|\WP_Error {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return new \WP_Error('name', __('Geef de verzendlijst een naam.', 'avpvh-members'));
        }
        $groups = static fn($value): array => array_values(array_intersect(
            $known_groups,
            array_map('strtolower', array_map('strval', (array) $value))
        ));
        $kind = in_array($data['kind'] ?? '', self::KINDS, true) ? $data['kind'] : 'practical';
        // reply_mode: 'default' (info@), 'address' (reply_to) or 'noreply'.
        $mode = (string) ($data['reply_mode'] ?? 'default');
        $reply_to = match ($mode) {
            'noreply' => self::NOREPLY,
            'address' => trim((string) ($data['reply_to'] ?? '')),
            default   => '',
        };
        if ($mode === 'address' && self::real_email($reply_to) === '') {
            return new \WP_Error('reply_to', __('Antwoorden naar: vul een geldig e-mailadres in.', 'avpvh-members'));
        }
        $from_email = strtolower(trim((string) ($data['from_email'] ?? '')));
        if ($from_email !== '' && !in_array($from_email, $sender_addresses, true)) {
            return new \WP_Error('from_email', __('Verzendadres: kies een adres waarvoor de site een verbinding heeft.', 'avpvh-members'));
        }
        return [
            'name'          => mb_substr($name, 0, 100),
            'description'   => mb_substr(trim((string) ($data['description'] ?? '')), 0, 255),
            'kind'          => $kind,
            'owner_groups'  => $groups($data['owner_groups'] ?? []),
            'sender_groups' => $groups($data['sender_groups'] ?? []),
            'statuses'      => array_values(array_intersect(self::STATUSES, array_map('strval', (array) ($data['statuses'] ?? [])))),
            'from_name'     => mb_substr(trim(str_replace(["\r", "\n", '<', '>', '"'], '', (string) ($data['from_name'] ?? ''))), 0, 100),
            'reply_to'      => mb_substr($reply_to, 0, 255),
            'from_email'    => $from_email,
            // The form posts a hidden 0 before the checkbox; absent means on.
            'group_copy'    => (string) ($data['group_copy'] ?? '1') === '1' ? 1 : 0,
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
            'from_name'     => $clean['from_name'] ?? '',
            'reply_to'      => $clean['reply_to'] ?? '',
            'from_email'    => $clean['from_email'] ?? '',
            'group_copy'    => $clean['group_copy'] ?? 1,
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
            "SELECT * FROM {$wpdb->prefix}avm_mailing_list_sources WHERE list_id = %d ORDER BY source_type, id",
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
            "SELECT * FROM {$wpdb->prefix}avm_mailing_list_exclusions WHERE list_id = %d",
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
    /**
     * A directory group as a mailing list, for a mailing to the group: every
     * member of the group, whatever their status, no exclusions; replies go
     * to $reply_to (the sender), no copy to a group mailbox.
     */
    public static function group_list(string $group, string $reply_to = ''): object {
        return (object) [
            'id'            => 0,
            'group'         => $group,
            'name'          => $group,
            'kind'          => 'practical',
            'statuses'      => [],
            'owner_groups'  => [],
            'sender_groups' => [],
            'from_name'     => '',
            'from_email'    => '',
            'reply_to'      => $reply_to,
            'group_copy'    => 0,
        ];
    }

    public static function resolve(object $list): array {
        $candidates = [];
        $order_emails = [];
        if (isset($list->group)) {
            $candidates = AVPVH_Mailing_List_Sources::group_member_ids((string) $list->group);
        }
        foreach (isset($list->group) ? [] : self::get_sources((int) $list->id) as $source) {
            array_push($candidates, ...AVPVH_Mailing_List_Sources::member_ids($source));
            if ($source->source_type === 'book_order') {
                $order_emails += AVPVH_Mailing_List_Sources::book_order_emails((string) $source->source_value);
            }
        }
        $members = [];
        $contacts = [];
        $incorrect = AVPVH_DB::incorrect_identity_emails();
        // The address each member picked for this kind of mail (address_for()).
        $choices = AVPVH_DB::mail_choices(self::purpose_of($list));
        foreach (AVPVH_DB::get_members() as $member) {
            $member = self::mail_address_of($member, $choices, $incorrect);
            // Keep relatives' own contact addresses separate from order-specific mail.
            $contacts[(int) $member->id] = $member;
            $id = (int) $member->id;
            if (isset($order_emails[$id]) && self::real_email((string) ($member->email ?? '')) === '') {
                // No real address on the record: the one from the order form.
                $member = clone $member;
                $member->email = $order_emails[$id];
                $member = self::without_incorrect_email($member, $incorrect);
            }
            $members[$id] = $member;
        }
        $consented = $list->kind === 'newsletter' ? AVPVH_Mailing_List_Sources::flag_member_ids(self::NEWSLETTER_FLAG) : [];
        $excluded = isset($list->group) ? [] : array_keys(self::get_exclusions((int) $list->id));
        $family = null;
        foreach (array_unique($candidates) as $id) {
            $member = $members[$id] ?? null;
            if (!$member || self::real_email((string) ($member->email ?? '')) !== '') {
                continue;
            }
            $family ??= self::relatives_by_role(AVPVH_DB::mailing_relationships());
            $via = self::relative_address($id, $family, $contacts, static fn(int $other_id): bool =>
                !in_array($other_id, $excluded, true)
                && ($list->kind !== 'newsletter' || in_array($other_id, $consented, true)));
            if ($via) {
                // Only the delivery address changes. Eligibility and audit stay with the member.
                $members[$id] = clone $member;
                $members[$id]->email = $via['email'];
                $members[$id]->mail_via = $via['via'];
            }
        }
        return self::combine(
            $candidates,
            $members,
            $excluded,
            $list->statuses,
            $list->kind === 'newsletter',
            $consented
        );
    }

    /**
     * The first current partner, then parent, with a real address and alive.
     * $contacts maps member id to member row; $allowed can veto a relative.
     *
     * @return array{email: string, via: string, member_id: int}|null
     */
    private static function relative_address(int $member_id, array $family, array $contacts, ?callable $allowed = null): ?array {
        foreach (['partner', 'ouder'] as $role) {
            foreach ($family[$member_id][$role] ?? [] as $other_id) {
                $other = $contacts[$other_id] ?? null;
                if (!$other || !empty($other->death_date) || ($allowed && !$allowed((int) $other_id))) {
                    continue;
                }
                $address = self::real_email((string) ($other->email ?? ''));
                if ($address !== '') {
                    return ['email' => $address, 'via' => $role, 'member_id' => (int) $other_id];
                }
            }
        }
        return null;
    }

    /** 'newsletter' for a newsletter list, 'club' for every other list. */
    public static function purpose_of(object $list): string {
        return ($list->kind ?? '') === 'newsletter' ? 'newsletter' : 'club';
    }

    /**
     * Where club mail for one member goes: address_for($member_id, 'club').
     *
     * @return array{email: string, via: string, member_id: int, name: string}|null
     */
    public static function mail_recipient(int $member_id): ?array {
        return self::address_for($member_id, 'club');
    }

    /**
     * Where mail of one kind ($purpose 'club' or 'newsletter') for one
     * member goes: the address the member picked for it, otherwise the
     * primary address, otherwise a current partner's or parent's (their
     * pick or primary; same rules as list mail). Never an address marked
     * wrong. Null when nobody can be reached.
     *
     * @return array{email: string, via: string, member_id: int, name: string}|null
     */
    public static function address_for(int $member_id, string $purpose): ?array {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member) {
            return null;
        }
        $incorrect = AVPVH_DB::incorrect_identity_emails();
        $choices = AVPVH_DB::mail_choices($purpose);
        $own = self::real_email((string) (self::mail_address_of($member, $choices, $incorrect)->email ?? ''));
        if ($own !== '') {
            return ['email' => $own, 'via' => 'self', 'member_id' => $member_id, 'name' => avpvh_format_name($member)];
        }
        $family = self::relatives_by_role(AVPVH_DB::mailing_relationships());
        $contacts = [];
        foreach (array_merge($family[$member_id]['partner'] ?? [], $family[$member_id]['ouder'] ?? []) as $other_id) {
            $other = $contacts[$other_id] ?? AVPVH_DB::get_member((int) $other_id);
            $contacts[$other_id] = $other ? self::mail_address_of($other, $choices, $incorrect) : null;
        }
        $via = self::relative_address($member_id, $family, array_filter($contacts));
        return $via ? $via + ['name' => avpvh_format_name($contacts[$via['member_id']])] : null;
    }

    /**
     * $member with the address it gets mail on: its pick from $choices
     * (member id => address, AVPVH_DB::mail_choices()), otherwise its own
     * address unless that is marked wrong.
     */
    private static function mail_address_of(object $member, array $choices, array $incorrect): object {
        $pick = $choices[(int) $member->id] ?? '';
        if ($pick === '') {
            return self::without_incorrect_email($member, $incorrect);
        }
        $member = clone $member;
        $member->email = $pick;
        return $member;
    }

    /**
     * A copy of $member without its address when the board marked that
     * address as wrong ($incorrect: lower-case address => true), flagged
     * email_incorrect so the skip reason can say so.
     */
    private static function without_incorrect_email(object $member, array $incorrect): object {
        $email = strtolower(trim((string) ($member->email ?? '')));
        if ($email === '' || !isset($incorrect[$email])) {
            return $member;
        }
        $member = clone $member;
        $member->email = '';
        $member->email_incorrect = true;
        return $member;
    }

    /** Partner links work both ways. A child never becomes a parent's fallback. */
    private static function relatives_by_role(array $rows): array {
        $family = [];
        foreach ($rows as $row) {
            $a = (int) $row->member_id;
            $b = (int) $row->related_member_id;
            if ($row->category === 'partner') {
                $family[$a]['partner'][] = $b;
                $family[$b]['partner'][] = $a;
            } elseif ($row->code === 'ouder') {
                $family[$a]['ouder'][] = $b;
            } elseif ($row->code === 'kind') {
                $family[$b]['ouder'][] = $a;
            }
        }
        return $family;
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
                $email === '' && !empty($member->email_incorrect) => self::SKIP_INCORRECT_EMAIL,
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

    /**
     * The recipients of a newsletter list as a CSV for Mailchimp's import:
     * Email Address, First Name, Last Name (tussenvoegsel included), one row
     * per address as resolve() gives them; people resolve() skips, and rows
     * without a real address, are not in it. A cell starting with = + - or @ gets a leading apostrophe, so a
     * spreadsheet does not run it as a formula.
     *
     * @param list<object> $recipients
     */
    public static function mailchimp_csv(array $recipients): string {
        $lines = [];
        $row = static function (array $cells) use (&$lines): void {
            $lines[] = implode(',', array_map(static function (string $cell): string {
                $cell = preg_match('/^[=+\-@]/', $cell) ? "'" . $cell : $cell;
                // Quoted like fputcsv(): when it holds a separator, quote, space or line break.
                return preg_match('/[,"\s]/', $cell) ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
            }, $cells));
        };
        $row(['Email Address', 'First Name', 'Last Name']);
        foreach ($recipients as $member) {
            $email = self::real_email((string) ($member->email ?? ''));
            if ($email === '') {
                continue;
            }
            $suffix = trim((string) ($member->suffix ?? ''));
            $row([
                $email,
                trim((string) ($member->first_name ?? '')),
                trim(($suffix !== '' ? $suffix . ' ' : '') . (string) ($member->last_name ?? '')),
            ]);
        }
        return implode("\n", $lines) . "\n";
    }

    /** '' for an empty or @avpvh.local placeholder address. */
    public static function real_email(string $email): string {
        $email = trim($email);
        return $email === '' || preg_match('/@avp(v)?h[.]local$/i', $email) || !is_email($email) ? '' : $email;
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
            self::SKIP_INCORRECT_EMAIL => __('e-mailadres staat als onjuist gemarkeerd', 'avpvh-members'),
        ];
    }

}

/**
 * For other plugins (e.g. bookkeeping reminders): where to mail a member.
 * ['email', 'via' => 'self'|'partner'|'ouder', 'member_id' (who owns the
 * address), 'name' (that person's name)], or null when nobody is reachable.
 * Club mail; same as avpvh_mbrs_mail_address($member_id, 'club').
 */
function avpvh_member_mail_recipient(int $member_id): ?array {
    return AVPVH_Mailing_Lists::mail_recipient($member_id);
}

/**
 * For other plugins: where mail of one kind for a member goes. $purpose
 * 'club' (payment requests, reminders, credit notices, anything from the
 * club) or 'newsletter'. The address the member picked for it, otherwise
 * the primary address, otherwise a current partner's or parent's; never an
 * address marked wrong. Same shape as avpvh_member_mail_recipient(); null
 * when nobody is reachable. Not for login or confirmation mail: those go to
 * the login address itself.
 *
 * @return array{email: string, via: string, member_id: int, name: string}|null
 */
function avpvh_mbrs_mail_address(int $member_id, string $purpose = 'club'): ?array {
    return AVPVH_Mailing_Lists::address_for($member_id, in_array($purpose, AVPVH_DB::MAIL_PURPOSES, true) ? $purpose : 'club');
}
