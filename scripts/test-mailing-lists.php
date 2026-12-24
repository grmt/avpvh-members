<?php
declare(strict_types=1);

/**
 * AVPVH_Mailing_Lists: storing lists, who a list reaches and why someone
 * is skipped, and the rights of managers, owners and senders. In-memory
 * database, fictitious people (tests/fixtures/mailings.php).
 *
 * Run: php scripts/test-mailing-lists.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';

test_reset();
$groups = ['leden', 'bestuur', 'boek'];

// --- Cleaning and saving a list ------------------------------------------
$error = AVPVH_Mailing_Lists::clean_list_data(['name' => '  '], $groups);
check('a list needs a name', $error instanceof WP_Error && $error->get_error_code() === 'name');
$clean = AVPVH_Mailing_Lists::clean_list_data([
    'name' => ' Werkgroep ', 'description' => 'Fictief', 'kind' => 'bogus',
    'owner_groups' => ['Bestuur', 'hackers'], 'sender_groups' => ['boek'], 'statuses' => ['active', 'deleted'],
], $groups);
check('clean: trimmed name, unknown kind becomes practical', $clean['name'] === 'Werkgroep' && $clean['kind'] === 'practical');
check('clean: only known groups, lower case', $clean['owner_groups'] === ['bestuur'] && $clean['sender_groups'] === ['boek']);
check('clean: only real statuses', $clean['statuses'] === ['active']);
check('clean: default replies and no own name', $clean['reply_to'] === '' && $clean['from_name'] === '');
check('clean: sending address only one the site can send from',
    AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'from_email' => ' Boek@example.test '], $groups, ['boek@example.test'])['from_email'] === 'boek@example.test'
    && AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'from_email' => 'ander@example.test'], $groups, ['boek@example.test'])->get_error_code() === 'from_email'
    && AVPVH_Mailing_Lists::clean_list_data(['name' => 'x'], $groups)['from_email'] === '');
check('clean: group copy on unless the form says 0', $clean['group_copy'] === 1
    && AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'group_copy' => '0'], $groups)['group_copy'] === 0
    && AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'group_copy' => '1'], $groups)['group_copy'] === 1);
$named = AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'from_name' => " Werkgroep <Boek>\n", 'reply_mode' => 'address', 'reply_to' => ' boek@example.test '], $groups);
check('clean: own sender name without header characters, own reply address', $named['from_name'] === 'Werkgroep Boek' && $named['reply_to'] === 'boek@example.test');
check('clean: no replies', AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'reply_mode' => 'noreply', 'reply_to' => 'boek@example.test'], $groups)['reply_to'] === AVPVH_Mailing_Lists::NOREPLY);
$bad = AVPVH_Mailing_Lists::clean_list_data(['name' => 'x', 'reply_mode' => 'address', 'reply_to' => 'geen adres'], $groups);
check('clean: an invalid reply address is refused', $bad instanceof WP_Error && $bad->get_error_code() === 'reply_to');

$id = AVPVH_Mailing_Lists::save_list($clean);
$list = AVPVH_Mailing_Lists::get_list($id);
check('saved list reads back with decoded arrays', $list->name === 'Werkgroep' && $list->owner_groups === ['bestuur'] && $list->statuses === ['active']);
AVPVH_Mailing_Lists::save_list(['kind' => 'newsletter', 'name' => 'Werkgroep 2'] + $clean, $id);
check('update keeps the id', AVPVH_Mailing_Lists::get_list($id)->name === 'Werkgroep 2' && AVPVH_Mailing_Lists::get_list($id)->kind === 'newsletter');
check('unknown list is null', AVPVH_Mailing_Lists::get_list(999) === null);
check('broken JSON decodes to empty arrays', AVPVH_Mailing_Lists::decode((object) ['id' => '3', 'owner_groups' => 'x', 'sender_groups' => null, 'statuses' => '[]'])->owner_groups === []);

// --- Sources and exclusions ----------------------------------------------
check('add a group source', AVPVH_Mailing_Lists::add_source($id, 'group', 'boek'));
check('the same source twice is refused', !AVPVH_Mailing_Lists::add_source($id, 'group', 'boek'));
check('an unknown source type is refused', !AVPVH_Mailing_Lists::add_source($id, 'email', 'x@example.test'));
check('an empty value is refused', !AVPVH_Mailing_Lists::add_source($id, 'flag', ' '));
AVPVH_Mailing_Lists::add_source($id, 'member', '4');
$sources = AVPVH_Mailing_Lists::get_sources($id);
check('two sources stored', count($sources) === 2);
AVPVH_Mailing_Lists::remove_source($id, (int) $sources[1]->id);
check('a source can be removed', count(AVPVH_Mailing_Lists::get_sources($id)) === 1);

AVPVH_Mailing_Lists::exclude($id, 2, ' wil dit niet ');
AVPVH_Mailing_Lists::exclude($id, 2, 'nog eens');
$exclusions = AVPVH_Mailing_Lists::get_exclusions($id);
check('exclusion stored once, with its reason', count($exclusions) === 1 && $exclusions[2]->reason === 'wil dit niet');
AVPVH_Mailing_Lists::unexclude($id, 2);
check('exclusion can be undone', AVPVH_Mailing_Lists::get_exclusions($id) === []);

// --- Who a source names ---------------------------------------------------
$source = static fn(string $type, string $value): object => (object) ['source_type' => $type, 'source_value' => $value];
check('group: members of the group', AVPVH_Mailing_List_Sources::member_ids($source('group', 'boek')) === [2]);
check('group bestuur includes the officers', AVPVH_Mailing_List_Sources::member_ids($source('group', 'bestuur')) === [1]);
check('group without members', AVPVH_Mailing_List_Sources::member_ids($source('group', 'secretaris')) === []);
check('kenmerk: members with the flag', AVPVH_Mailing_List_Sources::member_ids($source('flag', 'nieuwsbrief')) === [1, 2, 5]);
check('unknown kenmerk: nobody', AVPVH_Mailing_List_Sources::member_ids($source('flag', 'onbekend')) === []);
check('status: members with that status', AVPVH_Mailing_List_Sources::member_ids($source('status', 'inactive')) === [3, 6]);
check('unknown status: nobody', AVPVH_Mailing_List_Sources::member_ids($source('status', 'deleted')) === []);
check('activity: its participants', AVPVH_Mailing_List_Sources::member_ids($source('activity', '30')) === [2, 3]);
check('book order: who ticked the choice, members only', AVPVH_Mailing_List_Sources::member_ids($source('book_order', 'keep_updated')) === [3]);
check('book order: unknown column is refused', AVPVH_Mailing_List_Sources::member_ids($source('book_order', 'member_id')) === []);
check('one person', AVPVH_Mailing_List_Sources::member_ids($source('member', '4')) === [4]);
check('unknown source type: nobody', AVPVH_Mailing_List_Sources::member_ids($source('email', 'x')) === []);
check('book orders available when the table exists', AVPVH_Mailing_List_Sources::book_orders_available());
unset($GLOBALS['wpdb']->tables['wp_avb_orders']);
check('no book-order table: no book-order source', !AVPVH_Mailing_List_Sources::book_orders_available()
    && AVPVH_Mailing_List_Sources::member_ids($source('book_order', 'keep_updated')) === []);

// --- Combining: who gets the mail and why not ----------------------------
$members = [];
foreach (array_keys(TEST_PEOPLE) as $person) {
    $members[$person] = AVPVH_DB::get_member($person);
}
$result = AVPVH_Mailing_Lists::combine([1, 2, 2, 3, 4, 5, 6, 99], $members, [3], [], false, []);
$reasons = array_map(static fn($s) => [(int) $s['member']->id, $s['reason']], $result['skipped']);
check('combine: each person once, unknown ids ignored', array_map(static fn($m) => (int) $m->id, $result['recipients']) === [1, 2]);
check('combine: excluded, placeholder address, same address, deceased', $reasons === [
    [3, AVPVH_Mailing_Lists::SKIP_EXCLUDED],
    [4, AVPVH_Mailing_Lists::SKIP_NO_EMAIL],
    [5, AVPVH_Mailing_Lists::SKIP_SAME_EMAIL],
    [6, AVPVH_Mailing_Lists::SKIP_DECEASED],
]);
$result = AVPVH_Mailing_Lists::combine([1, 2, 3], $members, [], ['active'], true, [2]);
check('combine: only allowed statuses, newsletter needs consent',
    array_map(static fn($m) => (int) $m->id, $result['recipients']) === [2]
    && $result['skipped'][0]['reason'] === AVPVH_Mailing_Lists::SKIP_NO_CONSENT && count($result['skipped']) === 1);

$csv = AVPVH_Mailing_Lists::mailchimp_csv([
    (object) ['email' => 'a@example.test', 'first_name' => 'Anna', 'suffix' => 'van der', 'last_name' => 'Voorbeeld'],
    (object) ['email' => 'b@example.test', 'first_name' => '=SOM(1)', 'suffix' => '', 'last_name' => 'Proef, Jr'],
    (object) ['email' => 'x@avpvh.local', 'first_name' => 'Geen', 'last_name' => 'Adres'],
    (object) ['email' => 'c@example.test', 'first_name' => 'Cor', 'suffix' => '', 'last_name' => 'de "Kleine"'],
]);
check('Mailchimp CSV: header, tussenvoegsel in the last name, quoting, formula guard, no row without an address', $csv === implode("\n", [
    '"Email Address","First Name","Last Name"',
    'a@example.test,Anna,"van der Voorbeeld"',
    "b@example.test,'=SOM(1),\"Proef, Jr\"",
    'c@example.test,Cor,"de ""Kleine"""',
    '',
]));
check('real e-mail: placeholder is not real', AVPVH_Mailing_Lists::real_email('x@avpvh.local') === '');
check('real e-mail: invalid is not real', AVPVH_Mailing_Lists::real_email('geen adres') === '');
check('real e-mail: trimmed', AVPVH_Mailing_Lists::real_email(' a@example.test ') === 'a@example.test');

// --- Resolving a stored list ----------------------------------------------
test_reset();
$newsletter = make_list('Nieuwsbrief', 'newsletter', ['bestuur'], ['secretaris'], ['active'], [['status', 'active']]);
$resolved = AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($newsletter));
check('newsletter list: active members who opted in, one per address',
    array_map(static fn($m) => (int) $m->id, $resolved['recipients']) === [1, 2]
    && $resolved['skipped'][0]['reason'] === AVPVH_Mailing_Lists::SKIP_SAME_EMAIL);
$practical = make_list('Opgraving', 'practical', ['boek'], ['boek'], [], [['activity', 30], ['member', 4]]);
AVPVH_Mailing_Lists::exclude($practical, 3, '');
$resolved = AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($practical));
check('practical list: participants plus a picked person, minus the excluded',
    array_map(static fn($m) => (int) $m->id, $resolved['recipients']) === [2] && count($resolved['skipped']) === 2);
$book = make_list('Boekpresentatie', 'practical', ['boek'], ['boek'], [], [['book_order', 'attend_presentation']]);
$resolved = AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($book));
$emails = array_column(array_map(static fn($m) => (array) $m, $resolved['recipients']), 'email', 'id');
check('book order: a record without an address gets the newest one from the order form', $emails === [2 => 'bram@example.test', 4 => 'dien@example.test'] && $resolved['skipped'] === []);
check('book order: a real address on the record is kept', AVPVH_Mailing_List_Sources::book_order_emails('attend_presentation')[2] === 'bram@example.test'
    && AVPVH_DB::get_member(4)->email === 'dien.test@avpvh.local');
check('book order: no addresses for an unknown column', AVPVH_Mailing_List_Sources::book_order_emails('member_id') === []);
$relative = static fn($a, $b, $code) => (object) [
    'member_id' => $a, 'related_member_id' => $b, 'code' => $code,
    'category' => $code === 'partner' ? 'partner' : 'ouder_kind',
];
$family = make_list('Familie', 'practical', [], [], [], [['member', 4]]);
$target = static fn() => AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($family))['recipients'][0] ?? null;
$GLOBALS['test']['relationships'] = [$relative(4, 1, 'ouder'), $relative(2, 4, 'partner')];
check('partner precedes parent and preserves the intended member', $target()->id === 4 && $target()->mail_via === 'partner'
    && $target()->email === TEST_PEOPLE[2][3] && AVPVH_DB::get_member(4)->email === TEST_PEOPLE[4][3]);
check('specific order address still precedes relatives', empty(AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($book))['recipients'][1]->mail_via));
AVPVH_Mailing_Lists::exclude($family, 2, '');
check('excluded partner is skipped in favour of the parent', $target()->mail_via === 'ouder' && $target()->email === TEST_PEOPLE[1][3]);
$GLOBALS['test']['relationships'] = [$relative(4, 6, 'partner'), $relative(1, 4, 'kind')];
check('deceased partner skipped and inverse parent link works', $target()->email === TEST_PEOPLE[1][3]);
AVPVH_Mailing_Lists::add_source($family, 'member', '1');
check('parent already on the list receives one copy', count(AVPVH_Mailings::recipients([AVPVH_Mailing_Lists::get_list($family)])['recipients']) === 1);
$GLOBALS['test']['relationships'] = [$relative(4, 2, 'kind')];
check('never route to a child or local placeholder', $target()->id === 1 && AVPVH_Mailing_Lists::real_email('test@avph.local') === '');
$news_family = AVPVH_Mailing_Lists::get_list($family);
$news_family->kind = 'newsletter';
$GLOBALS['test']['relationships'] = [$relative(4, 3, 'ouder')];
$GLOBALS['test']['newsletter'] = [4];
check('newsletter fallback needs the parent to opt in too', !AVPVH_Mailing_Lists::resolve($news_family)['recipients']);
$GLOBALS['test']['newsletter'] = [4, 3];
check('newsletter can reach the opted-in parent', AVPVH_Mailing_Lists::resolve($news_family)['recipients'][0]->mail_via === 'ouder');
$GLOBALS['test']['relationships'] = [$relative(4, 1, 'ouder'), $relative(2, 4, 'partner')];
$via = avpvh_member_mail_recipient(4);
check('other plugins get the partner address, owner and name for a member without one',
    $via['email'] === TEST_PEOPLE[2][3] && $via['via'] === 'partner' && $via['member_id'] === 2
    && $via['name'] === avpvh_format_name(AVPVH_DB::get_member(2)));
check('a member with a real address is mailed directly', avpvh_member_mail_recipient(2) === [
    'email' => TEST_PEOPLE[2][3], 'via' => 'self', 'member_id' => 2, 'name' => avpvh_format_name(AVPVH_DB::get_member(2))]);
$GLOBALS['test']['relationships'] = [$relative(4, 6, 'partner'), $relative(4, 2, 'kind')];
check('nobody reachable: no deceased partner, never a child', avpvh_member_mail_recipient(4) === null && avpvh_member_mail_recipient(999) === null);
// Addresses the board marked as wrong get no mail.
$GLOBALS['test']['incorrect'] = [strtolower(TEST_PEOPLE[2][3])];
$GLOBALS['test']['relationships'] = [$relative(2, 1, 'ouder')];
check('a wrong own address: the mail goes to the parent instead', avpvh_member_mail_recipient(2)['via'] === 'ouder'
    && avpvh_member_mail_recipient(2)['email'] === TEST_PEOPLE[1][3]);
$GLOBALS['test']['relationships'] = [$relative(4, 2, 'partner')];
check('a partner with a wrong address is no fallback', avpvh_member_mail_recipient(4) === null);
$GLOBALS['test']['relationships'] = [];
$alone = make_list('Alleen', 'practical', [], [], [], [['member', 2]]);
$resolved = AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($alone));
check('a list skips a wrong address, with its own reason', $resolved['recipients'] === []
    && $resolved['skipped'][0]['reason'] === AVPVH_Mailing_Lists::SKIP_INCORRECT_EMAIL
    && isset(AVPVH_Mailing_Lists::skip_labels()[AVPVH_Mailing_Lists::SKIP_INCORRECT_EMAIL]));
AVPVH_Mailing_Lists::delete_list($alone);
unset($GLOBALS['test']['incorrect']);

// A picked address per kind of mail (address_for()).
$GLOBALS['test']['relationships'] = [];
$GLOBALS['test']['choices'] = ['newsletter' => [2 => 'bram.nieuws@example.test'], 'club' => [1 => 'anna.club@example.test']];
check('no pick: the primary address', AVPVH_Mailing_Lists::address_for(2, 'club')['email'] === TEST_PEOPLE[2][3]);
check('a pick for the newsletter only changes newsletter mail', AVPVH_Mailing_Lists::address_for(2, 'newsletter')['email'] === 'bram.nieuws@example.test'
    && AVPVH_Mailing_Lists::address_for(2, 'newsletter')['via'] === 'self');
check('club mail for other plugins follows the club pick', avpvh_member_mail_recipient(1)['email'] === 'anna.club@example.test'
    && AVPVH_Mailing_Lists::address_for(1, 'newsletter')['email'] === TEST_PEOPLE[1][3]);
$GLOBALS['test']['choices']['club'][4] = 'dien.eigen@example.test';
check('a pick also works for someone without a primary address', AVPVH_Mailing_Lists::address_for(4, 'club')['email'] === 'dien.eigen@example.test');
unset($GLOBALS['test']['choices']['club'][4]);
$GLOBALS['test']['relationships'] = [$relative(4, 1, 'ouder')];
check('the parent fallback uses the parent\'s pick for that kind of mail', AVPVH_Mailing_Lists::address_for(4, 'club')['email'] === 'anna.club@example.test'
    && AVPVH_Mailing_Lists::address_for(4, 'club')['via'] === 'ouder' && AVPVH_Mailing_Lists::address_for(4, 'newsletter')['email'] === TEST_PEOPLE[1][3]);
$GLOBALS['test']['incorrect'] = [strtolower(TEST_PEOPLE[1][3])];
check('a wrong primary does not matter when there is a pick', AVPVH_Mailing_Lists::address_for(1, 'club')['email'] === 'anna.club@example.test'
    && AVPVH_Mailing_Lists::address_for(1, 'newsletter') === null);
check('an unknown member: nobody', AVPVH_Mailing_Lists::address_for(999, 'club') === null);
check('other plugins ask per kind of mail; an unknown kind is club mail',
    avpvh_mbrs_mail_address(1, 'club')['email'] === 'anna.club@example.test' && avpvh_mbrs_mail_address(1)['email'] === 'anna.club@example.test'
    && avpvh_mbrs_mail_address(2, 'newsletter')['email'] === 'bram.nieuws@example.test' && avpvh_mbrs_mail_address(2, 'bogus')['email'] === TEST_PEOPLE[2][3]);

// Lists use the pick for their kind of mail.
$GLOBALS['test']['incorrect'] = [];
$GLOBALS['test']['relationships'] = [];
$GLOBALS['test']['newsletter'] = [1, 2, 5];
$GLOBALS['test']['choices'] = ['newsletter' => [2 => 'bram.nieuws@example.test', 5 => 'eef.nieuws@example.test'], 'club' => [2 => 'bram.club@example.test']];
$emails_of = static fn(array $resolved): array => array_column(array_map(static fn($m) => (array) $m, $resolved['recipients']), 'email', 'id');
$news_list = AVPVH_Mailing_Lists::get_list($newsletter);
check('a newsletter list mails the newsletter picks; a shared primary is no longer shared', $emails_of(AVPVH_Mailing_Lists::resolve($news_list))
    === [1 => TEST_PEOPLE[1][3], 2 => 'bram.nieuws@example.test', 5 => 'eef.nieuws@example.test']);
$club_list = make_list('Club', 'practical', [], [], [], [['member', 2], ['member', 1]]);
check('any other list mails the club pick', $emails_of(AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($club_list)))
    === [2 => 'bram.club@example.test', 1 => TEST_PEOPLE[1][3]]);
check('a mailing to both lists sends each person one mail, on the first list\'s address',
    array_column(array_map(static fn($m) => (array) $m, AVPVH_Mailings::recipients([AVPVH_Mailing_Lists::get_list($club_list), $news_list])['recipients']), 'email', 'id')
    === [2 => 'bram.club@example.test', 1 => TEST_PEOPLE[1][3], 5 => 'eef.nieuws@example.test']);
$GLOBALS['test']['relationships'] = [$relative(4, 2, 'partner')];
$partner_list = make_list('Partner', 'practical', [], [], [], [['member', 4]]);
check('a list\'s partner fallback uses the partner\'s club pick', $emails_of(AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::get_list($partner_list)))
    === [4 => 'bram.club@example.test']);
check('the kind of mail of a list', AVPVH_Mailing_Lists::purpose_of($news_list) === 'newsletter'
    && AVPVH_Mailing_Lists::purpose_of(AVPVH_Mailing_Lists::get_list($club_list)) === 'club' && AVPVH_Mailing_Lists::purpose_of((object) []) === 'club');
AVPVH_Mailing_Lists::delete_list($club_list);
AVPVH_Mailing_Lists::delete_list($partner_list);
unset($GLOBALS['test']['incorrect'], $GLOBALS['test']['choices']);
unset($GLOBALS['test']['newsletter'], $GLOBALS['test']['relationships']);
AVPVH_Mailing_Lists::delete_list($family);
AVPVH_Mailing_Lists::delete_list($book);

// --- Rights ----------------------------------------------------------------
$list = AVPVH_Mailing_Lists::get_list($practical);
check('manager: owns and sends every list', AVPVH_Mailing_List_Rights::rights($list, [], true) === ['own' => true, 'send' => true]);
check('owner group: owns and sends', AVPVH_Mailing_List_Rights::rights($list, ['leden', 'boek'], false) === ['own' => true, 'send' => true]);
$news = AVPVH_Mailing_Lists::get_list($newsletter);
check('sender group: sends, does not own', AVPVH_Mailing_List_Rights::rights($news, ['secretaris'], false) === ['own' => false, 'send' => true]);
check('other member: nothing', AVPVH_Mailing_List_Rights::rights($news, ['leden'], false) === ['own' => false, 'send' => false]);

$GLOBALS['test']['groups'] = ['leden', 'boek'];
$mine = AVPVH_Mailing_List_Rights::lists_for_current_user();
check('boek member sees only the list for boek', count($mine) === 1 && $mine[0]->name === 'Opgraving' && $mine[0]->rights['own']);
check('boek member has access to Mailings', AVPVH_Mailing_List_Rights::current_user_has_access());
$GLOBALS['test']['groups'] = ['leden'];
check('ordinary member has no access', !AVPVH_Mailing_List_Rights::current_user_has_access());
$GLOBALS['test']['manager'] = true;
check('manager has access and sees all lists', AVPVH_Mailing_List_Rights::current_user_has_access() && count(AVPVH_Mailing_List_Rights::lists_for_current_user()) === 2);
$GLOBALS['test']['user_id'] = 0;
check('logged out: no groups', AVPVH_Mailing_List_Rights::current_user_groups() === []);
$GLOBALS['test']['user_id'] = 1;

// --- Labels ------------------------------------------------------------------
check('every skip reason has a label', count(AVPVH_Mailing_Lists::skip_labels()) === 6);
$label = static fn(string $type, string $value): string => AVPVH_Mailing_List_Sources::label($source($type, $value));
check('labels per source type',
    $label('group', 'boek') === 'Groep: boek'
    && $label('flag', 'nieuwsbrief') === 'Kenmerk: nieuwsbrief'
    && $label('status', 'inactive') === 'Status: Ex-lid'
    && $label('activity', '30') === 'Activiteit: Opgraving 2026'
    && $label('activity', '31') === 'Activiteit: #31'
    && $label('book_order', 'keep_updated') === 'Boekbestelling: op de hoogte houden'
    && $label('member', '2') === 'Persoon: Bram Proef'
    && $label('member', '99') === 'Persoon: #99'
    && $label('other', 'x') === 'x');

// --- Deleting ------------------------------------------------------------------
AVPVH_Mailing_Lists::delete_list($practical);
check('deleting a list removes its sources and exclusions',
    AVPVH_Mailing_Lists::get_list($practical) === null && AVPVH_Mailing_Lists::get_sources($practical) === [] && AVPVH_Mailing_Lists::get_exclusions($practical) === []);

finish_tests('Mailing list');
