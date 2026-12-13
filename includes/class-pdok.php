<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Official spelling of a Dutch address from PDOK's Locatieserver (the
 * government's free BAG address service, no key needed). Only postcode
 * and house number are sent, never names. Answers are cached for 30 days;
 * when PDOK is unreachable, or the answer isn't one clear address, there's
 * simply no suggestion.
 */
class AVPVH_PDOK {

    const URL = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/free';
    const CACHE_TTL = 30 * DAY_IN_SECONDS;

    /**
     * The official address for $address's postcode, house number and
     * addition, as AVPVH_Address_Cleanup::FIELDS, or null.
     */
    public static function lookup(object|array $address): ?array {
        $query = self::query((array) $address);
        if (!$query) {
            return null;
        }
        [$postcode, $number, $want] = $query;
        $docs = self::cached_docs($postcode, $number) ?? self::fetch($postcode, $number);
        if ($docs === []) {
            // Nothing at this postcode: perhaps the postcode itself is
            // mistyped, so search by street, number and town instead.
            $docs = self::search_by_street((array) $address, $number);
        }
        $matches = array_values(array_filter(
            $docs ?? [],
            fn(array $doc) => AVPVH_Address_Normalizer::normalize_house_number((string) $doc['huisnummer'], self::addition($doc)) === $want
        ));
        if (count($matches) !== 1) {
            return null;
        }
        $doc = $matches[0];
        return [
            'street'                => (string) $doc['straatnaam'],
            'house_number'          => (string) $doc['huisnummer'],
            'house_number_addition' => AVPVH_Address_Normalizer::normalize_addition(self::addition($doc)),
            'postal_code'           => AVPVH_Address_Normalizer::normalize_postal_code((string) $doc['postcode']),
            'city'                  => (string) $doc['woonplaatsnaam'],
        ];
    }

    /**
     * Fetches every address not cached yet in parallel, so a page with many
     * suggestions waits for PDOK once instead of once per address.
     */
    public static function prefetch(array $addresses): void {
        $pending = [];
        foreach ($addresses as $address) {
            $query = self::query((array) $address);
            if ($query && self::cached_docs($query[0], $query[1]) === null) {
                $pending[$query[0] . '|' . $query[1]] = ['url' => self::url($query[0], $query[1]), 'type' => 'GET'];
            }
        }
        if (!$pending || !class_exists('\WpOrg\Requests\Requests')) {
            return;
        }
        $responses = \WpOrg\Requests\Requests::request_multiple($pending, ['timeout' => 5]);
        foreach ($responses as $id => $response) {
            if ($response instanceof \WpOrg\Requests\Response && $response->status_code === 200) {
                [$postcode, $number] = explode('|', (string) $id);
                self::store($postcode, $number, $response->body);
            }
        }

        // Where the number isn't in the BAG, street_of_postcode() will be
        // asked next: fetch those too, in one go.
        $streets = [];
        foreach ($addresses as $address) {
            $query = self::query((array) $address);
            if ($query && self::cached_docs($query[0], $query[1]) === [] && get_transient(self::street_key($query[0])) === false) {
                $streets[$query[0]] = ['url' => self::street_url($query[0]), 'type' => 'GET'];
            }
        }
        foreach ($streets ? \WpOrg\Requests\Requests::request_multiple($streets, ['timeout' => 5]) : [] as $postcode => $response) {
            if ($response instanceof \WpOrg\Requests\Response && $response->status_code === 200) {
                self::store_streets((string) $postcode, $response->body);
            }
        }
    }

    /**
     * The one street (and town) of a Dutch postcode, from the addresses the
     * BAG has there: ['street' => ..., 'city' => ...], or null when the
     * postcode holds no or several streets. For an address whose number
     * the BAG doesn't (or no longer) know, this still confirms the
     * official spelling of the street.
     */
    public static function street_of_postcode(string $postal_code): ?array {
        $postcode = strtoupper(str_replace(' ', '', $postal_code));
        if (!preg_match('/^\d{4}[A-Z]{2}$/', $postcode)) {
            return null;
        }
        $streets = get_transient(self::street_key($postcode));
        if (!is_array($streets)) {
            $response = wp_remote_get(self::street_url($postcode), ['timeout' => 5]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return null;
            }
            $streets = self::store_streets($postcode, wp_remote_retrieve_body($response));
        }
        return count($streets) === 1 ? $streets[0] : null;
    }

    private static function street_key(string $postcode): string {
        return 'avpvh_pdok_street_' . substr(hash('sha256', $postcode), 0, 32);
    }

    private static function street_url(string $postcode): string {
        return self::URL . '?fq=type:adres&fq=postcode:' . rawurlencode($postcode) . '&fl=straatnaam,woonplaatsnaam&rows=100';
    }

