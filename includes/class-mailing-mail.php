<?php
defined('ABSPATH') || exit;

/**
 * The e-mail of a mailing (AVPVH_Mailings) as every recipient gets it, and
 * sending one copy.
 */
class AVPVH_Mailing_Mail {

    /**
     * The HTML mail as every recipient gets it: the body in a plain frame,
     * with a footer saying why they get it (and, for a newsletter, how to
     * stop it).
     *
     * @param list<object> $lists
     */
    public static function render(object $mailing, array $lists): string {
        $names = implode(', ', array_map(static fn(object $l): string => '“' . $l->name . '”', $lists));
        $footer = sprintf(
            /* translators: %s: names of the mailing lists */
            esc_html__('Je ontvangt deze e-mail van de Archeologische Vereniging Philips van Horne omdat je op de verzendlijst %s staat.', 'avpvh-members'),
            esc_html($names)
        );
        if (array_filter($lists, static fn(object $l): bool => $l->kind === 'newsletter')) {
            $footer .= ' ' . sprintf(
                /* translators: %s: link to the profile page */
                __('Geen nieuwsbrief meer ontvangen? Zet het vinkje uit op %s.', 'avpvh-members'),
                '<a href="' . esc_url(AVPVH_Nav_Auth::profile_url()) . '">' . esc_html__('je profiel', 'avpvh-members') . '</a>'
            );
        }
        return '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . esc_html($mailing->subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f4f4;">'
            . '<div style="max-width:640px;margin:0 auto;padding:24px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#222;">'
            . wp_kses_post($mailing->body)
            . '<hr style="border:0;border-top:1px solid #ddd;margin:32px 0 12px;">'
            . '<p style="font-size:12px;color:#666;">' . $footer . '</p>'
            . '</div></body></html>';
    }

    public static function send(string $to, object $mailing, string $html): bool {
        return wp_mail($to, $mailing->subject, $html, ['Content-Type: text/html; charset=UTF-8']);
    }
}
