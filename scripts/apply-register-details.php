<?php
/**
 * Fill in address, birth date and birthplace from a camp's volunteer
 * register, for the people import-avpvh-camps.py recognised. Dry-run is the
 * default; set AVPVH_REGISTER_DETAILS_APPLY=1 to write.
 *
 * Run inside WordPress (wpcli-pvh) with:
 *   wp eval-file scripts/apply-register-details.php
 *   AVPVH_REGISTER_DETAILS_APPLY=1 wp eval-file scripts/apply-register-details.php
 * On the server the container can't see this checkout: README.md (Camp
 * participation imports) shows the docker compose run that mounts scripts/.
 *
 * Input (override with AVPVH_REGISTER_DETAILS_FILE; must match
 * scripts/*.local.* so Git never tracks it): scripts/register-details.local.json,
 * as written by
 *   import-avpvh-camps.py <register.xlsx> --dry-run --details-out register-details.local.json
 * {"people": [{"member_id": 7, "name": "...", "camp": "2010 Plaats",
 *   "camp_start": "2010-07-10", "camp_end": "2010-07-24",
 *   "address": "Straat 1, 1234 AB Plaats", "birth_date": "1970-01-02",
 *   "birth_place": "Plaats"}]}
 * Delete the file afterwards: it holds personal data.
 *
 * Rules (what is already recorded always wins):
 * - Birth date, birthplace and passport name are filled in only when
 *   empty; a birth year alone is completed by a date in that year. A
 *   different value is reported, not overwritten. Changes go through the
 *   member audit log.
 * - The address is added as an old address, valid during the camp, unless
 *   it is already known (any period). When a recorded address with a known
 *   start date already covers the camp and differs, it is reported instead.
 *   It never changes or closes the current address.
 * Lines show the member id only, plus the two values where they differ.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

const AVPVH_REGISTER_ISO_DATE = '/^\d{4}-\d{2}-\d{2}$/';
// A postcode: "1234 AB", "1234AB", "3920", "B-3920", "52062".
const AVPVH_REGISTER_POSTCODE = '/^(?:[A-Za-z]{1,2}-)?\d{4,5}(?:\s?[A-Za-z]{2})?$/';

/**
 * "Kerkstraat 12, 1234 AB Plaats", "Rue 3, 4000, Liège, België",
 * "Weg 5 3920 Plaats" -> address fields, cleaned; null when there is no
 * street or no place.
 *
 * @return array<string, string>|null
 */
function avpvh_register_parse_address(string $line): ?array {
    $parts = avpvh_register_address_parts($line);
    if (count($parts) < 2) {
        return null;
    }
    [$street, $number] = avpvh_register_street_number(array_shift($parts));
    [$code, $city, $country] = avpvh_register_locality($parts);
    if ($street === '' || $city === '') {
        return null;
    }
    $fields = AVPVH_Address_Normalizer::clean([
        'street' => $street, 'house_number' => $number, 'house_number_addition' => '',
        'postal_code' => $code, 'city' => $city, 'country' => $country ?: avpvh_register_country_of($code),
    ]);
    return array_map('strval', $fields);
}

/**
 * The line in parts: comma-separated, or for a line without commas the
 * street (up to the postcode) and the rest.
 *
 * @return list<string>
 */
function avpvh_register_address_parts(string $line): array {
    $line = trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $line)));
    $parts = array_values(array_filter(array_map('trim', explode(',', $line)), static fn(string $p): bool => $p !== ''));
    if (count($parts) !== 1) {
        return $parts;
    }
    $words = explode(' ', $line);
    for ($index = 2; $index < count($words); $index++) {
        $rest = implode(' ', array_slice($words, $index));
        if (avpvh_register_postcode($rest)[0] !== '') {
            return [implode(' ', array_slice($words, 0, $index)), $rest];
        }
    }
    return $parts;
}

/**
 * "Kerkstraat 40-1" -> ['Kerkstraat', '40-1'], "Lei 123 bus 4" -> ['Lei',
 * '123 bus 4']: the number starts at the first word that starts with a digit.
 *
 * @return array{0: string, 1: string}
 */
function avpvh_register_street_number(string $street): array {
    $words = explode(' ', trim($street));
    foreach ($words as $index => $word) {
        if ($index > 0 && ctype_digit($word[0] ?? '')) {
            return [implode(' ', array_slice($words, 0, $index)), implode(' ', array_slice($words, $index))];
        }
    }
    return [trim($street), ''];
}

/**
 * Postcode, place and country from the parts after the street.
 *
 * @param list<string> $parts
 * @return array{0: string, 1: string, 2: string}
 */
function avpvh_register_locality(array $parts): array {
    $code = $city = $country = '';
    foreach ($parts as $part) {
        [$found, $rest] = $code === '' ? avpvh_register_postcode($part) : ['', $part];
        if ($found !== '') {
            [$code, $city] = [$found, $city ?: $rest];
        } elseif ($city === '') {
            $city = $part;
        } else {
            $country = $part;
        }
    }
    // "Plaats België": a known country written after the place.
    $last = strrpos($city, ' ');
    if ($country === '' && $last !== false && avpvh_register_is_country(substr($city, $last + 1))) {
        [$city, $country] = [substr($city, 0, $last), substr($city, $last + 1)];
    }
    return [$code, $city, $country];
}

