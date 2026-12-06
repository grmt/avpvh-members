<?php
defined('ABSPATH') || exit;

/**
 * Self-service registration and participation editing for activities whose
 * online registration is open (or the current camp activity).
 * Usage: [avpvh_activiteit_deelname] or [avpvh_activiteit_deelname activity_id="6"]
 *
 * Same household-edit authorization model as AVPVH_Member_Profile_Form:
 * a member may edit their own participation, or that of anyone in their
 * household, via a ?member_id= query param.
 */
class AVPVH_Activity_Participation_Form {

    public function __construct() {
        add_shortcode('avpvh_activiteit_deelname', [$this, 'render_shortcode']);
        add_action('admin_post_avpvh_save_own_participation', [$this, 'handle_save']);
    }

    /** URL of the online activity registration page, optionally targeting an activity. */
    public static function registration_url(int $activity_id = 0): string {
        $page = function_exists('get_page_by_path')
            ? (get_page_by_path('leden/inschrijven') ?? get_page_by_path('inschrijven'))
            : null;
        $url = $page && function_exists('get_permalink')
            ? (string) get_permalink($page)
            : home_url('/leden/inschrijven/');
        return $activity_id > 0 ? add_query_arg('activity_id', $activity_id, $url) : $url;
    }

    /** Whether $activity accepts self-service registration right now. */
    private static function is_allowed_activity(?object $activity): bool {
        if (!$activity) {
            return false;
        }
        if (method_exists('AVPVH_DB', 'is_registration_open') && AVPVH_DB::is_registration_open($activity)) {
            return true;
        }
        $camp = AVPVH_DB::get_current_camp_activity();
        return $camp !== null && (int) $camp->id === (int) $activity->id;
    }

