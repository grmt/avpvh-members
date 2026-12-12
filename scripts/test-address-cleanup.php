<?php
declare(strict_types=1);

/**
 * Ad-hoc checks for Adressen opschonen (AVPVH_Address_Cleanup): which rows
 * of one member fold together, and which spelling is offered first.
 *
 * Run:
 *   php scripts/test-address-cleanup.php
 */

define('ABSPATH', __DIR__ . '/');

function __(string $text, string $domain = ''): string {
    return $text;
}
function esc_html__(string $text, string $domain = ''): string {
    return htmlspecialchars($text);
}
function esc_attr__(string $text, string $domain = ''): string {
    return htmlspecialchars($text);
}

class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
}
function is_wp_error(mixed $thing): bool {
    return $thing instanceof WP_Error;
}

require_once dirname(__DIR__) . '/includes/class-avpvh-address-normalizer.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-address-matcher.php';
require_once dirname(__DIR__) . '/includes/class-address-cleanup.php';

function check(string $label, mixed $actual, mixed $expected): void {
    echo ($actual === $expected ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if ($actual !== $expected) {
        echo '  expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL;
        exit(1);
    }
}

function row(int $id, int $member, ?string $from, ?string $until, string $street = 'Kerkstraat', string $number = '1', string $city = 'Utrecht'): object {
    return (object) ['id' => $id, 'member_id' => $member, 'street' => $street, 'house_number' => $number, 'house_number_addition' => '',
        'postal_code' => '1234 AB', 'city' => $city, 'valid_from' => $from, 'valid_until' => $until];
}

$clusters = [AVPVH_Address_Cleanup::class, 'clusters'];

check('overlapping periods fold', $clusters([row(1, 7, '2020-01-01', '2022-12-31'), row(2, 7, '2022-06-01', null)]), [[1, 2]]);
check('directly following periods fold', $clusters([row(1, 7, '2020-01-01', '2021-12-31'), row(2, 7, '2022-01-01', null)]), [[1, 2]]);
check('gap keeps rows apart (moved away and back)', $clusters([row(1, 7, '2010-01-01', '2012-12-31'), row(2, 7, '2020-01-01', null)]), []);
check('unknown start folds with anything', $clusters([row(1, 7, null, null), row(2, 7, '2020-01-01', null)]), [[1, 2]]);
check('different members never fold', $clusters([row(1, 7, '2020-01-01', null), row(2, 8, '2020-01-01', null)]), []);
check('open-ended run swallows later rows', $clusters([row(3, 7, '2010-01-01', null), row(1, 7, '2015-01-01', '2016-01-01'), row(2, 7, '2030-01-01', null)]), [[3, 1, 2]]);
check('two runs for one member', $clusters([
    row(1, 7, '2000-01-01', '2001-12-31'), row(2, 7, '2001-06-01', '2002-12-31'),
    row(3, 7, '2010-01-01', '2011-12-31'), row(4, 7, '2012-01-01', null),
]), [[1, 2], [3, 4]]);

$variants = (new ReflectionMethod(AVPVH_Address_Cleanup::class, 'variants'));
$v = $variants->invoke(null, [
    row(1, 7, null, null, 'Kerkstr', '40-I'),
    row(2, 8, null, null, 'Kerkstraat', '40 1 hoog'),
    row(3, 9, null, null, 'Kerkstraat', '40 1 hoog'),
]);
check('most common spelling first', $v[0]['fields']['street'] . ' ' . $v[0]['fields']['house_number'], 'Kerkstraat 40 1 hoog');
check('count kept', $v[0]['count'], 2);
$v = $variants->invoke(null, [row(1, 7, null, null, 'Kerkstr'), row(2, 8, null, null, 'Kerkstraat')]);
check('tie: written-out street first', $v[0]['fields']['street'], 'Kerkstraat');

$validate = new ReflectionMethod(AVPVH_Address_Cleanup::class, 'validated_fields');
$group = ['fingerprint' => 'fp', 'rows' => [(object) ['street' => 'Kerkstraat', 'house_number' => '40', 'house_number_addition' => '1', 'postal_code' => '1234 AB', 'city' => 'Utrecht', 'country' => 'Nederland']]];
$key = AVPVH_Address_Normalizer::match_key(['street' => 'Kerkstraat', 'house_number' => '40-1', 'postal_code' => '1234 AB']);
$ok = $validate->invoke(null, $group, $key, ['city' => 'Utrecht', 'street' => 'Kerkstr', 'house_number' => '40 1 hoog', 'postal_code' => '1234ab'], 'fp');
check('respelling accepted, cleaned and split, fields in fixed order', $ok,
    ['street' => 'Kerkstr', 'house_number' => '40', 'house_number_addition' => '1', 'postal_code' => '1234 AB', 'city' => 'Utrecht']);
$slip = $validate->invoke(null, $group, $key, ['street' => 'Kerkstraat', 'house_number' => '40', 'house_number_addition' => '1', 'postal_code' => '1234 AC', 'city' => 'Utrecht'], 'fp');
check('postcode typo corrected (one character, same street)', $slip['postal_code'] ?? null, '1234 AC');
check('other house number refused', $validate->invoke(null, $group, $key, ['street' => 'Kerkstraat', 'house_number' => '42', 'postal_code' => '1234 AB', 'city' => ''], 'fp')->code, 'other_address');
check('changed group refused', $validate->invoke(null, $group, $key, $ok, 'old')->code, 'stale');
check('vanished group refused', $validate->invoke(null, null, $key, $ok, 'fp')->code, 'gone');

function wp_json_encode(mixed $data): string {
    return (string) json_encode($data);
}
$wpdb = new class {
    public string $prefix = 'wp_';
    public array $open = [];
    public function get_results(string $sql): array {
        return $this->open;
    }
};
$wpdb->open = [
    // member 7: moved, both still open -> older one ends the day before
    row(1, 7, '2015-03-01', null, 'Kerkstraat', '1'),
    row(2, 7, '2021-06-15', null, 'Dorpsstraat', '9'),
    // member 8: same address twice -> left to the duplicate folding
    row(3, 8, '2020-01-01', null),
    row(4, 8, null, null),
    // member 9: no start dates -> no proposal
    row(5, 9, null, null, 'Kerkstraat', '1'),
    row(6, 9, null, null, 'Dorpsstraat', '9'),
    // member 10: newest address stored twice, plus an old one
    row(7, 10, '2010-01-01', null, 'Kerkstraat', '1'),
    row(8, 10, '2022-02-01', null, 'Dorpsstraat', '9'),
    row(9, 10, '2022-02-01', null, 'Dorpsstr', '9'),
];
$conflicts = AVPVH_Address_Cleanup::find_open_conflicts();
check('only members with different open addresses', array_keys($conflicts), [7, 9, 10]);
check('newest stays open', $conflicts[7]['keep'], 2);
check('older ends the day before the newest started', $conflicts[7]['close'], [1 => '2021-06-14']);
check('no start dates: no proposal', [$conflicts[9]['keep'], $conflicts[9]['close']], [null, []]);
check('duplicate of the newest is not closed', $conflicts[10]['close'], [7 => '2022-01-31']);

$wpdb->open = [
    row(31, 40, '1992-01-01', '1993-12-30', 'Kapeldreef', '8', 'Gent'),
    row(32, 40, '1993-12-31', '1997-01-26', 'Kapeldrecf', '8', 'Gent'),
    row(33, 41, '1995-03-01', null, 'M. Kerkstraat', '8', 'Gent'),
    row(34, 41, '1990-01-01', '1994-12-31', 'Molenweg', '8', 'Gent'),
];
foreach ($wpdb->open as $r) {
    $r->postal_code = '9000';
    $r->country = 'België';
}
$groups = AVPVH_Address_Cleanup::find_groups();
check('abroad: respelled street joins one group, other streets stay apart', array_map(fn($g) => array_map(fn($r) => (int) $r->id, $g['rows']), array_values($groups)), [[31, 32]]);
check('abroad: both spellings offered and the rows fold', [count(array_values($groups)[0]['variants']), array_values($groups)[0]['clusters']], [2, [[31, 32]]]);

$wpdb->open = [
    row(11, 20, '1999-06-01', null, 'J. van Lindenweg', '3'),
    row(12, 20, '2026-01-01', null, 'Johan van Lindeweg', '3'),
];
$wpdb->open[0]->postal_code = '1234 AC';
$wpdb->open[1]->postal_code = '1234 AB';
$conflicts = AVPVH_Address_Cleanup::find_open_conflicts();
check('typo pair is flagged, not closed', [$conflicts[20]['same_place'], $conflicts[20]['keep'], $conflicts[20]['close']], [true, null, []]);
check('both spellings offered', count($conflicts[20]['variants']), 2);

// plan_history(): two records' rows as one history.
$plan = AVPVH_Address_Cleanup::plan_history([
    row(1, 7, '1992-01-01', '1993-09-30', 'Dorpsstraat', '5'),          // kept record, old address
    row(2, 7, '1993-10-01', '2024-12-31', 'Kerkstraat', '1'),           // kept record
    row(3, 8, '1993-10-01', '1993-12-30', 'Kerkstr', '1'),              // duplicate, same address abbreviated
    row(4, 8, '1993-12-31', null, 'Kerkstraat', '1'),                   // duplicate, same address, still open
    row(5, 8, '2025-01-01', null, 'Molenweg', '9'),                     // duplicate, newest address
]);
$by_street = [];
foreach ($plan as $g) {
    $by_street[$g['variants'][0]['fields']['street']] = $g;
}
check('three addresses, spelling variants grouped', array_keys($by_street), ['Dorpsstraat', 'Kerkstraat', 'Molenweg']);
check('touching periods of both records fold into one', array_map(fn($r) => [$r['ids'], $r['from'], $r['until']], $by_street['Kerkstraat']['results']),
    [[[2, 3, 4], '1993-10-01', '2024-12-31']]);
check('only the newest start stays open; the folded open period ends the day before', [$by_street['Molenweg']['results'][0]['until'], $by_street['Kerkstraat']['results'][0]['closed']], [null, true]);
$plan = AVPVH_Address_Cleanup::plan_history([row(1, 7, '2000-01-01', null, 'Kerkstraat', '1'), row(2, 8, '2010-01-01', null, 'Molenweg', '9')]);
$results = array_merge(...array_column($plan, 'results'));
check('an older open address ends the day before the newest starts', array_map(fn($r) => [$r['until'], $r['closed']], $results), [['2009-12-31', true], [null, false]]);
$plan = AVPVH_Address_Cleanup::plan_history([row(1, 7, '1990-01-01', '1991-01-01', 'Kerkstraat', '1'), row(2, 7, '2000-01-01', null, 'Kerkstraat', '1')]);
check('a gap keeps two periods of one address apart (moved away and back)', count($plan[0]['results']), 2);

$badge = [AVPVH_Address_Cleanup::class, 'outdated_badge'];
check('open address of an ex-member is marked', str_contains($badge(row(1, 7, '1991-02-01', null), 'inactive'), 'mogelijk verouderd'), true);
check('closed address of an ex-member is not', $badge(row(1, 7, '1991-02-01', '1995-12-31'), 'inactive'), '');
check('open address of a member is not', $badge(row(1, 7, '1991-02-01', null), 'active'), '');
$incorrect = row(71, 7, '2000-01-01', null);
$incorrect->is_incorrect = 1;
$incorrect->incorrect_reason = '<b>Onleesbaar</b>';
check('incorrect data has an escaped warning', str_contains($badge($incorrect, 'active'), 'Adres onjuist: &lt;b&gt;Onleesbaar&lt;/b&gt;'), true);
$correct = row(72, 7, '2001-01-01', null);
$wpdb->open = [$incorrect, $correct];
check('incorrect source is not used to respell other addresses', AVPVH_Address_Cleanup::find_groups(), []);
check('incorrect open row does not drive closure proposals', AVPVH_Address_Cleanup::find_open_conflicts(), []);
$plan = AVPVH_Address_Cleanup::plan_history([$correct, $incorrect]);
check('member merge retains the marked source as a separate period', array_map(fn($g) => count($g['rows']), $plan), [1, 1]);
check('incorrect source does not close the correct address', array_column(array_merge(...array_column($plan, 'results')), 'until'), [null, null]);

// Render the real admin page without WordPress or external address lookups.
function esc_html(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr(mixed $value): string { return esc_html($value); }
function esc_url(string $value): string { return esc_html($value); }
function esc_html_e(string $text, string $domain = ''): void { echo esc_html($text); }
function get_transient(string $key): bool { return false; }
function get_current_user_id(): int { return 1; }
function admin_url(string $path): string { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
function wp_date(string $format, int $timestamp): string { return date($format, $timestamp); }
function wp_nonce_field(string $action): void { echo '<input type="hidden" name="_wpnonce" value="fixture">'; }
function checked(mixed $value, mixed $current = true): void { echo $value === $current ? ' checked' : ''; }
function _n(string $single, string $plural, int $number, string $domain = ''): string { return $number === 1 ? $single : $plural; }
function avpvh_format_name(object $member): string { return 'Fictief lid ' . $member->member_id; }
class AVPVH_Roles {
    public static function can_merge_members(): bool { return true; }
}
class AVPVH_Address_Lookup {
    public static function prefetch(array $rows): void {}
    public static function lookup(object $row): ?array { return null; }
}
class AVPVH_PDOK {
    public static function street_of_postcode(string $postcode): ?array { return null; }
}

$wpdb->open = [
    row(101, 51, '2000-01-01', null, 'Fictieve Laan', '1'),
    row(102, 51, '2020-01-01', null, 'Voorbeeldweg', '2'),
    row(103, 52, '2000-01-01', null, 'Teststraat', '3'),
    row(104, 52, '2000-01-01', null, 'Teststraat', '3'),
    row(105, 53, '2000-01-01', null, 'Proefstraat', '4'),
    row(106, 53, '2000-01-01', null, 'Proefstraat', '4'),
];
foreach ($wpdb->open as $fixture) {
    $fixture->country = 'Nederland';
    $fixture->status = 'active';
}
ob_start();
include dirname(__DIR__) . '/admin/address-cleanup.php';
$html = (string) ob_get_clean();
preg_match_all('/<form[^>]+id="(avpvh-address-group-[a-f0-9]+)"/', $html, $group_ids);
$group_ids = $group_ids[1];
check('rendered page has two duplicate address groups', count($group_ids), 2);
preg_match_all('/name="next_anchor" value="([^"]*)"/', $html, $targets);
check('each action points to the next rendered block, with no target after the last', $targets[1], [$group_ids[0], $group_ids[1], '']);
check('unknown anchor has no next block', $next_anchor('avpvh-address-group-unknown'), '');
check('partial hash does not match an existing block', $next_anchor(substr($group_ids[0], 0, -1)), '');
check('empty anchor has no next block', $next_anchor(''), '');

$wpdb->open = [];
ob_start();
include dirname(__DIR__) . '/admin/address-cleanup.php';
$html = (string) ob_get_clean();
check('empty page explains there are no addresses to clean up', str_contains($html, 'Geen adressen om op te schonen.'), true);
check('empty page has no next block', $next_anchor('avpvh-open-51'), '');

echo "Address cleanup tests: OK\n";
