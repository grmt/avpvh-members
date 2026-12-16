<?php
/**
 * Plugin start on a Rechtspreker tenant site; see avpvh-members.php.
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-identity.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-directory.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-sso.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-oauth.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-login-addresses.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-member-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-content.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-shares.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-files.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-site.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-account-privacy.php';

$avpvh_tenant_config = AVPVH_Tenant_Config::current();
add_filter('wp_is_application_passwords_available', '__return_false');
add_filter('xmlrpc_enabled', '__return_false');

$avpvh_tenant_accounts = new AVPVH_Account_Privacy();

if (!$avpvh_tenant_config->is_valid()) {
    // Fail closed: block front-end pages, REST, file auth and wp-login.php for
    // non-admins so an invalid tenant config can never expose members-only
    // content or private files. Existing WP admins can still reach wp-admin to
    // read the notice.
    add_action('admin_notices', static function () use ($avpvh_tenant_config): void {
        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>'
                . esc_html(sprintf(
                    /* translators: %s: comma-separated names of invalid settings */
                    __('AV-PvH Members: de tenantconfiguratie is ongeldig (%s). Inloggen via Authelia staat uit en de site is tijdelijk afgeschermd.', 'avpvh-members'),
                    implode(', ', $avpvh_tenant_config->errors())
                ))
                . '</p></div>';
        }
    });
    add_action('init', static function (): void {
        $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH);
        if (is_string($path) && trim($path, '/') === 'avpvh-file-auth') {
            status_header(503);
            nocache_headers();
            exit;
        }
    }, 0);
    $avpvh_deny_invalid_tenant = static function (): void {
        if (!current_user_can('manage_options')) {
            wp_die(
                esc_html__('Deze website is tijdelijk niet beschikbaar vanwege een configuratiefout. Probeer het later opnieuw.', 'avpvh-members'),
                esc_html__('Tijdelijk niet beschikbaar', 'avpvh-members'),
                ['response' => 503]
            );
        }
    };
    add_action('template_redirect', $avpvh_deny_invalid_tenant, 0);
    add_action('admin_init', $avpvh_deny_invalid_tenant, 0);
    add_filter('rest_authentication_errors', static function ($result) {
        if (current_user_can('manage_options')) {
            return $result;
        }
        return new \WP_Error(
            'avpvh_tenant_config_invalid',
            __('Deze website is tijdelijk niet beschikbaar vanwege een configuratiefout.', 'avpvh-members'),
            ['status' => 503]
        );
    }, 1);
    add_action('login_init', static function () use ($avpvh_tenant_config): void {
        if (!$avpvh_tenant_config->get('local_login')) {
            wp_die(
                esc_html__('Inloggen is tijdelijk niet beschikbaar vanwege een configuratiefout.', 'avpvh-members'),
                esc_html__('Tijdelijk niet beschikbaar', 'avpvh-members'),
                ['response' => 503]
            );
        }
    }, 0);
    return;
}

// Only the plugin's own texts are translated; the AVP-PvH language switcher
// (AVPVH_I18n) would change the locale of the whole site, so it is not
// loaded. plugin_locale sets the language of these texts only. WordPress
// keeps translations per locale, so that language is applied here directly.
$avpvh_plugin_locale = (string) $avpvh_tenant_config->get('plugin_locale');
if ($avpvh_plugin_locale !== '') {
    add_filter('gettext_avpvh-members', static function (string $translation, string $text) use ($avpvh_plugin_locale): string {
        static $mo = null;
        if ($mo === null) {
            $mo = new MO();
            $mo->import_from_file(AVPVH_PLUGIN_DIR . 'languages/avpvh-members-' . $avpvh_plugin_locale . '.mo');
        }
        return $mo->translate($text);
    }, 10, 2);
} else {
    add_action('init', static function (): void {
        load_plugin_textdomain('avpvh-members', false, dirname(plugin_basename(AVPVH_PLUGIN_DIR . 'avpvh-members.php')) . '/languages');
    });
}

$avpvh_tenant_sso = new AVPVH_Tenant_SSO($avpvh_tenant_config);
$avpvh_tenant_content = new AVPVH_Tenant_Content($avpvh_tenant_config, $avpvh_tenant_sso);
$avpvh_tenant_shares = new AVPVH_Tenant_Shares($avpvh_tenant_config, $avpvh_tenant_content);
$avpvh_tenant_site = $avpvh_tenant_config->get('members_only_site')
    ? new AVPVH_Tenant_Site($avpvh_tenant_config, $avpvh_tenant_sso)
    : null;
$avpvh_tenant_files = new AVPVH_Tenant_Files($avpvh_tenant_config, $avpvh_tenant_sso, $avpvh_tenant_content, $avpvh_tenant_site);
if ($avpvh_tenant_config->oauth_clients()) {
    $avpvh_tenant_oauth = new AVPVH_Tenant_OAuth($avpvh_tenant_config, $avpvh_tenant_sso);
}
if ($avpvh_tenant_config->get('member_admin')) {
    $avpvh_tenant_member_admin = new AVPVH_Tenant_Member_Admin($avpvh_tenant_config);
}
