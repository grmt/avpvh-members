<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * The e-mail of a mailing (AVPVH_Mailings) as every recipient gets it, and
 * sending one copy.
 */
class AVPVH_Mailing_Mail {

    /** What recipients see as sender, unless a list sets its own. */
    const DEFAULT_FROM_NAME = 'AV Philips van Horne';
    /** Where replies go, unless a list sets its own. */
    const DEFAULT_REPLY_TO = 'info@avphilipsvanhorne.nl';
    /** Reply address of a list that wants no replies. No mailbox: a reply bounces, and the mail says replies are not read. */
    const NOREPLY_ADDRESS = 'no-reply@avphilipsvanhorne.nl';
    /** Option: sending addresses only administrators (manage_options) may choose. Empty by default. */
    const ADMIN_ONLY_OPTION = 'avpvh_mailing_admin_only_senders';

    /**
     * Public HTTPS URL of the site icon (the troffel favicon on AV-PvH),
     * or '' when none is configured.
     */
    public static function logo_url(): string {
        if (!function_exists('get_site_icon_url')) {
            return '';
        }
        $url = (string) get_site_icon_url(64);
        if ($url === '') {
            return '';
        }
        return function_exists('set_url_scheme')
            ? set_url_scheme($url, 'https')
            : (string) preg_replace('#^http://#i', 'https://', $url);
    }

    /**
     * Turns a saved mailing body into HTML suitable for e-mail.
     *
     * wp_editor() runs TinyMCE with wpautop enabled, so submitting the form
     * strips <p> tags and stores blank-line-separated paragraphs. Applying
     * wpautop() here restores those paragraphs and line breaks (while leaving
     * full HTML uploads containing <table> or <div> layouts untouched), and
     * make_clickable() turns bare URLs into links.
     */
    public static function format_body(string $body): string {
        $clean = wp_kses_post($body);
        if ($clean !== '' && !preg_match('/<\s*(?:table|div)\b/i', $clean)) {
            if (function_exists('wpautop')) {
                $clean = wpautop($clean);
            } elseif (!preg_match('/<\s*(?:p|ul|ol|h[1-6]|blockquote)\b/i', $clean)) {
                $normalized = str_replace(["\r\n", "\r"], "\n", trim($clean));
                $parts = preg_split('/\n{2,}/', $normalized) ?: [];
                $clean = implode("\n", array_map(
                    static fn(string $part): string => '<p>' . nl2br(trim($part), false) . '</p>',
                    $parts
                ));
            }
        }
        if (function_exists('make_clickable')) {
            $clean = make_clickable($clean);
        }
        return $clean;
    }

