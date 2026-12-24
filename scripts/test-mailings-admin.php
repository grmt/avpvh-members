<?php
declare(strict_types=1);

/**
 * AVPVH_Mailings_Admin and its templates: every handler checks the rights
 * itself (bestuur, owner, sender, outsider), and each view renders. In-memory
 * database, fictitious people (tests/fixtures/mailings.php).
 *
 * Run: php scripts/test-mailings-admin.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';

function as_manager(): void { $GLOBALS['test']['manager'] = true; $GLOBALS['test']['groups'] = ['bestuur']; }
function as_boek(): void { $GLOBALS['test']['manager'] = false; $GLOBALS['test']['groups'] = ['leden', 'boek']; }
function as_member(): void { $GLOBALS['test']['manager'] = false; $GLOBALS['test']['groups'] = ['leden']; }
function post(string $method, array $post): string {
    $_POST = $post;
    $class = str_starts_with($method, 'handle_list_') ? AVPVH_Mailing_Lists_Admin::class : AVPVH_Mailings_Admin::class;
    return run_handler([$class, $method]);
}

test_reset();
AVPVH_Mailings_Admin::init();
check('every handler is registered', isset($GLOBALS['test']['actions']['admin_post_avpvh_mailing_send'], $GLOBALS['test']['actions']['admin_post_avpvh_mailing_list_exclude']));
check('the menu is registered', isset($GLOBALS['test']['actions']['admin_menu']));
check('the old Nieuwsbrief page leads to Mailings', run_handler([AVPVH_Mailings_Admin::class, 'redirect_old_page']) === AVPVH_Mailings_Admin::url());

$news = make_list('Nieuwsbrief', 'newsletter', ['bestuur'], ['secretaris'], ['active'], [['status', 'active']]);
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30]]);

// --- Lists: who may create, change and delete -----------------------------------
as_member();
check('a member cannot create a list', str_starts_with(post('handle_list_save', ['id' => 0, 'name' => 'Eigen']), 'die: Alleen het bestuur'));
as_manager();
$url = post('handle_list_save', ['id' => 0, 'name' => 'Werkgroep', 'kind' => 'practical', 'owner_groups' => ['boek'], 'sender_groups' => ['boek']]);
$new = (int) (preg_match('/id=(\d+)/', $url, $m) ? $m[1] : 0);
check('the bestuur creates a list', str_contains($url, 'list_saved=1') && AVPVH_Mailing_Lists::get_list($new)->name === 'Werkgroep');
check('a list without a name is refused', str_contains(post('handle_list_save', ['id' => 0, 'name' => '']), 'list_error=name'));
check('an invalid reply address is refused', str_contains(post('handle_list_save', ['id' => 0, 'name' => 'x', 'reply_mode' => 'address', 'reply_to' => 'nee']), 'list_error=reply_to'));

as_boek();
post('handle_list_save', ['id' => $new, 'name' => 'Gekaapt', 'description' => 'Nieuwe omschrijving', 'kind' => 'newsletter', 'owner_groups' => ['leden'], 'sender_groups' => ['secretaris', 'boek'], 'statuses' => ['active']]);
$list = AVPVH_Mailing_Lists::get_list($new);
check('an owner changes description and senders only', $list->description === 'Nieuwe omschrijving' && $list->sender_groups === ['secretaris', 'boek']
    && $list->name === 'Werkgroep' && $list->kind === 'practical' && $list->owner_groups === ['boek'] && $list->statuses === []);
check('an owner cannot change a list they do not own', str_starts_with(post('handle_list_save', ['id' => $news, 'name' => 'x']), 'die: Geen toegang'));
check('an owner cannot delete a list', str_starts_with(post('handle_list_delete', ['id' => $new]), 'die: Alleen het bestuur'));
check('an unknown list', str_starts_with(post('handle_list_source', ['id' => 999]), 'die: Deze verzendlijst bestaat niet'));

check('an owner adds a group source', str_contains(post('handle_list_source', ['id' => $new, 'source_type' => 'group', 'source_value_group' => 'boek']), 'source_added=1'));
check('an owner adds a person', str_contains(post('handle_list_source', ['id' => $new, 'source_type' => 'member', 'source_value' => '4']), 'source_added=1'));
check('a duplicate source is reported', str_contains(post('handle_list_source', ['id' => $new, 'source_type' => 'group', 'source_value_group' => 'boek']), 'list_error=source'));
$source_id = (int) AVPVH_Mailing_Lists::get_sources($new)[0]->id;
check('an owner removes a source', str_contains(post('handle_list_unsource', ['id' => $new, 'source_id' => $source_id]), 'source_removed=1') && count(AVPVH_Mailing_Lists::get_sources($new)) === 1);
check('an owner excludes someone', str_contains(post('handle_list_exclude', ['id' => $new, 'member_id' => 4, 'reason' => 'eigen verzoek']), 'excluded=1')
    && AVPVH_Mailing_Lists::get_exclusions($new)[4]->reason === 'eigen verzoek');
check('an owner undoes it', str_contains(post('handle_list_include', ['id' => $new, 'member_id' => 4]), 'included=1') && AVPVH_Mailing_Lists::get_exclusions($new) === []);

AVPVH_Mailing_Lists::save_list(['name' => 'Alleen versturen', 'description' => '', 'kind' => 'practical', 'owner_groups' => ['bestuur'], 'sender_groups' => ['boek'], 'statuses' => []]);
$send_only = count(AVPVH_Mailing_Lists::get_lists()) ? max(array_map(static fn($l) => $l->id, AVPVH_Mailing_Lists::get_lists())) : 0;
check('a sender cannot change the list', str_starts_with(post('handle_list_exclude', ['id' => $send_only, 'member_id' => 1]), 'die: Geen toegang'));

as_manager();
check('the bestuur deletes a list', str_contains(post('handle_list_delete', ['id' => $send_only]), 'list_deleted=1') && AVPVH_Mailing_Lists::get_list($send_only) === null);

// --- Mailings: save, test, send, delete -----------------------------------------
as_boek();
$url = post('handle_save', ['id' => 0, 'subject' => 'Boekpresentatie', 'body' => '<p>Welkom</p>', 'list_ids' => [$boek, $news], 'next' => 'preview']);
$mailing_id = (int) (preg_match('/id=(\d+)/', $url, $m) ? $m[1] : 0);
$mailing = AVPVH_Mailings::get_mailing($mailing_id);
check('save and preview: only lists the sender may use', str_contains($url, 'view=mailing') && $mailing->list_ids === [$boek]);
check('save: back to the editor', str_contains(post('handle_save', ['id' => $mailing_id, 'subject' => 'Boekpresentatie', 'body' => '<p>Welkom!</p>', 'list_ids' => [$boek]]), 'view=edit'));

$_FILES = ['html_file' => ['tmp_name' => '/tmp/x', 'name' => 'brief.pdf']];
check('only .html files', str_contains(post('handle_save', ['id' => $mailing_id, 'subject' => 'x', 'list_ids' => [$boek]]), 'mailing_error=html'));
$_FILES = ['html_file' => ['tmp_name' => __FILE__, 'name' => 'brief.html']];
post('handle_save', ['id' => $mailing_id, 'subject' => 'Boekpresentatie', 'body' => '<p>Welkom!</p>', 'list_ids' => [$boek]]);
check('a file that was not uploaded through the form is ignored', AVPVH_Mailings::get_mailing($mailing_id)->body === '<p>Welkom!</p>');
$_FILES = [];

check('test mail goes to the member address', str_contains(post('handle_test', ['id' => $mailing_id]), 'test_sent=1')
    && $GLOBALS['test']['mails'][0]['to'] === 'anna@example.test' && $GLOBALS['test']['mails'][0]['subject'] === '[TEST] Boekpresentatie');
$GLOBALS['test']['member'] = (object) ['id' => 4, 'email' => 'x@avpvh.local'];
post('handle_test', ['id' => $mailing_id]);
check('without a member address: the WordPress address', $GLOBALS['test']['mails'][1]['to'] === 'beheerder@example.test');
$GLOBALS['test']['user_email'] = '';
check('no address at all: test refused', str_contains(post('handle_test', ['id' => $mailing_id]), 'mailing_error=test'));
$GLOBALS['test']['member'] = (object) ['id' => 1, 'email' => 'anna@example.test'];

as_member();
$GLOBALS['test']['user_id'] = 2;
check('an outsider cannot see the mailing', str_starts_with(post('handle_send', ['id' => $mailing_id]), 'die: Deze mailing bestaat niet'));
check('an outsider cannot save mailings', str_starts_with(post('handle_save', ['id' => 0, 'subject' => 'x']), 'die: Geen toegang'));
as_boek();
$GLOBALS['test']['user_id'] = 1;
$GLOBALS['test']['mails'] = [];
$url = post('handle_send', ['id' => $mailing_id]);
check('send: queued and the first batch sent', str_contains($url, 'queued=2') && count($GLOBALS['test']['mails']) === 2);
check('send twice: refused', str_contains(post('handle_send', ['id' => $mailing_id]), 'mailing_error=state'));
check('a sent mailing cannot be saved', str_contains(post('handle_save', ['id' => $mailing_id, 'subject' => 'x', 'list_ids' => [$boek]]), 'mailing_error=state'));

$other = AVPVH_Mailings::save_draft(['subject' => 'Bestuur', 'body' => '<p>x</p>', 'list_ids' => [$news]]);
$GLOBALS['wpdb']->update('wp_avm_mailings', ['created_by' => 1], ['id' => $other]);
check('own draft to a list you may not use: send refused', str_starts_with(post('handle_send', ['id' => $other]), 'die: Je mag niet naar al deze'));
check('own draft deleted', str_contains(post('handle_delete', ['id' => $other]), 'deleted=1') && AVPVH_Mailings::get_mailing($other) === null);

// --- Pages ----------------------------------------------------------------------
as_member();
check('an outsider gets no page', str_starts_with(render_page([]), 'die: Geen toegang'));
as_boek();
$html = render_page([]);
check('overview: the archive with status and count', str_contains($html, 'Boekpresentatie') && str_contains($html, 'Verzonden') && str_contains($html, '>2<'));
$html = render_page(['view' => 'edit']);
check('new mailing: only the boek list, the editor and the HTML upload', str_contains($html, 'name="list_ids[]" value="' . $boek . '"') && !str_contains($html, 'name="list_ids[]" value="' . $news . '"')
    && str_contains($html, 'name="body"') && str_contains($html, 'name="html_file"')
    && str_contains($html, 'name="from_name"') && str_contains($html, 'name="reply_to"') && str_contains($html, 'name="cc_info"'));
check('editing a sent mailing is refused', str_contains(render_page(['view' => 'edit', 'id' => $mailing_id]), 'al verzonden'));
$html = render_page(['view' => 'mailing', 'id' => $mailing_id, 'queued' => '2']);
check('sent mailing: preview, recipients and their status, no addresses for a sender',
    str_contains($html, 'srcdoc=') && str_contains($html, 'Bram Proef') && str_contains($html, 'verzonden') && !str_contains($html, 'bram@example.test')
    && str_contains($html, 'Verzenden gestart naar 2 personen.'));

$draft = AVPVH_Mailings::save_draft(['subject' => 'Concept', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
$html = render_page(['view' => 'mailing', 'id' => $draft, 'test_sent' => '1']);
check('draft: test, send with count and confirmation, delete', str_contains($html, 'Testmail naar anna@example.test')
    && str_contains($html, 'Versturen naar 2 personen') && str_contains($html, 'data-avpvh-confirm=') && str_contains($html, 'Concept verwijderen'));
check('draft: who would get it', str_contains($html, 'Ontvangers (2)') && str_contains($html, 'Bram Proef, Cor Fictief'));
check('draft: shows sender and reply-to address', str_contains($html, 'Afzender:') && str_contains($html, 'Voorbeeldvereniging') && str_contains($html, 'Antwoord naar:') && str_contains($html, 'info@club.example.test'));
check('preview iframe opens links in a new normal tab', str_contains($html, 'sandbox="allow-popups allow-popups-to-escape-sandbox"') && str_contains($html, '&lt;base target=&quot;_blank&quot;&gt;'));
$GLOBALS['wpdb']->update('wp_avm_mailings', ['list_ids' => json_encode([])], ['id' => $draft]);
$html = render_page(['view' => 'mailing', 'id' => $draft, 'mailing_error' => 'nobody']);
check('draft without lists: send disabled and explained', str_contains($html, 'disabled="disabled"') && str_contains($html, 'bereikt niemand'));

as_manager();
$GLOBALS['wpdb']->update('wp_avm_mailing_recipients', ['status' => 'failed', 'error' => 'SMTP weigert'], ['member_id' => 2]);
$html = render_page(['view' => 'mailing', 'id' => $mailing_id]);
check('the bestuur sees addresses and errors', str_contains($html, 'bram@example.test') && str_contains($html, 'mislukt: SMTP weigert'));
$news_draft = AVPVH_Mailings::save_draft(['subject' => 'Nieuws', 'body' => '<p>x</p>', 'list_ids' => [$news]]);
$html = render_page(['view' => 'mailing', 'id' => $news_draft]);
check('draft: who on the list gets nothing and why', str_contains($html, 'krijgt deze mailing niet') && str_contains($html, 'zelfde e-mailadres'));
$GLOBALS['test']['groups'] = [];
$GLOBALS['test']['manager'] = true;
$html = render_page(['view' => 'edit']);
check('the bestuur may use every list', str_contains($html, 'value="' . $news . '"') && str_contains($html, '(nieuwsbrief)'));

// --- List pages ---------------------------------------------------------------
as_manager();
$html = render_page(['view' => 'lists', 'list_saved' => '1']);
check('create form: sending address choice with the automatic default', str_contains($html, 'name="from_email"') && str_contains($html, 'automatisch: het antwoordadres'));
check('create form: sender name, the three reply choices and the group copy', str_contains($html, 'name="from_name"') && substr_count($html, 'name="reply_mode"') === 3
    && str_contains($html, 'name="group_copy" value="0"') && str_contains($html, 'name="group_copy" value="1"  checked="checked"'));
check('lists overview for the bestuur: all lists and the create form', str_contains($html, 'Nieuwsbrief') && str_contains($html, 'Werkgroep') && str_contains($html, 'Nieuwe verzendlijst'));
AVPVH_Mailing_Lists::exclude($news, 5, 'dubbel');
$html = render_page(['view' => 'list', 'id' => $news]);
check('list page for the bestuur: settings, sources, addresses, exclusions', str_contains($html, 'Instellingen wijzigen') && str_contains($html, 'Status: Lid')
    && str_contains($html, 'anna@example.test') && str_contains($html, 'Uitsluiting opheffen') && str_contains($html, 'dubbel') && str_contains($html, 'Verzendlijst verwijderen'));
check('a newsletter list offers the Mailchimp export to its owners', str_contains($html, 'value="avpvh_mailing_list_export"') && str_contains($html, 'Mailchimp meldt dat niet terug'));
check('a practical list has no Mailchimp export', !str_contains(render_page(['view' => 'list', 'id' => $boek]), 'avpvh_mailing_list_export'));
$GLOBALS['test']['choices'] = ['newsletter' => [2 => 'bram.nieuws@example.test']];
$export = AVPVH_Mailing_Lists_Admin::export(AVPVH_Mailing_Lists::get_list($news));
unset($GLOBALS['test']['choices']);
check('the export: the list\'s recipients with their newsletter address, as a CSV file', $export['filename'] === 'mailchimp-Nieuwsbrief-2026-11-29.csv'
    && $export['body'] === "\"Email Address\",\"First Name\",\"Last Name\"\nanna@example.test,Anna,Voorbeeld\nbram.nieuws@example.test,Bram,Proef\n");
check('a practical list cannot be exported', str_starts_with(post('handle_list_export', ['id' => $boek]), 'die: Alleen een nieuwsbrieflijst'));
as_boek();
check('only owners may export', str_starts_with(post('handle_list_export', ['id' => $news]), 'die: Geen toegang'));
as_manager();
$html = render_page(['view' => 'list', 'id' => $boek, 'person_search' => 'proef']);
check('person search offers people from the administration', str_contains($html, 'Bram Proef (Lid)') && str_contains($html, 'value="member"'));
$html = render_page(['view' => 'list', 'id' => $boek, 'person_search' => 'niemand']);
check('nobody found: add them to the administration first', str_contains($html, 'Nieuwe persoon'));

as_boek();
$html = render_page(['view' => 'lists']);
check('lists overview for boek: own lists only, no create form', str_contains($html, 'Werkgroep') && !str_contains($html, 'Nieuwsbrief') && !str_contains($html, 'Nieuwe verzendlijst'));
AVPVH_Mailing_Lists::save_list(['name' => 'Alleen versturen', 'description' => 'Fictief', 'kind' => 'practical', 'owner_groups' => ['bestuur'], 'sender_groups' => ['boek'], 'statuses' => ['active']]);
$send_only = max(array_map(static fn($l) => $l->id, AVPVH_Mailing_Lists::get_lists()));
AVPVH_Mailing_Lists::add_source($send_only, 'group', 'boek');
$html = render_page(['view' => 'list', 'id' => $send_only]);
check('list page for a sender: names, reachable, no addresses, no changes',
    str_contains($html, 'Bram Proef') && str_contains($html, 'Per e-mail bereikbaar') && !str_contains($html, 'bram@example.test')
    && !str_contains($html, 'Instellingen wijzigen') && !str_contains($html, 'Bron toevoegen'));
$html = render_page(['view' => 'list', 'id' => $boek]);
check('list page for an owner: change settings, no delete', str_contains($html, 'Instellingen wijzigen') && !str_contains($html, 'Verzendlijst verwijderen'));
as_member();
check('an outsider cannot open a list', str_starts_with(render_page(['view' => 'list', 'id' => $boek]), 'die: Geen toegang'));

// --- Notices, copies and sending addresses ------------------------------------
as_boek();
$html = render_page(['mailing_saved' => '1', 'deleted' => '1']);
check('notices: draft saved and draft deleted', str_contains($html, 'Concept opgeslagen.') && str_contains($html, 'Concept verwijderd.'));
$GLOBALS['wpdb']->update('wp_avm_mailings', ['failed_count' => 1, 'copies' => 'boek@example.test'], ['id' => $mailing_id]);
$html = render_page([]);
check('overview: no count for a draft, failures counted', str_contains($html, '<td>—</td>') && str_contains($html, '(1 mislukt)'));
$html = render_page(['view' => 'mailing', 'id' => $mailing_id]);
check('sent mailing: where the copy went', str_contains($html, 'Kopie naar:') && str_contains($html, 'boek@example.test'));
$copy_list = make_list('Boekgroep', 'practical', ['boek'], ['boek'], [], [['member', 1]], 1, 'boek@example.test');
$copy_draft = AVPVH_Mailings::save_draft(['subject' => 'Met kopie', 'body' => '<p>x</p>', 'list_ids' => [$copy_list]]);
$html = render_page(['view' => 'mailing', 'id' => $copy_draft]);
check('draft: where the copy will go', str_contains($html, 'Kopie gaat naar:') && str_contains($html, 'boek@example.test'));
$GLOBALS['test']['options']['fluentmail-settings'] = ['mappings' => ['boek@example.test' => 'b']];
$html = render_page(['view' => 'list', 'id' => $copy_list, 'list_error' => 'name']);
check('list page: the sending addresses FluentSMTP has, and the error', str_contains($html, '<option value="boek@example.test"') && str_contains($html, 'notice-error'));
$html = render_page(['view' => 'edit']);
check('edit page: shows FluentSMTP sending address dropdown when configured', str_contains($html, 'id="avpvh-mailing-from-email"') && str_contains($html, '<option value="boek@example.test"'));
$GLOBALS['test']['display_name'] = '';
$GLOBALS['test']['member'] = null;
$GLOBALS['test']['user_email'] = '';
$html = render_page(['view' => 'edit']);
check('edit page: fallback descriptions when current user has no name or email',
    str_contains($html, 'overschrijft de naam van de verzendlijst voor deze mailing.')
    && str_contains($html, 'laat antwoorden naar een ander e-mailadres gaan dan de verzendlijst.'));
$GLOBALS['test']['display_name'] = 'Anna Voorbeeld';
$GLOBALS['test']['member'] = (object) ['id' => 1, 'email' => 'anna@example.test'];
$GLOBALS['test']['user_email'] = 'beheerder@example.test';
$empty = make_list('Leeg', 'practical', ['boek'], ['boek'], [], []);
check('a list without sources says so', str_contains(render_page(['view' => 'list', 'id' => $empty]), 'Nog geen bronnen.'));

// --- Menu -------------------------------------------------------------------------
function add_submenu_page($parent, $title, $menu, $cap, $slug, $callback) {
    if ($parent === null) {
        $GLOBALS['test']['hidden'] = $slug;
        return 'admin_page_' . $slug;
    }
    $GLOBALS['test']['menu'] = [$slug, $cap];
    return 'avpvh_page_' . $slug;
}
as_boek();
AVPVH_Mailings_Admin::register_menu();
check('menu item for a sender', $GLOBALS['test']['menu'] === ['avpvh-mailings', 'read']);
check('the old page is a hidden page that redirects', $GLOBALS['test']['hidden'] === 'avpvh-newsletter'
    && ($GLOBALS['test']['actions']['load-admin_page_avpvh-newsletter'][0] ?? null) === [AVPVH_Mailings_Admin::class, 'redirect_old_page']);
as_member();
AVPVH_Mailings_Admin::register_menu();
check('menu item hidden for others', $GLOBALS['test']['menu'] === ['avpvh-mailings', 'manage_options']);
check('known groups come from the directory', AVPVH_Mailing_Lists_Admin::known_groups() === AVPVH_Directory::PVH_GROUPS);

// --- A fresh start: nothing yet -------------------------------------------------
test_reset();
as_manager();
check('no mailings yet', str_contains(render_page([]), 'Nog geen mailings.'));
check('no list to send to yet', str_contains(render_page(['view' => 'edit']), 'nog geen verzendlijst'));
check('no lists yet', str_contains(render_page(['view' => 'lists']), 'Nog geen verzendlijsten.'));

// --- Sending addresses linked to administrators (AVPVH_Role_Emails) --------------
test_reset();
$GLOBALS['test']['options']['fluentmail-settings'] = ['mappings' => ['info@example.org' => 'a', 'admin@example.org' => 'b']];
$GLOBALS['test']['options'][AVPVH_Role_Emails::OPTION] = ['admin' => ['address' => 'admin@example.org', 'role' => AVPVH_Role_Emails::ADMINISTRATORS, 'label' => 'Beheer']];
as_manager();
$admin_list = make_list('Admin', 'practical', ['bestuur'], ['bestuur'], [], []);
$GLOBALS['test']['wp_admin'] = false;
check('forms: an admin-only address is not offered to a non-administrator', !str_contains(render_page(['view' => 'lists']), 'value="admin@example.org"')
    && !str_contains(render_page(['view' => 'edit']), 'value="admin@example.org"')
    && str_contains(render_page(['view' => 'edit']), 'value="info@example.org"'));
check('a crafted list save with an admin-only address from a non-administrator is refused',
    str_contains(post('handle_list_save', ['id' => $admin_list, 'name' => 'Admin', 'from_email' => 'admin@example.org']), 'list_error=from_email')
    && AVPVH_Mailing_Lists::get_list($admin_list)->from_email === '');
$draft = AVPVH_Mailings::save_draft(['subject' => 'Admin', 'body' => '<p>x</p>', 'list_ids' => [$admin_list]]);
post('handle_save', ['id' => $draft, 'subject' => 'Admin', 'body' => '<p>x</p>', 'list_ids' => [$admin_list], 'from_email' => 'admin@example.org']);
check('a crafted mailing save with an admin-only address from a non-administrator falls back to the default', AVPVH_Mailings::get_mailing($draft)->from_email === '');
$GLOBALS['test']['wp_admin'] = true;
check('forms: an admin-only address is offered to an administrator', str_contains(render_page(['view' => 'lists']), 'value="admin@example.org"')
    && str_contains(render_page(['view' => 'edit']), 'value="admin@example.org"'));
check('an administrator sets an admin-only address on a list', str_contains(post('handle_list_save', ['id' => $admin_list, 'name' => 'Admin', 'from_email' => 'admin@example.org']), 'list_saved=1')
    && AVPVH_Mailing_Lists::get_list($admin_list)->from_email === 'admin@example.org');
post('handle_save', ['id' => $draft, 'subject' => 'Admin', 'body' => '<p>x</p>', 'list_ids' => [$admin_list], 'from_email' => 'admin@example.org']);
check('an administrator sets an admin-only address on a mailing', AVPVH_Mailings::get_mailing($draft)->from_email === 'admin@example.org');
$GLOBALS['test']['wp_admin'] = false;
check('a non-administrator editing that list keeps the address and sees it selected',
    str_contains(render_page(['view' => 'list', 'id' => $admin_list]), 'value="admin@example.org"  selected')
    && str_contains(post('handle_list_save', ['id' => $admin_list, 'name' => 'Admin', 'from_email' => 'admin@example.org']), 'list_saved=1')
    && AVPVH_Mailing_Lists::get_list($admin_list)->from_email === 'admin@example.org');
post('handle_save', ['id' => $draft, 'subject' => 'Admin', 'body' => '<p>y</p>', 'list_ids' => [$admin_list], 'from_email' => 'admin@example.org']);
check('a non-administrator editing that mailing keeps the address', AVPVH_Mailings::get_mailing($draft)->from_email === 'admin@example.org');

finish_tests('Mailings admin');
