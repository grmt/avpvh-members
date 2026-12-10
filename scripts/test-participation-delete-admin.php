<?php
declare(strict_types=1);

/**
 * "Deelname verwijderen": the admin-post handler and the two admin pages
 * (button and refusal message on the participation page, notice on the
 * participant list). Fictitious people only.
 *
 * Run: php scripts/test-participation-delete-admin.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-list.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-participation-form.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-participation-deletion.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-admin.php';

function reset_participations(): void {
    test_reset();
    $GLOBALS['test']['activities'] = [];
    $GLOBALS['test']['manager'] = true;
    $GLOBALS['test']['groups'] = ['bestuur'];
    $GLOBALS['test']['participations'] = [
        700 => (object) ['id' => 700, 'member_id' => 2, 'activity_id' => 30, 'nights' => 7, 'nawacht' => 0, 'diet' => '', 'notes' => ''],
    ];
    $GLOBALS['test']['deleted_participations'] = [];
}

$admin = (new ReflectionClass(AVPVH_Admin::class))->newInstanceWithoutConstructor();

// --- Handler ------------------------------------------------------------------

// 1. Allowed: rows gone, back to the activity's participant list with the name.
reset_participations();
$deleted_args = null;
add_action('avpvh_activity_participation_deleted', static function (...$args) use (&$deleted_args): void { $deleted_args = $args; });
$_POST = ['participation_id' => '700'];
$url = run_handler([$admin, 'handle_delete_participation']);
check('nonce is per participation', in_array('avpvh_delete_participation_700', $GLOBALS['test']['nonces'], true));
check('participation is deleted', $GLOBALS['test']['deleted_participations'] === [700]);
check('other plugins hear about it with member, activity and participation id', $deleted_args === [2, 30, 700]);
check('redirects to the participant list of that activity',
    str_contains($url, 'page=avpvh-activity-participation&') && str_contains($url, 'activity_id=30'));
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
check('redirect names whose participation went', ($query['participation_deleted'] ?? '') === rawurlencode(avpvh_format_name(AVPVH_DB::get_member(2), 'list')));

// 2. Refused by another plugin: nothing deleted, message kept for the page.
reset_participations();
add_filter('avpvh_activity_participation_delete_blocked', static fn($blocked, $participation) => new WP_Error('paid', 'Er is al € 140,00 betaald.'), 10, 2);
$_POST = ['participation_id' => '700'];
$url = run_handler([$admin, 'handle_delete_participation']);
check('refusal deletes nothing', $GLOBALS['test']['deleted_participations'] === []);
check('refusal goes back to the participation page',
    str_contains($url, 'page=avpvh-activity-participation-detail') && str_contains($url, 'id=700') && str_contains($url, 'delete_failed=1'));
check('refusal message is kept for this user',
    ($GLOBALS['test']['transients']['avpvh_participation_delete_error_' . get_current_user_id()] ?? '') === 'Er is al € 140,00 betaald.');

// 3. No rights: stopped before anything happens.
reset_participations();
$GLOBALS['test']['manager'] = false;
$GLOBALS['test']['groups'] = ['leden'];
$_POST = ['participation_id' => '700'];
check('outsider cannot delete a participation', str_starts_with(run_handler([$admin, 'handle_delete_participation']), 'die: Geen toegang'));
check('outsider deleted nothing', $GLOBALS['test']['deleted_participations'] === []);

// --- Participation page -------------------------------------------------------

function render_detail(array $get): string {
    $_GET = $get;
    ob_start();
    require AVPVH_PLUGIN_DIR . 'admin/activity-participation-detail.php';
    return (string) ob_get_clean();
}

// 4. Existing participation: the delete form, with its own nonce and a confirm.
reset_participations();
$html = render_detail(['id' => '700']);
check('page offers "Deelname verwijderen" for an existing participation',
    str_contains($html, 'name="action" value="avpvh_delete_participation"')
    && str_contains($html, 'value="avpvh_delete_participation_700"')
    && str_contains($html, 'confirm(')
    && str_contains($html, 'name="participation_id" value="700"'));

// 5. New participation: nothing to delete yet.
reset_participations();
$html = render_detail(['activity_id' => '30']);
check('no delete form when adding a new participation', !str_contains($html, 'avpvh_delete_participation'));

// 6. After a refusal: the other plugin's message, shown once.
reset_participations();
set_transient('avpvh_participation_delete_error_' . get_current_user_id(), 'Er is al € 140,00 betaald.');
$html = render_detail(['id' => '700', 'delete_failed' => '1']);
check('refusal is shown with the reason', str_contains($html, 'De deelname is niet verwijderd. Er is al € 140,00 betaald.'));
check('reason is shown only once', get_transient('avpvh_participation_delete_error_' . get_current_user_id()) === false);

// --- Participant list ---------------------------------------------------------

if (!class_exists('WP_List_Table')) {
    class WP_List_Table {
        public array $items = [];
        protected array $_column_headers = [];
        public function __construct(array $args = []) {}
        public function get_columns(): array { return []; }
        public function prepare_items(): void {}
        public function display(): void { echo '<table></table>'; }
    }
}

// 7. Back on the list: who was removed.
reset_participations();
$GLOBALS['test']['activities'][30] = (object) [
    'id' => 30, 'name' => 'Opgraving', 'year' => 2026, 'kenmerk' => '', 'type_id' => 1,
    'start_date' => '2026-07-24', 'end_date' => '2026-08-08', 'show_on_site' => 0, 'registration_open' => 0,
    'registration_deadline' => null, 'location' => '', 'description' => '', 'details' => '',
];
$_GET = ['activity_id' => '30', 'participation_deleted' => 'Proef, Bram'];
ob_start();
require AVPVH_PLUGIN_DIR . 'admin/activity-participation-list.php';
$list_html = (string) ob_get_clean();
check('list confirms whose participation was removed', str_contains($list_html, 'De deelname van Proef, Bram is verwijderd.'));

finish_tests('Participation delete admin');
