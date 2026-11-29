<?php
declare(strict_types=1);

/**
 * scripts/apply-register-details.php: address lines of the 2010 register
 * parsed, birth details filled only when empty, old addresses added only
 * when new. Fictitious people and addresses.
 *
 * Run: php scripts/test-apply-register-details.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('AVPVH_REGISTER_DETAILS_NO_RUN', true);

require_once dirname(__DIR__) . '/includes/class-avpvh-address-normalizer.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-address-matcher.php';

final class AVPVH_DB {
    /** @var array<int, object> */
    public static array $members = [];
    /** @var array<int, list<object>> */
    public static array $addresses = [];
    public static array $updates = [];
    public static function get_member(int $id): ?object { return self::$members[$id] ?? null; }
    public static function get_addresses(int $id): array { return self::$addresses[$id] ?? []; }
    public static function update_member_with_audit(int $id, array $data, array $format): void { self::$updates[] = [$id, $data]; }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public array $inserts = [];
    public function insert(string $table, array $row): int { $this->inserts[] = [$table, $row]; return 1; }
};

require_once __DIR__ . '/apply-register-details.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

// --- Address lines ------------------------------------------------------------
$parse = static fn(string $line): ?array => avpvh_register_parse_address($line);
$nl = $parse('Fictieve Laan 12, 1234ab Teststad');
check('Dutch: street, number, postcode spaced, country Nederland', $nl !== null && $nl['street'] === 'Fictieve Laan' && $nl['house_number'] === '12'
    && $nl['postal_code'] === '1234 AB' && $nl['city'] === 'Teststad' && $nl['country'] === 'Nederland');
$addition = $parse('Proefstraat 40-1, 1234 AB  Teststad');
check('addition split off, double spaces tidied', $addition['house_number'] === '40' && $addition['house_number_addition'] === '1' && $addition['city'] === 'Teststad');
$be = $parse('Voorbeeldstraat 123 bus 4, 3999 Proefdorp');
check('Belgian: four digits means België, "bus" kept with the number', $be['country'] === 'België' && $be['postal_code'] === '3999' && $be['street'] === 'Voorbeeldstraat');
$de = $parse('Beispielweg 7, 99999, Musterstadt, Deutschland');
check('German: postcode on its own, country named', $de['postal_code'] === '99999' && $de['city'] === 'Musterstadt' && $de['country'] === 'Duitsland');
$nocode = $parse('Testweg 3, Proefdorp, België');
check('no postcode: place and country', $nocode['postal_code'] === '' && $nocode['city'] === 'Proefdorp' && $nocode['country'] === 'België');
$nocomma = $parse('Laantje 9 1234 AB Teststad');
check('no commas', $nocomma['street'] === 'Laantje' && $nocomma['house_number'] === '9' && $nocomma['postal_code'] === '1234 AB' && $nocomma['city'] === 'Teststad');
$trailing = $parse('Pad 5, 3999 Proefdorp België');
check('country after the place', $trailing['city'] === 'Proefdorp' && $trailing['country'] === 'België');
check('unreadable lines', $parse('onbekend') === null && $parse('') === null && $parse(', 1234 AB') === null);
check('a postcode without a place is not an address', $parse('Straat 1, 1234 AB') === null);
$plain = $parse('Testweg 3, Proefdorp');
check('no postcode or country: country left empty', $plain['city'] === 'Proefdorp' && $plain['country'] === '' && $plain['house_number'] === '3');
check('a line with one comma-less word is not an address', $parse('Straat') === null);
$nonumber = $parse('Hoofdstraat, 1234 AB Teststad');
check('a street without a house number', $nonumber['street'] === 'Hoofdstraat' && $nonumber['house_number'] === '');
$german = $parse('Beispielweg 7, 99999 Musterstadt');
check('five digits without a country: Duitsland', $german['country'] === 'Duitsland' && $german['city'] === 'Musterstadt');

