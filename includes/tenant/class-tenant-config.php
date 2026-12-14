<?php
/**
 * Server-side configuration of a Rechtspreker tenant site.
 *
 * A site is a tenant when wp-content/avpvh-tenant.php returns an array,
 * or wp-config.php defines AVPVH_TENANT_CONFIG as one (the constant wins).
 * Without either the plugin runs as the AVP-PvH member system, unchanged.
 * Prefer the file: it lives in wp-content, which the WordPress and WP-CLI
 * containers share, so wp-cli can never start the site in AVP mode and
 * create pvh_avm_* tables there. The values never come from request
 * headers or the host name; see PLAN-rsp-tenant-admin-sso.md.
 *
 *   <?php // wp-content/avpvh-tenant.php
 *   return [
 *       'tenant_id'               => 'rsp_vve_vp4042',
 *       'ancestors'               => ['rsp', 'rsp_vve'],
 *       'canonical_host'          => 'vp40-42.vve.rechtspreker.nl',
 *       'authelia_url'            => 'https://auth.rechtspreker.nl',
 *       'authelia_authz_url'      => 'http://authelia:9091/api/authz/auth-request',
 *       'authelia_session_cookie' => 'rechtspreker_session',
 *       'member_group'            => 'vp4042-leden',
 *       'admin_group'             => 'rsp-vve-vp4042-admins',
 *       'ancestor_admin_groups'   => ['rsp-admins', 'rsp-vve-admins'],
 *       // Pages (by slug) readable only for content_groups, with all
 *       // their descendants. A slug can also name its own groups; a page
 *       // below several listed pages needs a group of each.
 *       'members_only_pages'      => ['leden', 'brief-aan-x' => ['vp4042-bestuur']],
 *       // true: the whole site (pages, feeds, REST, AJAX, sitemaps) only
 *       // for content_groups and the admin groups; see AVPVH_Tenant_Site.
 *       'members_only_site'       => false,
 *       // Where "Inloggen"/"Uitloggen" goes: classic menu locations and/or
 *       // wp_navigation post IDs of a block theme's Navigation blocks
 *       // ('all' for every Navigation block, also one without a ref).
 *       'menu_locations'          => ['primary'],
 *       'navigation_refs'         => [123],
 *       // ('header' for the Navigation block in the header template part)
 *       // Language of the plugin's own texts when it differs from the
 *       // site's (e.g. a Dutch site whose admin language is English).
 *       'plugin_locale'           => 'nl_NL',
 *       // true keeps wp-login.php open for password login with local
 *       // (emergency) accounts, without Authelia's two-factor step.
 *       'local_login'             => false,
 *       // Files shared by e-mail address; see AVPVH_Tenant_Shares.
 *       'shares'                  => [],
 *       // The "Leden" screen in wp-admin: members of member_group and
 *       // their extra login addresses; see AVPVH_Tenant_Member_Admin.
 *       // On by itself when 'directory' is set; false turns it off,
 *       // true without a directory is an error.
 *       'member_admin'            => null,
 *       // Optional, read-only: finds the account behind a verified e-mail
 *       // address (Google/Microsoft login); see AVPVH_Tenant_Directory.
 *       'directory'               => [
 *           'url'                => 'ldap://openldap:1389',
 *           'bind_dn'            => 'cn=tenant-reader,dc=nl',
 *           'bind_password_file' => '/run/secrets/tenant_reader_password',
 *           'base_dn'            => 'dc=nl',
 *       ],
 *   ];
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_Tenant_Config {

    const GROUP_PATTERN  = '/^[a-z0-9][a-z0-9._-]{0,63}$/';
    const TENANT_PATTERN = '/^[a-z0-9]+(?:_[a-z0-9]+)*$/';

    /** @var array<string, mixed> */
    private array $values;

    /** @var string[] */
    private array $errors;

    private function __construct(array $values, array $errors) {
        $this->values = $values;
        $this->errors = $errors;
    }

    /** The tenant configuration of this site, or null for the AVP-PvH site. */
    public static function current(): ?self {
        static $config = false;
        if ($config === false) {
            $raw = defined('AVPVH_TENANT_CONFIG') ? AVPVH_TENANT_CONFIG : self::read_file();
            $config = $raw === null
                ? null
                // A file or constant that is not an array is a broken tenant
                // config, not an AVP-PvH site: fail closed.
                : self::from_array(is_array($raw) ? $raw : [], (string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        }
        return $config;
    }

    private static function read_file(): mixed {
        $file = WP_CONTENT_DIR . '/avpvh-tenant.php';
        if (!is_file($file)) {
            return null;
        }
        // Executed over HTTP the file only returns its array: no output.
        // current() reads it once per request.
        return include_once $file;
    }

    /**
     * Normalises and validates raw configuration. $site_host is the host of
     * home_url(); the configured canonical host must match it.
     */
    public static function from_array(array $raw, string $site_host): self {
        $defaults = [
            'tenant_id'               => '',
            'ancestors'               => [],
            'canonical_host'          => '',
            'authelia_url'            => '',
            'authelia_authz_url'      => '',
            'authelia_session_cookie' => '',
            'identity_probe_path'     => '/avpvh-sso/',
            'member_group'            => '',
            'admin_group'             => '',
            'ancestor_admin_groups'   => [],
            'content_groups'          => null,
            'members_only_pages'      => [],
            'members_only_site'       => false,
            'menu_locations'          => [],
            'navigation_refs'         => [],
            'plugin_locale'           => '',
            'shares'                  => [],
            'directory'               => null,
            'oauth'                   => [],
            'local_login'             => false,
            'member_admin'            => null,
            'recheck_seconds'         => 300,
        ];
        $values = array_merge($defaults, array_intersect_key($raw, $defaults));
        $values['ancestors']             = array_values(array_map('strval', (array) $values['ancestors']));
        $values['ancestor_admin_groups'] = array_values(array_map('strval', (array) $values['ancestor_admin_groups']));
        $values['page_groups']           = self::normalise_page_groups((array) $values['members_only_pages']);
        $values['members_only_pages']    = array_map('strval', array_keys($values['page_groups']));
        $values['menu_locations']        = array_values(array_map('strval', (array) $values['menu_locations']));
        $values['navigation_refs']       = in_array($values['navigation_refs'], ['all', 'header'], true)
            ? $values['navigation_refs']
            : array_values(array_map('intval', (array) $values['navigation_refs']));
        $values['plugin_locale']         = (string) $values['plugin_locale'];
        $values['content_groups']        = $values['content_groups'] === null
            ? [$values['member_group']]
            : array_values(array_map('strval', (array) $values['content_groups']));
        foreach ($values['page_groups'] as $slug => $page_groups) {
            $values['page_groups'][$slug] = $page_groups ?? $values['content_groups'];
        }
        $values['canonical_host']        = strtolower((string) $values['canonical_host']);
        $values['local_login']           = (bool) $values['local_login'];
        $values['members_only_site']     = (bool) $values['members_only_site'];
        $member_admin_asked              = $values['member_admin'] === null ? null : (bool) $values['member_admin'];
        $values['member_admin']          = $member_admin_asked ?? $values['directory'] !== null;
        $values['recheck_seconds']       = max(60, (int) $values['recheck_seconds']);

        $errors = [];
        $tenant_id = (string) $values['tenant_id'];
        if (!preg_match(self::TENANT_PATTERN, $tenant_id)) {
            $errors[] = 'tenant_id';
        }
        // The ancestor path is explicit: each tenant ID extends its parent's.
        $parent = '';
        foreach ($values['ancestors'] as $ancestor) {
            if (!preg_match(self::TENANT_PATTERN, $ancestor) || ($parent !== '' && !str_starts_with($ancestor, $parent . '_'))) {
                $errors[] = 'ancestors';
                break;
            }
            $parent = $ancestor;
        }
        if ($parent !== '' && !str_starts_with($tenant_id, $parent . '_')) {
            $errors[] = 'ancestors';
        }
        if ($values['canonical_host'] === '' || $values['canonical_host'] !== strtolower($site_host)) {
            $errors[] = 'canonical_host';
        }
        foreach (['authelia_url', 'authelia_authz_url'] as $key) {
            $scheme = wp_parse_url((string) $values[$key], PHP_URL_SCHEME);
            if (!in_array($scheme, ['http', 'https'], true) || !wp_parse_url((string) $values[$key], PHP_URL_HOST)) {
                $errors[] = $key;
            }
        }
        if (wp_parse_url((string) $values['authelia_url'], PHP_URL_SCHEME) !== 'https') {
            $errors[] = 'authelia_url';
        }
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string) $values['authelia_session_cookie'])) {
            $errors[] = 'authelia_session_cookie';
        }
        if (!preg_match('#^/[A-Za-z0-9/_-]*$#', (string) $values['identity_probe_path'])) {
            $errors[] = 'identity_probe_path';
        }
        $groups = array_merge(
            [$values['member_group'], $values['admin_group']],
            $values['ancestor_admin_groups'],
            $values['content_groups'],
            ...array_values($values['page_groups'])
        );
        foreach ($groups as $group) {
            if (!preg_match(self::GROUP_PATTERN, (string) $group)) {
                $errors[] = 'groups';
                break;
            }
        }
        // A page that names no group at all would be readable for nobody.
        if (in_array([], $values['page_groups'], true)) {
            $errors[] = 'members_only_pages';
        }
        // Member and admin groups stay separate (an admin is not a member by
        // virtue of being an admin, and the other way round).
        if (in_array($values['member_group'], self::admin_groups_of($values), true)) {
            $errors[] = 'groups';
        }
        if (count($values['ancestor_admin_groups']) !== count($values['ancestors'])) {
            $errors[] = 'ancestor_admin_groups';
        }
        if ($values['plugin_locale'] !== '' && !preg_match('/^[a-z]{2,3}_[A-Z]{2}$/', $values['plugin_locale'])) {
            $errors[] = 'plugin_locale';
        }
        $values['shares'] = self::normalise_shares($values['shares'], $errors);
        $values['directory'] = self::normalise_directory($values['directory'], $errors);
        $values['oauth'] = self::normalise_oauth($values['oauth'], $errors);
        // A verified address only means something with a directory to
        // find the account in.
        if ($values['oauth'] && $values['directory'] === null) {
            $errors[] = 'oauth';
        }
        // The member screen reads the member group from the directory.
        if ($values['member_admin'] && $values['directory'] === null) {
            $errors[] = 'member_admin';
        }

        return new self($values, array_values(array_unique($errors)));
    }

    /**
     * Shares: ID => title, a plain file name in uploads/private/delen/ and
     * the allowed addresses (lowercased).
     */
    private static function normalise_shares(mixed $shares, array &$errors): array {
        $result = [];
        foreach ((array) $shares as $id => $share) {
            $file   = (string) ($share['file'] ?? '');
            $emails = array_map(static fn($email): string => strtolower(trim((string) $email)), (array) ($share['emails'] ?? []));
            $valid  = preg_match('/^[a-z0-9_-]+$/', (string) $id)
                && $file !== '' && $file === basename($file) && !str_starts_with($file, '.')
                && trim((string) ($share['title'] ?? '')) !== ''
                && $emails === array_filter($emails, static fn(string $email): bool => (bool) filter_var($email, FILTER_VALIDATE_EMAIL));
            if (!$valid) {
                $errors[] = 'shares';
                continue;
            }
            $result[(string) $id] = ['title' => (string) $share['title'], 'file' => $file, 'emails' => array_values($emails)];
        }
        return $result;
    }

    /**
     * Read-only directory access for looking up an account by e-mail
     * address (Google/Microsoft login): optional, null without it.
     */
    private static function normalise_directory(mixed $directory, array &$errors): ?array {
        if ($directory === null) {
            return null;
        }
        $directory = (array) $directory;
        $result = [
            'url'                => (string) ($directory['url'] ?? ''),
            'bind_dn'            => (string) ($directory['bind_dn'] ?? ''),
            'bind_password_file' => (string) ($directory['bind_password_file'] ?? ''),
            'base_dn'            => (string) ($directory['base_dn'] ?? ''),
            'timeout'            => max(1, min(30, (int) ($directory['timeout'] ?? 5))),
        ];
        $dn = '/^[A-Za-z][A-Za-z0-9-]*=[^,=]+(,[A-Za-z][A-Za-z0-9-]*=[^,=]+)*$/';
        $valid = in_array(wp_parse_url($result['url'], PHP_URL_SCHEME), ['ldap', 'ldaps'], true)
            && wp_parse_url($result['url'], PHP_URL_HOST)
            && preg_match($dn, $result['bind_dn'])
            && preg_match($dn, $result['base_dn'])
            && str_starts_with($result['bind_password_file'], '/')
            && !str_contains($result['bind_password_file'], '..');
        if (!$valid) {
            $errors[] = 'directory';
        }
        return $result;
    }

    /**
     * OAuth clients per provider (google, microsoft): client ID and the
     * secret, from a file or inline (exactly one of the two).
     */
    private static function normalise_oauth(mixed $oauth, array &$errors): array {
        $result = [];
        foreach ((array) $oauth as $provider => $client) {
            $client = (array) $client;
            $id     = (string) ($client['client_id'] ?? '');
            $file   = (string) ($client['client_secret_file'] ?? '');
            $secret = (string) ($client['client_secret'] ?? '');
            $valid  = in_array($provider, ['google', 'microsoft'], true)
                && preg_match('/^[A-Za-z0-9._-]{1,200}$/', $id)
                && ($file === '') !== ($secret === '')
                && ($file === '' || (str_starts_with($file, '/') && !str_contains($file, '..')));
            if (!$valid) {
                $errors[] = 'oauth';
                continue;
            }
            $result[(string) $provider] = ['client_id' => $id, 'client_secret_file' => $file, 'client_secret' => $secret];
        }
        return $result;
    }

    private static function admin_groups_of(array $values): array {
        return array_values(array_unique(array_merge($values['ancestor_admin_groups'], [$values['admin_group']])));
    }

    public function is_valid(): bool {
        return $this->errors === [];
    }

    /** @return string[] names of the settings that failed validation */
    public function errors(): array {
        return $this->errors;
    }

    public function get(string $key): mixed {
        return $this->values[$key] ?? null;
    }

    public function tenant_id(): string {
        return (string) $this->values['tenant_id'];
    }

    /** Groups whose members administer this site: own plus ancestors'. */
    public function admin_groups(): array {
        return self::admin_groups_of($this->values);
    }

    /** Groups that may read the members-only pages. */
    public function content_groups(): array {
        return $this->values['content_groups'];
    }

    /** @return array<string, string[]> per members-only page slug, the groups that may read it */
    public function page_groups(): array {
        return $this->values['page_groups'];
    }

    /**
     * 'slug' or 'slug' => [groups]; null groups means content_groups,
     * filled in once those are known. Slugs are lowercase page names.
     *
     * @return array<string, string[]|null>
     */
    private static function normalise_page_groups(array $raw): array {
        $out = [];
        foreach ($raw as $key => $value) {
            // PHP turns a numeric slug key into an int, so a list entry is
            // told apart by its value: a slug, not a group list.
            [$slug, $groups] = is_int($key) && !is_array($value)
                ? [(string) $value, null]
                : [(string) $key, array_values(array_map('strval', (array) $value))];
            $slug = strtolower(trim($slug));
            if ($slug !== '') {
                $out[$slug] = $groups;
            }
        }
        return $out;
    }

    public function member_group(): string {
        return (string) $this->values['member_group'];
    }

    /** @return array{url: string, bind_dn: string, bind_password_file: string, base_dn: string, timeout: int}|null */
    public function directory(): ?array {
        return $this->values['directory'];
    }

    /** @return array<string, array{client_id: string, client_secret_file: string, client_secret: string}> */
    public function oauth_clients(): array {
        return $this->values['oauth'];
    }

    public function identity_probe_url(): string {
        return 'https://' . $this->values['canonical_host'] . $this->values['identity_probe_path'];
    }
}
