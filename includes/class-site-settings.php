<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * Site-specific values the plugin needs that are not role addresses (those
 * are AVPVH_Role_Emails): the sender name of mailings, the Authelia address
 * and the privacy statement, as options an administrator sets on the
 * AVP-PvH Instellingen page. An empty option means the default, which comes
 * from the site itself, never from a fixed domain. Every value also passes
 * a filter named after its option.
 */
class AVPVH_Site_Settings {

    /** Option => [label, kind]. Kind: text or url. */
    const FIELDS = [
        'avpvh_mail_from_name'      => ['Afzendernaam van mailings', 'text'],
        'avpvh_authelia_url'        => ['Authelia-adres (SSO)', 'url'],
        'avpvh_privacy_url'         => ['Privacyverklaring', 'url'],
    ];

    /** The value an empty option stands for. */
    public static function default_value(string $option): string {
        return match ($option) {
            'avpvh_mail_from_name'    => function_exists('get_bloginfo') ? (string) get_bloginfo('name') : '',
            'avpvh_privacy_url'       => function_exists('get_privacy_policy_url') ? (string) get_privacy_policy_url() : '',
            default                   => '', // avpvh_authelia_url: no SSO
        };
    }

    /** The stored value, or the default when empty; through the filter of the same name. */
    public static function get(string $option): string {
        $stored = trim((string) get_option($option, ''));
        $value = $stored !== '' ? $stored : self::default_value($option);
        $value = (string) apply_filters($option, $value);
        return $option === 'avpvh_authelia_url' ? rtrim($value, '/') : $value;
    }

    public static function mail_from_name(): string { return self::get('avpvh_mail_from_name'); }
    /** Authelia's base URL without a trailing slash; '' when the site has no SSO. */
    public static function authelia_url(): string { return self::get('avpvh_authelia_url'); }
    public static function privacy_url(): string { return self::get('avpvh_privacy_url'); }

    /**
     * Cleans one posted value; '' (use the default) when it is empty or
     * not valid for its kind.
     */
    public static function clean(string $option, string $value): string {
        $value = trim($value);
        return match (self::FIELDS[$option][1] ?? '') {
            'url'   => preg_match('#^https?://#i', $value) ? rtrim(esc_url_raw($value, ['http', 'https']), '/') : '',
            'text'  => mb_substr(str_replace(["\r", "\n", '<', '>', '"'], '', sanitize_text_field($value)), 0, 100),
            default => '',
        };
    }

    /** Saves the fields present in $data (unslashed POST); the caller checks nonce and capability. */
    public static function save(array $data): void {
        foreach (array_keys(self::FIELDS) as $option) {
            if (array_key_exists($option, $data)) {
                update_option($option, self::clean($option, (string) $data[$option]));
            }
        }
    }

    /** The rows for the settings form: the stored value, the default as placeholder. */
    public static function render_rows(): void {
        ?>
        <tr><th colspan="2"><h2 style="margin:0"><?php esc_html_e('Site', 'avpvh-members'); ?></h2>
            <p class="description" style="font-weight:normal"><?php esc_html_e('Leeg: de standaardwaarde (grijs), afgeleid van het adres en de naam van de site. Bij Authelia betekent leeg: geen SSO.', 'avpvh-members'); ?></p></th></tr>
        <?php foreach (self::FIELDS as $option => [$label, $kind]) : ?>
            <tr>
                <th><label for="<?php echo esc_attr($option); ?>"><?php echo esc_html($label); ?></label></th>
                <td><input type="<?php echo $kind === 'text' ? 'text' : esc_attr($kind); ?>" id="<?php echo esc_attr($option); ?>" name="<?php echo esc_attr($option); ?>" class="regular-text"
                           value="<?php echo esc_attr((string) get_option($option, '')); ?>"
                           placeholder="<?php echo esc_attr(self::default_value($option)); ?>"></td>
            </tr>
        <?php endforeach;
    }

    /**
     * 2.43: an existing install keeps the values that were fixed in the
     * code before they became settings. Only empty options are filled.
     * (The addresses: AVPVH_Role_Emails::seed_previous_values().)
     */
    public static function seed_previous_values(): void {
        $previous = [
            'avpvh_mail_from_name'    => 'AV Philips van Horne',
            'avpvh_authelia_url'      => 'https://auth.avphilipsvanhorne.nl',
            'avpvh_privacy_url'       => 'https://www.avphilipsvanhorne.nl/wp-content/uploads/public/2024/04/Privacy-Verklaring.pdf',
        ];
        foreach ($previous as $option => $value) {
            if ((string) get_option($option, '') === '') {
                update_option($option, $value);
            }
        }
    }
}
