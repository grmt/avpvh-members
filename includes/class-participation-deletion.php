<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Removes one activity participation (a registration), for example someone
 * who signed up for camp but did not come.
 *
 * Other plugins hang data off a participation (avpvh-bookkeeping makes the
 * camp fee item from it), so the removal goes through two hooks:
 *
 * - filter `avpvh_activity_participation_delete_blocked` (false|WP_Error,
 *   $participation): return a WP_Error to refuse, with a message for the
 *   administrator. Bookkeeping refuses when money was already paid against
 *   the participation, since that needs a refund or a reallocation first.
 * - action `avpvh_activity_participation_deleted` ($member_id,
 *   $activity_id, $participation_id), after the rows are gone: clean up
 *   whatever was derived from it (an unpaid camp fee item).
 */
class AVPVH_Participation_Deletion {

    /** @return true|WP_Error */
    public static function delete(int $participation_id) {
        $participation = AVPVH_DB::get_participation_by_id($participation_id);
        if (!$participation) {
            return new WP_Error('avpvh_participation_missing', __('Deze deelname bestaat niet (meer).', 'avpvh-members'));
        }
        $blocked = apply_filters('avpvh_activity_participation_delete_blocked', false, $participation);
        if (is_wp_error($blocked)) {
            return $blocked;
        }
        AVPVH_DB::delete_participation($participation_id);
        do_action(
            'avpvh_activity_participation_deleted',
            (int) $participation->member_id,
            (int) $participation->activity_id,
            $participation_id
        );
        return true;
    }
}
