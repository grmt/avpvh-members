<?php
declare(strict_types=1);

/**
 * AVPVH_Mailings: drafts, the mail as sent, fixing the recipients, sending
 * in batches with the result per recipient, and resuming. In-memory
 * database, fictitious people (tests/fixtures/mailings.php).
 *
 * Run: php scripts/test-mailings.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';

test_reset();
AVPVH_Mailing_Sender::init();
check('the batch hook is registered', ($GLOBALS['test']['actions'][AVPVH_Mailing_Sender::BATCH_HOOK][0] ?? null) === [AVPVH_Mailing_Sender::class, 'process_batch']);

$news = make_list('Nieuwsbrief', 'newsletter', ['bestuur'], ['secretaris'], ['active'], [['status', 'active']]);
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30], ['member', 1]]);

// --- Drafts ------------------------------------------------------------------
$clean = AVPVH_Mailings::clean_draft([
    'subject' => ' <b>Nieuws</b> ', 'body' => '<p><strong>Hallo</strong></p><script>alert(1)</script>', 'list_ids' => [$news, $boek, 99],
], [$boek]);
check('draft: subject cleaned, script removed, only sendable lists kept',
    $clean['subject'] === 'Nieuws' && $clean['body'] === '<p><strong>Hallo</strong></p>' && $clean['list_ids'] === [$boek]);
$id = AVPVH_Mailings::save_draft($clean);
$mailing = AVPVH_Mailings::get_mailing($id);
check('draft stored with its lists', $mailing->status === 'draft' && $mailing->list_ids === [$boek] && $mailing->created_by === 1);
check('draft updated in place', AVPVH_Mailings::save_draft(['subject' => 'Nieuws 2'] + $clean, $id) === $id && AVPVH_Mailings::get_mailing($id)->subject === 'Nieuws 2');
check('unknown mailing is null', AVPVH_Mailings::get_mailing(999) === null);
check('broken list ids decode to none', AVPVH_Mailings::decode((object) ['id' => '1', 'list_ids' => 'x'])->list_ids === []);

check('html upload: body only, cleaned', AVPVH_Mailings::html_from_upload('<html><head><title>x</title></head><body class="a"><h1>Kop</h1><script>x()</script></body></html>') === '<h1>Kop</h1>');
check('html upload without body tag: the whole fragment', AVPVH_Mailings::html_from_upload(' <p>Los</p> ') === '<p>Los</p>');

// --- Who sees which mailing ---------------------------------------------------
$mailings = [
    (object) ['id' => 1, 'created_by' => 5, 'list_ids' => [$news]],
    (object) ['id' => 2, 'created_by' => 5, 'list_ids' => [$boek]],
    (object) ['id' => 3, 'created_by' => 1, 'list_ids' => []],
    (object) ['id' => 4, 'created_by' => 5, 'list_ids' => [$news, $boek]],
];
$ids = static fn(array $list): array => array_map(static fn($m) => $m->id, $list);
check('manager sees every mailing', $ids(AVPVH_Mailings::visible($mailings, [], true, 1)) === [1, 2, 3, 4]);
check('sender sees mailings to their lists and their own drafts', $ids(AVPVH_Mailings::visible($mailings, [$boek], false, 1)) === [2, 3]);

// --- Recipients across lists ------------------------------------------------
$recipients = AVPVH_Mailings::recipients([AVPVH_Mailing_Lists::get_list($news), AVPVH_Mailing_Lists::get_list($boek)]);
check('union of lists: each person once', array_map(static fn($m) => (int) $m->id, $recipients['recipients']) === [1, 2, 3]);
check('skipped people carry their list', $recipients['skipped'][0]['list'] === 'Nieuwsbrief');

// --- The mail ----------------------------------------------------------------
$html = AVPVH_Mailing_Mail::render((object) ['subject' => 'Kop & staart', 'body' => '<p>Tekst</p>'], [AVPVH_Mailing_Lists::get_list($boek)]);
check('mail: body, subject escaped, why you get it', str_contains($html, '<p>Tekst</p>') && str_contains($html, '<title>Kop &amp; staart</title>') && str_contains($html, 'verzendlijst “Boek”'));
check('practical mail: no newsletter unsubscribe line', !str_contains($html, 'Geen nieuwsbrief meer'));
$html = AVPVH_Mailing_Mail::render((object) ['subject' => 'x', 'body' => ''], [AVPVH_Mailing_Lists::get_list($news)]);
check('newsletter mail: how to stop it, with the profile link', str_contains($html, 'Geen nieuwsbrief meer ontvangen?') && str_contains($html, 'https://club.example.test/leden/profiel/'));
// --- Sender name and replies ------------------------------------------------
$plain = (object) ['from_name' => '', 'reply_to' => ''];
$own = (object) ['from_name' => 'Werkgroep "Boek" <x>', 'reply_to' => 'boek@example.test'];
$silent = (object) ['from_name' => '', 'reply_to' => AVPVH_Mailing_Lists::NOREPLY];
check('defaults: club name and secretaris', AVPVH_Mailing_Mail::from_name([$plain]) === 'AV Philips van Horne' && AVPVH_Mailing_Mail::reply_to([$plain]) === 'info@avphilipsvanhorne.nl');
check('a list of its own: its name (no header characters) and address', AVPVH_Mailing_Mail::from_name([$plain, $own]) === 'Werkgroep Boek x' && AVPVH_Mailing_Mail::reply_to([$plain, $own]) === 'boek@example.test');
check('no replies: the noreply address, first list wins', AVPVH_Mailing_Mail::reply_to([$silent, $own]) === 'no-reply@avphilipsvanhorne.nl');
check('a broken reply setting falls back to the default', AVPVH_Mailing_Mail::reply_to([(object) ['reply_to' => 'geen adres']]) === 'info@avphilipsvanhorne.nl');
$html = AVPVH_Mailing_Mail::render((object) ['subject' => 'x', 'body' => ''], [(object) ['name' => 'Stil', 'kind' => 'practical', 'reply_to' => AVPVH_Mailing_Lists::NOREPLY]]);
check('no-reply mail says replies are not read', str_contains($html, 'Antwoorden op deze e-mail worden niet gelezen.'));
check('other mails do not', !str_contains(AVPVH_Mailing_Mail::render((object) ['subject' => 'x', 'body' => ''], [(object) ['name' => 'x', 'kind' => 'practical', 'reply_to' => '']]), 'niet gelezen'));
check('lists of a mailing skip deleted lists', count(AVPVH_Mailings::lists_of((object) ['list_ids' => [$news, 999]])) === 1);

// --- Queueing: refusals --------------------------------------------------------
check('queue: unknown mailing', AVPVH_Mailing_Sender::queue(999) instanceof WP_Error);
$empty = AVPVH_Mailings::save_draft(['subject' => '', 'body' => '', 'list_ids' => [$boek]]);
check('queue: empty subject or text refused', AVPVH_Mailing_Sender::queue($empty)->get_error_code() === 'empty');
$nobody = AVPVH_Mailings::save_draft(['subject' => 'x', 'body' => '<p>x</p>', 'list_ids' => []]);
check('queue: no list, nobody', AVPVH_Mailing_Sender::queue($nobody)->get_error_code() === 'nobody');

// --- Queueing and sending ------------------------------------------------------
$sent = AVPVH_Mailing_Sender::queue($id);
$mailing = AVPVH_Mailings::get_mailing($id);
check('queue: recipients fixed and counted', $sent === 3 && (int) $mailing->recipient_count === 3 && (int) $mailing->sent_by === 1);
check('first batch sent in the request: one mail per person, HTML', count($GLOBALS['test']['mails']) === 3
    && array_column($GLOBALS['test']['mails'], 'to') === ['bram@example.test', 'cor@example.test', 'anna@example.test']
    && $GLOBALS['test']['mails'][0]['headers'] === ['Content-Type: text/html; charset=UTF-8', 'Reply-To: info@avphilipsvanhorne.nl']
    && $GLOBALS['test']['mails'][0]['from_name'] === 'AV Philips van Horne');
check('the sender name filter is removed after each mail', apply_filters('wp_mail_from_name', 'WordPress') === 'WordPress');
check('all sent: mailing marked sent', $mailing->status === 'sent' && $mailing->finished_at !== null && (int) $mailing->failed_count === 0);
$rows = AVPVH_Mailings::get_recipients($id);
check('each recipient row: sent with time and name', count($rows) === 3 && $rows[0]->status === 'sent' && $rows[0]->sent_at !== null && $rows[0]->last_name === 'Proef');
check('progress counts', AVPVH_Mailings::progress($rows) === ['sent' => 3, 'failed' => 0, 'pending' => 0]);
check('a sent mailing cannot be queued again', AVPVH_Mailing_Sender::queue($id)->get_error_code() === 'state');
check('a sent mailing is no longer a draft to save', AVPVH_Mailings::save_draft($clean, $id) === 0);
check('a sent mailing cannot be deleted as a draft', !AVPVH_Mailings::delete_draft($id) && AVPVH_Mailings::get_mailing($id) !== null);
check('a draft can be deleted', AVPVH_Mailings::delete_draft($nobody) && AVPVH_Mailings::get_mailing($nobody) === null);

// --- Failures and batches --------------------------------------------------------
test_reset();
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30], ['member', 1]]);
$id = AVPVH_Mailings::save_draft(['subject' => 'Mislukt', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
$GLOBALS['test']['mail_ok'] = false;
AVPVH_Mailing_Sender::queue($id);
$rows = AVPVH_Mailings::get_recipients($id);
check('failed mail: status and the SMTP error kept', $rows[0]->status === 'failed' && $rows[0]->error === 'SMTP weigert');
check('failed mails counted on the mailing', (int) AVPVH_Mailings::get_mailing($id)->failed_count === 3);
check('wp_mail_failed listener removed after each mail', ($GLOBALS['test']['actions']['wp_mail_failed'] ?? []) === []);

test_reset();
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30], ['member', 1]]);
$id = AVPVH_Mailings::save_draft(['subject' => 'In delen', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
// Pretend the first two were sent in an earlier request and two more are waiting.
$GLOBALS['wpdb']->update('wp_avm_mailings', ['status' => 'sending'], ['id' => $id]);
foreach ([1 => 'sent', 2 => 'pending', 3 => 'pending'] as $member => $status) {
    $GLOBALS['wpdb']->insert('wp_avm_mailing_recipients', ['mailing_id' => $id, 'member_id' => $member, 'email' => "p$member@example.test", 'status' => $status]);
}
$GLOBALS['wpdb']->update('wp_avm_mailing_recipients', ['status' => 'sending'], ['mailing_id' => $id, 'member_id' => 3]);
AVPVH_Mailing_Sender::process_batch($id);
check('a row already claimed by another run is not sent again', count($GLOBALS['test']['mails']) === 1 && $GLOBALS['test']['mails'][0]['to'] === 'p2@example.test');
check('nothing pending any more: mailing sent', AVPVH_Mailings::get_mailing($id)->status === 'sent');
AVPVH_Mailing_Sender::process_batch($id);
check('a finished mailing is left alone', count($GLOBALS['test']['mails']) === 1);

// Another run claims the row between reading the batch and sending it.
test_reset();
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], []);
$id = AVPVH_Mailings::save_draft(['subject' => 'Gelijktijdig', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
$GLOBALS['wpdb']->update('wp_avm_mailings', ['status' => 'sending'], ['id' => $id]);
$GLOBALS['wpdb']->insert('wp_avm_mailing_recipients', ['mailing_id' => $id, 'member_id' => 1, 'email' => 'p1@example.test', 'status' => 'pending']);
$GLOBALS['wpdb']->refuse_updates = ['wp_avm_mailing_recipients'];
AVPVH_Mailing_Sender::process_batch($id);
check('a row claimed by another run in the meantime is skipped', $GLOBALS['test']['mails'] === []);

// Another request sends the draft between reading and claiming it.
test_reset();
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['member', 1]]);
$id = AVPVH_Mailings::save_draft(['subject' => 'Dubbel', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
$GLOBALS['wpdb']->refuse_updates = ['wp_avm_mailings'];
$result = AVPVH_Mailing_Sender::queue($id);
check('a draft claimed by another request is not queued twice', is_wp_error($result) && $result->get_error_code() === 'state' && $GLOBALS['test']['mails'] === []);

test_reset();
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], []);
$id = AVPVH_Mailings::save_draft(['subject' => 'Groot', 'body' => '<p>x</p>', 'list_ids' => [$boek]]);
$GLOBALS['wpdb']->update('wp_avm_mailings', ['status' => 'sending'], ['id' => $id]);
for ($i = 1; $i <= AVPVH_Mailing_Sender::BATCH_SIZE + 5; $i++) {
    $GLOBALS['wpdb']->insert('wp_avm_mailing_recipients', ['mailing_id' => $id, 'member_id' => 100 + $i, 'email' => "p$i@example.test", 'status' => 'pending']);
}
AVPVH_Mailing_Sender::process_batch($id);
check('one batch at a time', count($GLOBALS['test']['mails']) === AVPVH_Mailing_Sender::BATCH_SIZE);
check('the rest is scheduled', wp_next_scheduled(AVPVH_Mailing_Sender::BATCH_HOOK, [$id]) !== false && AVPVH_Mailings::get_mailing($id)->status === 'sending');
AVPVH_Mailing_Sender::resume_unfinished();
check('resume skips a mailing whose next batch is scheduled', count($GLOBALS['test']['mails']) === AVPVH_Mailing_Sender::BATCH_SIZE);
$GLOBALS['test']['scheduled'] = [];
AVPVH_Mailing_Sender::resume_unfinished();
check('resume sends the rest when the cron event went missing', count($GLOBALS['test']['mails']) === AVPVH_Mailing_Sender::BATCH_SIZE + 5
    && AVPVH_Mailings::get_mailing($id)->status === 'sent');
// --- One copy per mailing for the group --------------------------------------
test_reset();
$news = make_list('Nieuwsbrief', 'newsletter', ['bestuur'], ['secretaris'], ['active'], [['status', 'active']], 1, AVPVH_Mailing_Lists::NOREPLY);
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30]], 1, 'boek@example.test');
$stil = make_list('Stil', 'practical', ['boek'], ['boek'], [], [['member', 1]], 0);
check('copy addresses: reply address, default for no replies, none when switched off', AVPVH_Mailing_Mail::copy_addresses(array_map([AVPVH_Mailing_Lists::class, 'get_list'], [$news, $boek, $stil]))
    === ['info@avphilipsvanhorne.nl', 'boek@example.test']);
check('a list without the setting keeps a copy', AVPVH_Mailing_Mail::copy_addresses([(object) ['reply_to' => '']]) === ['info@avphilipsvanhorne.nl']);
$id = AVPVH_Mailings::save_draft(['subject' => 'Boekdag', 'body' => '<p>Kom!</p>', 'list_ids' => [$boek, $stil]]);
AVPVH_Mailing_Sender::queue($id);
$copies = array_values(array_filter($GLOBALS['test']['mails'], static fn($m) => str_starts_with($m['subject'], '[Kopie]')));
check('one copy per mailing, not per recipient, to the group', count($copies) === 1 && $copies[0]['to'] === 'boek@example.test' && $copies[0]['subject'] === '[Kopie] Boekdag');
check('the copy says which lists, how many and who sent it', str_contains($copies[0]['body'], 'Kopie van de mailing aan “Boek”, “Stil” (3 ontvangers), verstuurd door Anna Voorbeeld')
    && str_contains($copies[0]['body'], '<p>Kom!</p>'));
check('recipients still get the mail without the note', count($GLOBALS['test']['mails']) === 4 && !str_contains($GLOBALS['test']['mails'][1]['body'], 'Kopie van de mailing'));
check('the copy addresses are kept on the mailing', AVPVH_Mailings::get_mailing($id)->copies === 'boek@example.test');
$GLOBALS['test']['mails'] = [];
$id = AVPVH_Mailings::save_draft(['subject' => 'Stil', 'body' => '<p>x</p>', 'list_ids' => [$stil]]);
AVPVH_Mailing_Sender::queue($id);
check('copy switched off: only the recipient', count($GLOBALS['test']['mails']) === 1 && AVPVH_Mailings::get_mailing($id)->copies === '');

// --- Sending address ---------------------------------------------------------
test_reset();
check('without FluentSMTP: no sending addresses, site default', AVPVH_Mailing_Mail::sender_addresses() === [] && AVPVH_Mailing_Mail::from_email([(object) ['from_email' => 'boek@example.test']]) === '');
$GLOBALS['test']['options']['fluentmail-settings'] = ['mappings' => ['Penningmeester@example.test' => 'a', 'boek@example.test' => 'b', 'info@avphilipsvanhorne.nl' => 'c', 'kapot' => 'd']];
check('sending addresses: FluentSMTP connections, lower case, valid only', AVPVH_Mailing_Mail::sender_addresses() === ['boek@example.test', 'info@avphilipsvanhorne.nl', 'penningmeester@example.test']);
check('own sending address wins', AVPVH_Mailing_Mail::from_email([(object) ['from_email' => 'Penningmeester@example.test', 'reply_to' => 'boek@example.test']]) === 'penningmeester@example.test');
check('else the reply address when the site can send from it', AVPVH_Mailing_Mail::from_email([(object) ['from_email' => '', 'reply_to' => 'boek@example.test']]) === 'boek@example.test'
    && AVPVH_Mailing_Mail::from_email([(object) ['reply_to' => '']]) === 'info@avphilipsvanhorne.nl');
check('an address without connection falls back to the site default', AVPVH_Mailing_Mail::from_email([(object) ['from_email' => 'weg@example.test', 'reply_to' => 'elders@example.test']]) === '');
AVPVH_Mailing_Mail::send('x@example.test', (object) ['subject' => 's'], '<p>x</p>', [(object) ['from_email' => '', 'reply_to' => 'boek@example.test']]);
check('send uses the sending address, filters removed afterwards', $GLOBALS['test']['mails'][0]['from'] === 'boek@example.test' && apply_filters('wp_mail_from', 'site@example.test') === 'site@example.test');
AVPVH_Mailing_Mail::send('x@example.test', (object) ['subject' => 's'], '<p>x</p>', [(object) ['reply_to' => 'elders@example.test']]);
check('no sendable address: the site default stays', $GLOBALS['test']['mails'][1]['from'] === 'site@example.test');

check('progress treats sending as not done', AVPVH_Mailings::progress([(object) ['status' => 'sending'], (object) ['status' => 'failed']]) === ['sent' => 0, 'failed' => 1, 'pending' => 1]);

// --- Body formatting (TinyMCE blank-line paragraphs vs uploaded HTML) --------
$plain_body = "Dag allemaal,\r\n\r\nRegel een\r\nRegel twee\r\n\r\nGroet";
$plain_html = AVPVH_Mailing_Mail::render((object) ['subject' => 'Opmaak', 'body' => $plain_body], [(object) ['name' => 'Bestuur', 'kind' => 'practical', 'reply_to' => '']]);
check('plain editor paragraphs become <p> and single newlines become <br>',
    str_contains($plain_html, '<p>Dag allemaal,</p>') && str_contains($plain_html, "<p>Regel een<br>\nRegel twee</p>") && str_contains($plain_html, '<p>Groet</p>'));
$copy_html = AVPVH_Mailing_Mail::render_copy((object) ['subject' => 'Opmaak', 'body' => $plain_body], [(object) ['name' => 'Bestuur', 'kind' => 'practical', 'reply_to' => '']], 2, 'Anna Voorbeeld');
check('copy keeps both banner and formatted paragraphs',
    str_contains($copy_html, 'Kopie van de mailing') && str_contains($copy_html, '<p>Dag allemaal,</p>') && str_contains($copy_html, '<p>Groet</p>'));
$table_body = "<table>\n<tr><td>Cel</td></tr>\n</table>";
$table_html = AVPVH_Mailing_Mail::render((object) ['subject' => 'Tabel', 'body' => $table_body], [(object) ['name' => 'Bestuur', 'kind' => 'practical', 'reply_to' => '']]);
check('uploaded HTML tables are left untouched', str_contains($table_html, $table_body));

if (!function_exists('get_site_icon_url')) {
    function get_site_icon_url(int $size = 512): string {
        return $GLOBALS['test']['site_icon_url'] ?? 'http://club.example.test/wp-content/plugins/avpvh-gallery/frontend/images/troffel-150.png';
    }
}
$GLOBALS['test']['site_icon_url'] = '';
check('empty site icon returns no logo URL', AVPVH_Mailing_Mail::logo_url() === '');
$GLOBALS['test']['site_icon_url'] = 'http://club.example.test/wp-content/plugins/avpvh-gallery/frontend/images/troffel-150.png';
$branded = AVPVH_Mailing_Mail::render((object) ['subject' => 'Logo', 'body' => '<p>Hallo</p>'], [(object) ['name' => 'Bestuur', 'kind' => 'practical', 'reply_to' => '']]);
check('header uses HTTPS site icon (troffel) and association title',
    str_contains($branded, 'src="https://club.example.test/wp-content/plugins/avpvh-gallery/frontend/images/troffel-150.png"')
    && str_contains($branded, 'Archeologische Vereniging Philips van Horne'));

if (!function_exists('set_url_scheme')) {
    function set_url_scheme(string $url, ?string $scheme = null): string {
        return $scheme === 'https' ? (string) preg_replace('#^http://#i', 'https://', $url) : $url;
    }
}
if (!function_exists('wpautop')) {
    function wpautop(string $text): string {
        return '<p>' . trim($text) . '</p>';
    }
}
if (!function_exists('make_clickable')) {
    function make_clickable(string $text): string {
        return (string) preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $text);
    }
}
check('logo_url uses set_url_scheme when available',
    AVPVH_Mailing_Mail::logo_url() === 'https://club.example.test/wp-content/plugins/avpvh-gallery/frontend/images/troffel-150.png');
check('format_body uses wpautop and make_clickable when available',
    AVPVH_Mailing_Mail::format_body('Zie https://club.example.test/') === '<p>Zie <a href="https://club.example.test/">https://club.example.test/</a></p>');

// --- Per-mailing sender overrides and CC to info@ ----------------------------
test_reset();
$GLOBALS['test']['options']['fluentmail-settings'] = ['mappings' => ['secretaris@example.test' => 'a', 'info@avphilipsvanhorne.nl' => 'b']];
$bestuur = make_list('Bestuur', 'practical', ['bestuur'], ['bestuur'], [], [['member', 1]], 1, 'secretaris@example.test');
$list_obj = AVPVH_Mailing_Lists::get_list($bestuur);

$override_clean = AVPVH_Mailings::clean_draft([
    'subject'    => 'Website',
    'body'       => 'Tekst',
    'list_ids'   => [$bestuur],
    'from_name'  => 'Anna Voorbeeld (IT-beheer)',
    'from_email' => 'info@avphilipsvanhorne.nl',
    'reply_to'   => 'anna@example.test',
    'cc_info'    => '1',
], [$bestuur]);
check('clean_draft keeps valid sender overrides and cc_info',
    $override_clean['from_name'] === 'Anna Voorbeeld (IT-beheer)'
    && $override_clean['from_email'] === 'info@avphilipsvanhorne.nl'
    && $override_clean['reply_to'] === 'anna@example.test'
    && $override_clean['cc_info'] === 1);

$bad_override = AVPVH_Mailings::clean_draft([
    'subject'    => 'x',
    'body'       => 'y',
    'list_ids'   => [$bestuur],
    'from_email' => 'niet-gekoppeld@example.test',
    'reply_to'   => 'geen-adres',
], [$bestuur]);
check('clean_draft drops unconfigured from_email and invalid reply_to',
    $bad_override['from_email'] === '' && $bad_override['reply_to'] === '' && $bad_override['cc_info'] === 0);

$oid = AVPVH_Mailings::save_draft($override_clean);
$omailing = AVPVH_Mailings::get_mailing($oid);
check('per-mailing overrides win over list defaults',
    AVPVH_Mailing_Mail::from_name([$list_obj], $omailing) === 'Anna Voorbeeld (IT-beheer)'
    && AVPVH_Mailing_Mail::from_email([$list_obj], $omailing) === 'info@avphilipsvanhorne.nl'
    && AVPVH_Mailing_Mail::reply_to([$list_obj], $omailing) === 'anna@example.test');
check('cc_info adds info@ to copy addresses alongside list copy',
    AVPVH_Mailing_Mail::copy_addresses([$list_obj], $omailing) === ['secretaris@example.test', 'info@avphilipsvanhorne.nl']);

// When reply_to is overridden to an external personal address and from_email is blank,
// from_email falls back to info@ (not secretaris@).
$reply_only = (object) ['from_name' => 'Anna', 'from_email' => '', 'reply_to' => 'anna@example.test', 'cc_info' => 0];
check('reply_to override without from_email avoids list officer address',
    AVPVH_Mailing_Mail::from_email([$list_obj], $reply_only) === 'info@avphilipsvanhorne.nl');
check('reply_to override to a sendable address uses that address as from_email',
    AVPVH_Mailing_Mail::from_email([$list_obj], (object) ['from_email' => '', 'reply_to' => 'info@avphilipsvanhorne.nl']) === 'info@avphilipsvanhorne.nl');
check('per-mailing noreply override returns noreply address',
    AVPVH_Mailing_Mail::reply_to([$list_obj], (object) ['reply_to' => AVPVH_Mailing_Lists::NOREPLY]) === AVPVH_Mailing_Mail::NOREPLY_ADDRESS);

AVPVH_Mailing_Sender::queue($oid);
$recipient_mail = array_values(array_filter($GLOBALS['test']['mails'], static fn($m) => $m['to'] === 'anna@example.test'))[0] ?? null;
$copy_tos = array_values(array_map(static fn($m) => $m['to'], array_filter($GLOBALS['test']['mails'], static fn($m) => str_starts_with($m['subject'], '[Kopie]'))));
check('queued mailing sends with overridden sender/reply-to and sends copy to info@',
    $recipient_mail !== null
    && $recipient_mail['from_name'] === 'Anna Voorbeeld (IT-beheer)'
    && $recipient_mail['from'] === 'info@avphilipsvanhorne.nl'
    && in_array('Reply-To: anna@example.test', $recipient_mail['headers'], true)
    && $copy_tos === ['secretaris@example.test', 'info@avphilipsvanhorne.nl']);

// --- Admin-only sending addresses (setting) -----------------------------------
test_reset();
$GLOBALS['test']['options']['fluentmail-settings'] = ['mappings' => ['info@example.org' => 'a', 'Admin@example.org' => 'b']];
$admin_list = AVPVH_Mailing_Lists::get_list(make_list('Admin', 'practical', ['bestuur'], ['bestuur'], [], [['member', 1]], 1, 'info@example.org'));
check('by default no address is admin-only', AVPVH_Mailing_Mail::admin_only_senders() === []
    && AVPVH_Mailing_Mail::choosable_sender_addresses() === ['admin@example.org', 'info@example.org']);
AVPVH_Mailing_Mail::save_admin_only_senders([' ADMIN@example.org ', 'geen-verbinding@example.org']);
check('the setting keeps only addresses the site can send from, lower case',
    $GLOBALS['test']['options'][AVPVH_Mailing_Mail::ADMIN_ONLY_OPTION] === ['admin@example.org'] && AVPVH_Mailing_Mail::admin_only_senders() === ['admin@example.org']);
check('an admin-only address is not choosable for a non-administrator',
    AVPVH_Mailing_Mail::choosable_sender_addresses() === ['info@example.org']
    && in_array('admin@example.org', AVPVH_Mailing_Mail::sender_addresses(), true));
check('an already stored admin-only address stays choosable for a non-administrator',
    in_array('admin@example.org', AVPVH_Mailing_Mail::choosable_sender_addresses('Admin@example.org'), true));
$crafted = ['subject' => 'x', 'body' => 'y', 'list_ids' => [$admin_list->id], 'from_email' => 'ADMIN@example.org'];
check('clean_draft drops an admin-only address from a non-administrator', AVPVH_Mailings::clean_draft($crafted, [$admin_list->id])['from_email'] === '');
check('clean_draft keeps an admin-only address a non-administrator did not change',
    AVPVH_Mailings::clean_draft($crafted, [$admin_list->id], 'admin@example.org')['from_email'] === 'admin@example.org');
check('a reply address never makes an admin-only address the sender',
    AVPVH_Mailing_Mail::from_email([$admin_list], (object) ['from_email' => '', 'reply_to' => 'admin@example.org']) === ''
    && AVPVH_Mailing_Mail::from_email([(object) ['from_email' => '', 'reply_to' => 'admin@example.org']]) === '');
$GLOBALS['test']['wp_admin'] = true;
check('an admin-only address is choosable for an administrator', in_array('admin@example.org', AVPVH_Mailing_Mail::choosable_sender_addresses(), true));
check('clean_draft keeps an admin-only address from an administrator', AVPVH_Mailings::clean_draft($crafted, [$admin_list->id])['from_email'] === 'admin@example.org');
check('a chosen admin-only address is the sender', AVPVH_Mailing_Mail::from_email([$admin_list], (object) ['from_email' => 'admin@example.org', 'reply_to' => '']) === 'admin@example.org');
$GLOBALS['test']['wp_admin'] = false;
$GLOBALS['test']['actions']['avpvh_mailing_admin_only_senders'] = [static fn(array $a): array => [...$a, 'Info@example.org']];
check('the filter can add admin-only addresses', AVPVH_Mailing_Mail::admin_only_senders() === ['admin@example.org', 'info@example.org']);
unset($GLOBALS['test']['actions']['avpvh_mailing_admin_only_senders']);

finish_tests('Mailing');