// --- Applying -------------------------------------------------------------------
$camp = ['camp' => '2010 Proefdorp', 'camp_start' => '2010-07-10', 'camp_end' => '2010-07-24'];
AVPVH_DB::$members = [
    1 => (object) ['id' => 1, 'birth_date' => null, 'birth_year' => null, 'birth_place' => ''],
    2 => (object) ['id' => 2, 'birth_date' => '1970-01-02', 'birth_year' => null, 'birth_place' => 'Oudplaats'],
    3 => (object) ['id' => 3, 'birth_date' => null, 'birth_year' => 1980, 'birth_place' => ''],
    4 => (object) ['id' => 4, 'birth_date' => null, 'birth_year' => 1990, 'birth_place' => 'teststad'],
];
$current = (object) ['street' => 'Nieuweweg', 'house_number' => '1', 'house_number_addition' => '', 'postal_code' => '1111 AA', 'city' => 'Nu', 'country' => 'Nederland', 'valid_from' => '2015-01-01', 'valid_until' => null];
AVPVH_DB::$addresses = [
    1 => [$current],
    2 => [(object) ['street' => 'Fictieve Laan', 'house_number' => '12', 'house_number_addition' => '', 'postal_code' => '1234 AB', 'city' => 'Teststad', 'country' => 'Nederland', 'valid_from' => null, 'valid_until' => null]],
    3 => [(object) (['valid_from' => '2005-01-01', 'valid_until' => '2012-12-31'] + (array) $current)],
];
$people = [
    ['member_id' => 1, 'address' => 'Fictieve Laan 12, 1234 AB Teststad', 'birth_date' => '1975-05-06', 'birth_place' => 'Teststad'] + $camp,
    ['member_id' => 2, 'address' => 'Fictieve Laan 12, 1234AB Teststad', 'birth_date' => '1970-01-03', 'birth_place' => 'Anderplaats'] + $camp,
    ['member_id' => 3, 'address' => 'Fictieve Laan 12, 1234 AB Teststad', 'birth_date' => '1980-08-09', 'birth_place' => 'Teststad'] + $camp,
    ['member_id' => 4, 'address' => 'onleesbaar', 'birth_date' => '1991-01-01', 'birth_place' => 'Teststad'] + $camp,
    ['member_id' => 99] + $camp,
];

$dry = avpvh_apply_register_details($people, false);
check('dry-run writes nothing', AVPVH_DB::$updates === [] && $wpdb->inserts === []);
check('dry-run counts', $dry['changed'] === 3 && $dry['errors'] === 2);

$done = avpvh_apply_register_details($people, true);
$updates = [];
foreach (AVPVH_DB::$updates as [$id, $data]) {
    $updates[$id] = $data;
}
check('empty birth date and birthplace filled', $updates[1] === ['birth_date' => '1975-05-06', 'birth_year' => null, 'birth_place' => 'Teststad']
    && in_array('[0] member_id 1: ingevuld: birth_date, birth_place.', $done['lines'], true));
check('a recorded birth date or birthplace wins, the difference reported', !isset($updates[2])
    && in_array('[1] member_id 2: geboortedatum verschilt: geregistreerd 1970-01-02, register 1970-01-03; niet gewijzigd.', $done['lines'], true)
    && in_array('[1] member_id 2: geboorteplaats verschilt: geregistreerd Oudplaats, register Anderplaats; niet gewijzigd.', $done['lines'], true));
check('a birth year alone is completed by a date in that year', $updates[3] === ['birth_date' => '1980-08-09', 'birth_year' => null, 'birth_place' => 'Teststad']);
check('a birth year in another year is a difference', !isset($updates[4]['birth_date'])
    && in_array('[3] member_id 4: geboortedatum verschilt: geregistreerd 1990, register 1991-01-01; niet gewijzigd.', $done['lines'], true));
check('birthplace spelled the same way counts as known', in_array('[3] member_id 4: geboorteplaats klopt al.', $done['lines'], true));

check('one old address added, during the camp, never touching the current one', count($wpdb->inserts) === 1
    && $wpdb->inserts[0][0] === 'wp_avm_addresses'
    && $wpdb->inserts[0][1]['member_id'] === 1 && $wpdb->inserts[0][1]['street'] === 'Fictieve Laan'
    && $wpdb->inserts[0][1]['valid_from'] === '2010-07-10' && $wpdb->inserts[0][1]['valid_until'] === '2010-07-24'
    && $wpdb->inserts[0][1]['member_entered'] === 0);
