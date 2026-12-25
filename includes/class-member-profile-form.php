<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once __DIR__ . '/redirect.php';

class AVPVH_Member_Profile_Form {

    /** Query args that carry a one-off notice; stripped before redirecting back with a new one. */
    const NOTICE_ARGS = ['identity_added', 'identity_error', 'identity_removed', 'identity_primary', 'identity_requested', 'identity_email_sent', 'email_updated', 'email_error', 'mail_choice_saved', 'payment_opt_out_saved', 'relationship_error'];

    public function __construct() {
        add_shortcode('avpvh_member_profile', [$this, 'render_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_avpvh_save_member_profile', [$this, 'handle_save_profile']);
        add_action('admin_post_avpvh_remove_identity', [$this, 'handle_remove_identity']);
        add_action('admin_post_avpvh_make_primary_identity', [$this, 'handle_make_primary_identity']);
        add_action('admin_post_avpvh_request_identity', [$this, 'handle_request_identity']);
        add_action('admin_post_avpvh_save_mail_choice', [$this, 'handle_save_mail_choice']);
        add_action('admin_post_avpvh_add_relationship', [$this, 'handle_add_relationship']);
        add_action('admin_post_avpvh_remove_relationship', [$this, 'handle_remove_relationship']);
        add_action('admin_post_avpvh_set_payment_opt_out', [$this, 'handle_set_payment_opt_out']);
    }

    /**
     * Where a profile form action returns to: the page it came from, else the
     * profile page, without the previous action's notice.
     */
    public static function back_url(): string {
        $fallback = method_exists('AVPVH_Nav_Auth', 'profile_url') ? AVPVH_Nav_Auth::profile_url() : home_url('/member-profile/');
        return remove_query_arg(self::NOTICE_ARGS, AVPVH_Access::safe_same_site_redirect(wp_get_referer() ?: $fallback));
    }

    /**
     * Render member profile form shortcode.
     * Usage: [avpvh_member_profile]
     */
    public function render_shortcode(): string {
        if (!is_user_logged_in()) {
            return '<p style="color: red;">' . esc_html__('Log in om je profiel te bewerken.', 'avpvh-members') . '</p>';
        }

        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the profile to show; access is checked by resolve()
        [$member, $view] = AVPVH_Member_Profile_Page::resolve($own_member, absint(wp_unslash($_GET['member_id'] ?? 0)));
        if (!$member) {
            return '<p style="color: red;">' . esc_html__('Ledenprofiel niet gevonden.', 'avpvh-members') . '</p>';
        }

        ob_start();
        AVPVH_Member_Profile_Page::render($member, $own_member, $view);
        return ob_get_clean();
    }

    /**
     * Handle form submission via AJAX.
     */
    public function handle_save_profile(): void {
        check_ajax_referer('avpvh_member_profile', 'avpvh_nonce');

        if (!is_user_logged_in()) {
            wp_send_json_error(__('Je bent niet ingelogd.', 'avpvh-members'));
        }

        $member = $this->get_target_member_for_save();

        if (!$member) {
            wp_send_json_error(__('Ledenprofiel niet gevonden.', 'avpvh-members'));
        }

        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        $has_2fa = !class_exists('AVPVH_Access') || !method_exists('AVPVH_Access', 'current_session_has_2fa')
            || AVPVH_Access::current_session_has_2fa();
        $is_admin_edit = AVPVH_Roles::can_manage_members() && $has_2fa
            && !empty($_POST['member_id'])
            && (!$own_member || (int) $member->id !== (int) $own_member->id || array_key_exists('birth_date', $_POST));
        $member_data = $this->sanitize_member_data($_POST, $is_admin_edit);
        if (!$is_admin_edit && $own_member && (int) $member->id === (int) $own_member->id) {
            $member_data += self::own_birth_reduction($member, wp_unslash($_POST));
        }

        $emergency_member_id = absint(wp_unslash($_POST['emergency_member_id'] ?? 0));
        if ($emergency_member_id && !isset(self::emergency_candidates($member, $own_member)[$emergency_member_id])) {
            wp_send_json_error(__('Dit lid kan niet als noodcontact gekozen worden.', 'avpvh-members'));
        }
        // As a string, like the stored value, so the audit log only notes real changes.
        $member_data['emergency_member_id'] = $emergency_member_id ? (string) $emergency_member_id : null;

        // A name alone is no use in an emergency (a linked member brings
        // their own number). Only on the member's own profile: an admin or
        // housemate editing someone else usually doesn't know the number.
        // Refused only when the emergency contact itself is being changed:
        // a name stored earlier without a number must not block an
        // unrelated change, such as removing a phone number; that save goes
        // through with a warning instead.
        $is_own_profile = (int) ($member->wp_user_id ?? 0) === get_current_user_id();
        $missing_emergency_phone = $is_own_profile && !$emergency_member_id
            && $member_data['emergency_contact'] !== '' && $member_data['emergency_phone'] === '';
        if ($missing_emergency_phone && self::emergency_contact_changed($member, $member_data)) {
            wp_send_json_error([
                'message' => __('Niet opgeslagen: vul ook het telefoonnummer van je noodcontact in.', 'avpvh-members'),
                'field'   => 'emergency_phone',
            ]);
        }

        $address_data = null;
        $confirmed = false;
        if (!empty($_POST['street']) || !empty($_POST['postal_code'])) {
            $address_data = [
                'street' => sanitize_text_field(wp_unslash($_POST['street'] ?? '')),
                'house_number' => sanitize_text_field(wp_unslash($_POST['house_number'] ?? '')),
                'house_number_addition' => sanitize_text_field(wp_unslash($_POST['house_number_addition'] ?? '')),
                'postal_code' => sanitize_text_field(wp_unslash($_POST['postal_code'] ?? '')),
                'city' => sanitize_text_field(wp_unslash($_POST['city'] ?? '')),
                'country' => sanitize_text_field(wp_unslash($_POST['country'] ?? 'Nederland')),
            ];
            $confirmed = AVPVH_Roles::can_manage_members() && $has_2fa && !$is_own_profile;
            if ($confirmed) {
                AVPVH_Roles::require_address_household_admin((int) $member->id, (object) $address_data);
            }
        }

        try {
            // Save language preference if provided
            if (isset($_POST['user_locale'])) {
                $requested = sanitize_text_field(wp_unslash($_POST['user_locale']));
                // The locale is taken from the supported list, not from the
                // request, so the cookie and user meta only ever get a known value.
                $supported = array_keys(AVPVH_I18n::get_supported_locales());
                $index = array_search($requested, $supported, true);
                if ($index !== false) {
                    $chosen_locale = $supported[$index];
                    $target_wp_uid = !empty($member->wp_user_id) ? (int) $member->wp_user_id : get_current_user_id();
                    update_user_meta($target_wp_uid, 'locale', $chosen_locale);
                    if ($target_wp_uid === get_current_user_id()) {
                        AVPVH_I18n::remember_locale($chosen_locale);
                    }
                }
            }

            // Update member with audit trail
            if ($member_data) {
                $formats = array_fill(0, count($member_data), '%s');
                AVPVH_DB::update_member_with_audit(
                    $member->id,
                    $member_data,
                    $formats
                );

                // sanitize_member_data() always includes first_name/suffix/
                // last_name (unconditionally, whether or not they actually
                // changed), so there's no cheap way to tell if the name
                // specifically changed — just always re-sync displayName.
                // It's the only place in the plugin that ever pushes a name
                // to OpenLDAP, so without this, a name edit here would silently
                // drift from OpenLDAP until someone remembered the manual
                // sync button on Ledendetail.
                $updated_member = (object) array_merge((array) $member, $member_data);
                $result = AVPVH_Directory::update_user($member->lldap_user_id, ['display_name' => avpvh_format_name($updated_member)]);
                if (is_wp_error($result)) {
                    error_log("AVPVH_Member_Profile_Form: failed to sync displayName to OpenLDAP for member {$member->id}: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
                }
            }

            if ($address_data !== null) {
                // Self-service addresses grant household rights only after confirmation.
                AVPVH_DB::add_member_address((int) $member->id, $address_data, !$confirmed);
            }

            if ($missing_emergency_phone) {
                wp_send_json_success([
                    'message' => __('Profiel bijgewerkt. Let op: je noodcontact heeft nog geen telefoonnummer; vul dat hieronder aan.', 'avpvh-members'),
                    'field'   => 'emergency_phone',
                    'warning' => true,
                ]);
            }
            wp_send_json_success(__('Profiel succesvol bijgewerkt!', 'avpvh-members'));
        } catch (Exception $e) {
            wp_send_json_error($e->getMessage());
        }
    }

    /** Whether this save changes the emergency contact's name, number or linked member. */
    private static function emergency_contact_changed(object $member, array $data): bool {
        return (string) ($member->emergency_contact ?? '') !== $data['emergency_contact']
            || (string) ($member->emergency_phone ?? '') !== $data['emergency_phone']
            || (int) ($member->emergency_member_id ?? 0) !== (int) ($data['emergency_member_id'] ?? 0);
    }

    /**
     * Members that can be picked as $member's emergency contact, id => name:
     * the ledenlijst as the editor sees it (AVPVH_DB::get_members_with_address(),
     * so opted-out members and other people's minors are left out), minus
     * $member. The current link always stays selectable, even if that
     * member has since left the ledenlijst.
     */
    /** Members someone can pick as emergency contact: active members/admins see everyone with an address; visitors/ex-members only keep their current pick. */
    public static function emergency_candidates(object $member, ?object $own_member): array {
        $candidates = [];
        $admin = AVPVH_Roles::can_manage_members() && AVPVH_Access::current_session_has_2fa();
        $may_list_members = $admin
            || ($own_member && (!isset($own_member->status) || $own_member->status === 'active'));
        if ($may_list_members) {
            foreach (AVPVH_DB::get_members_with_address((int) ($own_member->id ?? 0), $admin) as $m) {
                if ((int) $m->id !== (int) $member->id) {
                    $candidates[(int) $m->id] = avpvh_format_name($m);
                }
            }
        }
        $current_id = (int) ($member->emergency_member_id ?? 0);
        if ($current_id && !isset($candidates[$current_id]) && ($current = AVPVH_DB::get_member($current_id))) {
            $candidates[$current_id] = avpvh_format_name($current);
        }
        return $candidates;
    }

    private function get_target_member_for_save(): ?object {
        $wp_user = wp_get_current_user();
        $own_member = AVPVH_DB::get_member_by_wp_user($wp_user->ID);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only called after check_ajax_referer() in the save handlers
        $member_id = absint(wp_unslash($_POST['member_id'] ?? 0));
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only called after check_ajax_referer() in the save handlers
        if (isset($_POST['member_id'])) {
            if ($member_id <= 0 || !self::can_edit_member($own_member, $member_id)) {
                wp_send_json_error(__('Geen toegang tot dit ledenprofiel.', 'avpvh-members'), 403);
            }
            return AVPVH_DB::get_member($member_id);
        }

        return $own_member;
    }

    /**
     * Member admins (AVPVH_Roles::can_manage_members()) can edit any non-elevated
     * member (and WP admins can edit anyone) once their session has completed 2FA;
     * everyone else can edit their own profile or a non-elevated household member's.
     */
    public static function can_edit_member(?object $own_member, int $target_member_id): bool {
        $is_self = $own_member && (int) $own_member->id === $target_member_id;
        if ($is_self) {
            return true;
        }
        $target_elevated = method_exists('AVPVH_Roles', 'member_has_elevated_access')
            && AVPVH_Roles::member_has_elevated_access($target_member_id);
        $has_2fa = !class_exists('AVPVH_Access') || !method_exists('AVPVH_Access', 'current_session_has_2fa')
            || AVPVH_Access::current_session_has_2fa();
        if (AVPVH_Roles::can_manage_members() && $has_2fa) {
            if (!$target_elevated || (function_exists('current_user_can') && current_user_can('manage_options'))) {
                return true;
            }
        }
        if ($target_elevated) {
            return false;
        }
        $household = $own_member ? AVPVH_DB::get_manageable_members((int) $own_member->id) : [];
        return in_array($target_member_id, array_map('intval', array_column($household, 'id')), true);
    }

    /**
     * Login identities (removing or changing the primary OpenLDAP mail) are
     * stricter than general profile fields: adults manage their own; a
     * household member may only manage a minor's (< 16); admins with 2FA follow
     * the elevated-target boundary.
     */
    private static function can_manage_identities(?object $own_member, object $target): bool {
        $target_id = (int) $target->id;
        if ($own_member && (int) $own_member->id === $target_id) {
            return true;
        }
        $target_elevated = method_exists('AVPVH_Roles', 'member_has_elevated_access')
            && AVPVH_Roles::member_has_elevated_access($target_id);
        $has_2fa = !class_exists('AVPVH_Access') || !method_exists('AVPVH_Access', 'current_session_has_2fa')
            || AVPVH_Access::current_session_has_2fa();
        if (AVPVH_Roles::can_manage_members() && $has_2fa) {
            if (!$target_elevated || (function_exists('current_user_can') && current_user_can('manage_options'))) {
                return true;
            }
        }
        if ($target_elevated || !AVPVH_DB::is_minor_member($target, 16, true)) {
            return false;
        }
        $household = $own_member ? AVPVH_DB::get_manageable_members((int) $own_member->id) : [];
        return in_array($target_id, array_map('intval', array_column($household, 'id')), true);
    }

    /**
     * Wider than can_edit_member() — also reaches a housemate's own partner
     * (AVPVH_DB::get_extended_household(), e.g. a child's girlfriend who
     * lives elsewhere), but only for requesting identity verification, not
     * for editing anything else. Deliberately kept separate from
     * can_edit_member() rather than widening it, since that would also open
     * up name/address/relationship editing for that wider circle.
     */
    public static function can_request_identity_only(?object $own_member, int $target_member_id): bool {
        if (!$own_member) {
            return false;
        }
        foreach (AVPVH_DB::get_extended_household((int) $own_member->id) as $m) {
            if ((int) $m->id === $target_member_id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove one of the member's login identities (self-service). Keeps at
     * least one identity, and e-mails the change to the person who made it
     * plus — if they edited a household member's profile rather than their
     * own — to the affected member too.
     */
    public function handle_remove_identity(): void {
        check_admin_referer('avpvh_remove_identity');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());

        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        if (!self::can_manage_identities($own_member, $member)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $identities = AVPVH_DB::get_member_identities($member_id);
        // A member: never the primary or the last verified login. A member
        // administrator may remove any address (see can_delete_identity()).
        $by_admin = AVPVH_Roles::can_manage_members();
        if (!AVPVH_DB::can_delete_identity($identities, $identity_id, $by_admin)) {
            wp_safe_redirect(add_query_arg(['member_id' => $member_id, 'identity_error' => 'last_identity'], self::back_url()));
            exit;
        }

        $removed = null;
        foreach ($identities as $identity) {
            if ((int) $identity->id === $identity_id) {
                $removed = $identity;
                break;
            }
        }

        if ($removed) {
            $removed_email = $removed->email;
            $removed_provider = $removed->provider;
            $done = $by_admin ? self::remove_identity_as_admin($member, $removed) : AVPVH_DB::delete_identity_by_id($member_id, $identity_id);
            if (!$done) {
                wp_die(esc_html__('Verwijderen is niet gelukt. Kies een ander primair adres als je dit adres als primair gebruikt. Probeer het anders later opnieuw.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 503]);
            }
            self::notify_identity_change($member, $own_member, 'verwijderd', $removed_provider, $removed_email);
        }

        wp_safe_redirect(add_query_arg(['member_id' => $member_id, 'identity_removed' => '1'], self::back_url()));
        exit;
    }

    /**
     * A member administrator removes an address. When it is the primary one,
     * another address of the member becomes primary first (a confirmed one
     * if there is one) and the directory's contact e-mail follows it; with
     * no other address left, the directory gets the placeholder, as when the
     * contact address is cleared. False when a step failed.
     */
    public static function remove_identity_as_admin(object $member, object $identity): bool {
        return (empty($identity->is_primary) || self::hand_over_primary($member, $identity))
            && AVPVH_DB::delete_identity_by_id((int) $member->id, (int) $identity->id, true);
    }

    /** Moves the primary role away from $identity before it is removed. */
    private static function hand_over_primary(object $member, object $identity): bool {
        $member_id = (int) $member->id;
        $next      = self::next_primary(AVPVH_DB::get_member_identities($member_id), (int) $identity->id);
        // Directory first: if the flag below then fails, the next login
        // re-marks the primary from the directory's address.
        $mail   = $next ? (string) $next->email : $member->lldap_user_id . '@avpvh.local';
        $result = AVPVH_Directory::update_user((string) $member->lldap_user_id, ['mail' => $mail]);
        if (is_wp_error($result)) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational directory failure, no address
            error_log("AVPVH_Member_Profile_Form: new contact e-mail for member {$member_id} not stored: " . $result->get_error_message());
            return false;
        }
        if ($next && !AVPVH_DB::set_primary_identity($member_id, (int) $next->id)) {
            return false;
        }
        AVPVH_DB::log_member_change($member_id, 'email', (string) $identity->email, $next ? $mail : null);
        return true;
    }

    /** The member's other own address to make primary, a confirmed one first, never a wrong one; null when there is none. */
    private static function next_primary(array $identities, int $leaving_id): ?object {
        $next = null;
        foreach ($identities as $row) {
            if ((int) $row->id === $leaving_id || !empty($row->alias_of) || !empty($row->is_incorrect)) {
                continue;
            }
            if (!$next || (!empty($row->verified_at) && empty($next->verified_at))) {
                $next = $row;
            }
        }
        return $next;
    }

    /**
     * Designate one of the member's identities as primary — self-service
     * equivalent of the admin's "Maak primair" button in Ledendetail. Also
     * pushes that address to the OpenLDAP account's own contact e-mail
     * (member-detail.php's "E-mail" field, used for correspondence, separate
     * from Inlogadressen/login), replacing whatever was there before — e.g.
     * an old address nobody uses for either purpose anymore.
     */
    public function handle_make_primary_identity(): void {
        check_admin_referer('avpvh_make_primary_identity');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $identity_id = absint(wp_unslash($_POST['identity_id'] ?? 0));
        $own_member  = AVPVH_DB::get_member_by_wp_user(get_current_user_id());

        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        if (!self::can_manage_identities($own_member, $member)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $target  = self::find_identity($member_id, $identity_id);
        $refusal = $target ? self::primary_refusal($target) : '';
        if ($refusal !== '') {
            avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, 'identity_error' => $refusal], self::back_url()));
        }

        if ($target) {
            if (!empty($target->alias_of) || !AVPVH_DB::set_primary_identity($member_id, $identity_id)) {
                wp_die(esc_html__('Dit adres kan niet als primair adres worden ingesteld.', 'avpvh-members'), '', ['response' => 400]);
            }
            $result = AVPVH_Directory::update_user($member->lldap_user_id, ['mail' => $target->email]);
            if (is_wp_error($result)) {
                error_log("AVPVH_Member_Profile_Form: failed to sync primary identity to OpenLDAP for member {$member_id}: " . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational failure log
            }
            self::notify_identity_change($member, $own_member, 'als primair adres ingesteld', $target->provider, $target->email);
        }

        wp_safe_redirect(add_query_arg(['member_id' => $member_id, 'identity_primary' => '1'], self::back_url()));
        exit;
    }

    /**
     * Saves which address gets club mail and which the newsletter
     * (AVPVH_DB::set_mail_choice()). Whoever may manage the member's login
     * addresses may do this; a member administrator may also pick an
     * unconfirmed address. An empty choice means the primary address.
     */
    public function handle_save_mail_choice(): void {
        check_admin_referer('avpvh_save_mail_choice');
        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }
        $member_id  = absint(wp_unslash($_POST['member_id'] ?? 0));
        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        $member     = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }
        if (!self::can_manage_identities($own_member, $member)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $by_admin = AVPVH_Roles::can_manage_members();
        $saved = true;
        foreach (AVPVH_DB::MAIL_PURPOSES as $purpose) {
            $identity_id = absint(wp_unslash($_POST['mail_' . $purpose] ?? 0));
            $saved = AVPVH_DB::set_mail_choice($member_id, $purpose, $identity_id ?: null, $by_admin) && $saved;
        }
        $notice = $saved ? ['mail_choice_saved' => '1'] : ['identity_error' => 'mail_choice'];
        avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id] + $notice, self::back_url()));
    }

    /** One of the member's identity rows by id, or null. */
    private static function find_identity(int $member_id, int $identity_id): ?object {
        foreach (AVPVH_DB::get_member_identities($member_id) as $identity) {
            if ((int) $identity->id === $identity_id) {
                return $identity;
            }
        }
        return null;
    }

    /** Why an address cannot become primary ('unverified', 'incorrect'), or '' when it can. */
    private static function primary_refusal(object $identity): string {
        if (empty($identity->verified_at)) {
            return 'unverified';
        }
        return empty($identity->is_incorrect) ? '' : 'incorrect';
    }

    /**
     * A household member (e.g. a spouse) asks another household member to
     * verify-and-add a new login e-mail. This only sends a request e-mail —
     * it never starts the OAuth flow itself, since only the target member
     * can complete that (see class-oauth.php). The link in the e-mail just
     * points at their own profile, where the real "Verifieer en voeg toe"
     * buttons render fresh for their own session once they're logged in.
     */
    public function handle_request_identity(): void {
        check_admin_referer('avpvh_request_identity');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member_id  = absint(wp_unslash($_POST['member_id'] ?? 0));
        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());

        $has_access = $member_id && (
            self::can_edit_member($own_member, $member_id)
            || self::can_request_identity_only($own_member, $member_id)
        );
        if (!$has_access) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member = AVPVH_DB::get_member($member_id);
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }

