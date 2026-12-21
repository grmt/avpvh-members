<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only search, filters, sorting and paging, like WordPress core list tables

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class AVPVH_Login_Attempts_List_Table extends WP_List_Table {

    private const ERROR_STYLE = 'color:#c00';
    private const ERROR_EMPHASIS_STYLE = self::ERROR_STYLE . ';font-weight:bold';
    private const VERIFIED_STYLE = 'color:#2271b1';

    public static function method_labels(): array {
        return [
            'proxy'          => __('Wachtwoord (Authelia)', 'avpvh-members'),
            'google'         => 'Google',
            'microsoft'      => 'Microsoft',
            'password_reset' => __('Wachtwoord instellen', 'avpvh-members'),
            'email'          => __('E-maillink', 'avpvh-members'),
            'authelia'       => __('Inlogpagina (Authelia)', 'avpvh-members'),
        ];
    }

    public static function result_labels(): array {
        return [
            'success'     => __('✓ Website-login gelukt', 'avpvh-members'),
            'oauth_pending' => __('✓ Aangemeld bij aanbieder, koppeling nog te bevestigen', 'avpvh-members'),
            'password_ok' => __('✓ Wachtwoord geaccepteerd', 'avpvh-members'),
            'second_factor_ok' => __('✓ 2FA geaccepteerd', 'avpvh-members'),
            'no_member'   => __('✗ Onbekend e-mailadres', 'avpvh-members'),
            'hibp_warned' => __('⚠ Gelekt wachtwoord gekozen', 'avpvh-members'),
            'link_sent'   => __('E-maillink verzonden', 'avpvh-members'),
            'wrong_password' => __('✗ Verkeerd wachtwoord', 'avpvh-members'),
            'wrong_2fa'   => __('✗ Verkeerde 2FA-code', 'avpvh-members'),
            'unknown_user' => __('✗ Onbekende gebruiker of e-mailadres', 'avpvh-members'),
            'banned'      => __('✗ Tijdelijk geblokkeerd (te vaak mis)', 'avpvh-members'),
            'no_account'  => __('✗ Geen website-account te koppelen', 'avpvh-members'),
            'identity_mismatch' => __('✗ WordPress- en LDAP-account komen niet overeen', 'avpvh-members'),
        ];
    }

    private const MONTH_LABELS = [
        '01' => 'jan', '02' => 'feb', '03' => 'mrt', '04' => 'apr',
        '05' => 'mei', '06' => 'jun', '07' => 'jul', '08' => 'aug',
        '09' => 'sep', '10' => 'okt', '11' => 'nov', '12' => 'dec',
    ];

    /** Lowercased e-mail => member id, for the e-mails on this page (empty without Ledenbeheer). */
    private array $members_by_email = [];

    /** Attempt id => [member id, display name], for this page (empty without Ledenbeheer). */
    private array $members_by_attempt = [];

    public function __construct() {
        parent::__construct(['singular' => 'loginpoging', 'plural' => 'loginpogingen', 'ajax' => false]);
    }

    public function get_columns(): array {
        return [
            'id' => 'ID',
            'attempted_at' => __('Tijdstip', 'avpvh-members'),
            'name' => __('Naam', 'avpvh-members'),
            'email' => __('E-mailadres', 'avpvh-members'),
            'username' => __('Gebruikersnaam / invoer', 'avpvh-members'),
            'method' => __('Methode', 'avpvh-members'),
            'stage' => __('Stap', 'avpvh-members'),
            'result' => __('Resultaat', 'avpvh-members'),
            'ip' => __('IP-adres', 'avpvh-members'),
        ];
    }

    public function get_sortable_columns(): array {
        return [
            'id' => ['id', false],
            'attempted_at' => ['attempted_at', true],
            'email' => ['email', false],
            'username' => ['username', false],
            'method' => ['method', false],
            'result' => ['result', false],
            'ip' => ['ip', false],
        ];
    }

    protected function get_default_primary_column_name(): string {
        return 'attempted_at';
    }

    public function no_items(): void {
        echo esc_html__('Geen loginpogingen gevonden.', 'avpvh-members');
    }

    public function prepare_items(): void {
        $columns = $this->get_columns();
        $hidden = get_hidden_columns(get_current_screen());
        $this->_column_headers = [$columns, $hidden, $this->get_sortable_columns(), $this->get_default_primary_column_name()];

        $per_page = $this->get_items_per_page('avpvh_login_attempts_per_page', 50);
        [$date_from, $date_to] = $this->get_date_filters();
        $query = AVPVH_DB::query_login_attempts([
            'search' => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_filter_values() unslashes and sanitize_key()s each value
            'method' => $this->sanitize_filter_values($_GET['method'] ?? []),
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_filter_values() unslashes and sanitize_key()s each value
            'result' => $this->sanitize_filter_values($_GET['result'] ?? []),
            'date_from' => $date_from,
            'date_to' => $date_to,
            'orderby' => sanitize_key(wp_unslash($_GET['orderby'] ?? 'attempted_at')),
            'order' => sanitize_key(wp_unslash($_GET['order'] ?? 'desc')),
            'per_page' => $per_page,
            'page' => $this->get_pagenum(),
        ]);
        $this->items = $query['items'];
        $this->members_by_email = AVPVH_Roles::can_manage_members()
            ? AVPVH_DB::get_member_ids_by_emails(array_column($this->items, 'email'))
            : [];
        $this->members_by_attempt = AVPVH_Roles::can_manage_members() ? $this->resolve_members() : [];
        $this->set_pagination_args([
            'total_items' => $query['total'],
            'per_page' => $per_page,
            'total_pages' => (int) ceil($query['total'] / $per_page),
        ]);
    }

    public function column_default($item, $column_name) {
        return match ($column_name) {
            'id' => esc_html((string) $item->id),
            'attempted_at' => esc_html(wp_date('d-m-Y H:i:s', strtotime($item->attempted_at))),
            'name' => $this->format_name((int) $item->id),
            'email' => ($item->result ?? '') === 'oauth_pending'
                ? esc_html((string) $item->email)
                : $this->format_email((string) $item->email),
            'username' => $this->format_login_input((string) ($item->username ?? '')),
            'method' => esc_html(self::method_labels()[$item->method] ?? $item->method),
            'stage' => esc_html(match (true) {
                $item->method === 'password_reset' => __('Accountbeheer', 'avpvh-members'),
                ($item->result ?? '') === 'oauth_pending' => __('Account koppelen', 'avpvh-members'),
                $item->method !== 'authelia' => __('Website', 'avpvh-members'),
                in_array($item->result, ['second_factor_ok', 'wrong_2fa'], true) => __('Tweestapsverificatie', 'avpvh-members'),
                default => __('Wachtwoord', 'avpvh-members'),
            }),
            'result' => $this->format_result($item->result, $item->method ?? ''),
            'ip' => '<code>' . esc_html($item->ip) . '</code>',
            default => '',
        };
    }

    protected function extra_tablenav($which): void {
        if ($which !== 'top') {
            return;
        }
        $filters = AVPVH_DB::get_login_attempt_filter_values();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_filter_values() unslashes and sanitize_key()s each value
        $selected_methods = $this->sanitize_filter_values($_GET['method'] ?? []);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_filter_values() unslashes and sanitize_key()s each value
        $selected_results = $this->sanitize_filter_values($_GET['result'] ?? []);
        $today = wp_date('Y-m-d');
        $latest_date_from = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        [$date_from, $date_to] = $this->get_date_filters();
        $minimum_date_to = $date_from
            ? (new DateTimeImmutable($date_from))->modify('+1 day')->format('Y-m-d')
            : '';
        ?>
        <div class="alignleft actions avpvh-login-filters" data-avpvh-auto-filter
             data-msg-invalid="<?php esc_attr_e('Gebruik een geldige datum als dd-mmm-yyyy.', 'avpvh-members'); ?>"
             data-msg-from-future="<?php esc_attr_e('Van moet vóór vandaag liggen.', 'avpvh-members'); ?>"
             data-msg-to-future="<?php esc_attr_e('Tot kan niet later zijn dan vandaag.', 'avpvh-members'); ?>"
             data-msg-to-before-from="<?php esc_attr_e('Tot moet later zijn dan van.', 'avpvh-members'); ?>">
            <details class="avpvh-checkbox-filter<?php echo $selected_methods ? ' is-active' : ''; ?>" data-filter-key="method">
                <summary class="button">
                    <?php echo esc_html($this->filter_summary(__('Methode', 'avpvh-members'), $selected_methods, self::method_labels())); ?>
                </summary>
                <div class="avpvh-checkbox-filter__panel">
                <?php foreach ($filters['methods'] as $method) : ?>
                    <label>
                        <input type="checkbox" name="method[]" value="<?php echo esc_attr($method); ?>" data-auto-submit <?php checked(in_array($method, $selected_methods, true)); ?>>
                        <?php echo esc_html(self::method_labels()[$method] ?? $method); ?>
                    </label>
                <?php endforeach; ?>
                </div>
            </details>
            <details class="avpvh-checkbox-filter<?php echo $selected_results ? ' is-active' : ''; ?>" data-filter-key="result">
                <summary class="button">
                    <?php echo esc_html($this->filter_summary(__('Resultaat', 'avpvh-members'), $selected_results, self::result_labels())); ?>
                </summary>
                <div class="avpvh-checkbox-filter__panel">
                <?php foreach ($filters['results'] as $result) : ?>
                    <label>
                        <input type="checkbox" name="result[]" value="<?php echo esc_attr($result); ?>" data-auto-submit <?php checked(in_array($result, $selected_results, true)); ?>>
                        <?php echo esc_html(self::result_labels()[$result] ?? $result); ?>
                    </label>
                <?php endforeach; ?>
                </div>
            </details>
            <label for="filter-date-from"><?php esc_html_e('Van', 'avpvh-members'); ?></label>
            <input type="text" name="date_from" id="filter-date-from" value="<?php echo esc_attr($this->format_date_input($date_from)); ?>" placeholder="dd-mmm-yyyy" autocomplete="off" data-maximum-date="<?php echo esc_attr($latest_date_from); ?>" data-auto-submit>
            <label for="filter-date-to"><?php esc_html_e('tot', 'avpvh-members'); ?></label>
            <input type="text" name="date_to" id="filter-date-to" value="<?php echo esc_attr($this->format_date_input($date_to)); ?>" placeholder="dd-mmm-yyyy" autocomplete="off" data-minimum-date="<?php echo esc_attr($minimum_date_to); ?>" data-maximum-date="<?php echo esc_attr($today); ?>" data-auto-submit>
        </div>
        <?php
    }

    /**
     * With Ledenbeheer: an e-mail that belongs to a member links to the
     * profile, any other one to "E-mailadres koppelen" to add it to one.
     */
    private function format_email(string $email): string {
        if (!AVPVH_Roles::can_manage_members() || !is_email($email)) {
            return esc_html($email);
        }
        $member_id = $this->members_by_email[AVPVH_DB::normalize_identity_email($email)] ?? 0;
        [$url, $title] = $member_id
            ? [add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id], admin_url('admin.php')), __('Naar het profiel', 'avpvh-members')]
            : [add_query_arg(['page' => 'avpvh-link-email', 'email' => rawurlencode($email)], admin_url('admin.php')), __('Niet gekoppeld: aan een lid koppelen', 'avpvh-members')];
        return '<a href="' . esc_url($url) . '" title="' . esc_attr($title) . '">' . esc_html($email) . '</a>'
            . ($member_id ? '' : ' <span class="dashicons dashicons-admin-links" aria-hidden="true" style="' . esc_attr(self::ERROR_STYLE . ';font-size:16px') . '"></span>');
    }

    /**
     * The member behind each attempt on this page: by the login name (the
     * LDAP uid) when there is one, else by the e-mail address.
     *
     * @return array<int, array{int, string}>
     */
    private function resolve_members(): array {
        $by_uid = [];
        $by_id = [];
        $resolved = [];
        foreach ($this->items as $item) {
            // At this step the provider has only suggested an address.
            if ($item->result === 'oauth_pending') {
                continue;
            }
            $uid = strtolower(trim((string) ($item->username ?? '')));
            $member = null;
            if ($uid !== '') {
                if (!array_key_exists($uid, $by_uid)) {
                    $by_uid[$uid] = AVPVH_DB::get_member_by_lldap_uid($uid);
                }
                $member = $by_uid[$uid];
            }
            $member_id = $member ? (int) $member->id
                : (int) ($this->members_by_email[AVPVH_DB::normalize_identity_email((string) $item->email)] ?? 0);
            if (!$member_id) {
                continue;
            }
            if (!array_key_exists($member_id, $by_id)) {
                $by_id[$member_id] = $member ?? AVPVH_DB::get_member($member_id);
            }
            if ($by_id[$member_id]) {
                $resolved[(int) $item->id] = [$member_id, avpvh_format_name($by_id[$member_id])];
            }
        }
        return $resolved;
    }

    private function format_name(int $attempt_id): string {
        if (!isset($this->members_by_attempt[$attempt_id])) {
            return '';
        }
        [$member_id, $name] = $this->members_by_attempt[$attempt_id];
        $url = add_query_arg(['page' => 'avpvh-member-detail', 'id' => $member_id], admin_url('admin.php'));
        return '<a href="' . esc_url($url) . '">' . esc_html($name) . '</a>';
    }

    private function format_login_input(string $username): string {
        if ($username === '') {
            return '';
        }
        $url = add_query_arg(['page' => 'avpvh-login-attempts', 's' => $username], admin_url('admin.php'));
        return '<a href="' . esc_url($url) . '" title="' . esc_attr__('Toon de inlogstappen voor deze gebruikersnaam of invoer', 'avpvh-members') . '">'
            . esc_html($username) . '</a>';
    }

    private function format_result(string $result, string $method): string {
        $styles = [
            'success' => 'color:green',
            'password_ok' => self::VERIFIED_STYLE,
            'oauth_pending' => self::VERIFIED_STYLE,
            'second_factor_ok' => self::VERIFIED_STYLE,
            'no_member' => self::ERROR_STYLE,
            'wrong_password' => self::ERROR_STYLE,
            'wrong_2fa' => self::ERROR_STYLE,
            'unknown_user' => self::ERROR_STYLE,
            'banned' => self::ERROR_EMPHASIS_STYLE,
            'no_account' => self::ERROR_EMPHASIS_STYLE,
            'identity_mismatch' => self::ERROR_EMPHASIS_STYLE,
            'hibp_warned' => 'color:#b8600a;font-weight:bold',
        ];
        $label = self::result_labels()[$result] ?? $result;
        if ($result === 'no_member' && in_array($method, ['google', 'microsoft'], true)) {
            // The provider returned an address, but the website found no member.
            return '<span style="' . self::VERIFIED_STYLE . '">'
                /* translators: %s: Google or Microsoft. */
                . esc_html(sprintf(__('✓ Aangemeld bij %s', 'avpvh-members'), self::method_labels()[$method]))
                . '</span><br><span style="' . self::ERROR_STYLE . '">'
                . esc_html__('✗ Geen website-login. Doorgegeven e-mailadres niet gekoppeld.', 'avpvh-members') . '</span>';
        }
        return '<span style="' . esc_attr($styles[$result] ?? '') . '">' . esc_html($label) . '</span>';
    }

    private function sanitize_date($value): string {
        $value = sanitize_text_field(wp_unslash((string) $value));
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return $value;
        }
        if (preg_match('/\A(\d{2})-(\d{2})-(\d{4})\z/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
            return $parts[3] . '-' . $parts[2] . '-' . $parts[1];
        }
        if (preg_match('/\A(\d{2})-([a-z]{3})-(\d{4})\z/Di', $value, $parts)) {
            $month = array_search(strtolower($parts[2]), self::MONTH_LABELS, true);
            if ($month && checkdate((int) $month, (int) $parts[1], (int) $parts[3])) {
                return $parts[3] . '-' . $month . '-' . $parts[1];
            }
        }
        return '';
    }

    private function format_date_input(string $value): string {
        if (!$value) {
            return '';
        }
        $month = self::MONTH_LABELS[substr($value, 5, 2)] ?? '';
        return substr($value, 8, 2) . '-' . $month . '-' . substr($value, 0, 4);
    }

    private function get_date_filters(): array {
        $today = wp_date('Y-m-d');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_date() unslashes, sanitizes and validates the date
        $date_from = $this->sanitize_date($_GET['date_from'] ?? '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_date() unslashes, sanitizes and validates the date
        $date_to = $this->sanitize_date($_GET['date_to'] ?? '');

        if (!$date_to || $date_to > $today || ($date_from && $date_to <= $date_from)) {
            $date_to = $today;
        }
        if ($date_from && $date_from >= $date_to) {
            $date_from = '';
        }

        return [$date_from, $date_to];
    }

    private function sanitize_filter_values($values): array {
        $sanitized = [];
        foreach ((array) wp_unslash($values) as $value) {
            if (is_scalar($value)) {
                $sanitized[] = sanitize_key((string) $value);
            }
        }
        return array_values(array_filter(array_unique($sanitized), 'strlen'));
    }

    private function filter_summary(string $label, array $selected, array $labels): string {
        if (!$selected) {
            /* translators: %s: filter name, e.g. "Methode" */
            return sprintf(__('%s: alle', 'avpvh-members'), $label);
        }
        if (count($selected) === 1) {
            return $label . ': ' . ($labels[$selected[0]] ?? $selected[0]);
        }
        /* translators: 1: filter name, 2: number of selected values */
        return sprintf(__('%1$s: %2$d gekozen', 'avpvh-members'), $label, count($selected));
    }
}
