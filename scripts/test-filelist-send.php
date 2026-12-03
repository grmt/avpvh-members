<?php
declare(strict_types=1);

/**
 * AVPVH_Filelist_Send: which groups and mailing lists AV-PvH File List
 * offers a user, and files sent to one going out as a mailing. In-memory
 * database, fictitious people (tests/fixtures/mailings.php).
 *
 * Run: php scripts/test-filelist-send.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-filelist-send.php';

test_reset();
AVPVH_Filelist_Send::init();
check('filters registered', ($GLOBALS['test']['actions']['avpvh_flst_send_targets'][0] ?? null) === [AVPVH_Filelist_Send::class, 'targets']
    && ($GLOBALS['test']['actions']['avpvh_flst_send_to_target'][0] ?? null) === [AVPVH_Filelist_Send::class, 'send']);

$GLOBALS['test']['groups'] = ['leden', 'voorzitter', 'bestuur', 'penningmeester', 'onbekend'];
$news = make_list('Nieuwsbrief', 'newsletter', ['secretaris'], ['secretaris'], ['active'], [['status', 'active']]);
$board = make_list('Bestuursleden', 'practical', ['secretaris'], ['bestuur'], [], [['member', 1], ['member', 2]]);

// --- What is offered ----------------------------------------------------------
$targets = AVPVH_Filelist_Send::targets([], 1);
check('own groups, without the membership groups or unknown ones, then sendable lists', array_column($targets, 'id') === ['group:bestuur', 'group:penningmeester', 'group:voorzitter', 'list:' . $board]);
check('labels and kinds', $targets[0] === ['id' => 'group:bestuur', 'label' => 'Bestuur', 'kind' => 'group'] && end($targets)['label'] === 'Bestuursleden' && end($targets)['kind'] === 'list');
check('nothing for someone else than the current user', AVPVH_Filelist_Send::targets([['id' => 'x']], 7) === [['id' => 'x']]);
check('nothing for a visitor', AVPVH_Filelist_Send::targets([], 0) === []);

// --- Sending ------------------------------------------------------------------
$mail = [
    'subject' => 'Notulen <b>maart</b>',
    'message' => "Zie de notulen.\nGroet & tot ziens",
    'links'   => [['name' => 'Notulen <2026>.pdf', 'url' => 'https://club.example.test/?f=1'], ['name' => 'leeg', 'url' => '']],
    'list_id' => 3,
    'user_id' => 1,
];

check('another plugin\'s answer is kept', AVPVH_Filelist_Send::send(5, 'group:bestuur', $mail) === 5);

$result = AVPVH_Filelist_Send::send(null, 'group:leden', $mail);
check('a group not offered is refused, nothing stored', is_wp_error($result) && $result->get_error_code() === 'not_allowed' && AVPVH_Mailings::get_mailings() === []);
$result = AVPVH_Filelist_Send::send(null, 'group:voorzitter', ['user_id' => 2] + $mail);
check('files sent as someone else are refused', is_wp_error($result) && $result->get_error_code() === 'not_allowed');

$result = AVPVH_Filelist_Send::send(null, 'group:voorzitter', $mail);
$mailing = AVPVH_Mailings::get_mailings()[0] ?? null;
check('to a group: one mail per address, as a mailing', $result === 1 && $mailing && $mailing->group_names === ['voorzitter'] && $mailing->list_ids === [] && $mailing->status === 'sent');
check('to a group: replies go to the sender', $mailing->reply_to === 'beheerder@example.test');
$sent = $GLOBALS['test']['mails'];
check('to a group: the member gets it, with the sender as reply address', count($sent) === 1 && $sent[0]['to'] === 'anna@example.test' && in_array('Reply-To: beheerder@example.test', $sent[0]['headers'], true));
check('to a group: subject without tags', $sent[0]['subject'] === 'Notulen maart');
check('to a group: message and links, escaped', str_contains($sent[0]['body'], 'Zie de notulen.<br />' . "\n" . 'Groet &amp; tot ziens')
    && str_contains($sent[0]['body'], '<a href="https://club.example.test/?f=1">Notulen &lt;2026&gt;.pdf</a>') && substr_count($sent[0]['body'], '<li>') === 1);
check('to a group: says who sent it and why they get it', str_contains($sent[0]['body'], 'Verstuurd door Anna Voorbeeld') && str_contains($sent[0]['body'], 'omdat je bij de groep “voorzitter” hoort'));

$before = count(AVPVH_Mailings::get_mailings());
$result = AVPVH_Filelist_Send::send(null, 'group:penningmeester', $mail);
check('a group with nobody in it: an error, and no draft left behind', is_wp_error($result) && $result->get_error_code() === 'nobody' && count(AVPVH_Mailings::get_mailings()) === $before);

$GLOBALS['test']['mails'] = [];
$result = AVPVH_Filelist_Send::send(null, 'list:' . $board, $mail);
$mailing = AVPVH_Mailings::get_mailings()[0];
check('to a mailing list: its people, through the list', $result === 2 && $mailing->list_ids === [$board] && $mailing->group_names === [] && $mailing->reply_to === '');
check('to a mailing list: the list\'s reply address and footer', in_array('Reply-To: info@avphilipsvanhorne.nl', $GLOBALS['test']['mails'][0]['headers'], true)
    && str_contains($GLOBALS['test']['mails'][0]['body'], 'op de verzendlijst “Bestuursleden” staat'));
check('a list the user may not send to is refused', is_wp_error(AVPVH_Filelist_Send::send(null, 'list:' . $news, $mail)));

// --- A group mailing, read back -------------------------------------------------
$lists = AVPVH_Mailings::lists_of((object) ['list_ids' => [$board, 999], 'group_names' => ['boek'], 'reply_to' => 'x@example.test']);
check('lists of a mailing: its lists, then its groups as lists', count($lists) === 2 && $lists[1]->group === 'boek' && $lists[1]->reply_to === 'x@example.test');
check('a group as list: all its members, whatever their status', array_map(static fn($m) => (int) $m->id, AVPVH_Mailing_Lists::resolve(AVPVH_Mailing_Lists::group_list('boek'))['recipients']) === [2]);
check('old mailings without groups decode to none', AVPVH_Mailings::decode((object) ['id' => '1', 'list_ids' => '[]'])->group_names === []);

finish_tests('Filelist send');
