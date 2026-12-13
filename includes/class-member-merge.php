<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once __DIR__ . '/class-member-merge-refusal.php';

/**
 * Merges a duplicate member ("remove") into the member that stays ("keep").
 * Powers the "Leden samenvoegen" admin page — the interactive successor of
 * scripts/merge-duplicate-members.php, which only handled duplicates
 * without any dependent rows.
 *
 * Flow: preview() reports everything that will happen plus a fingerprint
 * of the current state; execute() recomputes that fingerprint and refuses
 * if anything changed in between, then rewrites every reference to the
 * removed member inside one transaction. Only after COMMIT is the removed
 * member's account deleted — a failure there leaves an orphaned account,
 * never half-merged member data.
 *
 * Every column named member_id / *_member_id in another plugin's table
 * (avpvh-bookkeeping, avpvh-gallery, ...) is repointed generically; a
 * unique-key collision there aborts the whole merge rather than guessing
 * which of the two rows is right.
 */
class AVPVH_Member_Merge {

    /** Member columns offered as a per-field keep/remove choice. Name parts are chosen together as 'name'. */
    public const FIELDS = [
        'name'              => 'Naam',
        'passport_name'     => 'Naam in paspoort',
        'initials'          => 'Voorletters',
        'birth_date'        => 'Geboortedatum',
        'birth_year'        => 'Geboortejaar',
        'birth_place'       => 'Geboorteplaats',
        'is_student'        => 'Student',
        'phone'             => 'Telefoon',
        'mobile'            => 'Mobiel',
        'emergency_contact' => 'Noodcontact',
        'diet'              => 'Dieet',
        'status'            => 'Status',
        'joined_year'       => 'Lid sinds',
        'left_year'         => 'Lid tot',
        'directory_consent' => 'Ledenlijst-toestemming',
        'share_email'       => 'E-mail delen',
        'share_phone'       => 'Telefoon delen',
        'share_address'     => 'Adres delen',
        'share_activity_history' => 'Activiteiten delen',
    ];

    public static function get_field_labels(): array {
        return [
            'name'                   => __('Naam', 'avpvh-members'),
            'passport_name'          => __('Naam in paspoort', 'avpvh-members'),
            'initials'               => __('Voorletters', 'avpvh-members'),
            'birth_date'             => __('Geboortedatum', 'avpvh-members'),
            'birth_year'             => __('Geboortejaar', 'avpvh-members'),
            'birth_place'            => __('Geboorteplaats', 'avpvh-members'),
            'is_student'             => __('Student', 'avpvh-members'),
            'phone'                  => __('Telefoon', 'avpvh-members'),
            'mobile'                 => __('Mobiel', 'avpvh-members'),
            'emergency_contact'      => __('Noodcontact', 'avpvh-members'),
            'diet'                   => __('Dieet', 'avpvh-members'),
            'status'                 => __('Status', 'avpvh-members'),
            'joined_year'            => __('Lid sinds', 'avpvh-members'),
            'left_year'              => __('Lid tot', 'avpvh-members'),
            'directory_consent'      => __('Ledenlijst-toestemming', 'avpvh-members'),
            'share_email'            => __('E-mail delen', 'avpvh-members'),
            'share_phone'            => __('Telefoon delen', 'avpvh-members'),
            'share_address'          => __('Adres delen', 'avpvh-members'),
            'share_activity_history' => __('Activiteiten delen', 'avpvh-members'),
        ];
    }

    public static function get_field_label(string $field): string {
        $labels = self::get_field_labels();
        return $labels[$field] ?? (self::FIELDS[$field] ?? ucfirst($field));
    }

    // Privacy choices default to the most restrictive of the two rows — a
    // member who opted out on either record must stay opted out (AVG).
    private const RESTRICTIVE_FIELDS = ['directory_consent', 'share_email', 'share_phone', 'share_address', 'share_activity_history'];

    /** member-referencing columns in this plugin's own tables, each handled explicitly in execute(). */
    private const HANDLED_COLUMNS = [
        'avm_addresses.member_id',
        'avm_activity_participation.member_id',
        'avm_fees.member_id',
        'avm_member_identities.member_id',
        'avm_member_flag_assignments.member_id',
        'avm_relationships.member_id',
        'avm_relationships.related_member_id',
        'avm_member_audit_log.member_id',
        'avm_role_delegations.delegated_to_member_id',
        'avm_role_delegations.delegated_by_member_id',
        'avm_member_name_aliases.member_id',
    ];