        if ($own_member && (int) $member->id === (int) $own_member->id) {
            wp_die(esc_html__('Je kunt geen verzoek naar jezelf sturen.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 400]);
        }

        $rate_key = 'avpvh_identity_request_rate_' . get_current_user_id() . '_' . $member_id;
        if (get_transient($rate_key)) {
            wp_die(esc_html__('Dit verzoek is al verstuurd. Probeer het later opnieuw.', 'avpvh-members'), '', ['response' => 429]);
        }
        set_transient($rate_key, 1, HOUR_IN_SECONDS);

        $requester_user = wp_get_current_user();
        $requester_name = $requester_user->display_name ?: $requester_user->user_login;
        $subject = __('AV Philips van Horne — vraag om e-mailadres te verifiëren', 'avpvh-members');
        // Links straight into Authelia's own reset-password flow with the
        // username field prefilled (see nginx-config: custom/authelia-custom.js
        // prefillResetUsername() + njs/authelia-nonce.js) — the member only
        // has to confirm the flow themselves, not first go find where to
        // start it. Authelia's users_filter matches on username OR mail, so
        // prefilling with the e-mail address works even though OpenLDAP's
        // actual username differs from it.
        // Without SSO: WordPress's own lost-password page.
        $reset_url = AVPVH_Nav_Auth::authelia_url() !== ''
            ? add_query_arg('username', rawurlencode($member->email), AVPVH_Nav_Auth::authelia_url() . '/reset-password/step1')
            : add_query_arg('user_login', rawurlencode($member->email), wp_lostpassword_url());
        $body = sprintf(
            /* translators: 1: requester name, 2: e-mail address, 3: requester name, 4: link */ __("%1\$s heeft dit e-mailadres (%2\$s) toegevoegd aan jouw profiel bij AV Philips van Horne en vraagt of je het wilt verifiëren als inlogmethode.\n\nAlleen jij kunt dit zelf afronden — %3\$s kan dit niet namens jou doen. Klik hieronder om het adres te verifiëren en een wachtwoord in te stellen:\n%4\$s\n\nWas dit geen terecht verzoek? Dan hoef je niets te doen.", 'avpvh-members'),
            esc_html($requester_name),
            $member->email,
            esc_html($requester_name),
            $reset_url
        );
        wp_mail($member->email, $subject, $body);
        set_transient(self::identity_request_transient_key($member_id), get_current_user_id(), 3 * DAY_IN_SECONDS);

        wp_safe_redirect(add_query_arg(['member_id' => $member_id, 'identity_requested' => '1'], self::back_url()));
        exit;
    }

    public function handle_add_relationship(): void {
        check_admin_referer('avpvh_add_relationship');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member_id         = absint(wp_unslash($_POST['member_id'] ?? 0));
        $related_member_id = absint(wp_unslash($_POST['related_member_id'] ?? 0));
        $label_id           = absint(wp_unslash($_POST['label_id'] ?? 0));
        $valid_from         = sanitize_text_field(wp_unslash($_POST['valid_from'] ?? '')) ?: null;
        $valid_until        = sanitize_text_field(wp_unslash($_POST['valid_until'] ?? '')) ?: null;

        // Picking an activity ("een kamp of weekend") is an alternative to
        // typing dates by hand — its real start/end date becomes the
        // relationship's validity period (e.g. temporary voogdij for the
        // activity's duration), overriding whatever was typed manually.
        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));
        if ($activity_id) {
            $activity = AVPVH_DB::get_activity($activity_id);
            if ($activity) {
                $valid_from  = $activity->start_date ?: $valid_from;
                $valid_until = $activity->end_date ?: $valid_until;
            }
        }

