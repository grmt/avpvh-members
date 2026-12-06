<?php
declare(strict_types=1);

/**
 * Activity registration + agenda link + mailing integration:
 * AVPVH_Activity_Mailings, AVPVH_Activity_List::agenda(), and the activity
 * create/save/mail handlers in AVPVH_Admin. Fictitious data only.
 *
 * Run: php scripts/test-activity-mailings.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-list.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-participation-form.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-admin.php';

test_reset();
$GLOBALS['test']['activities'] = [];
$GLOBALS['test']['manager'] = true;
$GLOBALS['test']['groups'] = ['bestuur', 'secretaris'];

AVPVH_Activity_Mailings::init();
check('activity delete cleanup hook is registered', ($GLOBALS['test']['actions']['avpvh_activity_deleted'][0] ?? null) === [AVPVH_Activity_Mailings::class, 'cleanup_deleted_activity']);

// --- Invitation list & participants list -------------------------------------
make_list('Nieuwsbrief', 'newsletter', ['bestuur'], ['secretaris'], ['active'], [['status', 'active']]);
$inv_id = AVPVH_Activity_Mailings::ensure_invitation_list();
$inv_list = AVPVH_Mailing_Lists::get_list($inv_id);
check('ensure_invitation_list creates practical Alle leden list', $inv_list !== null && $inv_list->name === 'Alle leden'
    && $inv_list->kind === 'practical' && $inv_list->reply_to === 'secretaris@avphilipsvanhorne.nl'
    && AVPVH_Mailing_Lists::get_sources($inv_id)[0]->source_type === 'status');
check('ensure_invitation_list reuses existing active-members list', AVPVH_Activity_Mailings::ensure_invitation_list() === $inv_id);

$weekend = (object) [
    'id'                    => 60,
    'name'                  => 'Reünieweekend',
    'year'                  => 2026,
    'kenmerk'               => 'De Peel',
    'start_date'            => '2026-03-20',
    'end_date'              => '2026-03-22',
    'location'              => '<p>Groepshuis De Peel</p>',
    'description'           => 'Gezellig weekend met lezingen.',
    'details'               => 'Neem laarzen mee.',
    'show_on_site'          => 1,
    'registration_open'     => 1,
    'registration_deadline' => '2026-03-10',
];
check('no participants list yet for activity', AVPVH_Activity_Mailings::participants_list_id(60) === 0);
$part_id = AVPVH_Activity_Mailings::ensure_participants_list($weekend);
$part_list = AVPVH_Mailing_Lists::get_list($part_id);
check('ensure_participants_list creates activity-sourced list', $part_list !== null
    && str_contains($part_list->name, 'Reünieweekend (2026)')
    && AVPVH_Mailing_Lists::get_sources($part_id)[0]->source_type === 'activity'
    && (int) AVPVH_Mailing_Lists::get_sources($part_id)[0]->source_value === 60);
check('ensure_participants_list is idempotent', AVPVH_Activity_Mailings::ensure_participants_list($weekend) === $part_id);

// --- Invitation & participants drafts ----------------------------------------
$draft_id = AVPVH_Activity_Mailings::create_invitation_draft($weekend);
$draft = AVPVH_Mailings::get_mailing($draft_id);
check('invitation draft targets Alle leden with period, location, description, details and registration link + deadline',
    $draft !== null
    && $draft->list_ids === [$inv_id]
    && $draft->subject === 'Uitnodiging: Reünieweekend (2026)'
    && str_contains($draft->body, 'Groepshuis De Peel')
    && str_contains($draft->body, 'Gezellig weekend met lezingen.')
    && str_contains($draft->body, 'Neem laarzen mee.')
    && str_contains($draft->body, 'https://club.example.test/leden/inschrijven/?activity_id=60')
    && str_contains($draft->body, 'tot en met 10 March 2026'));

$weekend_no_deadline = clone $weekend;
$weekend_no_deadline->location = '';
$weekend_no_deadline->registration_deadline = null;
$draft2 = AVPVH_Mailings::get_mailing(AVPVH_Activity_Mailings::create_invitation_draft($weekend_no_deadline));
check('invitation draft falls back to kenmerk and omits deadline when unset',
    str_contains($draft2->body, 'Locatie: De Peel')
    && str_contains($draft2->body, 'Je kunt je online inschrijven via https://club.example.test/leden/inschrijven/?activity_id=60')
    && !str_contains($draft2->body, 'tot en met'));

$closed = clone $weekend;
$closed->registration_open = 0;
$draft3 = AVPVH_Mailings::get_mailing(AVPVH_Activity_Mailings::create_invitation_draft($closed));
check('invitation draft without open registration omits registration link', !str_contains($draft3->body, 'inschrijven'));

$part_draft_id = AVPVH_Activity_Mailings::create_participants_draft($weekend);
$part_draft = AVPVH_Mailings::get_mailing($part_draft_id);
check('participants draft targets the activity participants list', $part_draft !== null
    && $part_draft->list_ids === [$part_id] && $part_draft->subject === 'Reünieweekend (2026)');

// --- Cleanup when an unused activity is deleted ------------------------------
$multi = make_list('Combi', 'practical', ['bestuur'], ['bestuur'], [], [['activity', 60], ['status', 'active']]);
AVPVH_Activity_Mailings::cleanup_deleted_activity(60);
check('cleanup deletes single-source activity list but preserves multi-source list',
    AVPVH_Mailing_Lists::get_list($part_id) === null && AVPVH_Mailing_Lists::get_list($multi) !== null);

// --- Agenda rendering with registration link ---------------------------------
$agenda_method = new ReflectionMethod(AVPVH_Activity_List::class, 'agenda');
$agenda_html = $agenda_method->invoke(null, [$weekend, $closed]);
check('agenda shows Inschrijven link and deadline for open activity only',
    substr_count($agenda_html, 'avpvh-activity-agenda__register') === 1
    && str_contains($agenda_html, 'https://club.example.test/leden/inschrijven/?activity_id=60')
    && str_contains($agenda_html, '(tot en met 10 March 2026)'));
$agenda_no_deadline = $agenda_method->invoke(null, [$weekend_no_deadline]);
check('agenda omits deadline span when no deadline is set',
    str_contains($agenda_no_deadline, 'Inschrijven &rarr;') && !str_contains($agenda_no_deadline, 'avpvh-activity-agenda__deadline'));

// --- AVPVH_Admin handlers: create, save, mail_invite, mail_participants ------
$admin = (new ReflectionClass(AVPVH_Admin::class))->newInstanceWithoutConstructor();

// Create with agenda type & no show_on_site_submitted -> defaults show_on_site=1
$_POST = [
    'name' => 'Voorjaarsweekend', 'year' => '2026', 'type_id' => '2', 'kenmerk' => 'Weert',
    'start_date' => '2026-04-10', 'end_date' => '2026-04-12', 'registration_open' => '1',
    'registration_deadline' => '2026-04-01', 'description' => 'Leuk weekend',
];
$url = run_handler([$admin, 'handle_create_activity']);
$created_id = (int) (preg_match('/activity_id=(\d+)/', $url, $m) ? $m[1] : 0);
$created = AVPVH_DB::get_activity($created_id);
check('create activity defaults show_on_site=1 for agenda types and auto-creates participants list',
    $created !== null && (int) $created->show_on_site === 1 && (int) $created->registration_open === 1
    && $created->registration_deadline === '2026-04-01'
    && AVPVH_Activity_Mailings::participants_list_id($created_id) > 0);

// Create with explicit show_on_site_submitted=1 and unchecked -> show_on_site=0
$_POST = ['name' => 'Intern', 'year' => '2026', 'type_id' => '2', 'show_on_site_submitted' => '1'];
$url2 = run_handler([$admin, 'handle_create_activity']);
$created_id2 = (int) (preg_match('/activity_id=(\d+)/', $url2, $m) ? $m[1] : 0);
check('create activity respects explicit unchecked show_on_site', (int) AVPVH_DB::get_activity($created_id2)->show_on_site === 0);

// Mail invite handler
$_POST = ['activity_id' => $created_id];
$invite_redirect = run_handler([$admin, 'handle_activity_mail_invite']);
check('mail invite handler redirects to edit view of new draft',
    str_contains($invite_redirect, 'page=avpvh-mailings') && str_contains($invite_redirect, 'view=edit') && str_contains($invite_redirect, 'id='));

// Mail participants handler
$_POST = ['activity_id' => $created_id];
$part_redirect = run_handler([$admin, 'handle_activity_mail_participants']);
check('mail participants handler redirects to edit view of new draft',
    str_contains($part_redirect, 'page=avpvh-mailings') && str_contains($part_redirect, 'view=edit'));

// Missing activity -> 404
$_POST = ['activity_id' => 9999];
check('mail invite for missing activity dies cleanly', str_starts_with(run_handler([$admin, 'handle_activity_mail_invite']), 'die: Activiteit niet gevonden'));
check('mail participants for missing activity dies cleanly', str_starts_with(run_handler([$admin, 'handle_activity_mail_participants']), 'die: Activiteit niet gevonden'));

// Unauthorized member -> 403
$GLOBALS['test']['manager'] = false;
$GLOBALS['test']['groups'] = ['leden'];
$_POST = ['activity_id' => $created_id];
check('outsider cannot trigger activity invitation mail', str_starts_with(run_handler([$admin, 'handle_activity_mail_invite']), 'die: Geen toegang'));
check('outsider cannot trigger activity participants mail', str_starts_with(run_handler([$admin, 'handle_activity_mail_participants']), 'die: Geen toegang'));

// Save activity settings with registration_open ensures participants list
$GLOBALS['test']['manager'] = true;
$GLOBALS['test']['groups'] = ['bestuur'];
$_POST = ['activity_id' => $created_id2, 'type_id' => '2', 'kenmerk' => 'X', 'registration_open' => '1', 'registration_deadline' => '2026-05-01'];
$save_redirect = run_handler([$admin, 'handle_save_activity']);
check('save activity enables registration and ensures participants list',
    str_contains($save_redirect, 'activity_saved=1') && AVPVH_Activity_Mailings::participants_list_id($created_id2) > 0);

// --- Render admin/activity-participation-list.php ----------------------------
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
$_GET = ['activity_id' => $created_id, 'activity_created' => '1'];
ob_start();
require AVPVH_PLUGIN_DIR . 'admin/activity-participation-list.php';
$admin_html = (string) ob_get_clean();
check('activity admin page renders mail buttons, agenda link, registration link and create/settings fields',
    str_contains($admin_html, 'Uitnodiging mailen (Alle leden)')
    && str_contains($admin_html, 'Mail deelnemers')
    && str_contains($admin_html, 'Deelnemerslijst bekijken')
    && str_contains($admin_html, 'Bekijk op de agenda')
    && str_contains($admin_html, 'Inschrijflink:')
    && str_contains($admin_html, 'data-default-show-on-site="1"')
    && str_contains($admin_html, 'data-default-show-on-site="0"')
    && str_contains($admin_html, 'name="registration_open"')
    && str_contains($admin_html, 'name="registration_deadline"'));

finish_tests('Activity mailings');
