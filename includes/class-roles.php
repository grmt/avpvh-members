<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

// Club-officer roles, backed by OpenLDAP group membership (the same
// infrastructure already used for the "boek" document-search gate in
// AVPVH_Nav_Auth::has_boek_access()) plus a lightweight, time-boxed
// delegation layer for temporary handoffs (e.g. penningmeester during
// camp) that never touches the real OpenLDAP group.
class AVPVH_Roles {

    // Holding any of these implies 'bestuur' too — computed here rather
    // than requiring a second OpenLDAP group membership per officer.
    const OFFICER_ROLES = ['voorzitter', 'secretaris', 'penningmeester'];
    const ALL_ROLES = ['bestuur', 'voorzitter', 'secretaris', 'penningmeester'];

    /** @var array<string, array|\WP_Error> Live group reads, reused only within this request. */
    private static array $elevated_group_cache = [];

    /** Invalidate security reads after a directory group write. */
    public static function forget_elevated_groups(string ...$uids): void {
        foreach ($uids as $uid) {
            unset(self::$elevated_group_cache[$uid]);
        }
    }

    /**
     * Real (OpenLDAP-derived) roles for a member, with implied 'bestuur'
     * folded in. Does not include delegated roles — use member_has_role()
     * for the effective (real-or-delegated) check.
     */
    public static function get_member_roles(int $member_id): array {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || empty($member->user_id) || (isset($member->status) && $member->status !== 'active')) {
            return [];
        }

        $names = AVPVH_Directory::cached_user_groups($member->user_id);