    /** Distinct [street, city] pairs from a PDOK answer, cached. */
    private static function store_streets(string $postcode, string $body): array {
        $decoded = json_decode($body, true);
        $streets = [];
        foreach ($decoded['response']['docs'] ?? [] as $doc) {
            $street = ['street' => (string) ($doc['straatnaam'] ?? ''), 'city' => (string) ($doc['woonplaatsnaam'] ?? '')];
            $streets[implode('|', $street)] = $street;
        }
        $streets = array_values($streets);
        set_transient(self::street_key($postcode), $streets, self::CACHE_TTL);
        return $streets;
    }

    /**
     * Addresses with this house number in the stored town, found by street
     * name (PDOK's free-text search); [] when street or town is missing.
     * The caller still requires exactly one match.
     */
    private static function search_by_street(array $address, string $number): array {
        $street = trim((string) ($address['street'] ?? ''));
        $city = trim((string) ($address['city'] ?? ''));
        if ($street === '' || $city === '') {
            return [];
        }
        $url = self::URL . '?q=' . rawurlencode("{$street} {$number} {$city}") . '&fq=type:adres&fq=huisnummer:' . rawurlencode($number)
            . '&fl=straatnaam,huisnummer,huisletter,huisnummertoevoeging,postcode,woonplaatsnaam&rows=10';
        $key = 'avpvh_pdok_q_' . substr(hash('sha256', $url), 0, 32);
        $docs = get_transient($key);
        if (!is_array($docs)) {
            $http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
            $response = $http_get($url, ['timeout' => 5, 'redirection' => 0]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                return [];
            }
            $decoded = json_decode(wp_remote_retrieve_body($response), true);
            $docs = is_array($decoded['response']['docs'] ?? null) ? $decoded['response']['docs'] : [];
            set_transient($key, $docs, $docs ? self::CACHE_TTL : 15 * MINUTE_IN_SECONDS);
        }
        $town = AVPVH_Address_Normalizer::fold($city);
        return array_values(array_filter($docs, fn(array $doc) => AVPVH_Address_Normalizer::fold((string) ($doc['woonplaatsnaam'] ?? '')) === $town));
    }

    /** [postcode, number, normalized number] for a Dutch address, or null. */
    private static function query(array $address): ?array {
        $postcode = strtoupper(str_replace(' ', '', (string) ($address['postal_code'] ?? '')));
        [$number, $addition] = AVPVH_Address_Normalizer::split_house_number(
            ($address['house_number'] ?? '') . ' ' . ($address['house_number_addition'] ?? '')
        );
        if (!preg_match('/^\d{4}[A-Z]{2}$/', $postcode) || !preg_match('/^\d+$/', $number)) {
            return null;
        }
        return [$postcode, $number, AVPVH_Address_Normalizer::normalize_house_number($number, $addition)];
    }

    /** BAG huisletter and huisnummertoevoeging as one addition ("A", "1", "A-1"). */
    private static function addition(array $doc): string {
        return implode('-', array_filter([(string) ($doc['huisletter'] ?? ''), (string) ($doc['huisnummertoevoeging'] ?? '')], 'strlen'));
    }

    private static function url(string $postcode, string $number): string {
        return self::URL . '?fq=type:adres&fq=postcode:' . rawurlencode($postcode) . '&fq=huisnummer:' . rawurlencode($number)
            . '&fl=straatnaam,huisnummer,huisletter,huisnummertoevoeging,postcode,woonplaatsnaam&rows=50';
    }

    private static function cache_key(string $postcode, string $number): string {
        return 'avpvh_pdok_' . substr(hash('sha256', $postcode . '|' . $number), 0, 32);
    }

    private static function cached_docs(string $postcode, string $number): ?array {
        $cached = get_transient(self::cache_key($postcode, $number));
        return is_array($cached) ? $cached : null;
    }

    private static function fetch(string $postcode, string $number): ?array {
        $http_get = function_exists('wp_safe_remote_get') ? 'wp_safe_remote_get' : 'wp_remote_get';
        $response = $http_get(self::url($postcode, $number), ['timeout' => 5, 'redirection' => 0]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        return self::store($postcode, $number, wp_remote_retrieve_body($response));
    }

    /** Caches a PDOK answer (short TTL for empty misses to avoid options bloat). */
    private static function store(string $postcode, string $number, string $body): ?array {
        $decoded = json_decode($body, true);
        if (!is_array($decoded['response']['docs'] ?? null)) {
            return null;
        }
        $docs = $decoded['response']['docs'];
        $ttl = $docs ? self::CACHE_TTL : (defined('MINUTE_IN_SECONDS') ? 15 * MINUTE_IN_SECONDS : 900);
        set_transient(self::cache_key($postcode, $number), $docs, $ttl);
        return $docs;
    }
}
