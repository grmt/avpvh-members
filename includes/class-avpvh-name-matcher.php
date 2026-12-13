<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Pure name-normalization logic — no DB access. Wrapped by
 * AVPVH_DB::normalize_person_name() / find_members_by_name_or_alias() /
 * get_member_name_variants(), which are the public API (plan.md §7).
 *
 * Replaces the normalize_name_key() copies previously duplicated in
 * scripts/_avpvh_import_common.py, scripts/reconcile-members.py, and
 * inline in scripts/import-dgeen-ledenlijsten.php.
 *
 * pvh_avm_members stores tussenvoegsel five different ways depending on
 * when/how a row was created: cleanly split into the `suffix` column;
 * glued into `last_name` with a comma ("Achternaam, suffix" — legacy bulk
 * import); glued directly onto the front of `last_name` with no comma
 * ("De Voorbeeld"); glued as an abbreviation onto the END of `last_name`
 * ("Achternaam v/d", historical DGéén import); or glued (as a full word or an
 * abbreviation) onto `first_name` ("Voornaam van", "v/d Voornaam", also
 * DGéén). Matching must treat all of these as the same person while
 * NEVER guessing which full tussenvoegsel an abbreviation like "v/d"
 * stands for (van de / van den / van der are all possible) — see plan.md
 * §2/§3. Abbreviations are recognized (so they don't block a match or get
 * silently dropped) but never expanded to a specific canonical form.
 */
class AVPVH_Name_Matcher {

    public const TUSSENVOEGSEL_PREFIXES = [
        'van der ', 'van den ', 'van de ', 'ten ', 'ter ',
        'de ', 'van ', 'te ', 'von ', 'la ', 'le ', 'du ',
    ];

    // Abbreviated tussenvoegsel forms seen glued onto the end of last_name
    // or onto first_name in the historical DGéén data. Checked longest
    // first so "v/dr" isn't mistaken for "v/d" plus a stray "r".
    private const GLUED_ABBREVIATIONS = ['v/dr', 'v.dr.', 'v/d', 'v.d.', 'vd', 'v'];

    /**
     * "first|core-last" match key — same shape this has always been
     * computed in, now also stripping an abbreviated or full-word
     * tussenvoegsel glued onto either end of first_name or last_name.
     * $suffix is accepted (per plan.md §7's prescribed signature) but not
     * part of the key: suffix-column storage is unreliable across rows
     * (see class docblock), so matching has always relied on first name +
     * core surname alone — unchanged here.
     */
    public static function normalize_person_name(string $first_name, string $suffix, string $last_name): string {
        $core_last = self::strip_core_last_name($last_name);
        $core_first = self::strip_glued_tussenvoegsel_from_first_name($first_name);
        return strtolower(trim($core_first)) . '|' . strtolower(trim($core_last));
    }

    /**
     * Words dropped from the loose key wherever they appear: every
     * tussenvoegsel word, and the pieces abbreviations fall apart into once
     * punctuation is a space ("v/d" -> "v d", "v.d." -> "v d", "'t" -> "t").
     */
    private const LOOSE_DROP_WORDS = [
        'van', 'von', 'vom', 'de', 'den', 'der', 'des', 'het', 't', 'te', 'ten', 'ter',
        'in', 'op', 'uit', 'aan', 'bij', 'la', 'le', 'du', 'di', 'da', 'del', 'dos',
        'v', 'vd', 'vdr', 'd', 'dr',
    ];

    /**
     * Much looser "first|last" key, ONLY for the merge page's duplicate
     * suggestions (a human always checks them). On top of
     * normalize_person_name() it ignores accents ("Fülöp" = "Fulöp"),
     * punctuation, hyphens and spacing, and every tussenvoegsel or
     * abbreviation of one anywhere in either name ("v/d Berg" = "vd Berg" =
     * "van den Berg" = "Berg, van der"), and "ij" = "y" ("van Dijk" = "van
     * Dyk"). Too loose for automatic linking —
     * imports and the "Nieuw lid" check keep using normalize_person_name().
     * Returns '' when either part ends up empty.
     */
    public static function loose_key(string $first_name, string $last_name): string {
        $first = self::loose_words($first_name);
        $last  = self::loose_words($last_name);
        return ($first === '' || $last === '') ? '' : $first . '|' . $last;
    }

    /** The surname part of loose_key(): "van Rooij" = "Rooy" = "Rooij, van". */
    public static function loose_surname(string $last_name): string {
        return self::loose_words($last_name);
    }