    public static function get_raw_member(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_members WHERE id = %d",
            $id
        )) ?: null;
    }

    /** Every member, for the two pickers on the page — raw rows, so a member whose account is missing can still be merged away. */
    public static function get_member_options(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT id, first_name, suffix, last_name, status, birth_date, birth_year
             FROM {$wpdb->prefix}avm_members
             ORDER BY last_name, first_name, id"
        ) ?: [];
    }

    /**
     * Groups of 2+ members sharing a loose name key (accents and every
     * tussenvoegsel ignored, see AVPVH_Name_Matcher::loose_key()), through their
     * official name or a name alias (each row's matched_via says which) —
     * suggestions only, a human decides. A pair found through both routes
     * is listed once. Also pairs with the same surname whose first names
     * differ only by initials ("Anna-M." and "Anna Maria").
     */
    public static function find_duplicate_candidates(): array {
        $groups = [];
        foreach (AVPVH_DB::get_name_key_index(true) as $members) {
            if (count($members) < 2) {
                continue;
            }
            ksort($members);
            $signature = implode(',', array_keys($members));
            if (!isset($groups[$signature])) {
                $groups[$signature] = array_values($members);
            }
        }
        foreach (self::abbreviated_first_name_pairs() as $pair) {
            $ids = array_map(fn($m) => (int) $m->id, $pair);
            sort($ids);
            $already = array_filter(array_keys($groups), fn($signature) => !array_diff($ids, explode(',', $signature)));
            if (!$already) {
                $groups[implode(',', $ids)] = $pair;
            }
        }
        return array_values($groups);
    }

    /** Pairs of members with the same surname and first names that differ only by initials. */
    private static function abbreviated_first_name_pairs(): array {
        global $wpdb;
        $by_surname = [];
        foreach ($wpdb->get_results("SELECT id, first_name, suffix, last_name, status, birth_date, birth_year FROM {$wpdb->prefix}avm_members") ?: [] as $member) {
            $surname = AVPVH_Name_Matcher::loose_surname((string) $member->last_name);
            if ($surname !== '') {
                $by_surname[$surname][] = $member;
            }
        }
        $pairs = [];
        foreach ($by_surname as $members) {
            foreach ($members as $i => $left) {
                foreach (array_slice($members, $i + 1) as $right) {
                    if (AVPVH_Name_Matcher::first_names_compatible((string) $left->first_name, (string) $right->first_name)) {
                        $note = __('voornaam afgekort', 'avpvh-members');
                        $pairs[] = [(object) ((array) $left + ['matched_via' => '']), (object) ((array) $right + ['matched_via' => $note])];
                    }
                }
            }
        }
        return $pairs;
    }

    /**
     * Everything the page needs to show before merging. 'blockers' are
     * reasons the merge can't run at all; 'warnings' need the admin's
     * attention but don't stop it.
     */
    public static function preview(int $keep_id, int $remove_id): array|\WP_Error {
        global $wpdb;
        $p = $wpdb->prefix;

        if ($keep_id < 1 || $remove_id < 1) {
            return new \WP_Error('missing', __('Kies twee leden.', 'avpvh-members'));
        }
        if ($keep_id === $remove_id) {
            return new \WP_Error('same', __('Je hebt twee keer hetzelfde lid gekozen.', 'avpvh-members'));
        }
        $keep = self::get_raw_member($keep_id);
        $remove = self::get_raw_member($remove_id);
        if (!$keep || !$remove) {
            return new \WP_Error('not_found', __('Een van beide leden bestaat niet (meer).', 'avpvh-members'));
        }

        $blockers = [];
        $warnings = [];

        if ($remove->wp_user_id !== null) {
            $blockers[] = $keep->wp_user_id === null
                ? __('Het lid dat verdwijnt heeft al eens ingelogd (gekoppelde WordPress-gebruiker). Wissel de richting om, zodat dat lid behouden blijft.', 'avpvh-members')
                : __('Beide leden hebben al eens ingelogd (allebei een gekoppelde WordPress-gebruiker). Dat kan deze pagina niet veilig samenvoegen.', 'avpvh-members');
        }

        $accounts = [];
        foreach (['keep' => $keep, 'remove' => $remove] as $side => $member) {
            $full = AVPVH_DB::get_member((int) $member->id);
            $groups = AVPVH_Directory::get_user_groups((string) $member->lldap_user_id);
            $groups_known = !is_wp_error($groups);
            if (!$groups_known) {
                $warnings[] = sprintf(/* translators: %s: member name */ __('De groepen van %s konden niet worden opgehaald.', 'avpvh-members'), avpvh_format_name($member));
                $groups = [];
            }
            $accounts[$side] = [
                'groups_known' => $groups_known,
                'uid'    => (string) $member->lldap_user_id,
                'exists' => $full !== null,
                'email'  => $full ? (string) $full->email : '',
                'groups' => AVPVH_Directory::only_pvh_groups($groups),
            ];
        }
        if (!current_user_can('manage_options') && self::involves_elevated_access($keep, $remove, $accounts)) {
            $blockers[] = __('Een van beide leden heeft een bestuursfunctie, beheerrechten of blogrechten. Alleen een WordPress-beheerder kan zulke leden samenvoegen.', 'avpvh-members');
        }

        $missing_groups = array_values(array_diff($accounts['remove']['groups'], $accounts['keep']['groups']));
        if ($missing_groups) {
            $warnings[] = sprintf(
                /* translators: %s: comma-separated group names */ __('Het lid dat verdwijnt zit in groepen die het behouden lid niet heeft: %s. Die worden niet overgenomen — voeg ze zo nodig daarna toe via Ledendetail.', 'avpvh-members'),
                implode(', ', $missing_groups)
            );
        }
        if (!$accounts['remove']['exists']) {
            $warnings[] = __('Het lid dat verdwijnt heeft geen account (meer); er wordt dus ook geen account verwijderd.', 'avpvh-members');
        }
        $email = [
            'keep'   => self::real_email($accounts['keep']['email']),
            'remove' => self::real_email($accounts['remove']['email']),
        ];
        $email['default'] = $email['keep'] === '' && $email['remove'] !== '' ? 'remove' : 'keep';

        $fields = [];
        foreach (self::FIELDS as $field => $label) {
            $keep_value = self::field_display($keep, $field);
            $remove_value = self::field_display($remove, $field);
            if ($keep_value === $remove_value) {
                continue;
            }
            $fields[$field] = [
                'label'   => $label,
                'keep'    => $keep_value,
                'remove'  => $remove_value,
                'default' => self::default_choice($keep, $remove, $field),
            ];
        }

        $addresses = [
            'keep'   => AVPVH_DB::get_addresses($keep_id),
            'remove' => AVPVH_DB::get_addresses($remove_id),
        ];
        // Both records' addresses as one history, planned the same way as
        // Adressen opschonen: per address, touching periods folded, one open.
        $address_plan = AVPVH_Address_Cleanup::plan_history(array_merge($addresses['keep'], $addresses['remove']));

        $participation = [];
        foreach (AVPVH_DB::get_activities_for_member($remove_id) as $row) {
            $participation[] = [
                'name'     => $row->name . ' ' . $row->year,
                'conflict' => AVPVH_DB::get_participation($keep_id, (int) $row->id) !== null,
            ];
        }

        $fees = [];
        foreach (AVPVH_DB::get_fees_for_member($remove_id) as $fee) {
            $existing = AVPVH_DB::get_fee_for_year($keep_id, (int) $fee->year);
            $fees[] = [
                'year'     => (int) $fee->year,
                'status'   => (string) $fee->status,
                'conflict' => $existing !== null,
                'wins'     => self::fee_source_wins($existing, $fee),
            ];
        }

        $counts = [
            'Inlogadressen'          => self::count("{$p}avm_member_identities", 'member_id', $remove_id),
            'Kenmerken'              => self::count("{$p}avm_member_flag_assignments", 'member_id', $remove_id),
            'Relaties'               => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$p}avm_relationships WHERE member_id = %d OR related_member_id = %d",
                $remove_id, $remove_id
            )),
            'Naamvarianten'          => self::count("{$p}avm_member_name_aliases", 'member_id', $remove_id),
            'Wijzigingslog-regels'   => self::count("{$p}avm_member_audit_log", 'member_id', $remove_id),
            'Roldelegaties'          => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$p}avm_role_delegations WHERE delegated_to_member_id = %d OR delegated_by_member_id = %d",
                $remove_id, $remove_id
            )),
        ];
        $external = [];
        foreach (self::external_columns() as [$table, $column]) {
            $n = self::count($table, $column, $remove_id);
            if ($n > 0) {
                $external["$table.$column"] = $n;
            }
        }

        $preview = [
            'keep'             => $keep,
            'remove'           => $remove,
            'accounts'         => $accounts,
            'email'            => $email,
            'fields'           => $fields,
            'addresses'        => $addresses,
            'address_plan'     => $address_plan,
            'participation'    => $participation,
            'fees'             => $fees,
            'counts'           => array_filter($counts),
            'external'         => $external,
            'blockers'         => $blockers,
            'warnings'         => $warnings,
        ];
        $preview['fingerprint'] = self::fingerprint($preview);
        return $preview;
    }

    /**
     * $choices: ['fields' => [field => 'keep'|'remove'|'custom'], 'name_custom' => [first_name, suffix, last_name],
     * 'address_groups' => [group id => ['fields' => spelling, 'drop' => bool, 'until' => 'Y-m-d' or '']],
     * 'email' => see resolve_email()].
     * Returns ['warnings' => post-commit problems, 'notes' => what happened to the e-mail addresses].
     */
    public static function execute(int $keep_id, int $remove_id, array $choices, string $fingerprint): array|\WP_Error {
        try {
            $plan = self::merge_plan($keep_id, $remove_id, $choices, $fingerprint);
        } catch (AVPVH_Member_Merge_Refusal $refusal) {
            return $refusal->error;
        }
        return self::write_merge($plan) ?? self::after_merge($plan);
    }

    /**
     * The checked preview and every choice resolved, before anything is
     * written: preview, email, address_choices, updates, final, final_key.
     *
     * @throws AVPVH_Member_Merge_Refusal
     */
    private static function merge_plan(int $keep_id, int $remove_id, array $choices, string $fingerprint): array {
        $preview = self::checked_preview($keep_id, $remove_id, $fingerprint);
        $email = self::checked_email($preview, $choices['email'] ?? [], $keep_id, $remove_id);
        $address_choices = self::address_choices($preview['address_plan'], $choices['address_groups'] ?? [], $keep_id);
        $updates = self::field_updates($preview, $choices);
        $final = (object) array_merge((array) $preview['keep'], $updates);
        $final_key = AVPVH_Name_Matcher::normalize_person_name($final->first_name, $final->suffix, $final->last_name);
        return compact('preview', 'email', 'address_choices', 'updates', 'final', 'final_key');
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a refusal carries a WP_Error; its message is escaped where it is shown
    /** @throws AVPVH_Member_Merge_Refusal */
    private static function checked_preview(int $keep_id, int $remove_id, string $fingerprint): array {
        $preview = self::preview($keep_id, $remove_id);
        if (is_wp_error($preview)) {
            throw new AVPVH_Member_Merge_Refusal($preview);
        }
        if ($preview['blockers']) {
            throw new AVPVH_Member_Merge_Refusal(new \WP_Error('blocked', implode(' ', $preview['blockers'])));
        }
        if (!hash_equals($preview['fingerprint'], $fingerprint)) {
            throw new AVPVH_Member_Merge_Refusal(new \WP_Error('stale', __('De gegevens van een van beide leden zijn gewijzigd sinds je de vergelijking opende. Bekijk de vergelijking opnieuw.', 'avpvh-members')));
        }
        return $preview;
    }

    /** @throws AVPVH_Member_Merge_Refusal */
    private static function checked_email(array $preview, array $choice, int $keep_id, int $remove_id): array {
        $email = self::resolve_email($preview['email'], $choice);
        if (is_wp_error($email)) {
            throw new AVPVH_Member_Merge_Refusal($email);
        }
        $owner = $email['primary'] !== '' ? AVPVH_DB::get_identity_by_email($email['primary']) : null;
        if ($owner && !in_array((int) $owner->member_id, [$keep_id, $remove_id], true)) {
            throw new AVPVH_Member_Merge_Refusal(new \WP_Error('email_taken', sprintf(/* translators: %s: e-mail address */ __('%s is al een inlogadres van een ander lid.', 'avpvh-members'), $email['primary'])));
        }
        return $email;
    }

    /**
     * @return array<string, array> address group id => address_choice()
     * @throws AVPVH_Member_Merge_Refusal
     */
    private static function address_choices(array $address_plan, array $posted, int $keep_id): array {
        $address_choices = [];
        foreach ($address_plan as $group) {
            $choice = self::address_choice($group, $posted[$group['id']] ?? [], $keep_id);
            if (is_wp_error($choice)) {
                throw new AVPVH_Member_Merge_Refusal($choice);
            }
            $address_choices[$group['id']] = $choice;
        }
        return $address_choices;
    }

    /**
     * Member columns that take the duplicate's value or a typed-in name.
     *
     * @throws AVPVH_Member_Merge_Refusal
     */
    private static function field_updates(array $preview, array $choices): array {
        $updates = [];
        foreach ($preview['fields'] as $field => $info) {
            $choice = $choices['fields'][$field] ?? $info['default'];
            if ($field === 'name' && $choice === 'custom') {
                $updates += self::custom_name($choices['name_custom'] ?? []);
            } elseif ($choice === 'remove') {
                foreach (self::field_columns($field) as $column) {
                    $updates[$column] = $preview['remove']->$column;
                }
            }
        }
        return $updates;
    }

    /**
     * A name typed in, e.g. both records abbreviated differently.
     *
     * @throws AVPVH_Member_Merge_Refusal
     */
    private static function custom_name(array $posted): array {
        $custom = array_map(fn($part) => trim((string) $part), $posted);
        if (($custom['first_name'] ?? '') === '' || ($custom['last_name'] ?? '') === '') {
            throw new AVPVH_Member_Merge_Refusal(new \WP_Error('name', __('Vul bij een eigen naam ten minste voornaam en achternaam in.', 'avpvh-members')));
        }
        return ['first_name' => $custom['first_name'], 'suffix' => $custom['suffix'] ?? '', 'last_name' => $custom['last_name']];
    }

    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /** Every database change of the merge in one transaction; null when committed. */
    private static function write_merge(array $plan): ?\WP_Error {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            self::merge_rows($plan);
            $wpdb->query('COMMIT');
        } catch (\Throwable $exception) {
            $wpdb->query('ROLLBACK');
            return new \WP_Error('failed', sprintf(/* translators: %s: error message */ __('Samenvoegen afgebroken, er is niets gewijzigd: %s', 'avpvh-members'), $exception->getMessage()));
        }
        return null;
    }

    private static function merge_rows(array $plan): void {
        $keep = $plan['preview']['keep'];
        $remove = $plan['preview']['remove'];
        $keep_id = (int) $keep->id;
        $remove_id = (int) $remove->id;

        self::update_member_fields($keep, $plan['updates']);
        foreach ($plan['preview']['address_plan'] as $group) {
            self::apply_address_group($group, $plan['address_choices'][$group['id']], $keep_id);
        }
        self::merge_participation($keep_id, $remove_id);
        self::merge_fees($keep_id, $remove_id);
        self::merge_flags($keep_id, $remove_id);
        self::merge_identities($keep_id, $remove_id);
        self::merge_relationships($keep_id, $remove_id);
        self::merge_aliases($keep, $remove, $plan['final_key']);
        self::repoint_remaining($keep_id, $remove_id);
        self::delete_duplicate($keep_id, $remove);
    }

    private static function update_member_fields(object $keep, array $updates): void {
        global $wpdb;
        if (!$updates) {
            return;
        }
        self::check($wpdb->update("{$wpdb->prefix}avm_members", $updates, ['id' => (int) $keep->id]), 'lidgegevens bijwerken');
        foreach ($updates as $column => $value) {
            AVPVH_DB::log_member_change((int) $keep->id, $column, self::str($keep->$column ?? null), self::str($value));
        }
    }

    private static function merge_flags(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        self::check($wpdb->query($wpdb->prepare(
            "DELETE r FROM {$p}avm_member_flag_assignments r
                 JOIN {$p}avm_member_flag_assignments k ON k.flag_id = r.flag_id AND k.member_id = %d
                 WHERE r.member_id = %d",
            $keep_id, $remove_id
        )), 'dubbele kenmerken opruimen');
        self::repoint("{$p}avm_member_flag_assignments", 'member_id', $remove_id, $keep_id);
    }

    private static function merge_identities(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        if (self::count("{$p}avm_member_identities", 'member_id', $keep_id) > 0) {
            self::check($wpdb->update("{$p}avm_member_identities", ['is_primary' => 0], ['member_id' => $remove_id]), 'inlogadressen bijwerken');
        }
        self::repoint("{$p}avm_member_identities", 'member_id', $remove_id, $keep_id);
    }

    private static function repoint_remaining(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        self::repoint("{$p}avm_member_audit_log", 'member_id', $remove_id, $keep_id);
        self::repoint("{$p}avm_role_delegations", 'delegated_to_member_id', $remove_id, $keep_id);
        self::repoint("{$p}avm_role_delegations", 'delegated_by_member_id', $remove_id, $keep_id);
        self::repoint("{$p}avm_members", 'emergency_member_id', $remove_id, $keep_id);
        // Whoever had one of the two as emergency contact now has the
        // merged member; the merged member itself can't be its own.
        self::check($wpdb->update("{$p}avm_members", ['emergency_member_id' => null], ['id' => $keep_id, 'emergency_member_id' => $keep_id]), 'noodcontact bijwerken');

        foreach (self::external_columns() as [$table, $column]) {
            self::repoint($table, $column, $remove_id, $keep_id);
        }
    }

    private static function delete_duplicate(int $keep_id, object $remove): void {
        global $wpdb;
        $remove_id = (int) $remove->id;
        if ($wpdb->delete("{$wpdb->prefix}avm_members", ['id' => $remove_id], ['%d']) !== 1) {
            throw new \RuntimeException('verwijderen van het dubbele lid mislukt');
        }
        AVPVH_DB::log_member_change(
            $keep_id,
            'samenvoeging',
            'lid #' . $remove_id . ' (' . avpvh_format_name($remove) . ')',
            'samengevoegd in lid #' . $keep_id
        );
    }

    /** The account changes after COMMIT; a failure there is a warning, the merge stands. */
    private static function after_merge(array $plan): array {
        $parts = [self::sync_merged_status($plan), self::rename_account($plan), self::delete_account($plan), self::change_email($plan), self::add_extra_email($plan)];
        return array_merge_recursive(['warnings' => [], 'notes' => []], ...$parts);
    }

    private static function sync_merged_status(array $plan): array {
        if (!isset($plan['updates']['status']) || $plan['final']->status === $plan['preview']['keep']->status) {
            return [];
        }
        $id = (int) $plan['final']->id;
        if ($plan['final']->status !== 'active') {
            AVPVH_Roles::strip_bestuur_roles($id);
        }
        $result = AVPVH_Roles::sync_status_group($id);
        return is_wp_error($result)
            ? ['warnings' => [__('De lidstatus is opgeslagen, maar de directorygroepen konden niet worden bijgewerkt.', 'avpvh-members')]]
            : [];
    }

    /** The account's display name follows a changed name, as when it's edited on the profile. */
    private static function rename_account(array $plan): array {
        $account = $plan['preview']['accounts']['keep'];
        if (!array_intersect_key($plan['updates'], array_flip(['first_name', 'suffix', 'last_name'])) || !$account['exists']) {
            return [];
        }
        $renamed = AVPVH_Directory::update_user($account['uid'], ['display_name' => avpvh_format_name($plan['final'])]);
        return is_wp_error($renamed)
            /* translators: %s: error message */
            ? ['warnings' => [sprintf(__('De naam van het account kon niet worden bijgewerkt: %s', 'avpvh-members'), $renamed->get_error_message())]]
            : [];
    }

    private static function delete_account(array $plan): array {
        $account = $plan['preview']['accounts']['remove'];
        if (!$account['exists']) {
            return [];
        }
        $result = AVPVH_Directory::delete_user($account['uid']);
        AVPVH_Directory::forget_groups($account['uid']);
        return is_wp_error($result)
            ? ['warnings' => [sprintf(
                /* translators: 1: account name, 2: error message */ __('De leden zijn samengevoegd, maar het account "%1$s" kon niet worden verwijderd: %2$s', 'avpvh-members'),
                $account['uid'],
                $result->get_error_message()
            )]]
            : [];
    }

    /**
     * Only after the duplicate's account is gone: the directory may refuse
     * an address another account still holds.
     */
    private static function change_email(array $plan): array {
        $primary = $plan['email']['primary'];
        $old_email = $plan['preview']['email']['keep'];
        if ($primary === '' || strcasecmp($primary, $old_email) === 0) {
            return [];
        }
        $result = AVPVH_Directory::update_user($plan['preview']['accounts']['keep']['uid'], ['mail' => $primary]);
        if (is_wp_error($result)) {
            return ['warnings' => [sprintf(
                /* translators: 1: e-mail address, 2: error message */ __('Het e-mailadres kon niet worden gewijzigd in %1$s: %2$s', 'avpvh-members'),
                $primary,
                $result->get_error_message()
            )]];
        }
        return self::record_new_email((int) $plan['preview']['keep']->id, $old_email, $primary);
    }

    private static function record_new_email(int $keep_id, string $old_email, string $primary): array {
        AVPVH_DB::log_member_change($keep_id, 'email', $old_email, $primary);
        $outcome = ['notes' => [sprintf(/* translators: %s: e-mail address */ __('Het e-mailadres is nu %s.', 'avpvh-members'), $primary)]];
        if (!self::make_primary_identity($keep_id, $primary)) {
            $outcome['warnings'] = [__('Het nieuwe e-mailadres kon niet als primair inlogadres worden vastgelegd (maximum bereikt?).', 'avpvh-members')];
        }
        return $outcome;
    }

    /**
     * The duplicate's address would otherwise vanish with its account — keep
     * it reachable as a (not yet verified) login address, unless the admin
     * said it was wrong.
     */
    private static function add_extra_email(array $plan): array {
        $extra = $plan['email']['extra'];
        if ($extra === '' || AVPVH_DB::get_identity_by_email($extra)) {
            return [];
        }
        return AVPVH_DB::ensure_identity((int) $plan['preview']['keep']->id, 'email', $extra)
            ? ['notes' => [sprintf(/* translators: %s: e-mail address */ __('%s is toegevoegd als extra (onbevestigd) inlogadres.', 'avpvh-members'), $extra)]]
            : ['warnings' => [__('Het e-mailadres van het verwijderde account kon niet als inlogadres worden toegevoegd (maximum bereikt?).', 'avpvh-members')]];
    }

    /**
     * The kept member's contact e-mail after the merge ('primary', '' when
     * neither has one) and the duplicate's address to keep as an extra
     * login ('extra', '' for none). $choice: ['choice' => 'keep'|'remove'|'custom',
     * 'custom' => typed address, 'add_other' => keep the duplicate's address].
     */
    public static function resolve_email(array $email, array $choice): array|\WP_Error {
        $selected = $choice['choice'] ?? $email['default'];
        if ($selected === 'custom') {
            $primary = strtolower(trim((string) ($choice['custom'] ?? '')));
            if ($primary === '' || !is_email($primary) || self::real_email($primary) === '') {
                return new \WP_Error('email_invalid', __('Het gecorrigeerde e-mailadres is ongeldig.', 'avpvh-members'));
            }
        } else {
            $primary = $selected === 'remove' && $email['remove'] !== '' ? $email['remove'] : $email['keep'];
        }
        $extra = $email['remove'] !== '' && ($choice['add_other'] ?? true) && strcasecmp($email['remove'], $primary) !== 0
            ? $email['remove']
            : '';
        return ['primary' => $primary, 'extra' => $extra];
    }

    /** '' for an empty or @avpvh.local placeholder address. */
    public static function real_email(string $email): string {
        $email = trim($email);
        return $email === '' || str_ends_with(strtolower($email), '@avpvh.local') ? '' : $email;
    }

    private static function make_primary_identity(int $member_id, string $email): bool {
        foreach (AVPVH_DB::get_member_identities($member_id) as $identity) {
            if (strcasecmp((string) $identity->email, $email) === 0) {
                return AVPVH_DB::set_primary_identity($member_id, (int) $identity->id);
            }
        }
        return AVPVH_DB::ensure_identity($member_id, 'email', $email, true);
    }

    // -------------------------------------------------------------------

    private static function merge_participation(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$p}avm_activity_participation WHERE member_id = %d",
            $remove_id
        )) ?: [];
        foreach ($rows as $row) {
            $existing = AVPVH_DB::get_participation($keep_id, (int) $row->activity_id);
            if (!$existing) {
                self::check($wpdb->update("{$p}avm_activity_participation", ['member_id' => $keep_id], ['id' => (int) $row->id]), 'deelname overzetten');
                continue;
            }
            // Both took part in the same activity: keep the existing row,
            // filling only what it's missing from the duplicate.
            $fill = [];
            if ($existing->nights === null && $row->nights !== null) {
                $fill['nights'] = $row->nights;
            }
            if (!(int) $existing->nawacht && (int) $row->nawacht) {
                $fill['nawacht'] = $row->nawacht;
            }
            foreach (['diet', 'notes'] as $column) {
                if (trim((string) $existing->$column) === '' && trim((string) $row->$column) !== '') {
                    $fill[$column] = $row->$column;
                }
            }
            if ($fill) {
                self::check($wpdb->update("{$p}avm_activity_participation", $fill, ['id' => (int) $existing->id]), 'deelname aanvullen');
            }
            self::check($wpdb->query($wpdb->prepare(
                "DELETE d FROM {$p}avm_activity_participation_days d
                 JOIN {$p}avm_activity_participation_days k ON k.date = d.date AND k.participation_id = %d
                 WHERE d.participation_id = %d",
                (int) $existing->id, (int) $row->id
            )), 'dubbele deelnamedagen opruimen');
            self::repoint("{$p}avm_activity_participation_days", 'participation_id', (int) $row->id, (int) $existing->id);
            self::check($wpdb->delete("{$p}avm_activity_participation", ['id' => (int) $row->id]), 'dubbele deelname verwijderen');
        }
    }

    private static function merge_fees(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        foreach (AVPVH_DB::get_fees_for_member($remove_id) as $fee) {
            $existing = AVPVH_DB::get_fee_for_year($keep_id, (int) $fee->year);
            if ($existing) {
                $loser = self::fee_source_wins($existing, $fee) ? (int) $existing->id : (int) $fee->id;
                self::check($wpdb->delete("{$p}avm_fees", ['id' => $loser]), 'dubbele contributie verwijderen');
                if ($loser === (int) $fee->id) {
                    continue;
                }
            }
            self::check($wpdb->update("{$p}avm_fees", ['member_id' => $keep_id], ['id' => (int) $fee->id]), 'contributie overzetten');
        }
    }

    /** A settled (paid/waived) fee beats a pending one for the same year; otherwise the kept member's row wins. */
    private static function fee_source_wins(?object $existing, object $fee): bool {
        return $existing !== null && $existing->status === 'pending' && $fee->status !== 'pending';
    }

    private static function merge_relationships(int $keep_id, int $remove_id): void {
        global $wpdb;
        $p = $wpdb->prefix;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$p}avm_relationships WHERE member_id = %d OR related_member_id = %d",
            $remove_id, $remove_id
        )) ?: [];
        foreach ($rows as $row) {
            $member = (int) $row->member_id === $remove_id ? $keep_id : (int) $row->member_id;
            $related = (int) $row->related_member_id === $remove_id ? $keep_id : (int) $row->related_member_id;
            $duplicate = $member === $related || (bool) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$p}avm_relationships
                 WHERE member_id = %d AND related_member_id = %d AND label_id = %d AND id <> %d",
                $member, $related, (int) $row->label_id, (int) $row->id
            ));
            if ($duplicate) {
                self::check($wpdb->delete("{$p}avm_relationships", ['id' => (int) $row->id]), 'dubbele relatie verwijderen');
                continue;
            }
            self::check($wpdb->update(
                "{$p}avm_relationships",
                ['member_id' => $member, 'related_member_id' => $related],
                ['id' => (int) $row->id]
            ), 'relatie overzetten');
        }
    }

    /** Moves the duplicate's aliases over and records whichever name was dropped as a new alias, so imports keep finding this person by it. */
    private static function merge_aliases(object $keep, object $remove, string $final_key): void {
        global $wpdb;
        $p = $wpdb->prefix;
        $keep_id = (int) $keep->id;
        $remove_id = (int) $remove->id;

        self::check($wpdb->query($wpdb->prepare(
            "DELETE r FROM {$p}avm_member_name_aliases r
             JOIN {$p}avm_member_name_aliases k ON k.normalized_key = r.normalized_key AND k.member_id = %d
             WHERE r.member_id = %d",
            $keep_id, $remove_id
        )), 'dubbele naamvarianten opruimen');
        self::repoint("{$p}avm_member_name_aliases", 'member_id', $remove_id, $keep_id);

        foreach ([$keep, $remove] as $member) {
            $key = AVPVH_Name_Matcher::normalize_person_name($member->first_name, $member->suffix, $member->last_name);
            if ($key === $final_key) {
                continue;
            }
            $exists = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$p}avm_member_name_aliases WHERE member_id = %d AND normalized_key = %s",
                $keep_id, $key
            ));
            if ($exists) {
                continue;
            }
            self::check($wpdb->insert("{$p}avm_member_name_aliases", [
                'member_id'           => $keep_id,
                'first_name'          => $member->first_name,
                'suffix'              => $member->suffix,
                'last_name'           => $member->last_name,
                'alias_type'          => 'historical',
                'normalized_key'      => $key,
                // member_normalized's UNIQUE KEY is (member_id,
                // normalized_key_hash) — this column was never actually
                // populated anywhere, so every row silently kept the
                // column's '' default, and a member's *second* alias ever
                // (from a later, separate merge) collided with their
                // first on that index and aborted the whole merge.
                'normalized_key_hash' => hash('sha256', $key),
                'source'              => 'samenvoeging lid #' . $remove_id,
            ]), 'naamvariant toevoegen');
        }
    }

    /** [table, column] for every integer member_id / *_member_id column outside the explicitly handled set. */
    private static function external_columns(): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME LIKE %s
               AND (COLUMN_NAME = 'member_id' OR COLUMN_NAME LIKE %s)
               AND DATA_TYPE IN ('tinyint','smallint','mediumint','int','bigint')
             ORDER BY TABLE_NAME, COLUMN_NAME",
            $wpdb->esc_like($wpdb->prefix) . '%',
            '%' . $wpdb->esc_like('_member_id')
        )) ?: [];
        $columns = [];
        foreach ($rows as $row) {
            $short = substr($row->TABLE_NAME, strlen($wpdb->prefix)) . '.' . $row->COLUMN_NAME;
            if ($short === 'avm_members.id' || in_array($short, self::HANDLED_COLUMNS, true)) {
                continue;
            }
            $columns[] = [$row->TABLE_NAME, $row->COLUMN_NAME];
        }
        return $columns;
    }

    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table/$column come from fixed names or information_schema, never from request input
    private static function count(string $table, string $column, int $id): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = %d", $id));
    }

    private static function repoint(string $table, string $column, int $from, int $to): void {
        global $wpdb;
        $result = $wpdb->query($wpdb->prepare("UPDATE `$table` SET `$column` = %d WHERE `$column` = %d", $to, $from));
        if ($result === false) {
            throw new \RuntimeException("$table.$column kon niet worden overgezet ({$wpdb->last_error})"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped where it is shown
        }
    }
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

    private static function check(int|bool|null $result, string $step): void {
        global $wpdb;
        if ($result === false) {
            throw new \RuntimeException("$step mislukt ({$wpdb->last_error})"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is escaped where it is shown
        }
    }

    private static function field_columns(string $field): array {
        return match ($field) {
            'name'              => ['first_name', 'suffix', 'last_name'],
            'directory_consent' => ['directory_consent', 'directory_consent_at'],
            'emergency_contact' => ['emergency_contact', 'emergency_member_id', 'emergency_relation', 'emergency_phone', 'emergency_address'],
            default             => [$field],
        };
    }

    public static function field_display(object $member, string $field): string {
        return match ($field) {
            'name'       => avpvh_format_name($member),
            'is_student' => (int) $member->is_student ? 'ja' : 'nee',
            'emergency_contact' => self::emergency_display($member),
            default      => str_starts_with($field, 'share_')
                ? ((int) $member->$field ? 'ja' : 'nee')
                : self::str($member->$field ?? null),
        };
    }

    /**
     * Name (relation) · phone · address, empty parts left out. A linked
     * member (emergency_member_id) supplies all three from their own
     * record; the typed-in fields are only the fallback.
     */
    private static function emergency_display(object $member): string {
        [$name, $phone, $address] = [self::str($member->emergency_contact), self::str($member->emergency_phone ?? ''), self::str($member->emergency_address ?? '')];
        $linked = !empty($member->emergency_member_id) ? AVPVH_DB::get_member((int) $member->emergency_member_id) : null;
        if ($linked) {
            $a = AVPVH_DB::current_address((int) $linked->id);
            $name = avpvh_format_name($linked) . ' [lid]';
            $phone = self::str($linked->mobile) !== '' ? self::str($linked->mobile) : self::str($linked->phone);
            $address = $a ? trim(AVPVH_Address_Normalizer::format_street_line($a) . ', ' . trim("{$a->postal_code} {$a->city}"), ' ,') : '';
        }
        $relation = self::str($member->emergency_relation ?? '');
        $name = trim($name . ($relation !== '' ? " ($relation)" : ''));
        return implode(' · ', array_filter([$name, $phone, $address], fn($part) => $part !== ''));
    }

    private static function default_choice(object $keep, object $remove, string $field): string {
        if (in_array($field, self::RESTRICTIVE_FIELDS, true)) {
            $restrictive = fn(object $m) => $field === 'directory_consent'
                ? ['declined' => 0, 'pending' => 1, 'granted' => 2][$m->$field] ?? 1
                : (int) $m->$field;
            return $restrictive($remove) < $restrictive($keep) ? 'remove' : 'keep';
        }
        if ($field === 'joined_year' && self::is_empty($keep->joined_year) === false && self::is_empty($remove->joined_year) === false) {
            return (int) $remove->joined_year < (int) $keep->joined_year ? 'remove' : 'keep';
        }
        if ($field === 'status') {
            $rank = ['inactive' => 0, 'visitor' => 1, 'active' => 2];
            return $rank[$remove->status] > $rank[$keep->status] ? 'remove' : 'keep';
        }
        foreach (self::field_columns($field) as $column) {
            if (!self::is_empty($keep->$column ?? null)) {
                return 'keep';
            }
        }
        return 'remove';
    }

    private static function is_empty(mixed $value): bool {
        return $value === null || $value === '' || $value === '0000-00-00';
    }

    private static function str(mixed $value): string {
        return $value === null ? '' : (string) $value;
    }


    /**
     * A merge can change the kept account's login e-mail and deletes the
     * other account, so a non-admin granted Leden samenvoegen must not be
     * able to aim it at someone with real access: a board role, it-beheer,
     * bloggers, the boek group, or a WP user with more than member rights.
     * An existing account whose groups couldn't be read counts as elevated
     * (fail closed).
     */
    private static function involves_elevated_access(object $keep, object $remove, array $accounts): bool {
        $elevated_groups = AVPVH_Roles::elevated_groups();
        foreach (['keep' => $keep, 'remove' => $remove] as $side => $member) {
            if (((string) ($member->lldap_user_id ?? '') !== '' && !$accounts[$side]['groups_known']) || array_intersect($elevated_groups, array_map('strtolower', $accounts[$side]['groups']))) {
                return true;
            }
            if (!empty($member->id) && AVPVH_Roles::has_any_active_delegation((int) $member->id)) {
                return true;
            }
            $wp_user = $member->wp_user_id ? get_userdata((int) $member->wp_user_id) : null;
            if ($wp_user && (user_can($wp_user, 'manage_options') || user_can($wp_user, 'edit_users') || array_diff($wp_user->roles, ['subscriber', 'contributor']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * What to do with one address group of the plan: the chosen spelling
     * (still recognizably this address), "niet overnemen" (only for a group
     * that is the duplicate's alone) and an own end date for its latest
     * period.
     */
    private static function address_choice(array $group, array $posted, int $keep_id): array|\WP_Error {
        $label = AVPVH_Address_Cleanup::format($group['variants'][0]['fields']);
        $only_remove = !array_filter($group['rows'], fn($r) => (int) $r->member_id === $keep_id);
        $fields = $group['variants'][0]['fields'];
        if (!empty($posted['fields']) && is_array($posted['fields'])) {
            $cleaned = AVPVH_Address_Normalizer::clean(array_intersect_key($posted['fields'], array_flip(AVPVH_Address_Cleanup::FIELDS)) + ['country' => $group['rows'][0]->country]);
            $fields = [];
            foreach (AVPVH_Address_Cleanup::FIELDS as $field) {
                $fields[$field] = (string) ($cleaned[$field] ?? '');
            }
            $same = array_filter($group['rows'], fn($row) => AVPVH_Address_Matcher::same($fields, $row));
            if (!$same) {
                /* translators: %s: address */
                return new \WP_Error('address', sprintf(__('De schrijfwijze bij %s is een ander adres geworden. Kies daar alleen de schrijfwijze.', 'avpvh-members'), $label));
            }
        }
        $until = trim((string) ($posted['until'] ?? ''));
        $latest = end($group['results']);
        if ($until !== '') {
            $parsed = \DateTime::createFromFormat('!Y-m-d', $until);
            if (!$parsed || $parsed->format('Y-m-d') !== $until || ($latest['from'] !== null && $until < $latest['from'])) {
                /* translators: %s: address */
                return new \WP_Error('address_until', sprintf(__('Geef bij %s een geldige einddatum op, niet vóór de begindatum.', 'avpvh-members'), $label));
            }
        }
        return ['drop' => $only_remove && !empty($posted['drop']), 'fields' => $fields, 'until' => $until !== '' ? $until : null];
    }

    /**
     * Writes one planned address group: each folded period becomes one row
     * of the kept member (preferably a row that was already theirs) in the
     * chosen spelling, the other rows of that period go.
     */
    private static function apply_address_group(array $group, array $choice, int $keep_id): void {
        global $wpdb;
        $table = "{$wpdb->prefix}avm_addresses";
        if ($choice['drop']) {
            foreach ($group['rows'] as $row) {
                self::check($wpdb->delete($table, ['id' => (int) $row->id]), 'adres verwijderen');
            }
            return;
        }
        $rows = [];
        foreach ($group['rows'] as $row) {
            $rows[(int) $row->id] = $row;
        }
        $last = count($group['results']) - 1;
        foreach ($group['results'] as $i => $result) {
            $ids = $result['ids'];
            sort($ids);
            $own = array_values(array_filter($ids, fn($id) => (int) $rows[$id]->member_id === $keep_id));
            $target = $own ? $own[0] : $ids[0];
            $until = $i === $last && $choice['until'] !== null ? $choice['until'] : $result['until'];
            self::check($wpdb->update($table, $choice['fields'] + [
                'member_id' => $keep_id, 'valid_from' => $result['from'], 'valid_until' => $until,
            ], ['id' => $target]), 'adres overzetten');
            foreach (array_diff($ids, [$target]) as $id) {
                self::check($wpdb->delete($table, ['id' => $id]), 'dubbel adres verwijderen');
            }
        }
    }

    private static function format_address(object $address): string {
        return trim(AVPVH_Address_Normalizer::format_street_line($address) . ", {$address->postal_code} {$address->city}", ' ,');
    }

    /** Address dates are inclusive; an empty boundary means open-ended. */
    public static function address_periods_overlap(object $left, object $right): bool {
        $left_from   = $left->valid_from ?: '0000-01-01';
        $left_until  = $left->valid_until ?: '9999-12-31';
        $right_from  = $right->valid_from ?: '0000-01-01';
        $right_until = $right->valid_until ?: '9999-12-31';

        return $left_from <= $right_until && $right_from <= $left_until;
    }

    private static function fingerprint(array $preview): string {
        global $wpdb;
        $state = [
            (array) $preview['keep'],
            (array) $preview['remove'],
            [$preview['email']['keep'], $preview['email']['remove']],
            $preview['addresses'],
            $preview['participation'],
            $preview['fees'],
            $preview['counts'],
            $preview['external'],
            $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}avm_relationships WHERE member_id = %d OR related_member_id = %d ORDER BY id",
                (int) $preview['remove']->id, (int) $preview['remove']->id
            )),
        ];
        return hash('sha256', wp_json_encode($state));
    }
}
