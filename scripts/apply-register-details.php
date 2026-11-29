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
 * - Birth date and birthplace are filled in only when empty; a birth year
 *   alone is completed by a date in that year. A different value is
 *   reported, not overwritten. Changes go through the member audit log.
 * - The address is added as an old address, valid during the camp, unless
 *   it is already known (any period). When a recorded address with a known
 *   start date already covers the camp and differs, it is reported instead.
 *   It never changes or closes the current address.
 * Lines show the member id only, plus the two values where they differ.
 */

defined('ABSPATH') || exit;

/**
 * "Kerkstraat 12, 1234 AB Plaats", "Rue 3, 4000, Liège, België",
 * "Weg 5 3920 Lommel" -> address fields, cleaned; null when there is no
 * street or no place.
 *
 * @return array<string, string>|null
 */
function avpvh_register_parse_address(string $line): ?array {
    $line = trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $line)));
    $postal = '/^((?:[A-Za-z]{1,2}-)?\d{4}\s?[A-Za-z]{2}|(?:[A-Za-z]{1,2}-)?\d{4,5})(?:\s+(\D.*))?$/u';
    $parts = array_values(array_filter(array_map('trim', explode(',', $line)), static fn(string $p): bool => $p !== ''));
    if (count($parts) === 1 && preg_match('/^(.*?\d\S*)\s+((?:[A-Za-z]{1,2}-)?\d{4}\s?[A-Za-z]{2}|(?:[A-Za-z]{1,2}-)?\d{4,5})\s+(\D.*)$/u', $line, $m)) {
        $parts = [$m[1], $m[2] . ' ' . $m[3]];
    }
    if (count($parts) < 2) {
        return null;
    }
    $street = array_shift($parts);
    $code = $city = $country = '';
    foreach ($parts as $part) {
        if ($code === '' && preg_match($postal, $part, $m)) {
            $code = $m[1];
            $city = $city ?: trim($m[2] ?? '');
        } elseif ($city === '') {
            $city = $part;
        } else {
            $country = $part;
        }
    }
    // "Lommel België": a known country written after the place.
    if ($country === '' && preg_match('/^(.+?)\s+(\S+)$/u', $city, $m)
        && in_array(AVPVH_Address_Normalizer::canonical_country($m[2]), AVPVH_Address_Normalizer::COUNTRIES, true)) {
        [$city, $country] = [$m[1], $m[2]];
    }
    if ($street === '' || $city === '') {
        return null;
    }
    if ($country === '') {
        $digits = (string) preg_replace('/^[A-Za-z]{1,2}-/', '', $code);
        $country = match (true) {
            (bool) preg_match('/^\d{4}\s?[A-Za-z]{2}$/', $digits) => 'Nederland',
            (bool) preg_match('/^\d{5}$/', $digits) => 'Duitsland',
            (bool) preg_match('/^\d{4}$/', $digits) => 'België',
            default => '',
        };
    }
    // The number with its addition ("40-1", "12a", "123 bus 4") off the street.
    $number = '';
    if (preg_match('/^(.*?\D)\s+(\d+[\w\/-]*(?:\s+(?:bus|bte)\s*\w+)?)$/iu', $street, $m)) {
        [$street, $number] = [trim($m[1]), $m[2]];
    }
    $fields = AVPVH_Address_Normalizer::clean([
        'street' => $street, 'house_number' => $number, 'house_number_addition' => '',
        'postal_code' => $code, 'city' => $city, 'country' => $country,
    ]);
    return array_map('strval', $fields);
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
        foreach ([avpvh_register_birth($member, $person, $apply), avpvh_register_address($member, $person, $apply)] as $outcomes) {
            foreach ($outcomes as [$outcome, $message]) {
                $result[$outcome]++;
                $result['lines'][] = "[{$index}] member_id {$id}: {$message}";
            }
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
    $out = [];
    $data = [];
    $date = (string) ($person['birth_date'] ?? '');
    if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $known = (string) ($member->birth_date ?? '');
        $year = (int) ($member->birth_year ?? 0);
        if ($known === $date) {
            $out[] = ['same', 'geboortedatum klopt al.'];
        } elseif ($known !== '' || ($year && $year !== (int) substr($date, 0, 4))) {
            $out[] = ['differ', 'geboortedatum verschilt: geregistreerd ' . ($known ?: $year) . ", register {$date}; niet gewijzigd."];
        } else {
            $data['birth_date'] = $date;
            $data['birth_year'] = null;
        }
    }
    $place = trim((string) ($person['birth_place'] ?? ''));
    if ($place !== '') {
        $known = trim((string) ($member->birth_place ?? ''));
        if ($known === '') {
            $data['birth_place'] = mb_substr($place, 0, 100);
        } elseif (AVPVH_Address_Normalizer::fold($known) === AVPVH_Address_Normalizer::fold($place)) {
            $out[] = ['same', 'geboorteplaats klopt al.'];
        } else {
            $out[] = ['differ', "geboorteplaats verschilt: geregistreerd {$known}, register {$place}; niet gewijzigd."];
        }
    }
    if ($data) {
        if ($apply) {
            AVPVH_DB::update_member_with_audit((int) $member->id, $data, array_fill(0, count($data), '%s'));
        }
        $out[] = ['changed', ($apply ? 'ingevuld: ' : 'zou invullen: ') . implode(', ', array_keys($data)) . '.'];
    }
    return $out;
}

