<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/** A review of member data only. Accounting remains responsible for all rates and fees. */
final class AVPVH_Student_Review {
    /** Use the same age reference dates as the contribution and camp calculations. */
    public static function rules(string $today): array {
        if (!method_exists('AVBK_DB', 'get_student_activity_rate')) {
            return [];
        }
        $year = (int) substr($today, 0, 4);
        $rules = [];
        foreach (AVPVH_DB::get_activities() as $activity) {
            if ((int) $activity->year !== $year || !in_array($activity->type_name, ['Contributie', 'Kamp'], true)) {
                continue;
            }
            $rate = AVBK_DB::get_student_activity_rate((int) $activity->id);
            if (!$rate) {
                continue;
            }
            // An unbounded student row may have no starting age. Use the
            // open-ended adult bracket in that case, never the youngest child band.
            $min = (int) $rate->min_age;
            if ($min < 1) {
                $adult = AVBK_DB::get_adult_activity_rate((int) $activity->id);
                $min = (int) ($adult->min_age ?? 0);
            }
            if ($min > 0 && $min < 26) {
                // A camp counts age on its first day; contribution on 1 January.
                $date = $year . '-01-01';
                if ($activity->type_name === 'Kamp') {
                    $date = $activity->start_date ?: $today;
                }
                $rules[] = ['name' => $activity->type_name, 'min' => $min, 'date' => $date];
            }
        }
        return $rules;
    }

    /** Unknown birthdays use the same January 1 estimate as bookkeeping. */
    public static function age(object $member, string $date): ?int {
        if (empty($member->birth_date)) {
            return empty($member->birth_year) ? null : (int) substr($date, 0, 4) - (int) $member->birth_year;
        }
        $birth = DateTimeImmutable::createFromFormat('!Y-m-d', $member->birth_date);
        return !$birth || $member->birth_date > $date || $birth->format('Y-m-d') !== $member->birth_date
            ? null : $birth->diff(new DateTimeImmutable($date))->y;
    }

    public static function needs_review(object $member, array $rules, string $today): bool {
        if (!$rules || $member->status !== 'active' || !empty($member->death_date)
            || !empty($member->is_student) || !empty($member->non_student_confirmed)
            || (self::age($member, $today) ?? 26) >= 26) {
            return false;
        }
        foreach ($rules as $rule) {
            if (self::age($member, $rule['date']) < $rule['min']) {
                continue;
            }
            // An explicit yes OR no for this year has already been reviewed.
            if (method_exists('AVBK_DB', 'get_member_student_years')) {
                foreach (AVBK_DB::get_member_student_years((int) $member->id) as $record) {
                    if ((int) $record->year === (int) substr($today, 0, 4)) {
                        return false;
                    }
                }
            }
            return true;
        }
        return false;
    }

    public static function confirm(): void {
        if (!AVPVH_Roles::can_manage_members()) {
            wp_die(esc_html__('Geen toegang.', 'avpvh-members'), '', ['response' => 403]);
        }
        $id = absint(wp_unslash($_POST['member_id'] ?? 0));
        check_admin_referer('avpvh_confirm_non_student_' . $id);
        $today = current_time('Y-m-d');
        $member = AVPVH_DB::get_member($id);
        if (!$member || !self::needs_review($member, self::rules($today), $today)) {
            wp_die(esc_html__('Deze controle is niet meer nodig. Vernieuw de lijst.', 'avpvh-members'), '', ['response' => 409]);
        }
        AVPVH_DB::update_member_with_audit($id, ['non_student_confirmed' => 1], ['%d']);
        if (empty(AVPVH_DB::get_member($id)->non_student_confirmed)) {
            wp_die(esc_html__('Opslaan is niet gelukt. Probeer het opnieuw.', 'avpvh-members'), '', ['response' => 500]);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avpvh-members', 'student_review' => 1, 'confirmed' => 1], admin_url('admin.php')));
        exit;
    }
}