/**
 * The postcode at the start of a part, and what follows it.
 *
 * @return array{0: string, 1: string}
 */
function avpvh_register_postcode(string $part): array {
    $words = explode(' ', $part);
    foreach ([2, 1] as $length) {
        $code = implode(' ', array_slice($words, 0, $length));
        if (count($words) >= $length && preg_match(AVPVH_REGISTER_POSTCODE, $code)) {
            return [$code, implode(' ', array_slice($words, $length))];
        }
    }
    return ['', $part];
}

function avpvh_register_is_country(string $word): bool {
    return in_array(AVPVH_Address_Normalizer::canonical_country($word), AVPVH_Address_Normalizer::COUNTRIES, true);
}

/** The country a postcode's shape points to, when the line names none. */
function avpvh_register_country_of(string $code): string {
    $code = (string) preg_replace('/^[A-Za-z]{1,2}-/', '', $code);
    if (preg_match('/[A-Za-z]/', $code)) {
        return 'Nederland';
    }
    return match (strlen($code)) {
        5 => 'Duitsland',
        4 => 'België',
        default => '',
    };
}

/**
 * @param array<int, mixed> $people
 * @return array{changed: int, same: int, differ: int, errors: int, lines: string[]}
 */
function avpvh_apply_register_details(array $people, bool $apply): array {
    $result = ['changed' => 0, 'same' => 0, 'differ' => 0, 'errors' => 0, 'lines' => []];
    foreach ($people as $index => $person) {
        $member = is_array($person) ? AVPVH_DB::get_member((int) ($person['member_id'] ?? 0)) : null;
        if (!$member) {
            $result['errors']++;
            $result['lines'][] = "[{$index}] FOUT: lid niet gevonden.";
            continue;
        }
        $id = (int) $member->id;
        foreach ([...avpvh_register_birth($member, $person, $apply), ...avpvh_register_address($member, $person, $apply)] as [$outcome, $message]) {
            $result[$outcome]++;
            $result['lines'][] = "[{$index}] member_id {$id}: {$message}";
        }
    }
    return $result;
}

/**
 * Birth date and birthplace: fill gaps, report differences.
 *
 * @return list<array{0: string, 1: string}>
 */
function avpvh_register_birth(object $member, array $person, bool $apply): array {
    [$out, $data] = avpvh_register_birth_date($member, (string) ($person['birth_date'] ?? ''));
    [$place_out, $place_data] = avpvh_register_birth_place($member, trim((string) ($person['birth_place'] ?? '')));
    [$name_out, $name_data] = avpvh_register_passport_name($member, trim((string) ($person['passport_name'] ?? '')));
    $out = [...$out, ...$place_out, ...$name_out];
    $data += $place_data + $name_data;
    if ($data) {
        if ($apply) {
            AVPVH_DB::update_member_with_audit((int) $member->id, $data, array_fill(0, count($data), '%s'));
        }
        $fields = array_diff(array_keys($data), ['birth_year']);
        $out[] = ['changed', ($apply ? 'ingevuld: ' : 'zou invullen: ') . implode(', ', $fields) . '.'];
    }
    return $out;
}

/**
 * The register's birth date against the record: a date or a year alone
 * already recorded wins; an empty record or a year that matches is filled.
 *
 * @return array{0: list<array{0: string, 1: string}>, 1: array<string, mixed>}
 */
function avpvh_register_birth_date(object $member, string $date): array {
    $known = (string) ($member->birth_date ?? '');
    $year = (int) ($member->birth_year ?? 0);
    return match (true) {
        !preg_match(AVPVH_REGISTER_ISO_DATE, $date) => [[], []],
        $known === $date => [[['same', 'geboortedatum klopt al.']], []],
        $known !== '' || ($year && $year !== (int) substr($date, 0, 4))
            => [[['differ', 'geboortedatum verschilt: geregistreerd ' . ($known ?: $year) . ", register {$date}; niet gewijzigd."]], []],
        default => [[], ['birth_date' => $date, 'birth_year' => null]],
    };
}

/**
 * @return array{0: list<array{0: string, 1: string}>, 1: array<string, string>}
 */
function avpvh_register_birth_place(object $member, string $place): array {
    $known = trim((string) ($member->birth_place ?? ''));
    if ($place === '') {
        return [[], []];
    }
    if ($known === '') {
        return [[], ['birth_place' => mb_substr($place, 0, 100)]];
    }
    return AVPVH_Address_Normalizer::fold($known) === AVPVH_Address_Normalizer::fold($place)
        ? [[['same', 'geboorteplaats klopt al.']], []]
        : [[['differ', "geboorteplaats verschilt: geregistreerd {$known}, register {$place}; niet gewijzigd."]], []];
}

