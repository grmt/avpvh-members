<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Function e-mail addresses of the association, each linked to a role: the
 * roles' own addresses (secretaris, penningmeester, ...), the general
 * contact address (info), the no-reply address, and extra ones an
 * administrator adds (e.g. declaraties, linked to the penningmeester).
 *
 * The link decides who may choose the address as sending address of a
 * mailing (sender_allowed()): holders of the role (also by delegation) and
 * administrators; an address linked to "administrators" only
 * administrators; one linked to nothing everyone who may send mailings.
 *
 * Stored in one option (slug => address, role, label); an empty address
 * falls back to the general contact address, whose default comes from the
 * site's own host (info@<host>; no-reply@<host> for the no-reply address).
 * Other plugins use AVPVH_Roles::role_email().
 */
class AVPVH_Role_Emails {

    const OPTION = 'avpvh_role_emails';
    /** Link value: only administrators (manage_options). */
    const ADMINISTRATORS = 'administrators';
    const GENERAL = 'info';
    const NOREPLY = 'noreply';

    /** Built-in slugs => [label, default role link]. */
    public static function builtin(): array {
        return [
            self::GENERAL           => [__('Algemeen contact', 'avpvh-members'), ''],
            self::NOREPLY           => [__('Geen antwoorden (no-reply)', 'avpvh-members'), ''],
            'voorzitter'            => [__('Voorzitter', 'avpvh-members'), 'voorzitter'],
            'secretaris'            => [__('Secretaris', 'avpvh-members'), 'secretaris'],
            'penningmeester'        => [__('Penningmeester', 'avpvh-members'), 'penningmeester'],
            'bestuur'               => [__('Bestuur', 'avpvh-members'), 'bestuur'],
            AVPVH_Roles::IT_ROLE    => [__('IT-beheer', 'avpvh-members'), AVPVH_Roles::IT_ROLE],
        ];
    }

    /** The roles an address can be linked to: '' (nobody in particular), a role, or administrators. */
    public static function link_choices(): array {
        $choices = ['' => __('iedereen die mailings mag versturen', 'avpvh-members')];
        foreach (AVPVH_Roles::PAGE_PERMISSION_ROLES as $role) {
            $choices[$role] = $role === AVPVH_Roles::IT_ROLE ? __('IT-beheer', 'avpvh-members') : AVPVH_Roles::get_role_label($role);
        }
        $choices[self::ADMINISTRATORS] = __('alleen beheerders', 'avpvh-members');
        return $choices;
    }

    /** The site's host without "www.", e.g. "example.org". */
    public static function site_host(): string {
        $host = strtolower((string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: ''));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * The whole catalog: slug => ['label', 'address' (as stored, may be ''),
     * 'role']. Built-in entries are always there; extra ones only when stored.
     *
     * @return array<string, array{label: string, address: string, role: string}>
     */
    public static function catalog(): array {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $catalog = [];
        foreach (self::builtin() as $slug => [$label, $role]) {
            $entry = is_array($stored[$slug] ?? null) ? $stored[$slug] : [];
            $catalog[$slug] = [
                'label'   => $label,
                'address' => strtolower(trim((string) ($entry['address'] ?? ''))),
                'role'    => array_key_exists('role', $entry) ? self::clean_role((string) $entry['role']) : $role,
            ];
        }
        foreach ($stored as $slug => $entry) {
            if (!isset($catalog[$slug]) && is_array($entry) && self::clean_slug((string) $slug) === $slug) {
                $catalog[$slug] = [
                    'label'   => (string) ($entry['label'] ?? $slug),
                    'address' => strtolower(trim((string) ($entry['address'] ?? ''))),
                    'role'    => self::clean_role((string) ($entry['role'] ?? '')),
                ];
            }
        }
        return $catalog;
    }

    /**
     * The address of a function (role slug or catalog slug). Without an
     * address of its own: the address of the role it is linked to (e.g.
     * declaraties -> penningmeester), then the general contact address,
     * which (like no-reply) defaults to info@ / no-reply@ the site's host.
     * With $fallback false only the function's own address, or ''.
     * Filter: avpvh_role_email ($address, $slug).
     */
    public static function email(string $slug, bool $fallback = true): string {
        $slug = strtolower(trim($slug));
        return strtolower((string) apply_filters('avpvh_role_email', self::resolve($slug, $fallback, []), $slug));
    }

    /** @param string[] $seen slugs already followed, against link loops */
    private static function resolve(string $slug, bool $fallback, array $seen): string {
        $catalog = self::catalog();
        $address = $catalog[$slug]['address'] ?? '';
        if ($address !== '' || !$fallback) {
            return $address;
        }
        $role = $catalog[$slug]['role'] ?? '';
        $seen[] = $slug;
        if ($role !== '' && $role !== self::ADMINISTRATORS && isset($catalog[$role]) && !in_array($role, $seen, true)) {
            $linked = self::resolve($role, false, $seen);
            if ($linked !== '') {
                return $linked;
            }
        }
        $host = self::site_host();
        return match (true) {
            $slug === self::NOREPLY => $host !== '' ? 'no-reply@' . $host : '',
            $slug !== self::GENERAL => self::resolve(self::GENERAL, true, $seen),
            default                 => $host !== '' ? 'info@' . $host : '',
        };
    }

    /** The role an address is linked to ('' none, a role, or ADMINISTRATORS); with several entries the strictest wins. */
    public static function linked_role(string $address): string {
        $address = strtolower(trim($address));
        $found = '';
        foreach (self::catalog() as $slug => $entry) {
            // Only an entry's own address counts (info and no-reply also by default).
            $own = ($slug === self::GENERAL || $slug === self::NOREPLY) ? self::email($slug) : $entry['address'];
            if ($address === '' || $own !== $address) {
                continue;
            }
            if ($entry['role'] === self::ADMINISTRATORS) {
                return self::ADMINISTRATORS;
            }
            $found = $found !== '' ? $found : $entry['role'];
        }
        return $found;
    }

    /** Whether the current user may choose $address as sending address. */
    public static function sender_allowed(string $address): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        $role = self::linked_role($address);
        return match ($role) {
            ''                   => true,
            self::ADMINISTRATORS => false,
            AVPVH_Roles::IT_ROLE => AVPVH_Roles::current_user_is_it_admin(),
            default              => AVPVH_Roles::current_user_has_role($role),
        };
    }

