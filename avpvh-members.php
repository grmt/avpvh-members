<?php
/**
 * Plugin Name: AV-PvH Members
 * Plugin URI:  https://github.com/grmt/avpvh-members
 * Description: Member login, access control, fee tracking and admin for AV Philips van Horne.
 * Version:     1.0.208
 * Author:      grmt
 * Author URI:  https://github.com/grmt/avpvh-members
 * Text Domain: avpvh-members
 * Domain Path: /languages
 * Requires at least: 7.2
 * Requires PHP: 8.4
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:  https://github.com/grmt/avpvh-members
 */

defined('ABSPATH') || exit; // @codeCoverageIgnore

define('AVPVH_PLUGIN_DIR', plugin_dir_path(__FILE__));
// Option in which dmarc-reports.py (docker-scripts) stores the ID of the
// page it publishes; matches page_option in its config file.
if (!defined('AVPVH_DMARC_PAGE_OPTION')) {
    define('AVPVH_DMARC_PAGE_OPTION', 'avpvh_dmarc_page_id');
}

/**
 * Cache-busting version for an asset: the file's own mtime, so every deploy
 * (which changes the file) invalidates browsers' cached copies automatically
 * instead of relying on a hand-maintained version string.
 */
function avpvh_asset_version(string $relative_path): string {
    $path = AVPVH_PLUGIN_DIR . ltrim($relative_path, '/');
    $mtime = file_exists($path) ? filemtime($path) : false;
    return $mtime ? (string) $mtime : '1.0';
}

require_once AVPVH_PLUGIN_DIR . 'includes/class-i18n.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-oidc.php';
require_once AVPVH_PLUGIN_DIR . 'includes/tenant/class-tenant-config.php';

// A Rechtspreker tenant site (AVPVH_TENANT_CONFIG in wp-config.php) loads
// only the generic login/provisioning layer: none of the AVP-PvH member,
// fee or camp modules and none of their pvh_avm_* tables.
// See PLAN-rsp-tenant-admin-sso.md.
if (AVPVH_Tenant_Config::current()) {
    require_once AVPVH_PLUGIN_DIR . 'includes/tenant/bootstrap.php';
    return;
}

require_once AVPVH_PLUGIN_DIR . 'includes/class-site-settings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-role-emails.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-db.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-fees.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-name-matcher.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-address-normalizer.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-address-matcher.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-merge.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-email-log.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-address-cleanup.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-pdok.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-address-lookup.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-address-entry-check.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-visitor-delete.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-directory.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-directory-cache.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-login-aliases.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-roles.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-profile-form.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-profile-page.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-profile-sections.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-access.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-archive-access.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-account-privacy.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-nav-auth.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-oauth.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-email-identity.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-ledenlijst.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-overview.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-list.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-participation-deletion.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-bestuur-page.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-contact-form.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-bestuur-section.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-participation-form.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-directory-consent.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-newsletter-consent.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-lists.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-list-sources.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-list-rights.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-mail.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-sender.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailings-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-mailing-lists-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-activity-mailings.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-filelist-send.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-member-status.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-fees-admin.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-student-review.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-media-protection.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-media-token.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-page-translations.php';

register_activation_hook(__FILE__, ['AVPVH_DB', 'activate']);
add_action('plugins_loaded', ['AVPVH_DB', 'maybe_upgrade']);

add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('avpvh', plugin_dir_url(__FILE__) . 'assets/avpvh.css', [], avpvh_asset_version('assets/avpvh.css'));
    wp_enqueue_script('avpvh-ui-actions', plugin_dir_url(__FILE__) . 'assets/ui-actions.js', [], avpvh_asset_version('assets/ui-actions.js'), true);
});

// The sortable/filterable table (assets/sortable-table.js) as registered
// handles, so other plugins (avpvh-bookkeeping) can depend on it instead of
// keeping their own copy: wp_enqueue_script('avpvh-sortable-table') plus
// wp_enqueue_style('avpvh-sortable-table'). Priority 5, ahead of their
// default-priority enqueue callbacks; front end and admin both.
function avpvh_register_sortable_table(): void {
    $base = plugin_dir_url(__FILE__);
    wp_register_style('avpvh-sortable-table', $base . 'assets/sortable-table.css', [], avpvh_asset_version('assets/sortable-table.css'));
    wp_register_script('avpvh-sortable-table', $base . 'assets/sortable-table.js', [], avpvh_asset_version('assets/sortable-table.js'), true);
}
add_action('wp_enqueue_scripts', 'avpvh_register_sortable_table', 5);
add_action('admin_enqueue_scripts', 'avpvh_register_sortable_table', 5);

add_action('login_init', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $redirect_to = sanitize_text_field(wp_unslash($_GET['redirect_to'] ?? ''));
    $login_url   = home_url('/avpvh-login/');
    if (!empty($redirect_to)) {
        $login_url = add_query_arg('redirect_to', rawurlencode($redirect_to), $login_url);
    }
    wp_safe_redirect($login_url);
    exit;
});

// No "session expired" dialog in wp-admin. It loads wp-login.php?interim-login=1
// in a 380px iframe; the redirect above turns that into the full front-end
// login page, which never sends the success signal the dialog waits for (so
// it never closes), and Google refuses to be framed. Without it, the next
// click after the session ends goes through auth_redirect() to /avpvh-login/.
remove_action('admin_enqueue_scripts', 'wp_auth_check_load');

add_filter('logout_url', fn(): string => AVPVH_Nav_Auth::logout_url());


$avpvh_i18n = new AVPVH_I18n();
$avpvh_page_translations = new AVPVH_Page_Translations();
$avpvh_access = new AVPVH_Access();
$avpvh_archive_access = new AVPVH_Archive_Access();
$avpvh_account_privacy = new AVPVH_Account_Privacy();
$avpvh_nav_auth = new AVPVH_Nav_Auth();
$avpvh_oauth = new AVPVH_OAuth();
$avpvh_email_identity = new AVPVH_Email_Identity();
$avpvh_ledenlijst = new AVPVH_Ledenlijst();
$avpvh_activity_overview = new AVPVH_Activity_Overview();
$avpvh_activity_list = new AVPVH_Activity_List();
$avpvh_bestuur_page = new AVPVH_Bestuur_Page();
$avpvh_contact_form = new AVPVH_Contact_Form();
$avpvh_bestuur_section = new AVPVH_Bestuur_Section();
AVPVH_Directory_Cache::init();
AVPVH_Login_Aliases::init();
$avpvh_activity_participation_form = new AVPVH_Activity_Participation_Form();
$avpvh_directory_consent = new AVPVH_Directory_Consent();
$avpvh_newsletter_consent = new AVPVH_Newsletter_Consent();
$avpvh_member_profile_form = new AVPVH_Member_Profile_Form();
AVPVH_Address_Entry_Check::init();
$avpvh_admin = new AVPVH_Admin();
AVPVH_Member_Status::init();
AVPVH_Mailing_Sender::init();
AVPVH_Filelist_Send::init();
AVPVH_Mailings_Admin::init();
AVPVH_Activity_Mailings::init();
$avpvh_fees_admin = new AVPVH_Fees_Admin();
$avpvh_media_protection = new AVPVH_Media_Protection();
$avpvh_media_token = new AVPVH_Media_Token();
