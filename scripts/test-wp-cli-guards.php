<?php
declare(strict_types=1);

/**
 * WP-CLI 3.0+ runs `wp plugin *` in admin context (WP_ADMIN + logged-in admin
 * user, no browser cookies). Browser-session guards must return early under
 * WP_CLI so they never log out or redirect the CLI bootstrap.
 */

define('ABSPATH', __DIR__ . '/');
define('WP_CLI', true);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
define('AVPVH_JWT_SECRET', '0123456789abcdef0123456789abcdef');

class WP_User {}

$GLOBALS['logout_count'] = 0;
$GLOBALS['redirect_count'] = 0;
$GLOBALS['meta_reads'] = 0;
$pagenow = 'plugins.php';

function add_action(...$args): void {}
function add_filter(...$args): void {}
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 1; }
function get_userdata(int $uid): WP_User { return new WP_User(); }
function user_can(WP_User $user, string $cap): bool { return true; }
function current_user_can(string $cap): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function wp_logout(): void { $GLOBALS['logout_count']++; }
function wp_safe_redirect(string $url): void { $GLOBALS['redirect_count']++; }
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function get_user_meta(int $uid, string $key, bool $single = false) { $GLOBALS['meta_reads']++; return 1; }
function delete_user_meta(int $uid, string $key): bool { return true; }
function update_user_meta(int $uid, string $key, $value): bool { return true; }

final class AVPVH_Roles {
    public static function current_user_needs_wp_admin(): bool { return false; }
}
class AVPVH_Tenant_Config {
    public function get(string $key) { return ''; }
}

require __DIR__ . '/../includes/class-media-token.php';
require __DIR__ . '/../includes/class-access.php';
require __DIR__ . '/../includes/tenant/class-tenant-sso.php';

function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) {
        exit(1);
    }
}

$token = new AVPVH_Media_Token();
$token->enforce_cookie();
check('AVPVH_Media_Token::enforce_cookie() does not log out under WP_CLI', $GLOBALS['logout_count'] === 0);

$access = new AVPVH_Access();
$access->restrict_wordpress_admin();
check('AVPVH_Access::restrict_wordpress_admin() does not redirect under WP_CLI', $GLOBALS['redirect_count'] === 0);

$access->enforce_session_idle_timeout();
check('AVPVH_Access::enforce_session_idle_timeout() is a no-op under WP_CLI', $GLOBALS['logout_count'] === 0 && $GLOBALS['meta_reads'] === 0);

$tenant_sso = new AVPVH_Tenant_SSO(new AVPVH_Tenant_Config());
$tenant_sso->restrict_wordpress_admin();
$tenant_sso->recheck_session();
check('AVPVH_Tenant_SSO guards are no-ops under WP_CLI', $GLOBALS['redirect_count'] === 0 && $GLOBALS['meta_reads'] === 0);