/**
 * The register's official given names, for "Naam in paspoort" (given
 * names only, the surname is not part of it): filled when empty, a
 * different recorded one is reported.
 *
 * @return array{0: list<array{0: string, 1: string}>, 1: array<string, string>}
 */
function avpvh_register_passport_name(object $member, string $name): array {
    $known = trim((string) ($member->passport_name ?? ''));
    if ($name === '') {
        return [[], []];
    }
    if ($known === '') {
        return [[], ['passport_name' => mb_substr($name, 0, 200)]];
    }
    return AVPVH_Address_Normalizer::fold($known) === AVPVH_Address_Normalizer::fold($name)
        ? [[['same', 'paspoortnaam klopt al.']], []]
        : [[['differ', "paspoortnaam verschilt: geregistreerd {$known}, register {$name}; niet gewijzigd."]], []];
}

/**
 * The register's address as an old address, valid during the camp.
 *
 * @return list<array{0: string, 1: string}>
 */
function avpvh_register_address(object $member, array $person, bool $apply): array {
    $line = trim((string) ($person['address'] ?? ''));
    $address = $line === '' ? null : avpvh_register_parse_address($line);
    $start = (string) ($person['camp_start'] ?? '');
    $end = (string) ($person['camp_end'] ?? $start);
    $problem = match (true) {
        $line === '' => null,
        $address === null => ['errors', 'adres niet te lezen; niet toegevoegd.'],
        !preg_match(AVPVH_REGISTER_ISO_DATE, $start) || !preg_match(AVPVH_REGISTER_ISO_DATE, $end) => ['errors', 'kampdatums ontbreken; adres niet toegevoegd.'],
        default => avpvh_register_address_conflict((int) $member->id, $address, $start),
    };
    if ($line === '' || $problem !== null) {
        return $problem === null ? [] : [$problem];
    }
    if ($apply) {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avm_addresses", ['member_id' => (int) $member->id] + $address + ['valid_from' => $start, 'valid_until' => $end, 'member_entered' => 0]);
    }
    return [['changed', ($apply ? 'oud adres toegevoegd' : 'zou oud adres toevoegen') . " ({$start} t/m {$end})."]];
}

/**
 * Why the address is not added: already known (any period), or another
 * recorded address with a known start covers the camp. Null: add it.
 *
 * @param array<string, string> $address
 * @return array{0: string, 1: string}|null
 */
function avpvh_register_address_conflict(int $member_id, array $address, string $start): ?array {
    $rows = AVPVH_DB::get_addresses($member_id);
    foreach ($rows as $row) {
        if (AVPVH_Address_Matcher::same($address, $row)) {
            return ['same', 'adres was al bekend.'];
        }
    }
    foreach ($rows as $row) {
        if (!empty($row->valid_from) && $row->valid_from <= $start && (empty($row->valid_until) || $row->valid_until >= $start)) {
            return ['differ', 'in die tijd stond een ander adres; register: ' . AVPVH_Address_Normalizer::format_street_line((object) $address) . ", {$address['city']}; niet toegevoegd."];
        }
    }
    return null;
}

function avpvh_register_details_load(string $file): array|string {
    $input = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_file($file)) {
        return "Bestand ontbreekt: {$file}";
    }
    if (!is_array($input) || !isset($input['people']) || !is_array($input['people'])) {
        return 'Ongeldig bestand: verwacht een people-array.';
    }
    return $input['people'];
}
/** Print the outcome; returns the exit status. */
function avpvh_register_details_report(array $result, bool $apply): int {
    echo $apply ? "=== GEGEVENS AANVULLEN ===\n" : "=== DRY-RUN GEGEVENS ===\n";
    echo implode("\n", $result['lines']), "\n";
    printf(
        "%s: %d; klopte al: %d; verschillen (niet gewijzigd): %d; fouten: %d.\n",
        $apply ? 'Aangevuld' : 'Aan te vullen',
        $result['changed'], $result['same'], $result['differ'], $result['errors']
    );
    if (!$apply) {
        echo "Dry-run compleet; niets gewijzigd.\n";
    }
    return $result['errors'] ? 1 : 0;
}

/** Read the file named in the environment, apply or dry-run, print; returns the exit status. */
function avpvh_register_details_main(string $default_file): int {
    $apply = getenv('AVPVH_REGISTER_DETAILS_APPLY') === '1';
    $people = avpvh_register_details_load(getenv('AVPVH_REGISTER_DETAILS_FILE') ?: $default_file);
    if (is_string($people)) {
        fwrite(STDERR, $people . "\n");
        return 1;
    }
    return avpvh_register_details_report(avpvh_apply_register_details($people, $apply), $apply);
}

if (!defined('AVPVH_REGISTER_DETAILS_NO_RUN')) {
    exit(avpvh_register_details_main(__DIR__ . '/register-details.local.json')); // @codeCoverageIgnore
}