    /** @param array<string, string>|string $atts */
    public function render_shortcode($atts = []): string {
        $atts = is_array($atts) ? $atts : [];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only activity selection
        $requested_id = absint($atts['activity_id'] ?? wp_unslash($_GET['activity_id'] ?? 0));

        if (!is_user_logged_in()) {
            $login_url = add_query_arg(
                'redirect_to',
                self::registration_url($requested_id),
                home_url('/avpvh-login/')
            );
            return '<p>' . esc_html__('Je moet ingelogd zijn om je in te schrijven of je deelname te wijzigen.', 'avpvh-members')
                . ' <a href="' . esc_url($login_url) . '">' . esc_html__('Inloggen', 'avpvh-members') . '</a></p>';
        }

        $own_member = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        if (!$own_member) {
            return '<p>' . esc_html__('Geen lidprofiel gevonden.', 'avpvh-members') . '</p>';
        }
        if ($own_member->status !== 'active' && !AVPVH_Roles::can_manage_activities()) {
            return '<p>' . esc_html__('Dit formulier is alleen beschikbaar voor actieve leden.', 'avpvh-members') . '</p>';
        }

        $open_activities = method_exists('AVPVH_DB', 'get_registration_activities')
            ? AVPVH_DB::get_registration_activities()
            : [];

        if ($requested_id > 0 && method_exists('AVPVH_DB', 'get_activity')) {
            $activity = AVPVH_DB::get_activity($requested_id);
            if (!self::is_allowed_activity($activity)) {
                return '<p>' . esc_html__('De inschrijving voor deze activiteit is niet (meer) geopend.', 'avpvh-members') . '</p>';
            }
        } elseif ($open_activities) {
            $activity = $open_activities[0];
        } else {
            $activity = AVPVH_DB::get_current_camp_activity();
        }

        if (!$activity) {
            return '<p>' . esc_html__('Er is nog geen activiteit beschikbaar om je voor in te schrijven.', 'avpvh-members') . '</p>';
        }

        $member = $this->get_target_member($own_member);
        $huisgenoten = AVPVH_DB::get_manageable_members((int) $own_member->id);

        $participation = AVPVH_DB::get_participation((int) $member->id, (int) $activity->id);
        $days = $participation ? AVPVH_DB::get_participation_days((int) $participation->id) : [];

        $type_name = (string) ($activity->type_name ?? '');
        $is_camp = $type_name === '' || $type_name === 'Kamp';
        $is_multiday = $is_camp || (!empty($activity->start_date) && !empty($activity->end_date) && $activity->start_date !== $activity->end_date);

        $date_range = [];
        if ($is_multiday && !empty($activity->start_date) && !empty($activity->end_date)) {
            $cursor = new DateTime($activity->start_date);
            $end = new DateTime($activity->end_date);
            while ($cursor <= $end) {
                $date_range[] = $cursor->format('Y-m-d');
                $cursor->modify('+1 day');
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag after redirect
        $updated = !empty($_GET['activiteit_updated']);
        $period = class_exists('AVPVH_Activity_List') && method_exists('AVPVH_Activity_List', 'period')
            ? AVPVH_Activity_List::period($activity)
            : '';

        ob_start();
        ?>
        <div class="avpvh-activiteit-deelname">
            <?php if (count($open_activities) > 1 && empty($atts['activity_id'])) : ?>
                <p>
                    <label for="avpvh-activiteit-select"><?php esc_html_e('Activiteit:', 'avpvh-members'); ?></label>
                    <select id="avpvh-activiteit-select" data-avpvh-navigate>
                        <?php foreach ($open_activities as $option) :
                            $option_url = add_query_arg('activity_id', (int) $option->id);
                        ?>
                            <option value="<?php echo esc_url($option_url); ?>" <?php selected((int) $option->id, (int) $activity->id); ?>>
                                <?php echo esc_html($option->name . ' (' . $option->year . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
            <?php endif; ?>

            <h2><?php echo esc_html($activity->name . ' ' . $activity->year); ?></h2>

            <?php if ($period !== '') : ?>
                <p class="avpvh-activiteit-deelname-meta"><?php echo esc_html($period); ?></p>
            <?php endif; ?>

            <?php if (count($huisgenoten) > 1) : ?>
                <p>
                    <label for="avpvh-activiteit-member-select"><?php esc_html_e('Voor wie:', 'avpvh-members'); ?></label>
                    <select id="avpvh-activiteit-member-select" data-avpvh-navigate>
                        <?php foreach ($huisgenoten as $h) :
                            $url = add_query_arg('member_id', $h->id);
                        ?>
                            <option value="<?php echo esc_url($url); ?>" <?php selected((int) $h->id, (int) $member->id); ?>>
                                <?php echo esc_html(avpvh_format_name($h, 'list')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
            <?php endif; ?>

            <?php if ($updated) : ?>
                <p style="color:green"><?php esc_html_e('Je deelname is opgeslagen.', 'avpvh-members'); ?></p>
            <?php elseif ($participation) : ?>
                <p><?php esc_html_e('Je bent ingeschreven voor deze activiteit. Je kunt je gegevens hieronder aanpassen.', 'avpvh-members'); ?></p>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('avpvh_save_own_participation'); ?>
                <input type="hidden" name="action" value="avpvh_save_own_participation">
                <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity->id); ?>">
                <input type="hidden" name="member_id" value="<?php echo esc_attr($member->id); ?>">
                <input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr(remove_query_arg('activiteit_updated')); ?>">

                <?php if ($is_multiday) : ?>
                    <p>
                        <label for="nights"><?php esc_html_e('Aantal nachten', 'avpvh-members'); ?></label><br>
                        <input type="number" id="nights" name="nights" min="0" value="<?php echo esc_attr($participation->nights ?? ''); ?>">
                    </p>
                <?php endif; ?>
                <?php if ($is_camp) : ?>
                    <p>
                        <label><input type="checkbox" name="nawacht" value="1" <?php checked(!empty($participation->nawacht)); ?>> <?php esc_html_e('Ik doe nawacht', 'avpvh-members'); ?></label>
                    </p>
                <?php endif; ?>
                <p>
                    <label for="diet"><?php esc_html_e('Dieetwensen', 'avpvh-members'); ?></label><br>
                    <input type="text" id="diet" name="diet" value="<?php echo esc_attr($participation->diet ?? ''); ?>">
                </p>
                <p>
                    <label for="notes"><?php esc_html_e('Opmerkingen', 'avpvh-members'); ?></label><br>
                    <textarea id="notes" name="notes" rows="3"><?php echo esc_textarea($participation->notes ?? ''); ?></textarea>
                </p>

                <?php if ($date_range) : ?>
                    <p><strong><?php esc_html_e('Welke dagen ben je aanwezig?', 'avpvh-members'); ?></strong></p>
                    <ul class="avpvh-activiteit-deelname-dagen">
                        <?php foreach ($date_range as $date) : ?>
                            <li>
                                <label>
                                    <input type="checkbox" name="day[<?php echo esc_attr($date); ?>]" value="n" <?php checked(($days[$date] ?? '') === 'n'); ?>>
                                    <?php echo esc_html(date_i18n('D j-n', strtotime($date))); ?>
                                </label>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <p><button type="submit" class="button"><?php echo $participation ? esc_html__('Opslaan', 'avpvh-members') : esc_html__('Inschrijven', 'avpvh-members'); ?></button></p>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    public function handle_save(): void {
        check_admin_referer('avpvh_save_own_participation');

        if (!is_user_logged_in()) {
            wp_die(esc_html__('Je moet ingelogd zijn.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $own_member  = AVPVH_DB::get_member_by_wp_user(get_current_user_id());
        $member_id   = absint(wp_unslash($_POST['member_id'] ?? 0));
        $activity_id = absint(wp_unslash($_POST['activity_id'] ?? 0));

        if (!$own_member || ($own_member->status !== 'active' && !AVPVH_Roles::can_manage_activities()) || !$this->can_edit_member($own_member, $member_id)) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        // Self-service edits only apply to activities with open registration
        // (or the current camp), never closed or historical activities.
        $activity = method_exists('AVPVH_DB', 'get_activity')
            ? AVPVH_DB::get_activity($activity_id)
            : AVPVH_DB::get_current_camp_activity();
        if (!self::is_allowed_activity($activity) || (int) $activity->id !== $activity_id) {
            wp_die(esc_html__('Deze activiteit kan niet meer via dit formulier worden gewijzigd.', 'avpvh-members'), esc_html__('Fout', 'avpvh-members'), ['response' => 403]);
        }

        $allowed_dates = [];
        if (!empty($activity->start_date) && !empty($activity->end_date)) {
            $cursor = new DateTime($activity->start_date);
            $end = new DateTime($activity->end_date);
            $guard = 0;
            while ($cursor <= $end && $guard < 62) {
                $allowed_dates[$cursor->format('Y-m-d')] = true;
                $cursor->modify('+1 day');
                $guard++;
            }
        }
        $max_nights = $allowed_dates ? count($allowed_dates) : 31;

        $nights = '';
        if (isset($_POST['nights']) && $_POST['nights'] !== '') {
            $nights = min(absint(wp_unslash($_POST['nights'])), $max_nights);
        }

        $fields = [
            'nights'  => $nights,
            'nawacht' => !empty($_POST['nawacht']),
            'diet'    => sanitize_text_field(wp_unslash($_POST['diet'] ?? '')),
            'notes'   => sanitize_textarea_field(wp_unslash($_POST['notes'] ?? '')),
        ];
        $participation_id = AVPVH_DB::save_participation($member_id, $activity_id, $fields);

        $days = [];
        foreach ((array) wp_unslash($_POST['day'] ?? []) as $date => $status) {
            $date = sanitize_text_field((string) $date);
            $status = sanitize_text_field((string) $status);
            if (isset($allowed_dates[$date]) && $status === 'n') {
                $days[$date] = 'n';
            }
        }
        AVPVH_DB::save_participation_days($participation_id, $days);

        $redirect = AVPVH_Access::safe_same_site_redirect(wp_get_referer() ?: home_url('/'));
        wp_safe_redirect(add_query_arg('activiteit_updated', '1', $redirect));
        exit;
    }

    private function get_target_member(object $own_member): object {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only household member selection
        $member_id = absint(wp_unslash($_GET['member_id'] ?? 0));
        if ($member_id > 0 && $this->can_edit_member($own_member, $member_id)) {
            $member = AVPVH_DB::get_member($member_id);
            if ($member) {
                return $member;
            }
        }
        return $own_member;
    }

    private function can_edit_member(object $own_member, int $target_member_id): bool {
        if ($target_member_id <= 0 || !AVPVH_DB::get_member($target_member_id)) {
            return false;
        }
        if (AVPVH_Roles::can_manage_activities() && AVPVH_Access::current_session_has_2fa()) {
            return true;
        }
        foreach (AVPVH_DB::get_manageable_members((int) $own_member->id) as $m) {
            if ((int) $m->id === $target_member_id) {
                return true;
            }
        }
        return false;
    }
}
