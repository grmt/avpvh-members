<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Connects activities with the Mailings system:
 *  - Ensures a practical "Alle leden" mailing list exists for activity
 *    invitations and creates a prefilled invitation draft (including period,
 *    location and online registration link when open).
 *  - Ensures a dedicated participants mailing list (source: activity = <id>)
 *    exists for an activity and creates a draft mailing to its participants.
 *  - Cleans up an auto-created participants list when an unused activity is
 *    deleted (avpvh_activity_deleted).
 */
class AVPVH_Activity_Mailings {

    const DEFAULT_REPLY_TO = 'secretaris@avphilipsvanhorne.nl';

    public static function init(): void {
        add_action('avpvh_activity_deleted', [self::class, 'cleanup_deleted_activity']);
    }

    /** Returns the id of an existing mailing list sourced from $activity_id, or 0. */
    public static function participants_list_id(int $activity_id): int {
        foreach (AVPVH_Mailing_Lists::get_lists() as $list) {
            foreach (AVPVH_Mailing_Lists::get_sources($list->id) as $source) {
                if ($source->source_type === 'activity' && (int) $source->source_value === $activity_id) {
                    return $list->id;
                }
            }
        }
        return 0;
    }

    /**
     * Finds or creates the participants mailing list for $activity.
     * Owned and sendable by secretaris and bestuur; replies go to secretaris@.
     */
    public static function ensure_participants_list(object $activity): int {
        $existing = self::participants_list_id((int) $activity->id);
        if ($existing > 0) {
            return $existing;
        }
        $list_id = AVPVH_Mailing_Lists::save_list([
            'name'          => mb_substr(sprintf('%s (%d) — deelnemers', (string) $activity->name, (int) $activity->year), 0, 100),
            'description'   => mb_substr(sprintf(
                /* translators: 1: activity name, 2: activity year */
                __('Ingeschreven deelnemers voor %1$s (%2$d).', 'avpvh-members'),
                (string) $activity->name,
                (int) $activity->year
            ), 0, 255),
            'kind'          => 'practical',
            'owner_groups'  => ['bestuur', 'secretaris'],
            'sender_groups' => ['secretaris', 'bestuur'],
            'statuses'      => [],
            'from_name'     => '',
            'reply_to'      => self::DEFAULT_REPLY_TO,
            'from_email'    => '',
            'group_copy'    => 1,
        ]);
        if ($list_id > 0) {
            AVPVH_Mailing_Lists::add_source($list_id, 'activity', (string) (int) $activity->id);
        }
        return $list_id;
    }

    /**
     * Finds or creates the practical "Alle leden" mailing list (active members)
     * used as the default target when sending an activity invitation.
     */
    public static function ensure_invitation_list(): int {
        foreach (AVPVH_Mailing_Lists::get_lists() as $list) {
            if ($list->kind !== 'practical') {
                continue;
            }
            foreach (AVPVH_Mailing_Lists::get_sources($list->id) as $source) {
                if ($source->source_type === 'status' && $source->source_value === 'active') {
                    return $list->id;
                }
            }
        }
        $list_id = AVPVH_Mailing_Lists::save_list([
            'name'          => __('Alle leden', 'avpvh-members'),
            'description'   => __('Alle actieve leden (voor uitnodigingen en praktische mededelingen).', 'avpvh-members'),
            'kind'          => 'practical',
            'owner_groups'  => ['bestuur'],
            'sender_groups' => ['secretaris', 'bestuur'],
            'statuses'      => ['active'],
            'from_name'     => '',
            'reply_to'      => self::DEFAULT_REPLY_TO,
            'from_email'    => '',
            'group_copy'    => 1,
        ]);
        if ($list_id > 0) {
            AVPVH_Mailing_Lists::add_source($list_id, 'status', 'active');
        }
        return $list_id;
    }