check('an address already known is not added again', in_array('[1] member_id 2: adres was al bekend.', $done['lines'], true));
check('another address covering the camp is reported, not overwritten', (bool) array_filter($done['lines'], static fn($l) => str_starts_with($l, '[2] member_id 3: in die tijd stond een ander adres')));
check('unreadable address and unknown member are errors', in_array('[3] member_id 4: adres niet te lezen; niet toegevoegd.', $done['lines'], true)
    && in_array('[4] FOUT: lid niet gevonden.', $done['lines'], true));

check('the same birth date is not filled again', avpvh_register_birth((object) ['id' => 2, 'birth_date' => '1970-01-02'], ['birth_date' => '1970-01-02'], false) === [['same', 'geboortedatum klopt al.']]);
check('no address in the register: nothing to do', avpvh_register_address((object) ['id' => 1], ['camp_start' => '2010-07-10'], true) === []);
check('no birth details: nothing to do', avpvh_register_birth((object) ['id' => 1], [], true) === []);
$before = count(AVPVH_DB::$updates);
$out = avpvh_register_birth((object) ['id' => 5, 'passport_name' => ''], ['passport_name' => 'Anna Maria'], true);
check('empty passport name filled from the register', AVPVH_DB::$updates[$before] === [5, ['passport_name' => 'Anna Maria']] && $out === [['changed', 'ingevuld: passport_name.']]);
check('the same passport name is left alone', avpvh_register_birth((object) ['id' => 5, 'passport_name' => 'anna  maria'], ['passport_name' => 'Anna Maria'], false) === [['same', 'paspoortnaam klopt al.']]);
check('a different passport name is reported, not changed', avpvh_register_birth((object) ['id' => 5, 'passport_name' => 'Anna'], ['passport_name' => 'Anna Maria'], false)
    === [['differ', 'paspoortnaam verschilt: geregistreerd Anna, register Anna Maria; niet gewijzigd.']]);
$missing = avpvh_register_address((object) ['id' => 1], ['address' => 'Fictieve Laan 12, 1234 AB Teststad'], false);
check('without camp dates no address', $missing === [['errors', 'kampdatums ontbreken; adres niet toegevoegd.']]);

// --- File and report -----------------------------------------------------------
check('missing file', str_starts_with((string) avpvh_register_details_load('/nonexistent/x.local.json'), 'Bestand ontbreekt'));
$file = tempnam(sys_get_temp_dir(), 'avpvh_details_');
file_put_contents($file, '{"nope": 1}');
check('wrong shape', avpvh_register_details_load($file) === 'Ongeldig bestand: verwacht een people-array.');
file_put_contents($file, json_encode(['people' => [['member_id' => 1]]]));
check('people read', avpvh_register_details_load($file) === [['member_id' => 1]]);
unlink($file);
ob_start();
$status = avpvh_register_details_report($dry, false);
$report = (string) ob_get_clean();
check('report: counts, dry-run note, exit status for errors', $status === 1 && str_contains($report, 'Aan te vullen: 3') && str_contains($report, 'Dry-run compleet'));
ob_start();
avpvh_register_details_report(['changed' => 1, 'same' => 0, 'differ' => 0, 'errors' => 0, 'lines' => []], true);
check('report when applying', str_contains((string) ob_get_clean(), 'Aangevuld: 1'));

// --- Running it ------------------------------------------------------------------
$file = tempnam(sys_get_temp_dir(), 'avpvh_details_');
file_put_contents($file, json_encode(['people' => [['member_id' => 99]]]));
putenv('AVPVH_REGISTER_DETAILS_FILE=' . $file);
ob_start();
$status = avpvh_register_details_main('/nonexistent/default.local.json');
$out = (string) ob_get_clean();
check('main: the file from the environment, a dry-run unless asked', $status === 1 && str_contains($out, 'DRY-RUN') && str_contains($out, 'lid niet gevonden'));
unlink($file);
putenv('AVPVH_REGISTER_DETAILS_FILE');
check('main: missing default file', avpvh_register_details_main('/nonexistent/default.local.json') === 1);

echo $failures ? "FAIL: $failures\n" : "Register details tests: OK\n";
exit($failures ? 1 : 0);