/**
 * The register's address as an old address, valid during the camp.
 *
 * @return list<array{0: string, 1: string}>
 */
function avpvh_register_address(object $member, array $person, bool $apply): array {
    $line = trim((string) ($person['address'] ?? ''));
    if ($line === '') {
        return [];
    }
    $address = avpvh_register_parse_address($line);
    if ($address === null) {
        return [['errors', 'adres niet te lezen; niet toegevoegd.']];
    }
    $start = (string) ($person['camp_start'] ?? '');
    $end = (string) ($person['camp_end'] ?? $start);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        return [['errors', 'kampdatums ontbreken; adres niet toegevoegd.']];
    }
    foreach (AVPVH_DB::get_addresses((int) $member->id) as $row) {
        if (AVPVH_Address_Matcher::same($address, $row)) {
            return [['same', 'adres was al bekend.']];
        }
    }
    foreach (AVPVH_DB::get_addresses((int) $member->id) as $row) {
        $covers = !empty($row->valid_from) && $row->valid_from <= $start && (empty($row->valid_until) || $row->valid_until >= $start);
        if ($covers) {
            return [['differ', 'in die tijd stond een ander adres; register: ' . AVPVH_Address_Normalizer::format_street_line((object) $address) . ", {$address['city']}; niet toegevoegd."]];
        }
    }
    if ($apply) {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avm_addresses", ['member_id' => (int) $member->id] + $address + ['valid_from' => $start, 'valid_until' => $end, 'member_entered' => 0]);
    }
    return [['changed', ($apply ? 'oud adres toegevoegd' : 'zou oud adres toevoegen') . " ({$start} t/m {$end})."]];
}

/**
 * Read and check the details file.
 *
 * @return array<int, mixed>|string the people, or an error message
 */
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

if (!defined('AVPVH_REGISTER_DETAILS_NO_RUN')) {
    $avpvh_apply = getenv('AVPVH_REGISTER_DETAILS_APPLY') === '1';
    $avpvh_people = avpvh_register_details_load(getenv('AVPVH_REGISTER_DETAILS_FILE') ?: __DIR__ . '/register-details.local.json');
    if (is_string($avpvh_people)) {
        fwrite(STDERR, $avpvh_people . "\n");
        exit(1);
    }
    exit(avpvh_register_details_report(avpvh_apply_register_details($avpvh_people, $avpvh_apply), $avpvh_apply));
}