    /**
     * The HTML mail as every recipient gets it: the body in a plain frame,
     * with a footer saying why they get it (and, for a newsletter, how to
     * stop it).
     *
     * @param list<object> $lists
     */
    public static function render(object $mailing, array $lists, string $banner = ''): string {
        $real = array_filter($lists, static fn(object $l): bool => !isset($l->group));
        $groups = array_filter($lists, static fn(object $l): bool => isset($l->group));
        $quote = static fn(array $ls): string => implode(', ', array_map(static fn(object $l): string => '“' . $l->name . '”', $ls));
        $footer = $real || !$groups
            ? sprintf(
                /* translators: %s: names of the mailing lists */
                esc_html__('Je ontvangt deze e-mail van de Archeologische Vereniging Philips van Horne omdat je op de verzendlijst %s staat.', 'avpvh-members'),
                esc_html($quote($real))
            )
            : sprintf(
                /* translators: %s: names of the directory groups */
                esc_html__('Je ontvangt deze e-mail van de Archeologische Vereniging Philips van Horne omdat je bij de groep %s hoort.', 'avpvh-members'),
                esc_html($quote($groups))
            );
        if (self::reply_to($lists, $mailing) === self::NOREPLY_ADDRESS) {
            $footer .= ' ' . esc_html__('Antwoorden op deze e-mail worden niet gelezen.', 'avpvh-members');
        }
        if (array_filter($lists, static fn(object $l): bool => $l->kind === 'newsletter')) {
            $footer .= ' ' . sprintf(
                /* translators: %s: link to the profile page */
                __('Geen nieuwsbrief meer ontvangen? Zet het vinkje uit op %s.', 'avpvh-members'),
                '<a href="' . esc_url(AVPVH_Nav_Auth::profile_url()) . '">' . esc_html__('je profiel', 'avpvh-members') . '</a>'
            );
        }
        $logo = self::logo_url();
        $site_url = function_exists('home_url') ? (string) home_url('/') : 'https://www.avphilipsvanhorne.nl/';
        $site_host = (string) (wp_parse_url($site_url, PHP_URL_HOST) ?: 'www.avphilipsvanhorne.nl');
        $logo_cell = $logo !== ''
            ? '<td width="48" valign="middle" style="padding-right:12px;"><img src="' . esc_url($logo) . '" alt="" width="36" height="36" style="display:block;width:36px;height:36px;border:0;"></td>'
            : '';

        return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . esc_html($mailing->subject) . '</title>'
            . '<style>'
            . 'body{margin:0;padding:0;background:#f4f3ef;color:#222;}'
            . '.avpvh-mail-body p{margin:0 0 14px;}'
            . '.avpvh-mail-body p:last-child{margin-bottom:0;}'
            . '.avpvh-mail-body ul,.avpvh-mail-body ol{margin:0 0 14px;padding-left:22px;}'
            . '.avpvh-mail-body li{margin-bottom:4px;}'
            . '.avpvh-mail-body a{color:#1a56db;text-decoration:underline;}'
            . '</style></head>'
            . '<body style="margin:0;padding:0;background:#f4f3ef;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f3ef;"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:640px;background:#ffffff;border:1px solid #e2dfd9;border-radius:8px;overflow:hidden;">'
            . '<tr><td style="padding:18px 28px;border-bottom:2px solid #222222;background:#ffffff;">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            . $logo_cell
            . '<td valign="middle">'
            . '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:18px;font-weight:bold;color:#111111;line-height:1.25;">Archeologische Vereniging Philips van Horne</div>'
            . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#666666;margin-top:2px;"><a href="' . esc_url($site_url) . '" style="color:#666666;text-decoration:none;">' . esc_html($site_host) . '</a></div>'
            . '</td></tr></table>'
            . '</td></tr>'
            . '<tr><td class="avpvh-mail-body" style="padding:24px 28px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.65;color:#222222;">'
            . $banner
            . self::format_body((string) $mailing->body)
            . '</td></tr>'
            . '<tr><td style="padding:14px 28px;background:#faf9f6;border-top:1px solid #e7e5e0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#666666;">'
            . $footer
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /**
     * Sends one copy. The sending address is the site's mail account
     * (FluentSMTP); only the sender name and the reply address follow the
     * lists.
     *
     * @param list<object> $lists
     */
    public static function send(string $to, object $mailing, string $html, array $lists): bool {
        $name = self::from_name($lists, $mailing);
        $set_name = static fn(): string => $name;
        $email = self::from_email($lists, $mailing);
        $set_email = static fn(string $current): string => $email !== '' ? $email : $current;
        add_filter('wp_mail_from_name', $set_name, 100);
        add_filter('wp_mail_from', $set_email, 100);
        $ok = wp_mail($to, $mailing->subject, $html, [
            'Content-Type: text/html; charset=UTF-8',
            'Reply-To: ' . self::reply_to($lists, $mailing),
        ]);
        remove_filter('wp_mail_from_name', $set_name, 100);
        remove_filter('wp_mail_from', $set_email, 100);
        return $ok;
    }

    /**
     * The addresses the site can send from: FluentSMTP's sender addresses,
     * one per connection. Empty without FluentSMTP.
     *
     * @return string[]
     */
    public static function sender_addresses(): array {
        $settings = get_option('fluentmail-settings', []);
        $mappings = is_array($settings) && isset($settings['mappings']) && is_array($settings['mappings']) ? array_keys($settings['mappings']) : [];
        $addresses = array_filter(array_map(static fn($email): string => strtolower(AVPVH_Mailing_Lists::real_email((string) $email)), $mappings));
        sort($addresses);
        return array_values(array_unique($addresses));
    }

    /**
     * The sending addresses only administrators may choose: the setting on
     * the Verzendlijsten page, through the avpvh_mailing_admin_only_senders
     * filter. Lower case; empty by default.
     *
     * @return string[]
     */
    public static function admin_only_senders(): array {
        $stored = get_option(self::ADMIN_ONLY_OPTION, []);
        $addresses = (array) apply_filters('avpvh_mailing_admin_only_senders', is_array($stored) ? $stored : []);
        return array_values(array_unique(array_filter(array_map(static fn($address): string => strtolower(trim((string) $address)), $addresses))));
    }

    /** Stores the admin-only sending addresses; only addresses the site can send from are kept. */
    public static function save_admin_only_senders(array $addresses): void {
        $wanted = array_map(static fn($address): string => strtolower(trim((string) $address)), $addresses);
        update_option(self::ADMIN_ONLY_OPTION, array_values(array_intersect(self::sender_addresses(), $wanted)));
    }

    /** Whether only administrators may choose this sending address. */
    public static function is_admin_only_sender(string $address): bool {
        return in_array(strtolower(trim($address)), self::admin_only_senders(), true);
    }

    /**
     * The sending addresses the current user may choose: all of
     * sender_addresses() for an administrator, without the admin-only ones
     * for anyone else. $keep (the address already stored) stays choosable,
     * so editing a list or mailing an administrator set up keeps its sender.
     *
     * @return string[]
     */
    public static function choosable_sender_addresses(string $keep = ''): array {
        $keep = strtolower(trim($keep));
        if (current_user_can('manage_options')) {
            return self::sender_addresses();
        }
        return array_values(array_filter(
            self::sender_addresses(),
            static fn(string $address): bool => !self::is_admin_only_sender($address) || $address === $keep
        ));
    }

    /**
     * The sending address: the mailing's own choice (if still sendable), else
     * if the mailing overrides reply_to we try that or fall back to info@/site
     * default rather than silently keeping a list's officer address; otherwise
     * the first list's own choice, else the first list's reply address if the
     * site can send from it; '' leaves FluentSMTP's default connection.
     * An admin-only address is used only when chosen as sending address
     * (which only an administrator can do), never via a reply address.
     *
     * @param list<object> $lists
     */
    public static function from_email(array $lists, ?object $mailing = null): string {
        $sendable = self::sender_addresses();
        if ($mailing !== null) {
            $own = strtolower(trim((string) ($mailing->from_email ?? '')));
            if ($own !== '' && in_array($own, $sendable, true)) {
                return $own;
            }
            $override_reply = trim((string) ($mailing->reply_to ?? ''));
            if ($override_reply !== '') {
                $reply_addr = strtolower(AVPVH_Mailing_Lists::real_email($override_reply));
                if ($reply_addr !== '' && in_array($reply_addr, $sendable, true) && !self::is_admin_only_sender($reply_addr)) {
                    return $reply_addr;
                }
                return in_array(self::DEFAULT_REPLY_TO, $sendable, true) ? self::DEFAULT_REPLY_TO : '';
            }
        }
        foreach ($lists as $list) {
            $own = strtolower(trim((string) ($list->from_email ?? '')));
            if ($own !== '' && in_array($own, $sendable, true)) {
                return $own;
            }
        }
        foreach ($lists as $list) {
            $reply = strtolower(self::reply_to([$list]));
            if (in_array($reply, $sendable, true) && !self::is_admin_only_sender($reply)) {
                return $reply;
            }
        }
        return '';
    }

    /** @param list<object> $lists the mailing's own name wins, else the first list with its own name */
    public static function from_name(array $lists, ?object $mailing = null): string {
        if ($mailing !== null) {
            $own = trim((string) ($mailing->from_name ?? ''));
            if ($own !== '') {
                return str_replace(["\r", "\n", '<', '>', '"'], '', $own);
            }
        }
        foreach ($lists as $list) {
            $name = trim((string) ($list->from_name ?? ''));
            if ($name !== '') {
                return str_replace(["\r", "\n", '<', '>', '"'], '', $name);
            }
        }
        return self::DEFAULT_FROM_NAME;
    }

    /**
     * Where the copy of a mailing goes: per list that keeps one (on by
     * default), its reply address, or the default one for a list that
     * wants no replies; plus info@ when cc_info is enabled on the mailing.
     * Each address once.
     *
     * @param list<object> $lists
     * @return string[]
     */
    public static function copy_addresses(array $lists, ?object $mailing = null): array {
        $addresses = [];
        foreach ($lists as $list) {
            if ((int) ($list->group_copy ?? 1)) {
                $address = self::reply_to([$list]);
                $addresses[] = $address === self::NOREPLY_ADDRESS ? self::DEFAULT_REPLY_TO : $address;
            }
        }
        if ($mailing !== null && !empty($mailing->cc_info)) {
            $addresses[] = self::DEFAULT_REPLY_TO;
        }
        return array_values(array_unique($addresses));
    }

    /**
     * The copy for the group: the same mail, with a line on top saying
     * which lists it went to, how many people and who sent it when.
     *
     * @param list<object> $lists
     */
    public static function render_copy(object $mailing, array $lists, int $count, string $sender): string {
        $note = sprintf(
            /* translators: 1: list names, 2: number of people, 3: sender, 4: date and time */
            esc_html__('Kopie van de mailing aan %1$s (%2$s ontvangers), verstuurd door %3$s op %4$s.', 'avpvh-members'),
            esc_html(implode(', ', array_map(static fn(object $l): string => '“' . $l->name . '”', $lists))),
            esc_html((string) $count),
            esc_html($sender),
            esc_html((string) current_time('mysql'))
        );
        $banner = '<p style="padding:8px 12px;background:#f0f6fc;border-left:4px solid #2271b1;font-size:13px;">' . $note . '</p>';
        return self::render($mailing, $lists, $banner);
    }

    /** @param list<object> $lists the mailing's own reply address wins, else the first list with its own setting */
    public static function reply_to(array $lists, ?object $mailing = null): string {
        if ($mailing !== null) {
            $own = trim((string) ($mailing->reply_to ?? ''));
            if ($own === AVPVH_Mailing_Lists::NOREPLY) {
                return self::NOREPLY_ADDRESS;
            }
            $own_email = AVPVH_Mailing_Lists::real_email($own);
            if ($own_email !== '') {
                return $own_email;
            }
        }
        foreach ($lists as $list) {
            $setting = (string) ($list->reply_to ?? '');
            if ($setting === AVPVH_Mailing_Lists::NOREPLY) {
                return self::NOREPLY_ADDRESS;
            }
            $email = AVPVH_Mailing_Lists::real_email($setting);
            if ($email !== '') {
                return $email;
            }
        }
        return self::DEFAULT_REPLY_TO;
    }
}