    /**
     * Whether two different first names can be the same person's, one
     * written with initials: "Anna-M." = "Anna Maria", "J." = "Jan",
     * "J.W." = "Jan Willem". Word by word, each pair equal or one an
     * initial (one or two letters) that starts the other. Only for the
     * merge page's suggestions.
     */
    public static function first_names_compatible(string $left, string $right): bool {
        $words = static function (string $name): array {
            if (function_exists('remove_accents')) {
                $name = remove_accents($name);
            }
            $name = mb_strtolower($name, 'UTF-8');
            // "J.W." is two initials, "Jw" isn't split.
            $name = (string) preg_replace('/\b(\p{L})\.(?=\p{L})/u', '$1 ', $name);
            return preg_split('/[^\p{L}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        };
        [$a, $b] = [$words($left), $words($right)];
        if (!$a || count($a) !== count($b) || $a === $b) {
            return false;
        }
        foreach ($a as $i => $word) {
            [$short, $long] = mb_strlen($word) <= mb_strlen($b[$i]) ? [$word, $b[$i]] : [$b[$i], $word];
            if ($short !== $long && (mb_strlen($short) > 2 || !str_starts_with($long, $short))) {
                return false;
            }
        }
        return true;
    }

    private static function loose_words(string $name): string {
        if (function_exists('remove_accents')) {
            $name = remove_accents($name);
        }
        $name  = mb_strtolower($name, 'UTF-8');
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // ij and y are the same sound and spelled either way ("Dijk"/"Dyk").
        return str_replace('ij', 'y', implode('', array_diff($words, self::LOOSE_DROP_WORDS)));
    }

    /** Back-compat shape for callers that only ever had first/last (no suffix column) to work with. */
    public static function normalize_name_key(string $first_name, string $last_name): string {
        return self::normalize_person_name($first_name, '', $last_name);
    }

    /**
     * Best-effort split of a possibly glue-mangled (first_name, suffix,
     * last_name) triple into clean parts, plus a readable full name. Used
     * to build a human-checkable alias entry when merging a duplicate —
     * NEVER used to silently rewrite a live member row, and never expands
     * an ambiguous abbreviation (returns it as-is; the caller may supply a
     * verified $known_suffix, e.g. from the surviving member's own clean
     * row, to use instead).
     */
    public static function split_glued_name(string $first_name, string $suffix, string $last_name, string $known_suffix = ''): array {
        $core_last = self::strip_core_last_name($last_name);
        $core_first = self::strip_glued_tussenvoegsel_from_first_name($first_name);
        $resolved_suffix = $known_suffix !== '' ? $known_suffix : trim($suffix);

        $display = trim(implode(' ', array_filter([trim($core_first), $resolved_suffix, trim($core_last)])));

        return [
            'first_name' => trim($core_first),
            'suffix'     => $resolved_suffix,
            'last_name'  => trim($core_last),
            'display'    => $display,
        ];
    }

    private static function strip_core_last_name(string $last_name): string {
        $last = trim($last_name);
        if (str_contains($last, ',')) {
            return trim(explode(',', $last, 2)[0]);
        }
        $lowered = strtolower($last);
        foreach (self::TUSSENVOEGSEL_PREFIXES as $prefix) {
            if (str_starts_with($lowered, $prefix)) {
                return trim(substr($last, strlen($prefix)));
            }
        }
        foreach (self::GLUED_ABBREVIATIONS as $abbr) {
            $suffix_pattern = ' ' . $abbr;
            if (strlen($last) > strlen($suffix_pattern)
                && strtolower(substr($last, -strlen($suffix_pattern))) === $suffix_pattern) {
                return trim(substr($last, 0, -strlen($suffix_pattern)));
            }
        }
        return $last;
    }

    private static function strip_glued_tussenvoegsel_from_first_name(string $first_name): string {
        $first = trim($first_name);
        $lowered = strtolower($first);

        // Leading abbreviation: "v/d Voornaam" -> "Voornaam"
        foreach (self::GLUED_ABBREVIATIONS as $abbr) {
            $prefix_pattern = $abbr . ' ';
            if (str_starts_with($lowered, $prefix_pattern)) {
                return trim(substr($first, strlen($prefix_pattern)));
            }
        }

        // Trailing full tussenvoegsel word: "Voornaam van" -> "Voornaam"
        foreach (self::TUSSENVOEGSEL_PREFIXES as $prefix) {
            $word = rtrim($prefix);
            $suffix_pattern = ' ' . $word;
            if (strlen($first) > strlen($suffix_pattern)
                && strtolower(substr($first, -strlen($suffix_pattern))) === $suffix_pattern) {
                return trim(substr($first, 0, -strlen($suffix_pattern)));
            }
        }

        return $first;
    }
}