    public static function clean_slug(string $slug): string {
        return substr((string) preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($slug))), 0, 40);
    }

    public static function clean_role(string $role): string {
        return array_key_exists($role, self::link_choices()) ? $role : '';
    }

    /**
     * Saves the posted catalog: rows[slug] = [address, role, label] for the
     * existing entries, new_* for one extra entry. An extra entry with an
     * empty address is removed. The caller checks nonce and capability.
     */
    public static function save(array $data): void {
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
        $builtin = self::builtin();
        $save = [];
        foreach (self::catalog() as $slug => $entry) {
            $row = is_array($rows[$slug] ?? null) ? $rows[$slug] : $entry;
            $clean = self::clean_row($row, isset($builtin[$slug]) ? null : $slug);
            if ($clean !== null) {
                $save[$slug] = $clean;
            }
        }
        $new_slug = self::clean_slug((string) ($data['new_slug'] ?? ''));
        if ($new_slug !== '' && !isset($save[$new_slug])) {
            $new = self::clean_row(['address' => $data['new_address'] ?? '', 'role' => $data['new_role'] ?? '', 'label' => $data['new_label'] ?? ''], $new_slug);
            if ($new !== null) {
                $save[$new_slug] = $new;
            }
        }
        update_option(self::OPTION, $save);
    }

    /**
     * One cleaned catalog row. $extra_slug is null for a built-in entry
     * (kept even without address, no label) and the slug for an extra one
     * (dropped without a valid address; its label defaults to the slug).
     */
    private static function clean_row(array $row, ?string $extra_slug): ?array {
        $address = trim((string) ($row['address'] ?? ''));
        $address = is_email($address) ? strtolower($address) : '';
        if ($extra_slug !== null && $address === '') {
            return null;
        }
        $clean = ['address' => $address, 'role' => self::clean_role((string) ($row['role'] ?? ''))];
        if ($extra_slug !== null) {
            $clean['label'] = mb_substr(sanitize_text_field((string) ($row['label'] ?? '')), 0, 60) ?: $extra_slug;
        }
        return $clean;
    }

    /**
     * 2.43: an existing install keeps the function addresses it had before
     * they became settings: <function>@<site host> for the ones that
     * existed (declaraties linked to the penningmeester), and admin@ (only
     * administrators) when FluentSMTP can send from it. Only an empty
     * catalog is seeded.
     */
    public static function seed_previous_values(): void {
        $stored = get_option(self::OPTION, []);
        $host = self::site_host();
        if ((is_array($stored) && $stored !== []) || $host === '') {
            return;
        }
        $catalog = [
            self::GENERAL    => ['address' => 'info@' . $host, 'role' => ''],
            self::NOREPLY    => ['address' => 'no-reply@' . $host, 'role' => ''],
            'secretaris'     => ['address' => 'secretaris@' . $host, 'role' => 'secretaris'],
            'penningmeester' => ['address' => 'penningmeester@' . $host, 'role' => 'penningmeester'],
            'boek'           => ['address' => 'boek@' . $host, 'role' => '', 'label' => 'Boek'],
            'declaraties'    => ['address' => 'declaraties@' . $host, 'role' => 'penningmeester', 'label' => 'Declaraties'],
        ];
        $fluent = get_option('fluentmail-settings', []);
        $senders = is_array($fluent) && is_array($fluent['mappings'] ?? null) ? array_map('strtolower', array_map('strval', array_keys($fluent['mappings']))) : [];
        if (in_array('admin@' . $host, $senders, true)) {
            $catalog['admin'] = ['address' => 'admin@' . $host, 'role' => self::ADMINISTRATORS, 'label' => 'Beheer'];
        }
        update_option(self::OPTION, $catalog);
    }
}
