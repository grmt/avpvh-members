<?php
/**
 * "Leden" in wp-admin of a tenant site: the people in the member group,
 * read from the directory, and their extra login addresses
 * (AVPVH_Tenant_Login_Addresses), which an administrator adds or removes.
 *
 * Only for manage_options, which AVPVH_Tenant_SSO gives a directory
 * account only in an Authelia session with two-factor authentication;
 * administrators of an ancestor tenant are administrators here as well.
 * An added address counts once its owner clicks the link mailed to it and
 * confirms (GET only shows the button, so mail scanners use up nothing);
 * the member hears of every change at the directory address.
 *
 * On for every tenant site with a directory; 'member_admin' => false in
 * the tenant file turns it off.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

class AVPVH_Tenant_Member_Admin {

    const PAGE          = 'avpvh-tenant-leden';
    const CAPABILITY    = 'manage_options';
    const ADD_ACTION    = 'avpvh_tenant_add_address';
    const REMOVE_ACTION = 'avpvh_tenant_remove_address';
    const REST_NAMESPACE = 'avpvh/v1';
    const CONFIRM_ROUTE  = '/tenant-login-address/confirm';

    private AVPVH_Tenant_Config $config;
    private ?AVPVH_Tenant_Directory $directory;

    public function __construct(AVPVH_Tenant_Config $config, ?AVPVH_Tenant_Directory $directory = null) {
        $this->config    = $config;
        $this->directory = $directory ?? AVPVH_Tenant_Directory::for_config($config);
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_post_' . self::ADD_ACTION, [$this, 'handle_add']);
        add_action('admin_post_' . self::REMOVE_ACTION, [$this, 'handle_remove']);
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_menu(): void {
        add_menu_page(
            __('Leden', 'avpvh-members'),
            __('Leden', 'avpvh-members'),
            self::CAPABILITY,
            self::PAGE,
            [$this, 'render_page'],
            'dashicons-groups',
            70
        );
    }

    public function register_routes(): void {
        register_rest_route(self::REST_NAMESPACE, self::CONFIRM_ROUTE, [
            'methods'             => ['GET', 'POST'],
            'callback'            => [$this, 'handle_confirm'],
            'permission_callback' => '__return_true',
        ]);
    }

    // -------------------------------------------------------------------
    // The screen
    // -------------------------------------------------------------------

    public function render_page(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Je hebt geen toegang tot deze pagina.', 'avpvh-members'), '', ['response' => 403]);
        }
        $result = $this->members();
        $extra  = [];
        foreach (AVPVH_Tenant_Login_Addresses::all() as $email => $entry) {
            $extra[$entry['uid']][] = $email;
        }

        echo '<div class="wrap"><h1>' . esc_html__('Leden', 'avpvh-members') . '</h1>';
        $this->render_notice();
        echo '<p>' . esc_html(sprintf(
            /* translators: %s: name of the member group */
            __('De mensen in de groep %s. Met een extra inlogadres kan een lid ook met Google of Microsoft inloggen als dat adres niet in zijn account staat. Het adres telt pas als het lid de bevestigingslink in de mail aan dat adres heeft gebruikt.', 'avpvh-members'),
            $this->config->member_group()
        )) . '</p>';

        if ($result['status'] !== AVPVH_Tenant_Directory::OK) {
            echo '<div class="notice notice-error inline"><p>'
                . esc_html__('De ledengroep kon niet uit de directory worden gelezen. Probeer het later opnieuw.', 'avpvh-members')
                . '</p></div></div>';
            return;
        }

        echo '<table class="widefat striped"><thead><tr>'
            . '<th>' . esc_html__('Naam', 'avpvh-members') . '</th>'
            . '<th>' . esc_html__('Gebruikersnaam', 'avpvh-members') . '</th>'
            . '<th>' . esc_html__('E-mailadres', 'avpvh-members') . '</th>'
            . '<th>' . esc_html__('Vastgelegd bij', 'avpvh-members') . '</th>'
            . '<th>' . esc_html__('Extra inlogadressen', 'avpvh-members') . '</th>'
            . '</tr></thead><tbody>';
        $listed = [];
        foreach ($result['members'] as $member) {
            $listed[$member['uid']] = true;
            echo '<tr><td>' . esc_html($member['name']) . '</td>'
                . '<td><code>' . esc_html($member['uid']) . '</code></td>'
                . '<td>' . esc_html($member['email'] !== '' ? $member['email'] : '—') . '</td>'
                . '<td>' . esc_html(AVPVH_Tenant_Directory::home_of($member['dn'])) . '</td>'
                . '<td>';
            foreach ($extra[$member['uid']] ?? [] as $email) {
                $this->render_remove_form($email);
            }
            $this->render_add_form($member['uid']);
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        // Addresses of people who left the group: they no longer give
        // access, but can be cleaned up here.
        $orphans = array_diff_key($extra, $listed);
        if ($orphans) {
            echo '<h2>' . esc_html__('Adressen van mensen die geen lid meer zijn', 'avpvh-members') . '</h2><ul>';
            foreach ($orphans as $uid => $emails) {
                foreach ($emails as $email) {
                    echo '<li><code>' . esc_html((string) $uid) . '</code> ';
                    $this->render_remove_form($email);
                    echo '</li>';
                }
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    private function render_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message
        $notice = sanitize_key(wp_unslash($_GET['avpvh_notice'] ?? ''));
        $messages = [
            'sent'        => ['success', __('Er is een bevestigingslink naar het nieuwe adres gestuurd. Het adres telt zodra het lid die heeft gebruikt (binnen 7 dagen).', 'avpvh-members')],
            'removed'     => ['success', __('Het inlogadres is verwijderd.', 'avpvh-members')],
            'invalid'     => ['error', __('Dat is geen geldig e-mailadres.', 'avpvh-members')],
            'in_use'      => ['error', __('Dat e-mailadres is al in gebruik, bij dit of een ander account.', 'avpvh-members')],
            'not_member'  => ['error', __('Deze persoon staat niet (meer) in de ledengroep.', 'avpvh-members')],
            'unavailable' => ['error', __('De directory is niet bereikbaar. Probeer het later opnieuw.', 'avpvh-members')],
            'mail_failed' => ['error', __('De bevestigingsmail kon niet worden verstuurd. Probeer het later opnieuw.', 'avpvh-members')],
            'not_found'   => ['error', __('Dat inlogadres bestaat niet (meer).', 'avpvh-members')],
        ];
        if (isset($messages[$notice])) {
            echo '<div class="notice notice-' . esc_attr($messages[$notice][0]) . ' is-dismissible"><p>' . esc_html($messages[$notice][1]) . '</p></div>';
        }
    }

    private function render_add_form(string $uid): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ADD_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ADD_ACTION) . '">'
            . '<input type="hidden" name="uid" value="' . esc_attr($uid) . '">'
            . '<input type="email" name="email" required class="regular-text" aria-label="' . esc_attr__('Nieuw inlogadres', 'avpvh-members') . '" placeholder="' . esc_attr__('naam@gmail.com', 'avpvh-members') . '"> '
            . '<button type="submit" class="button">' . esc_html__('Adres toevoegen', 'avpvh-members') . '</button>'
            . '</form>';
    }

    private function render_remove_form(string $email): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:4px">';
        wp_nonce_field(self::REMOVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::REMOVE_ACTION) . '">'
            . '<input type="hidden" name="email" value="' . esc_attr($email) . '">'
            . esc_html($email) . ' '
            . '<button type="submit" class="button-link button-link-delete">' . esc_html__('Verwijderen', 'avpvh-members') . '</button>'
            . '</form>';
    }

    // -------------------------------------------------------------------
    // Adding and removing
    // -------------------------------------------------------------------

    public function handle_add(): void {
        $this->guard(self::ADD_ACTION);
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard()
        $uid   = strtolower(sanitize_text_field(wp_unslash((string) ($_POST['uid'] ?? ''))));
        $email = AVPVH_Tenant_Login_Addresses::normalize(sanitize_email(wp_unslash((string) ($_POST['email'] ?? ''))));
        // phpcs:enable
        if ($email === '' || !is_email($email)) {
            $this->back('invalid');
        }
        $member = $this->member($uid);
        if (!is_array($member)) {
            $this->back($member);
        }
        $free = $this->address_free($email);
        if ($free !== true) {
            $this->back($free);
        }
        $token = AVPVH_Tenant_Login_Addresses::request(['uid' => $uid, 'email' => $email, 'added_by' => $this->actor()]);
        $site  = $this->site_name();
        $sent  = wp_mail(
            $email,
            /* translators: %s: site name */
            sprintf(__('%s — bevestig je inlogadres', 'avpvh-members'), $site),
            sprintf(
                /* translators: 1: site name, 2: member's name, 3: confirmation link */
                __("De beheerder van %1\$s wil dit e-mailadres toevoegen als inlogadres voor %2\$s. Daarna kun je met Google of Microsoft inloggen met dit adres.\n\nBevestig dat dit adres van jou is:\n%3\$s\n\nDe link is 7 dagen geldig. Heb je hier niet om gevraagd? Dan kun je deze mail negeren.", 'avpvh-members'),
                $site,
                $member['name'],
                add_query_arg('token', $token, rest_url(self::REST_NAMESPACE . self::CONFIRM_ROUTE))
            )
        );
        if (!$sent) {
            AVPVH_Tenant_Login_Addresses::consume($token);
            $this->back('mail_failed');
        }
        $this->log('add-requested', $uid);
        $this->back('sent');
    }

    public function handle_remove(): void {
        $this->guard(self::REMOVE_ACTION);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard()
        $email = AVPVH_Tenant_Login_Addresses::normalize(sanitize_email(wp_unslash((string) ($_POST['email'] ?? ''))));
        $entry = AVPVH_Tenant_Login_Addresses::remove($email);
        if ($entry === null) {
            $this->back('not_found');
        }
        $this->notify_member($entry['uid'], sprintf(
            /* translators: 1: e-mail address, 2: site name */
            __("Het extra inlogadres %1\$s is verwijderd van je account bij %2\$s. Je kunt daarmee niet meer inloggen.\n\nWas dit niet de bedoeling? Neem dan contact op met de beheerder.", 'avpvh-members'),
            $email,
            $this->site_name()
        ));
        $this->log('removed', $entry['uid']);
        $this->back('removed');
    }

    // -------------------------------------------------------------------
    // The confirmation link
    // -------------------------------------------------------------------

    public function handle_confirm(\WP_REST_Request $request): void {
        $token   = sanitize_text_field((string) $request->get_param('token'));
        $payload = AVPVH_Tenant_Login_Addresses::pending($token);
        if ($payload === null) {
            wp_die(esc_html__('Deze link is ongeldig, al gebruikt of verlopen. Vraag de beheerder om het adres opnieuw toe te voegen.', 'avpvh-members'), esc_html__('Inlogadres bevestigen', 'avpvh-members'), ['response' => 400]);
        }
        if (strtoupper((string) $request->get_method()) !== 'POST') {
            nocache_headers();
            header('Referrer-Policy: no-referrer');
            wp_die(
                '<p>' . sprintf(
                    /* translators: 1: e-mail address, 2: site name */
                    esc_html__('Wil je %1$s gebruiken om in te loggen bij %2$s?', 'avpvh-members'),
                    '<strong>' . esc_html((string) $payload['email']) . '</strong>',
                    esc_html($this->site_name())
                ) . '</p>'
                . '<form method="post" action="' . esc_url(rest_url(self::REST_NAMESPACE . self::CONFIRM_ROUTE)) . '">'
                . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
                . '<p><button type="submit" class="button button-primary">' . esc_html__('Ja, adres bevestigen', 'avpvh-members') . '</button></p>'
                . '</form>',
                esc_html__('Inlogadres bevestigen', 'avpvh-members'),
                ['response' => 200]
            );
        }
        if (!AVPVH_Tenant_Login_Addresses::consume($token)) {
            wp_die(esc_html__('Deze link is al gebruikt of verlopen.', 'avpvh-members'), esc_html__('Inlogadres bevestigen', 'avpvh-members'), ['response' => 400]);
        }
        $uid   = (string) $payload['uid'];
        $email = (string) $payload['email'];
        // Again at click time: the address may have been taken meanwhile,
        // or the person removed from the group.
        $saved = is_array($this->member($uid))
            && $this->address_free($email) === true
            && AVPVH_Tenant_Login_Addresses::add($uid, $email, (string) ($payload['added_by'] ?? ''));
        if (!$saved) {
            $this->log('confirm-refused', $uid);
            wp_die(esc_html__('Dit adres kon niet worden toegevoegd: het is inmiddels in gebruik, of je account heeft geen toegang meer. Neem contact op met de beheerder.', 'avpvh-members'), esc_html__('Inlogadres bevestigen', 'avpvh-members'), ['response' => 409]);
        }
        $this->notify_member($uid, sprintf(
            /* translators: 1: e-mail address, 2: site name */
            __("Het e-mailadres %1\$s is toegevoegd als inlogadres van je account bij %2\$s. Je kunt nu ook met Google of Microsoft inloggen met dat adres.\n\nWas jij dit niet? Neem dan contact op met de beheerder.", 'avpvh-members'),
            $email,
            $this->site_name()
        ));
        $this->log('confirmed', $uid);
        wp_die(
            '<p>' . esc_html__('Het adres is bevestigd. Je kunt nu inloggen met Google of Microsoft.', 'avpvh-members') . '</p>'
            . '<p><a class="button button-primary" href="' . esc_url(home_url(AVPVH_Tenant_SSO::CHOOSER_PATH)) . '">' . esc_html__('Naar inloggen', 'avpvh-members') . '</a></p>',
            esc_html__('Inlogadres bevestigen', 'avpvh-members'),
            ['response' => 200]
        );
    }

    // -------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------

    /** @return array{status: string, members?: list<array{uid: string, dn: string, email: string, name: string}>} */
    private function members(): array {
        return $this->directory
            ? $this->directory->group_members($this->config->member_group())
            : ['status' => AVPVH_Tenant_Directory::ERROR];
    }

    /** @return array{uid: string, dn: string, email: string, name: string}|string the member, or a notice */
    private function member(string $uid): array|string {
        $result = $this->members();
        if ($result['status'] === AVPVH_Tenant_Directory::ERROR) {
            return 'unavailable';
        }
        foreach ($result['members'] ?? [] as $member) {
            if ($uid !== '' && $member['uid'] === $uid) {
                return $member;
            }
        }
        return 'not_member';
    }

    /** True, or the notice why not: in the directory or already an extra address. */
    private function address_free(string $email): bool|string {
        if (AVPVH_Tenant_Login_Addresses::uid_for($email) !== null) {
            return 'in_use';
        }
        $status = $this->directory ? $this->directory->find_by_email($email)['status'] : AVPVH_Tenant_Directory::ERROR;
        if ($status === AVPVH_Tenant_Directory::ERROR) {
            return 'unavailable';
        }
        return $status === AVPVH_Tenant_Directory::NONE ? true : 'in_use';
    }

    /** Tells the member at the directory address, when the account has one. */
    private function notify_member(string $uid, string $message): void {
        $identity = $this->directory ? $this->directory->find_by_uid($uid) : ['status' => AVPVH_Tenant_Directory::ERROR];
        $to = (string) ($identity['email'] ?? '');
        if ($identity['status'] === AVPVH_Tenant_Directory::OK && $to !== '') {
            /* translators: %s: site name */
            wp_mail($to, sprintf(__('%s — inloggegevens gewijzigd', 'avpvh-members'), $this->site_name()), $message);
        }
    }

    private function guard(string $action): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Je hebt geen toegang tot deze pagina.', 'avpvh-members'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private function back(string $notice): never {
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'avpvh_notice' => $notice], admin_url('admin.php')));
        exit;
    }

    /** Who acts: the directory uid of the administrator, else the WordPress login. */
    private function actor(): string {
        $user    = wp_get_current_user();
        $subject = (string) get_user_meta($user->ID, AVPVH_Tenant_SSO::SUBJECT_META, true);
        $prefix  = $this->config->tenant_id() . '/';
        return str_starts_with($subject, $prefix) ? substr($subject, strlen($prefix)) : (string) $user->user_login;
    }

    private function site_name(): string {
        return wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
    }

    private function log(string $step, string $uid): void {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- admin decisions, without e-mail addresses
        error_log(sprintf(
            '[avpvh-tenant] tenant=%s step=member-admin decision=%s subject=%s by=%s',
            $this->config->tenant_id(),
            sanitize_key($step),
            AVPVH_Tenant_Identity::log_subject($uid),
            $step === 'confirmed' || $step === 'confirm-refused' ? '-' : AVPVH_Tenant_Identity::log_subject($this->actor())
        ));
    }
}