    /**
     * Creates a prefilled invitation draft for $activity targeting the active
     * members list, including period, location, description and (when open)
     * the direct online registration link and optional deadline.
     */
    public static function create_invitation_draft(object $activity): int {
        $list_id = self::ensure_invitation_list();
        $period = class_exists('AVPVH_Activity_List') && method_exists('AVPVH_Activity_List', 'period')
            ? AVPVH_Activity_List::period($activity)
            : (string) ($activity->start_date ?: $activity->year);
        $location = trim(wp_strip_all_tags((string) ($activity->location ?? '')));
        if ($location === '') {
            $location = trim((string) ($activity->kenmerk ?? ''));
        }
        $description = trim(wp_strip_all_tags((string) ($activity->description ?? '')));
        $details = trim(wp_strip_all_tags((string) ($activity->details ?? '')));

        $paragraphs = [__('Hallo allemaal,', 'avpvh-members')];
        $intro = sprintf(
            /* translators: 1: activity name, 2: activity period */
            __('Hierbij nodigen we je uit voor %1$s (%2$s).', 'avpvh-members'),
            (string) $activity->name,
            $period
        );
        if ($location !== '') {
            $intro .= "\n" . sprintf(
                /* translators: %s: activity location */
                __('Locatie: %s', 'avpvh-members'),
                $location
            );
        }
        $paragraphs[] = $intro;

        if ($description !== '') {
            $paragraphs[] = $description;
        }
        if ($details !== '') {
            $paragraphs[] = $details;
        }

        if (method_exists('AVPVH_DB', 'is_registration_open') && AVPVH_DB::is_registration_open($activity)) {
            $reg_url = class_exists('AVPVH_Activity_Participation_Form') && method_exists('AVPVH_Activity_Participation_Form', 'registration_url')
                ? AVPVH_Activity_Participation_Form::registration_url((int) $activity->id)
                : home_url('/leden/inschrijven/?activity_id=' . (int) $activity->id);
            $deadline = (string) ($activity->registration_deadline ?? '');
            if ($deadline !== '') {
                $reg_line = sprintf(
                    /* translators: 1: registration deadline date, 2: registration URL */
                    __('Je kunt je tot en met %1$s online inschrijven via %2$s', 'avpvh-members'),
                    date_i18n('j F Y', strtotime($deadline . ' 12:00')),
                    $reg_url
                );
            } else {
                $reg_line = sprintf(
                    /* translators: %s: registration URL */
                    __('Je kunt je online inschrijven via %s', 'avpvh-members'),
                    $reg_url
                );
            }
            $paragraphs[] = $reg_line;
        }

        $paragraphs[] = __("Met vriendelijke groet,\nHet bestuur", 'avpvh-members');

        return AVPVH_Mailings::save_draft([
            'subject'    => sprintf(
                /* translators: 1: activity name, 2: activity year */
                __('Uitnodiging: %1$s (%2$d)', 'avpvh-members'),
                (string) $activity->name,
                (int) $activity->year
            ),
            'body'       => implode("\n\n", $paragraphs),
            'list_ids'   => $list_id > 0 ? [$list_id] : [],
            'from_name'  => '',
            'from_email' => '',
            'reply_to'   => '',
            'cc_info'    => 0,
        ]);
    }

    /**
     * Ensures the participants list for $activity exists and creates a draft
     * mailing addressed to it.
     */
    public static function create_participants_draft(object $activity): int {
        $list_id = self::ensure_participants_list($activity);
        return AVPVH_Mailings::save_draft([
            'subject'    => sprintf('%s (%d)', (string) $activity->name, (int) $activity->year),
            'body'       => __("Hallo allemaal,\n\n\n\nMet vriendelijke groet,\nHet bestuur", 'avpvh-members'),
            'list_ids'   => $list_id > 0 ? [$list_id] : [],
            'from_name'  => '',
            'from_email' => '',
            'reply_to'   => '',
            'cc_info'    => 0,
        ]);
    }

    /** Deletes any auto-created mailing list whose sole source is the deleted activity. */
    public static function cleanup_deleted_activity(int $activity_id): void {
        foreach (AVPVH_Mailing_Lists::get_lists() as $list) {
            $sources = AVPVH_Mailing_Lists::get_sources($list->id);
            if (count($sources) === 1 && $sources[0]->source_type === 'activity' && (int) $sources[0]->source_value === $activity_id) {
                AVPVH_Mailing_Lists::delete_list($list->id);
            }
        }
    }
}
