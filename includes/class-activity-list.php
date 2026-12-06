<?php
defined('ABSPATH') || exit;

/**
 * The website's lists of activities, made from the activity registration
 * (avm_activities) instead of hand-kept tables: only activities marked
 * "Tonen op de website" (show_on_site), of the given types.
 *
 *   [avpvh_activiteiten soort="Weekend" kolommen="datum,waar,wat" koppen="Datum,Waar,Activiteit"]
 *   [avpvh_activiteiten soort="Uitje,Wandeling,Feest,Anders" kolommen="datum,wat,waar,details" koppen="wanneer,wat,waar,details"]
 *   [avpvh_activiteiten wanneer="komend"]
 *   [avpvh_activiteiten tot="2006-07-01"]   (the werkgroep's activities, for the Voorgeschiedenis page)
 *
 * wanneer="geweest" (default) shows a table, newest first, of activities
 * that have started; wanneer="komend" shows the agenda: one heading per
 * activity that hasn't ended yet, soonest first. Columns: datum (start date,
 * or just the year), wat (description, else the name), waar (location, else
 * the kenmerk), details. vanaf/tot (YYYY-MM-DD) limit the list to activities
 * starting on or after / before that date.
 */
class AVPVH_Activity_List {
    private const COLUMNS = [
        'datum'   => 'Datum',
        'wat'     => 'Wat',
        'waar'    => 'Waar',
        'details' => 'Details',
    ];

    public function __construct() {
        add_shortcode('avpvh_activiteiten', [$this, 'render']);
    }

    /** @param array<string, string>|string $atts */
    public function render($atts): string {
        $atts = shortcode_atts([
            'soort'    => '',
            'wanneer'  => 'geweest',
            'kolommen' => 'datum,wat,waar,details',
            'koppen'   => '',
            'vanaf'    => '',
            'tot'      => '',
        ], $atts, 'avpvh_activiteiten');

        $upcoming   = 'komend' === $atts['wanneer'];
        $activities = self::activities(self::list_attribute($atts['soort']), $upcoming, self::date_attribute($atts['vanaf']), self::date_attribute($atts['tot']));

        if (!$activities) {
            return $upcoming ? '<p>' . esc_html__('Er staan nog geen activiteiten op de agenda.', 'avpvh-members') . '</p>' : '';
        }

        return $upcoming
            ? self::agenda($activities)
            : self::table($activities, self::list_attribute($atts['kolommen']), self::list_attribute($atts['koppen']));
    }