        // Only the board: a relationship can give rights over another member.
        if (!$member_id || !AVPVH_Roles::can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        AVPVH_Roles::require_elevated_target_admin($member_id);
        AVPVH_Roles::require_elevated_target_admin($related_member_id);
        $label_ids = array_map('intval', array_column(AVPVH_DB::get_relationship_labels(), 'id'));
        $valid_date = static function (?string $date): bool {
            if ($date === null) {
                return true;
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            return $parsed && $parsed->format('Y-m-d') === $date;
        };
        if (!$related_member_id || $member_id === $related_member_id
            || !AVPVH_DB::get_member($member_id) || !AVPVH_DB::get_member($related_member_id)
            || !in_array($label_id, $label_ids, true)
            || !$valid_date($valid_from) || !$valid_date($valid_until)
            || ($valid_from && $valid_until && $valid_from > $valid_until)
            || ($activity_id && !$activity)) {
            wp_die(esc_html__('Ongeldige relatie.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 400]);
        }

        $duplicate = AVPVH_DB::relationship_exists($member_id, $related_member_id, $label_id, $valid_from, $valid_until);
        $saved = !$duplicate && AVPVH_DB::add_relationship(
            $member_id, $related_member_id, $label_id,
            $valid_from, $valid_until, '', get_current_user_id()
        );

        $status = $saved ? 'relationship_added' : ($duplicate ? 'relationship_duplicate' : 'relationship_error');
        wp_safe_redirect(add_query_arg(
            ['member_id' => $member_id, $status => '1'],
            self::back_url()
        ));
        exit;
    }

    /**
     * An adult living elsewhere stops (or allows again) their parent, or
     * their partner's parents, paying their open items. Only the member
     * themselves or the board (with 2FA).
     */
    public function handle_set_payment_opt_out(): void {
        check_admin_referer('avpvh_set_payment_opt_out');
        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }
        $member_id       = absint(wp_unslash($_POST['member_id'] ?? 0));
        $relationship_id = absint(wp_unslash($_POST['relationship_id'] ?? 0));
        $opt_out         = absint(wp_unslash($_POST['opt_out'] ?? 0)) === 1;
        $member          = $member_id ? AVPVH_DB::get_member($member_id) : null;
        if (!$member) {
            wp_die(esc_html__('Lid niet gevonden.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 404]);
        }
        if (!self::may_set_payment_opt_out($member_id)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }
        $rel = current(array_filter(AVPVH_DB::get_relationships($member_id), static fn($r) => (int) $r->id === $relationship_id));
        $saved = $rel && AVPVH_DB::payment_opt_out_kind($member, $rel) !== ''
            && AVPVH_DB::set_payment_opt_out($relationship_id, $member_id, $opt_out);
        avpvh_safe_redirect_exit(add_query_arg(['member_id' => $member_id, $saved ? 'payment_opt_out_saved' : 'relationship_error' => '1'], self::back_url()));
    }

    /** The member themselves, or the board with 2FA. */
    private static function may_set_payment_opt_out(int $member_id): bool {
        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        if ($own_member && (int) $own_member->id === $member_id) {
            return true;
        }
        $has_2fa = !class_exists('AVPVH_Access') || AVPVH_Access::current_session_has_2fa();
        if (!AVPVH_Roles::can_manage_members() || !$has_2fa) {
            return false;
        }
        AVPVH_Roles::require_elevated_target_admin($member_id);
        return true;
    }

    public function handle_remove_relationship(): void {
        check_admin_referer('avpvh_remove_relationship');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $member_id        = absint(wp_unslash($_POST['member_id'] ?? 0));
        $relationship_id  = absint(wp_unslash($_POST['relationship_id'] ?? 0));

        if (!$member_id || !AVPVH_Roles::can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        AVPVH_Roles::require_elevated_target_admin($member_id);
        $relationship = AVPVH_DB::get_relationship($relationship_id);
        if (!$relationship || !in_array($member_id, [(int) $relationship->member_id, (int) $relationship->related_member_id], true)) {
            wp_die(esc_html__('Ongeldige relatie.', 'avpvh-members'), '', ['response' => 400]);
        }
        AVPVH_Roles::require_elevated_target_admin((int) $relationship->member_id);
        AVPVH_Roles::require_elevated_target_admin((int) $relationship->related_member_id);
        $removed = $relationship_id && AVPVH_DB::remove_relationship($relationship_id, $member_id);

        wp_safe_redirect(add_query_arg(['member_id' => $member_id, $removed ? 'relationship_removed' : 'relationship_error' => '1'], self::back_url()));
        exit;
    }

    /**
     * E-mails everyone who should know an identity changed: the person who
     * made the change, and — only when they edited someone else's profile —
     * the affected member as well, at their remaining identities. For a
     * successful *add* specifically, also notifies whoever requested it via
     * handle_request_identity() (if anyone did, within the request's 3-day
     * window) — adding is self-only (see class-oauth.php), so that's the
     * only way a requester learns it actually happened.
     */
    private static function provider_label(string $provider): string {
        $provider_labels = [
            'email'     => __('e-mailadres', 'avpvh-members'),
            'google'    => __('Google-account', 'avpvh-members'),
            'microsoft' => __('Microsoft-account', 'avpvh-members'),
        ];
        return $provider_labels[$provider] ?? $provider;
    }

    /**
     * A Google or Microsoft account was linked while signing in, proven only
     * by a code sent to $email (which may be an alias). Nobody is logged in
     * yet, so there is no actor: tell every own (non-alias) address of the
     * member, so a link made through a borrowed mailbox does not go unseen.
     */
    public static function notify_login_linked_by_code(object $member, string $provider, string $email): void {
        $subject = __('AV Philips van Horne — inloggegevens gewijzigd', 'avpvh-members');
        $body = sprintf(
            /* translators: 1: login method (Google-account/Microsoft-account), 2: e-mail address the code was sent to */
            __("Er is zojuist een %1\$s gekoppeld aan jouw profiel, met een code die naar %2\$s is gestuurd. Je kunt nu met dat account inloggen.\n\nWas jij dit niet? Neem dan contact op met het bestuur.", 'avpvh-members'),
            self::provider_label($provider),
            $email
        );
        foreach (AVPVH_DB::get_member_identities((int) $member->id) as $identity) {
            if (empty($identity->alias_of) && empty($identity->is_incorrect)) {
                wp_mail($identity->email, $subject, $body);
            }
        }
    }

    public static function notify_identity_change(object $member, ?object $actor_member, string $action, string $provider, string $email, ?\WP_User $actor_user = null): void {
        $provider_label = self::provider_label($provider);
        $member_name = avpvh_format_name($member);

        $actor_user = $actor_user ?: wp_get_current_user();
        $is_self = $actor_member && (int) $actor_member->id === (int) $member->id;

        $subject = __('AV Philips van Horne — inloggegevens gewijzigd', 'avpvh-members');
        $body_actor = sprintf(
            /* translators: 1: login method, 2: e-mail address, 3: toegevoegd/verwijderd, 4: member name */ __("Er is zojuist een %1\$s (%2\$s) %3\$s bij het profiel van %4\$s.\n\nWas jij dit niet? Neem dan contact op met het bestuur.", 'avpvh-members'),
            $provider_label,
            $email,
            $action,
            $member_name
        );
        wp_mail($actor_user->user_email, $subject, $body_actor);

        if (!$is_self) {
            $body_member = sprintf(
                /* translators: 1: login method, 2: e-mail address, 3: toegevoegd/verwijderd, 4: name of who did it */ __("Er is zojuist een %1\$s (%2\$s) %3\$s bij jouw profiel door %4\$s.\n\nWas jij dit niet? Neem dan contact op met het bestuur.", 'avpvh-members'),
                $provider_label,
                $email,
                $action,
                esc_html($actor_user->display_name ?: $actor_user->user_login)
            );
            foreach (AVPVH_DB::get_member_identities((int) $member->id) as $identity) {
                if (empty($identity->alias_of) && empty($identity->is_incorrect)) {
                    wp_mail($identity->email, $subject, $body_member);
                }
            }
        }

        if ($action === 'toegevoegd') {
            $requester_id = get_transient(self::identity_request_transient_key((int) $member->id));
            if ($requester_id && (int) $requester_id !== (int) $actor_user->ID) {
                delete_transient(self::identity_request_transient_key((int) $member->id));
                $requester_user = get_userdata((int) $requester_id);
                if ($requester_user) {
                    $body_requester = sprintf(
                        /* translators: 1: login method, 2: e-mail address, 3: member name */ __("Je verzoek is opgevolgd: er is zojuist een %1\$s (%2\$s) toegevoegd aan het profiel van %3\$s.", 'avpvh-members'),
                        $provider_label,
                        $email,
                        $member_name
                    );
                    wp_mail($requester_user->user_email, $subject, $body_requester);
                }
            }
        }
    }

    private static function identity_request_transient_key(int $member_id): string {
        return 'avpvh_identity_request_' . $member_id;
    }

    /**
     * Fields every member (or a household member editing on their behalf)
     * may update themselves; admin-only fields (baptism name, birth date)
     * are added on top for the admin edit screen.
     */
    // Passport name must read exactly as printed in the passport — no
    // parenthetical nicknames/notes (a leftover habit from the old,
    // free-text doopnaam field this was merged from).
    private static function strip_brackets(string $value): string {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[()\[\]{}]/', '', $value)));
    }

    /** Free-typed "s j m", "SJM", "S.J.M." all become the one canonical "S.J.M." — so stored initials compare reliably against a passport name's derived initials, and against bank-export text (avpvh-bookkeeping normalizes both the same way before comparing). */
    private static function normalize_initials(string $raw): string {
        $letters = preg_replace('/[^A-Za-z]/', '', $raw);
        if ($letters === '') {
            return '';
        }
        return implode('.', str_split(mb_strtoupper($letters))) . '.';
    }

    private function sanitize_member_data(array $data, bool $is_admin): array {
        $fields = [
            'first_name' => sanitize_text_field($data['first_name'] ?? ''),
            'suffix' => sanitize_text_field($data['suffix'] ?? ''),
            'last_name' => sanitize_text_field($data['last_name'] ?? ''),
            'passport_name' => self::strip_brackets(sanitize_text_field($data['passport_name'] ?? '')),
            'initials' => self::normalize_initials(sanitize_text_field($data['initials'] ?? '')),
            'phone' => sanitize_text_field($data['phone'] ?? ''),
            'mobile' => sanitize_text_field($data['mobile'] ?? ''),
            'emergency_contact' => sanitize_text_field($data['emergency_contact'] ?? ''),
            'emergency_relation' => sanitize_text_field($data['emergency_relation'] ?? ''),
            'emergency_phone' => sanitize_text_field($data['emergency_phone'] ?? ''),
            'emergency_address' => sanitize_text_field($data['emergency_address'] ?? ''),
            'diet' => sanitize_text_field($data['diet'] ?? ''),
        ];

        if ($is_admin) {
            [$fields['birth_date'], $fields['birth_year']] = self::parse_birth_date(sanitize_text_field($data['birth_date'] ?? ''));
            $fields['birth_place'] = mb_substr(sanitize_text_field($data['birth_place'] ?? ''), 0, 100);
            if (isset($data['is_student'])) {
                $fields['is_student'] = (int) ((string) $data['is_student'] === '1');
                $fields['non_student_confirmed'] = (int) ($data['is_student'] === 'no');
            }
        }

        return $fields;
    }

    /**
     * Whether $member may shorten their own birth date to the year or
     * remove it: only when they are certainly 26 or older. Below 26 the
     * contribution and the student review need the exact age; above it
     * "adult" is enough, which is also what no birth date at all means.
     */
    public static function may_reduce_birth(object $member): bool {
        if (!empty($member->birth_date)) {
            $birth = new DateTimeImmutable((string) $member->birth_date);
            return $birth->diff(new DateTimeImmutable(current_time('Y-m-d')))->y >= 26;
        }
        // With only the year, the birthday may still be ahead this year.
        return !empty($member->birth_year) && (int) current_time('Y') - (int) $member->birth_year > 26;
    }

    /**
     * The member's own choice to keep less of their birth details:
     * birth_keep 'year' (date to year) or 'none' (remove date and year),
     * and birth_place_remove. Only ever removes data, never adds it.
     */
    private static function own_birth_reduction(object $member, array $data): array {
        $fields = [];
        $keep = (string) ($data['birth_keep'] ?? '');
        $has_date = !empty($member->birth_date);
        // 'year' changes only a full date; 'none' also a stored year.
        if ((($keep === 'year' && $has_date) || $keep === 'none') && self::may_reduce_birth($member)) {
            $fields['birth_date'] = null;
            $fields['birth_year'] = $keep === 'year' ? (int) substr((string) $member->birth_date, 0, 4) : null;
        }
        if (!empty($data['birth_place_remove']) && (string) ($member->birth_place ?? '') !== '') {
            $fields['birth_place'] = '';
        }
        return $fields;
    }

    /**
     * The Geboortedatum field accepts either a full "JJJJ-MM-DD" or, when
     * the exact date is genuinely unknown, just a year — real but
     * imprecise beats avpvh-bookkeeping's "no birth date at all, assume
     * adult" fallback. Returns [birth_date, birth_year], always exactly
     * one of the two non-null (or both null for an empty/invalid input) —
     * the two columns are mutually exclusive, never both set at once.
     * Shared with the "Nieuwe persoon" form (AVPVH_Admin::handle_add_member()).
     */
    public static function parse_birth_date(string $raw): array {
        $raw = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? [$raw, null] : [null, null];
        }
        if (preg_match('/^(\d{4})$/', $raw, $m)) {
            $year = (int) $m[1];
            if ($year >= 1900 && $year <= (int) current_time('Y')) {
                return [null, $year];
            }
        }
        return [null, null];
    }

    /**
     * Enqueue form assets.
     */
    public function enqueue_assets(): void {
        if (is_singular() && has_shortcode(get_post()->post_content ?? '', 'avpvh_member_profile')) {
            wp_enqueue_style(
                'avpvh-registration',
                plugin_dir_url(dirname(__FILE__)) . 'assets/registration.css',
                [],
                avpvh_asset_version('assets/registration.css')
            );

            wp_enqueue_script(
                'avpvh-registration',
                plugin_dir_url(dirname(__FILE__)) . 'assets/registration.js',
                ['jquery'],
                avpvh_asset_version('assets/registration.js'),
                true
            );

            $reg_config = wp_json_encode([
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'strings' => [
                    'saving'  => __('Bezig met opslaan...', 'avpvh-members'),
                    'success' => __('Profiel succesvol bijgewerkt!', 'avpvh-members'),
                    'error'   => __('Er is een fout opgetreden.', 'avpvh-members'),
                    'failed'  => __('Opslaan van het profiel is mislukt. Probeer het opnieuw.', 'avpvh-members'),
                ],
            ]);
            add_action('wp_footer', function () use ($reg_config) {
                wp_print_inline_script_tag($reg_config, ['type' => 'application/json', 'id' => 'avpvh-registration-config']);
            });
            AVPVH_Address_Entry_Check::enqueue();
        }
    }
}