        $roles = array_values(array_intersect(self::ALL_ROLES, $names));
        if (array_intersect($roles, self::OFFICER_ROLES) && !in_array('bestuur', $roles, true)) {
            $roles[] = 'bestuur';
        }
        return $roles;
    }

    // Directory group that grants blog-writing rights. Deliberately not a
    // club role in ALL_ROLES: it can't be delegated or appointed through
    // Rollen & delegatie, only granted by group membership.
    const BLOGGER_GROUP = 'bloggers';

    public static function member_is_blogger(int $member_id): bool {
        $member = AVPVH_DB::get_member($member_id);
        return $member && !empty($member->user_id)
            && (!isset($member->status) || $member->status === 'active')
            && in_array(self::BLOGGER_GROUP, AVPVH_Directory::cached_user_groups($member->user_id), true);
    }

    public static function current_user_is_blogger(): bool {
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && self::member_is_blogger((int) $member->id);
    }

    /**
     * Whether the current user has any reason to be in wp-admin: WP admins,
     * bloggers, and everyone who sees at least one plugin admin page.
     */
    public static function current_user_needs_wp_admin(): bool {
        return current_user_can('manage_options')
            || self::current_user_is_blogger()
            || self::current_user_has_role('bestuur')
            || self::can_manage_members()
            || self::can_manage_activities()
            || (class_exists('AVPVH_Mailing_Lists') && AVPVH_Mailing_List_Rights::current_user_has_access())
            || self::can_view_login_attempts()
            || self::can_view_dmarc()
            || self::can_view_email_log()
            || self::can_merge_members()
            || self::can_view_roles_page()
            || self::can_manage_page_permissions();
    }

    public static function member_has_role(int $member_id, string $role): bool {
        $role = strtolower($role);
        if (in_array($role, self::get_member_roles($member_id), true)) {
            return true;
        }
        return self::has_active_delegation($member_id, $role);
    }

    /**
     * Effective directory groups of a WordPress user for AV-PvH File List
     * (the avpvh_flst_user_groups filter): their OpenLDAP groups, plus
     * implied 'bestuur' and any active club-role delegations.
     *
     * @param string[] $groups
     * @return string[]
     */
    public static function user_filelist_groups(array $groups, int $user_id): array {
        if ($user_id <= 0) {
            return $groups;
        }
        $member = avpvh_get_member_by_wp_user($user_id);
        if ($member && empty($member->user_id) && !empty($member->id)) {
            $member = AVPVH_DB::get_member((int) $member->id);
        }
        if (!$member || ($member->status ?? '') !== 'active' || empty($member->user_id)) {
            return $groups;
        }

        $raw = AVPVH_Directory::cached_user_groups((string) $member->user_id);
        $member_groups = method_exists('AVPVH_Directory', 'only_pvh_groups')
            ? AVPVH_Directory::only_pvh_groups($raw)
            : array_values(array_map('strtolower', $raw));

        foreach (self::ALL_ROLES as $role) {
            if (!in_array($role, $member_groups, true) && self::has_active_delegation((int) $member->id, $role)) {
                $member_groups[] = $role;
            }
        }
        if (array_intersect($member_groups, self::OFFICER_ROLES) && !in_array('bestuur', $member_groups, true)) {
            $member_groups[] = 'bestuur';
        }

        return array_values(array_unique(array_merge($groups, $member_groups)));
    }

    /**
     * Directory groups AV-PvH File List may offer when granting access
     * (the avpvh_flst_available_groups filter).
     *
     * @param string[] $groups
     * @return string[]
     */
    public static function available_filelist_groups(array $groups): array {
        $pvh = defined('AVPVH_Directory::PVH_GROUPS')
            ? AVPVH_Directory::PVH_GROUPS
            : ['leden', 'ex-leden', 'ere-leden', 'bestuur', 'voorzitter', 'secretaris', 'penningmeester', 'boek', 'bloggers', 'it-beheer'];
        if (function_exists('apply_filters')) {
            $pvh = (array) apply_filters('avpvh_pvh_groups', $pvh);
        }
        return array_values(array_unique(array_merge($groups, array_map('strtolower', array_map('strval', $pvh)))));
    }

    // -------------------------------------------------------------------
    // Page permissions
    // -------------------------------------------------------------------
    //
    // Which club roles see which plugin admin page is a matrix the
    // voorzitter or the IT-beheerder edits on Paginarechten (stored in the
    // option below; get_default_page_permissions() until then). WP admins
    // always see every page. Deliberately not in the matrix, with fixed,
    // narrower rules: Instellingen (OAuth/directory credentials), groups and
    // flags (manage_options), and Rollen & delegatie (can_manage_roles()).
    // Leden samenvoegen is in the matrix but granted to nobody by default,
    // and a non-admin can't merge members with elevated access (see
    // AVPVH_Member_Merge::preview()).

    // Directory group for the IT-beheerder. A real group, not a delegation:
    // whoever is in it can edit the matrix, which a time-boxed handoff
    // shouldn't silently carry.
    const IT_GROUP = 'it-beheer';
    const IT_ROLE = 'it_beheerder';
    const PAGE_PERMISSION_ROLES = ['bestuur', 'voorzitter', 'secretaris', 'penningmeester', self::IT_ROLE];
    const PAGE_PERMISSIONS_OPTION = 'avpvh_role_page_permissions';

    public static function get_assignable_pages(): array {
        return [
            'members'        => __('Ledenbeheer', 'avpvh-members'),
            'activities'     => __('Activiteiten', 'avpvh-members'),
            'mailing_lists'  => __('Mailings: verzendlijsten beheren', 'avpvh-members'),
            'login_attempts' => __('Loginpogingen', 'avpvh-members'),
            'dmarc'          => __('DMARC-rapporten', 'avpvh-members'),
            'email_log'      => __('E-mail log', 'avpvh-members'),
            'merge_members'  => __('Leden samenvoegen', 'avpvh-members'),
            'address_history' => __('Ledenbeheer: oude adressen', 'avpvh-members'),
        ];
    }

    // The rules from before the matrix existed (Ledenbeheer: secretaris as
    // membership registrar, penningmeester for contributie; Activiteiten:
    // secretaris), plus the IT-beheerder everywhere. Mailings: the bestuur
    // manages the mailing lists; who may send to a list is set per list.
    // DMARC-rapporten is mail-server plumbing: IT-beheerder only. Leden
    // samenvoegen deletes an account and can't be undone: WP admins only
    // until the matrix grants it. E-mail log: the penningmeester checks
    // that payment mails went out. Oude adressen: an ended address is
    // nobody's business but the secretaris' (and IT's); Ledenbeheer without
    // it shows the current address only.
    public static function get_default_page_permissions(): array {
        return [
            'members'        => ['secretaris', 'penningmeester', self::IT_ROLE],
            'activities'     => ['secretaris', self::IT_ROLE],
            'mailing_lists'  => ['bestuur', self::IT_ROLE],
            'login_attempts' => [self::IT_ROLE],
            'dmarc'          => [self::IT_ROLE],
            'email_log'      => ['penningmeester', self::IT_ROLE],
            'merge_members'  => [],
            'address_history' => ['secretaris', self::IT_ROLE],
        ];
    }

    public static function get_page_permissions(): array {
        $saved = get_option(self::PAGE_PERMISSIONS_OPTION, []);
        $permissions = self::get_default_page_permissions();
        foreach (array_keys(self::get_assignable_pages()) as $page) {
            if (is_array($saved) && isset($saved[$page]) && is_array($saved[$page])) {
                $permissions[$page] = array_values(array_intersect(self::PAGE_PERMISSION_ROLES, $saved[$page]));
            }
        }
        return $permissions;
    }

    /** $submitted: page => list of roles, as posted by admin/page-permissions.php. */
    public static function save_page_permissions(array $submitted): void {
        $permissions = [];
        foreach (array_keys(self::get_assignable_pages()) as $page) {
            $roles = isset($submitted[$page]) && is_array($submitted[$page])
                ? array_map('sanitize_key', $submitted[$page])
                : [];
            $permissions[$page] = array_values(array_intersect(self::PAGE_PERMISSION_ROLES, $roles));
        }
        update_option(self::PAGE_PERMISSIONS_OPTION, $permissions, false);
    }

    public static function current_user_can_access_page(string $page): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        foreach (self::get_page_permissions()[$page] ?? [] as $role) {
            $has = $role === self::IT_ROLE ? self::current_user_is_it_admin() : self::current_user_has_role($role);
            if ($has) {
                return true;
            }
        }
        return false;
    }

    public static function member_is_it_admin(int $member_id): bool {
        $member = AVPVH_DB::get_member($member_id);
        return $member && !empty($member->user_id)
            && (!isset($member->status) || $member->status === 'active')
            && in_array(self::IT_GROUP, AVPVH_Directory::cached_user_groups($member->user_id), true);
    }

    public static function current_user_is_it_admin(): bool {
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && self::member_is_it_admin((int) $member->id);
    }

    // Paginarechten: only a real voorzitter (OpenLDAP group, not a temporary
    // delegation), the IT-beheerder, or a WP admin.
    public static function can_manage_page_permissions(): bool {
        return self::can_appoint_officers() || self::current_user_is_it_admin();
    }

    public static function can_manage_members(): bool {
        return self::current_user_can_access_page('members');
    }

    public static function can_manage_activities(): bool {
        return self::current_user_can_access_page('activities');
    }

    public static function can_view_login_attempts(): bool {
        return self::current_user_can_access_page('login_attempts');
    }

    public static function can_view_dmarc(): bool {
        return self::current_user_can_access_page('dmarc');
    }

    public static function can_view_email_log(): bool {
        return self::current_user_can_access_page('email_log');
    }

    /** Merging and Adressen opschonen show both records' whole address history. */
    public static function can_merge_members(): bool {
        return self::current_user_can_access_page('merge_members') && self::can_view_address_history();
    }

    /** Ended addresses (Ledendetail's Adreshistorie); the current one stays with Ledenbeheer. */
    public static function can_view_address_history(): bool {
        return self::current_user_can_access_page('address_history');
    }

    /**
     * The addresses the current user may see: all with Oude adressen, else
     * the ones still running or yet to start.
     *
     * @param list<object> $addresses
     * @return list<object>
     */
    public static function visible_addresses(array $addresses, string $today): array {
        if (self::can_view_address_history()) {
            return $addresses;
        }
        return array_values(array_filter($addresses, static fn(object $a): bool => !self::address_is_old($a, $today)));
    }

    /** True for an address that ended before today. */
    public static function address_is_old(object $address, string $today): bool {
        return !empty($address->valid_until) && (string) $address->valid_until < $today;
    }

    // Rollen & delegatie: real voorzitter (OpenLDAP group, not a temporary
    // delegation) or WP admin only — otherwise a temporary stand-in could
    // grant themselves a permanent or decades-long delegation.
    const ROLE_ADMIN_ROLES = ['voorzitter'];

    public static function can_manage_roles(): bool {
        return self::can_appoint_officers();
    }

    // Rollen & delegatie is visible to every real rolhouder too, so a
    // secretaris or penningmeester can step down there themselves; what
    // each viewer may change is gated per section/handler.
    public static function can_view_roles_page(): bool {
        if (self::can_manage_roles()) {
            return true;
        }
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && array_intersect(self::OFFICER_ROLES, self::get_member_roles((int) $member->id));
    }

    // The penningmeester may stand in as secretaris themselves, but only
    // briefly: a self-delegation of at most this many hours, end required.
    // (Delegating to anyone else stays with the voorzitter.)
    const SELF_DELEGATION_MAX_HOURS = 48;

    public static function can_self_delegate_secretaris(): bool {
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && in_array('penningmeester', self::get_member_roles((int) $member->id), true);
    }

    // A rolhouder may lay down their own (real, OpenLDAP) role; the voorzitter
    // or a WP admin may do it for any rolhouder.
    public static function can_step_down(string $role, int $holder_id): bool {
        if (self::can_appoint_officers()) {
            return true;
        }
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && (int) $member->id === $holder_id
            && in_array($role, self::get_member_roles($holder_id), true);
    }

    // Real WP admins always qualify; otherwise any one of the given club
    // roles, via OpenLDAP group membership or an active delegation.
    private static function is_admin_or_has_any_role(array $roles): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        foreach ($roles as $role) {
            if (self::current_user_has_role($role)) {
                return true;
            }
        }
        return false;
    }

    public static function current_user_has_role(string $role): bool {
        if (!is_user_logged_in()) {
            return false;
        }
        $member = avpvh_get_member_by_wp_user(get_current_user_id());
        return $member && self::member_has_role((int) $member->id, $role);
    }

    // -------------------------------------------------------------------
    // Delegations
    // -------------------------------------------------------------------

    public static function has_active_delegation(int $member_id, string $role): bool {
        global $wpdb;
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || (isset($member->status) && $member->status !== 'active')) {
            return false;
        }
        $now = current_time('mysql');
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avm_role_delegations
             WHERE role = %s AND delegated_to_member_id = %d
               AND starts_at <= %s AND (ends_at IS NULL OR ends_at >= %s)",
            $role, $member_id, $now, $now
        ));
        return (int) $count > 0;
    }

    /** True if $member_id currently holds any active role delegation. */
    public static function has_any_active_delegation(int $member_id): bool {
        global $wpdb;
        if ($member_id <= 0 || !$wpdb || !function_exists('current_time')) {
            return false;
        }
        $now = current_time('mysql');
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avm_role_delegations
             WHERE delegated_to_member_id = %d
               AND starts_at <= %s AND (ends_at IS NULL OR ends_at >= %s)",
            $member_id, $now, $now
        ));
        return (int) $count > 0;
    }

    /**
     * Directory groups that confer elevated access beyond ordinary membership.
     */
    public static function elevated_groups(): array {
        return array_merge(self::ALL_ROLES, [self::IT_GROUP, self::BLOGGER_GROUP, 'boek']);
    }

    /**
     * Whether $member_id holds elevated WordPress, OpenLDAP, or delegated
     * access. Used to prevent non-admin officers or household members from
     * taking over or demoting administrators, board members, IT-beheer, etc.
     * Fails closed when OpenLDAP groups cannot be read.
     */
    public static function member_has_elevated_access(int $member_id): bool {
        global $wpdb;
        // Identity cache misses must not hide the local account or delegations.
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_members WHERE id = %d", $member_id
        ));
        if (!$member) {
            return true; // missing target or database failure: refuse privileged mutations
        }
        if (!empty($member->wp_user_id) && function_exists('get_userdata')) {
            $wp_user = get_userdata((int) $member->wp_user_id);
            if ($wp_user && (user_can($wp_user, 'manage_options') || user_can($wp_user, 'edit_users') || array_diff($wp_user->roles, ['subscriber', 'contributor']))) {
                return true;
            }
        }
        if (self::has_any_active_delegation($member_id)) {
            return true;
        }
        $uid = (string) ($member->lldap_user_id ?? $member->user_id ?? '');
        if ($uid !== '' && method_exists('AVPVH_Directory', 'get_user_groups')) {
            $groups = self::$elevated_group_cache[$uid] ??= AVPVH_Directory::get_user_groups($uid);
            if (is_wp_error($groups)) {
                return true; // fail closed when directory is unreachable
            }
            if (array_intersect(self::elevated_groups(), array_map('strtolower', $groups))) {
                return true;
            }
        }
        return false;
    }

    public static function require_elevated_target_admin(int $member_id): void {
        if (!current_user_can('manage_options') && self::member_has_elevated_access($member_id)) {
            wp_die(esc_html__('Alleen een beheerder mag gegevens van een account met verhoogde rechten wijzigen.', 'avpvh-members'), '', ['response' => 403]);
        }
    }

    /** Confirmed matching addresses grant household access to the other account. */
    public static function require_address_household_admin(int $member_id, object $address): void {
        self::require_elevated_target_admin($member_id);
        if (current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $today = current_time('Y-m-d');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_addresses WHERE member_id <> %d AND member_entered = 0
             AND (valid_from IS NULL OR valid_from <= %s) AND (valid_until IS NULL OR valid_until >= %s)",
            $member_id, $today, $today
        ));
        if (!is_array($rows)) {
            wp_die(esc_html__('Adrescontrole is tijdelijk niet beschikbaar.', 'avpvh-members'), '', ['response' => 503]);
        }
        foreach ($rows as $other) {
            if (AVPVH_Address_Matcher::same($address, $other)) {
                self::require_elevated_target_admin((int) $other->member_id);
            }
        }
    }

    /** Active delegations, most recently created first — for the admin screen. */
    /**
     * What a member does in the bestuur, as display lines: their real
     * bestuursfunctie(s) or "Bestuurslid", plus active delegations
     * ("Secretaris (tijdelijk, tot 12 okt 2026)", "Secretaris (gedelegeerd)"
     * without end date) and an IT-beheerder appointment (stored as an
     * it_beheerder delegation by the voorzitter). Empty for an ordinary lid.
     */
    public static function describe_member_roles(int $member_id): array {
        $labels = ['voorzitter' => 'Voorzitter', 'secretaris' => 'Secretaris', 'penningmeester' => 'Penningmeester'];
        $real   = self::get_member_roles($member_id);
        $lines  = [];
        foreach ($labels as $role => $label) {
            if (in_array($role, $real, true)) {
                $lines[] = $label;
            }
        }
        if (!$lines && in_array('bestuur', $real, true)) {
            $lines[] = 'Bestuurslid';
        }
        foreach (self::get_active_delegations() as $d) {
            if ((int) $d->delegated_to_member_id !== $member_id) {
                continue;
            }
            if ($d->role === 'it_beheerder') {
                $lines[] = 'IT-beheerder';
            } elseif (isset($labels[$d->role])) {
                $lines[] = $labels[$d->role] . ($d->ends_at
                    ? ' (tijdelijk, tot ' . wp_date('j M Y', strtotime($d->ends_at)) . ')'
                    : ' (gedelegeerd)');
            }
        }
        return $lines;
    }

    public static function get_active_delegations(): array {
        global $wpdb;
        $now = current_time('mysql');
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_role_delegations
             WHERE starts_at <= %s AND (ends_at IS NULL OR ends_at >= %s)
             ORDER BY created_at DESC",
            $now, $now
        )) ?: [];
    }

    /** Most recently ended delegations (expired or revoked), newest first. */
    public static function get_expired_delegations(int $limit = 10): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_role_delegations
             WHERE ends_at IS NOT NULL AND ends_at < %s
             ORDER BY ends_at DESC LIMIT %d",
            current_time('mysql'), $limit
        )) ?: [];
    }

    /**
     * Delegate $role to $to_member_id. Fails (returns false) unless
     * $by_member_id genuinely holds $role or is bestuur — a delegation
     * can't be used to grant authority the delegator doesn't have — or
     * $by_admin is set (a WP admin, who may delegate any officer role and
     * may have no member record at all: $by_member_id is then 0).
     */
    public static function create_delegation(string $role, int $to_member_id, int $by_member_id, ?string $ends_at = null, bool $by_admin = false): bool {
        global $wpdb;
        $role = strtolower($role);
        if (!in_array($role, self::OFFICER_ROLES, true)) {
            return false;
        }
        if (!$by_admin) {
            $real_roles = self::get_member_roles($by_member_id);
            if (!in_array($role, $real_roles, true) && !in_array('bestuur', $real_roles, true)) {
                return false;
            }
        }

        return (bool) $wpdb->insert(
            "{$wpdb->prefix}avm_role_delegations",
            [
                'role'                    => $role,
                'delegated_to_member_id'  => $to_member_id,
                'delegated_by_member_id'  => $by_member_id,
                'starts_at'               => current_time('mysql'),
                'ends_at'                 => $ends_at ?: null,
            ],
            ['%s', '%d', '%d', '%s', $ends_at ? '%s' : null]
        );
    }

    public static function revoke_delegation(int $delegation_id): bool {
        global $wpdb;
        return (bool) $wpdb->update(
            "{$wpdb->prefix}avm_role_delegations",
            ['ends_at' => current_time('mysql')],
            ['id' => $delegation_id],
            ['%s'], ['%d']
        );
    }

    // The membership group that goes with each status; bezoekers are in
    // neither. GEMINI.md: status changes must keep leden/ex-leden in step.
    const STATUS_GROUPS = ['active' => 'leden', 'inactive' => 'ex-leden', 'visitor' => null];
    const STATUS_LABELS = ['active' => 'Lid', 'inactive' => 'Ex-lid', 'visitor' => 'Bezoeker'];

    /**
     * Put the member in exactly the group that matches their status (leden,
     * ex-leden or neither) and take them out of the other one. Called after
     * creating a person and whenever status can change (kenmerken such as
     * Overleden make a member inactive).
     */
    public static function sync_status_group(int $member_id): true|\WP_Error {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || empty($member->lldap_user_id)) {
            return new \WP_Error('avpvh_no_member', 'Lid niet gevonden.');
        }
        $target = self::STATUS_GROUPS[$member->status] ?? null;
        $groups = AVPVH_Directory::get_user_groups($member->lldap_user_id);
        if (is_wp_error($groups)) {
            return $groups;
        }
        $error = null;
        foreach (array_filter(self::STATUS_GROUPS) as $group) {
            $in = in_array($group, $groups, true);
            if ($group === $target && !$in) {
                $result = AVPVH_Directory::add_to_group($member->lldap_user_id, $group);
            } elseif ($group !== $target && $in) {
                $result = AVPVH_Directory::remove_from_group($member->lldap_user_id, $group);
            } else {
                continue;
            }
            if (is_wp_error($result) && !$error) {
                $error = $result;
            }
        }
        AVPVH_Directory::forget_groups($member->lldap_user_id);
        return $error ?? true;
    }

    /**
     * Only a real voorzitter (OpenLDAP group, not a delegation) or a WP admin
     * may appoint a new voorzitter, secretaris or penningmeester —
     * otherwise a temporary stand-in could make their own role permanent.
     */
    public static function can_appoint_officers(): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        $member = is_user_logged_in() ? avpvh_get_member_by_wp_user(get_current_user_id()) : null;
        return $member && in_array('voorzitter', self::get_member_roles((int) $member->id), true);
    }

    /**
     * Who can be appointed to an officer role: active members with a real
     * login. Placeholder @avpvh.local accounts (minors, see
     * AVPVH_Admin::handle_add_member()) can't log in, so are left out.
     */
    public static function get_officer_candidates(): array {
        return array_values(array_filter(
            AVPVH_DB::get_members(['status' => 'active']),
            static fn($m) => !empty($m->lldap_user_id)
                && !str_ends_with(strtolower((string) ($m->email ?? '')), '@avpvh.local')
        ));
    }

    /**
     * Add or remove a bestuurslid (OpenLDAP group "bestuur"). Only members who
     * qualify via get_officer_candidates() — active, with a real login —
     * can be added; anyone can be removed. Officers stay bestuur by
     * implication even when not in the group themselves.
     */
    public static function set_bestuur_member(int $member_id, bool $add): true|\WP_Error {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || empty($member->lldap_user_id)) {
            return new \WP_Error('avpvh_no_member', 'Lid niet gevonden.');
        }
        if ($add && !in_array($member_id, array_map(static fn($m) => (int) $m->id, self::get_officer_candidates()), true)) {
            return new \WP_Error('avpvh_not_eligible', 'Alleen actieve leden met een eigen login kunnen bestuurslid worden.');
        }

        $result = $add
            ? AVPVH_Directory::add_to_group($member->lldap_user_id, 'bestuur')
            : AVPVH_Directory::remove_from_group($member->lldap_user_id, 'bestuur');
        if (is_wp_error($result)) {
            return $result;
        }

        AVPVH_Directory::forget_groups($member->lldap_user_id);
        if (!$add) {
            self::mark_oud_bestuurder_if_left($member_id);
        }
        return true;
    }

    /**
     * Whoever leaves the bestuur keeps a lasting record of it as the
     * "oud-bestuurder" kenmerk. Called after a group change; does nothing
     * while the member still counts as bestuur (directly, or through an
     * officer role). The kenmerk is created on first use.
     */
    private static function mark_oud_bestuurder_if_left(int $member_id): void {
        if (in_array('bestuur', self::get_member_roles($member_id), true)) {
            return;
        }
        if (!AVPVH_DB::flag_exists('oud-bestuurder')) {
            AVPVH_DB::create_flag('oud-bestuurder', 'Oud-bestuurder');
        }
        AVPVH_DB::set_member_flag_by_slug($member_id, 'oud-bestuurder', true);
    }

    /**
     * Lay down $role (voorzitter, secretaris or penningmeester): $member_id
     * leaves that OpenLDAP group but stays an ordinary bestuurslid (added to
     * "bestuur" first, so they're never briefly outside the bestuur). The
     * role stays vacant until someone is appointed.
     */
    public static function step_down(string $role, int $member_id): true|\WP_Error {
        $role = strtolower($role);
        $member = AVPVH_DB::get_member($member_id);
        if (!in_array($role, self::OFFICER_ROLES, true) || !$member || empty($member->lldap_user_id)) {
            return new \WP_Error('avpvh_bad_input', 'Onbekende rol of lid.');
        }
        if (!in_array($role, self::get_member_roles($member_id), true)) {
            return new \WP_Error('avpvh_not_holder', 'Dit lid heeft deze rol niet.');
        }
        $added = AVPVH_Directory::add_to_group($member->lldap_user_id, 'bestuur');
        if (is_wp_error($added)) {
            return $added;
        }
        $removed = AVPVH_Directory::remove_from_group($member->lldap_user_id, $role);
        AVPVH_Directory::forget_groups($member->lldap_user_id);
        return is_wp_error($removed) ? $removed : true;
    }

    /**
     * Take $member_id out of the bestuur entirely — the "bestuur" group and
     * every officer group they're in — and end delegations to them. Used
     * when a member is geroyeerd (or gets any other kenmerk that makes them
     * inactive): a bestuurder can lose their place that way too.
     * Returns whether anything was removed.
     */
    public static function strip_bestuur_roles(int $member_id): bool {
        global $wpdb;
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || empty($member->lldap_user_id)) {
            return false;
        }
        $groups = AVPVH_Directory::get_user_groups($member->lldap_user_id);
        if (is_wp_error($groups)) {
            error_log("AVPVH_Roles: could not read groups of member {$member_id}: " . $groups->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
            return false;
        }

        $changed = false;
        $board_changed = false;
        $strip_groups = self::elevated_groups();
        foreach ($groups as $group) {
            if (!in_array(strtolower($group), $strip_groups, true)) {
                continue;
            }
            $removed = AVPVH_Directory::remove_from_group($member->lldap_user_id, $group);
            if (is_wp_error($removed)) {
                error_log("AVPVH_Roles: could not remove member {$member_id} from {$group}: " . $removed->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
                continue;
            }
            $changed = true;
            $board_changed = $board_changed || in_array(strtolower($group), self::ALL_ROLES, true);
        }

        $now = current_time('mysql');
        $ended = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}avm_role_delegations SET ends_at = %s
             WHERE delegated_to_member_id = %d AND (ends_at IS NULL OR ends_at > %s)",
            $now, $member_id, $now
        ));

        AVPVH_Directory::forget_groups($member->lldap_user_id);
        if ($board_changed) {
            self::mark_oud_bestuurder_if_left($member_id);
        }
        return $changed || $ended > 0;
    }

    /**
     * Appoint $to_member_id as the new $role (voorzitter, secretaris or
     * penningmeester): adds them to that OpenLDAP group, removes every other
     * current holder and ends active delegations of the role, so exactly
     * one person holds it afterwards. Adding happens first, so a failure
     * never leaves the role empty.
     */
    public static function appoint_officer(string $role, int $to_member_id): true|\WP_Error {
        global $wpdb;
        $role = strtolower($role);
        if (!in_array($role, self::OFFICER_ROLES, true)) {
            return new \WP_Error('avpvh_bad_role', 'Onbekende rol.');
        }
        $to = AVPVH_DB::get_member($to_member_id);
        if (!$to || empty($to->lldap_user_id)) {
            return new \WP_Error('avpvh_no_member', 'Lid niet gevonden.');
        }

        $previous = self::get_role_holders($role);
        $added = AVPVH_Directory::add_to_group($to->lldap_user_id, $role);
        if (is_wp_error($added)) {
            return $added;
        }

        $affected = [$to->lldap_user_id];
        $replaced = [];
        foreach ($previous as $holder) {
            if ((int) $holder->id === $to_member_id) {
                continue;
            }
            $removed = AVPVH_Directory::remove_from_group($holder->lldap_user_id, $role);
            if (is_wp_error($removed)) {
                error_log("AVPVH_Roles: {$role} appointment could not remove member {$holder->id}: " . $removed->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
            }
            $affected[] = $holder->lldap_user_id;
            $replaced[] = (int) $holder->id;
        }

        $now = current_time('mysql');
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}avm_role_delegations SET ends_at = %s
             WHERE role = %s AND (ends_at IS NULL OR ends_at > %s)",
            $now, $role, $now
        ));

        AVPVH_Directory::forget_groups(...$affected);
        foreach ($replaced as $member_id) {
            self::mark_oud_bestuurder_if_left($member_id);
        }
        return true;
    }

    /**
     * Every member currently holding $role for real (OpenLDAP group), for the
     * admin "who holds what" list. Uses AVPVH_Directory::get_all_group_memberships()
     * (one round-trip for every group) rather than a per-member lookup.
     */
    public static function get_role_holders(string $role, bool $include_implied = true): array {
        $role = strtolower($role);
        $memberships = AVPVH_Directory::get_all_group_memberships();
        if (is_wp_error($memberships)) {
            return [];
        }

        $holders = [];
        foreach ($memberships as $lldap_uid => $groups) {
            $names = array_map('strtolower', $groups);
            $has_role = in_array($role, $names, true)
                || ($include_implied && $role === 'bestuur' && array_intersect($names, self::OFFICER_ROLES));
            if (!$has_role) {
                continue;
            }
            $member = AVPVH_DB::get_member_by_lldap_uid($lldap_uid);
            if ($member) {
                $holders[] = $member;
            }
        }
        return $holders;
    }

    /**
     * The function e-mail address of a role or other function of the
     * association (AVPVH_Role_Emails: 'secretaris', 'penningmeester',
     * 'info', 'noreply', or an extra slug such as 'declaraties'). Without
     * an own address: the linked role's address, then the general contact
     * address; with $fallback false ''. Filter avpvh_role_email ($email, $slug).
     */
    public static function role_email(string $slug, bool $fallback = true): string {
        return AVPVH_Role_Emails::email($slug, $fallback);
    }

    public static function get_role_labels(): array {
        return [
            'bestuur'        => __('Bestuur', 'avpvh-members'),
            'voorzitter'     => __('Voorzitter', 'avpvh-members'),
            'secretaris'     => __('Secretaris', 'avpvh-members'),
            'penningmeester' => __('Penningmeester', 'avpvh-members'),
        ];
    }

    public static function get_role_label(string $role): string {
        $labels = self::get_role_labels();
        return $labels[strtolower($role)] ?? ucfirst($role);
    }

    public static function get_status_labels(): array {
        return [
            'active'   => __('Lid', 'avpvh-members'),
            'inactive' => __('Ex-lid', 'avpvh-members'),
            'visitor'  => __('Bezoeker', 'avpvh-members'),
        ];
    }

    public static function get_status_label(string $status): string {
        $labels = self::get_status_labels();
        return $labels[strtolower($status)] ?? ucfirst($status);
    }
}
