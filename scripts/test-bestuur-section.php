<?php
declare(strict_types=1);

/**
 * The bestuur section (/leden/bestuur/ and below) is only for the bestuur
 * and WordPress administrators; menus leave it out for everyone else.
 *
 * Run:
 *   php scripts/test-bestuur-section.php
 */

define('ABSPATH', __DIR__ . '/');

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

class WP_Post {
    public function __construct(public int $ID = 0) {}
}

// Pages: 10 /leden/, 20 /leden/bestuur/, 21 /leden/bestuur/2026/, 22 /leden/bestuur/2026/presentaties/
$GLOBALS['test_root_exists'] = true;
$GLOBALS['test_caps'] = [];
$GLOBALS['test_roles'] = [];
$GLOBALS['test_hooks'] = [];

function add_filter(string $hook, mixed ...$args): void { $GLOBALS['test_hooks'][$hook][] = $args; }
function get_page_by_path(string $path, string $output = 'OBJECT', string $type = 'page'): ?WP_Post {
    return $GLOBALS['test_root_exists'] && $path === 'leden/bestuur' && $type === 'page' ? new WP_Post(20) : null;
}
function get_pages(array $args): array {
    $GLOBALS['test_get_pages_args'] = $args;
    return ($args['child_of'] ?? 0) === 20 ? [new WP_Post(21), new WP_Post(22)] : [];
}
function wp_list_pluck(array $list, string $field): array { return array_map(static fn($o) => $o->$field, $list); }
function current_user_can(string $cap): bool { return in_array($cap, $GLOBALS['test_caps'], true); }

class AVPVH_Roles {
    const ALL_ROLES = ['bestuur', 'voorzitter', 'secretaris', 'penningmeester'];
    public static function current_user_has_role(string $role): bool { return in_array($role, $GLOBALS['test_roles'], true); }
}

require dirname(__DIR__) . '/includes/class-bestuur-section.php';

$section = new AVPVH_Bestuur_Section();
check('the menu filter is registered', isset($GLOBALS['test_hooks']['wp_nav_menu_objects']));
check('the navigation block filters are registered', isset($GLOBALS['test_hooks']['render_block_core/navigation-link'], $GLOBALS['test_hooks']['render_block_core/navigation-submenu']));

check('the section is the root and all its descendants', AVPVH_Bestuur_Section::page_ids() === [20, 21, 22]);
check('drafts and private pages below the root count too', str_contains((string) ($GLOBALS['test_get_pages_args']['post_status'] ?? ''), 'draft')
    && str_contains((string) $GLOBALS['test_get_pages_args']['post_status'], 'private'));

// A member outside the bestuur
check('a member outside the bestuur may not read it', !AVPVH_Bestuur_Section::current_user_may_read());
check('for them every section page is restricted', AVPVH_Bestuur_Section::restricted_ids_for_current_user() === [20, 21, 22]);
check('a presentation page below a year is restricted', AVPVH_Bestuur_Section::is_restricted_page(22));
check('the members root itself is not part of the section', !AVPVH_Bestuur_Section::is_restricted_page(10));
check('no page id is never restricted', !AVPVH_Bestuur_Section::is_restricted_page(0));

$items = [
    1 => (object) ['ID' => 101, 'object' => 'page', 'object_id' => 10, 'menu_item_parent' => 0],
    2 => (object) ['ID' => 102, 'object' => 'page', 'object_id' => 20, 'menu_item_parent' => 101],
    3 => (object) ['ID' => 103, 'object' => 'custom', 'object_id' => 103, 'menu_item_parent' => 102],
    4 => (object) ['ID' => 104, 'object' => 'category', 'object_id' => 20, 'menu_item_parent' => 0],
];
$filtered = AVPVH_Bestuur_Section::filter_menu_items($items);
check('the menu keeps /leden/', isset($filtered[1]));
check('the menu drops the bestuur page', !isset($filtered[2]));
check('the menu drops items below it, which WordPress would move to the top', !isset($filtered[3]));
check('a category that happens to share the page id stays', isset($filtered[4]));

$link = ['blockName' => 'core/navigation-link', 'attrs' => ['type' => 'page', 'kind' => 'post-type', 'id' => 21]];
check('the navigation block link to a section page renders as nothing', AVPVH_Bestuur_Section::filter_navigation_block('<li>link</li>', $link) === '');
$submenu = ['blockName' => 'core/navigation-submenu', 'attrs' => ['type' => 'page', 'kind' => 'post-type', 'id' => 20]];
check('a navigation submenu on the section root renders as nothing', AVPVH_Bestuur_Section::filter_navigation_block('<li>sub</li>', $submenu) === '');
$other = ['blockName' => 'core/navigation-link', 'attrs' => ['type' => 'page', 'kind' => 'post-type', 'id' => 10]];
check('a navigation link to another page stays', AVPVH_Bestuur_Section::filter_navigation_block('<li>leden</li>', $other) === '<li>leden</li>');
$custom = ['blockName' => 'core/navigation-link', 'attrs' => ['kind' => 'custom', 'url' => 'https://example.invalid/', 'id' => 21]];
check('a custom link with a matching number stays', AVPVH_Bestuur_Section::filter_navigation_block('<li>x</li>', $custom) === '<li>x</li>');

// A bestuurslid (group, officer role or delegation: AVPVH_Roles decides)
$GLOBALS['test_roles'] = ['bestuur'];
check('a bestuurslid may read it', AVPVH_Bestuur_Section::current_user_may_read());
check('for a bestuurslid nothing is restricted', AVPVH_Bestuur_Section::restricted_ids_for_current_user() === []);
check('a bestuurslid keeps every menu item', count(AVPVH_Bestuur_Section::filter_menu_items($items)) === 4);
check('a bestuurslid keeps the navigation block link', AVPVH_Bestuur_Section::filter_navigation_block('<li>link</li>', $link) === '<li>link</li>');

// Only a (delegated) officer role, as AVPVH_Roles reports a delegation
$GLOBALS['test_roles'] = ['secretaris'];
check('a delegated secretaris may read it', AVPVH_Bestuur_Section::current_user_may_read());

// A WordPress administrator outside the bestuur
$GLOBALS['test_roles'] = [];
$GLOBALS['test_caps'] = ['manage_options'];
check('an administrator may read it', AVPVH_Bestuur_Section::current_user_may_read());

// A site without /leden/bestuur/
$GLOBALS['test_caps'] = [];
$GLOBALS['test_root_exists'] = false;
AVPVH_Bestuur_Section::reset();
check('without the root page there is no section', AVPVH_Bestuur_Section::page_ids() === []);
check('and nothing is restricted', AVPVH_Bestuur_Section::restricted_ids_for_current_user() === []);

echo PHP_EOL . ($failures === 0 ? 'All checks passed.' : "{$failures} check(s) FAILED.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