    /** A YYYY-MM-DD attribute, or '' if it isn't one. */
    private static function date_attribute(string $value): string {
        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) ? trim($value) : '';
    }

    /** @return array<string> */
    private static function list_attribute(string $value): array {
        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }

    /**
     * Activities shown on the site, of the given type names (all when
     * empty): those that have started (newest first) or those that haven't
     * ended (soonest first), optionally only those starting from / before a
     * date.
     *
     * @param array<string> $types
     * @return array<object>
     */
    private static function activities(array $types, bool $upcoming, string $from = '', string $until = ''): array {
        global $wpdb;
        $today = current_time('Y-m-d');
        $where = ['a.show_on_site = 1'];
        $args  = [];

        if ($types) {
            $where[] = 't.name IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')';
            $args    = $types;
        }

        // Without a start date, an activity counts as on 1 January of its year.
        $where[] = $upcoming
            ? 'COALESCE(a.end_date, a.start_date, MAKEDATE(a.year, 1)) >= %s'
            : 'COALESCE(a.start_date, MAKEDATE(a.year, 1)) <= %s';
        $args[]  = $today;

        if ('' !== $from) {
            $where[] = 'COALESCE(a.start_date, MAKEDATE(a.year, 1)) >= %s';
            $args[]  = $from;
        }

        if ('' !== $until) {
            $where[] = 'COALESCE(a.start_date, MAKEDATE(a.year, 1)) < %s';
            $args[]  = $until;
        }

        $order = $upcoming ? 'ASC' : 'DESC';

        // $where holds only placeholders; the values go through prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, t.name AS type_name
             FROM {$wpdb->prefix}avm_activities a
             LEFT JOIN {$wpdb->prefix}avm_activity_types t ON t.id = a.type_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY COALESCE(a.start_date, MAKEDATE(a.year, 1)) {$order}, a.id {$order}",
            $args
        )) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * @param array<object> $activities
     * @param array<string> $columns
     * @param array<string> $headings
     */
    private static function table(array $activities, array $columns, array $headings): string {
        $columns = array_values(array_intersect($columns, array_keys(self::COLUMNS))) ?: array_keys(self::COLUMNS);
        $html    = '<figure class="wp-block-table avpvh-activity-list"><table><thead><tr>';

        $labels = [];
        foreach ($columns as $index => $column) {
            $labels[$column] = $headings[$index] ?? __(self::COLUMNS[$column], 'avpvh-members'); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- fixed column names.
            $html .= '<th>' . esc_html($labels[$column]) . '</th>';
        }

        $html .= '</tr></thead><tbody>';

        // data-label/class: on a phone each row becomes a card with the
        // heading above each cell (assets/avpvh.css).
        foreach ($activities as $activity) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $html .= '<td class="avpvh-activity-list__' . esc_attr($column) . '" data-label="' . esc_attr($labels[$column]) . '">' . self::cell($activity, $column) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></figure>';
    }

    /** One table cell's HTML. */
    private static function cell(object $activity, string $column): string {
        switch ($column) {
            case 'datum':
                return esc_html($activity->start_date ?: (string) $activity->year);
            case 'wat':
                return self::rich($activity->description ?? '', $activity->name);
            case 'waar':
                return self::rich($activity->location ?? '', $activity->kenmerk);
            default:
                return self::rich($activity->details ?? '', '');
        }
    }

    /**
     * Rich text as entered (links, bold, line breaks), else the plain
     * fallback. Text from the editor carries its own <br>; only plain text
     * with newlines gets them added.
     */
    private static function rich(string $html, string $fallback): string {
        if ('' === trim($html)) {
            return esc_html($fallback);
        }

        $html = wp_kses_post($html);

        return 1 === preg_match('/<(br|p)\b/i', $html) ? $html : nl2br($html, false);
    }

    /**
     * A small editor for Waar/Beschrijving/Details on the activity form:
     * bold, italic and links via buttons or Ctrl+B/I/K instead of typing
     * HTML. Enter makes a line break (<br>), as the website lists expect,
     * not a paragraph. Posts under $field, so the save handler is unchanged.
     */
    public static function editor(string $field, string $value, int $rows): void {
        wp_editor($value, 'avpvh_activity_' . $field, [
            'textarea_name' => $field,
            'textarea_rows' => $rows,
            'media_buttons' => false,
            'teeny'         => true,
            'wpautop'       => false,
            'quicktags'     => false,
            'tinymce'       => [
                'toolbar1'          => 'bold,italic,link,unlink,undo,redo',
                'forced_root_block' => false,
                'statusbar'         => false,
                'resize'            => true,
            ],
        ]);
    }

    /**
     * The agenda: per activity its period and what it is, e.g.
     * "24 juli – 8 augustus 2026: Goeblange", with where and details below.
     *
     * @param array<object> $activities
     */
    private static function agenda(array $activities): string {
        $html = '<div class="avpvh-activity-agenda">';

        foreach ($activities as $activity) {
            $period = self::period($activity);
            $html  .= '<h3 class="wp-block-heading">' . ('' === $period ? '' : esc_html($period) . ': ')
                . self::rich($activity->description ?? '', $activity->name) . '</h3>';

            $more = array_filter([
                self::rich($activity->location ?? '', $activity->kenmerk),
                self::rich($activity->details ?? '', ''),
            ], 'strlen');

            if ($more) {
                $html .= '<p>' . implode('<br>', $more) . '</p>';
            }

            if (class_exists('AVPVH_DB') && method_exists('AVPVH_DB', 'is_registration_open') && AVPVH_DB::is_registration_open($activity)) {
                $url = class_exists('AVPVH_Activity_Participation_Form') && method_exists('AVPVH_Activity_Participation_Form', 'registration_url')
                    ? AVPVH_Activity_Participation_Form::registration_url((int) $activity->id)
                    : home_url('/leden/inschrijven/?activity_id=' . (int) $activity->id);
                $deadline = (string) ($activity->registration_deadline ?? '');
                $deadline_note = $deadline !== ''
                    ? ' <span class="avpvh-activity-agenda__deadline">' . esc_html(sprintf(
                        /* translators: %s: registration deadline date */
                        __('(tot en met %s)', 'avpvh-members'),
                        date_i18n('j F Y', strtotime($deadline . ' 12:00'))
                    )) . '</span>'
                    : '';
                $html .= '<p class="avpvh-activity-agenda__register"><a href="' . esc_url($url) . '">'
                    . esc_html__('Inschrijven', 'avpvh-members') . ' &rarr;</a>' . $deadline_note . '</p>';
            }
        }

        return $html . '</div>';
    }

    /** "10 oktober 2026", "24 juli – 8 augustus 2026", "2027", or ''. */
    public static function period(object $activity): string {
        if (!$activity->start_date) {
            return (string) $activity->year;
        }

        $start = strtotime($activity->start_date . ' 12:00');
        $end   = $activity->end_date ? strtotime($activity->end_date . ' 12:00') : $start;

        if ($end <= $start) {
            return date_i18n('j F Y', $start);
        }

        $same_year = gmdate('Y', $start) === gmdate('Y', $end);

        return date_i18n($same_year ? 'j F' : 'j F Y', $start) . ' – ' . date_i18n('j F Y', $end);
    }
}
