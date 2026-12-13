<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * The bestuur section: /leden/bestuur/ and every page below it (for example
 * /leden/bestuur/2026/ and /leden/bestuur/2026/presentaties/) is only for
 * the bestuur. Who is bestuur comes from AVPVH_Roles: the OpenLDAP group
 * bestuur, the officer roles that imply it, and active delegations of any
 * of these roles.
 * WordPress administrators always have access.
 *
 * AVPVH_Access adds these pages to the pages the current viewer must not
 * see (search, feeds, REST, oEmbed, comments) and sends other visitors
 * away; menus and Navigation blocks leave them out here. Being below /leden/ also keeps them
 * members-only and their uploads private (AVPVH_Media_Protection).
 * The documents themselves live in AV-PvH File List lists that are shown
 * to the group bestuur.
 */
class AVPVH_Bestuur_Section {

    public const ROOT_PATH = 'leden/bestuur';
    private const STATUSES = 'publish,private,draft,pending,future';

    /** @var int[]|null */
    private static ?array $ids = null;

    public function __construct() {
        add_filter('wp_nav_menu_objects', [self::class, 'filter_menu_items']);
        // Block themes: the header's Navigation block renders these itself.
        add_filter('render_block_core/navigation-link', [self::class, 'filter_navigation_block'], 10, 2);
        add_filter('render_block_core/navigation-submenu', [self::class, 'filter_navigation_block'], 10, 2);
    }

    /** Forget the looked-up pages (tests, or after pages were moved in this request). */
    public static function reset(): void {
        self::$ids = null;
    }

    /**
     * The section's root page and all its descendants, in any status.
     *
     * @return int[]
     */
    public static function page_ids(): array {
        if (self::$ids !== null) {
            return self::$ids;
        }
        self::$ids = [];
        $root = get_page_by_path(self::ROOT_PATH, 'OBJECT', 'page');
        if (!$root instanceof \WP_Post) {
            return self::$ids;
        }
        $children = get_pages(['child_of' => (int) $root->ID, 'post_status' => self::STATUSES]);
        self::$ids = array_values(array_unique(array_merge(
            [(int) $root->ID],
            array_map('intval', wp_list_pluck($children, 'ID'))
        )));
        return self::$ids;
    }

    /**
     * Administrators, and whoever holds a bestuur role, real or delegated: a
     * delegated secretaris needs the bestuur pages too. This matches the
     * groups AVPVH_Roles::user_filelist_groups() gives AV-PvH File List.
     */
    public static function current_user_may_read(): bool {
        if (current_user_can('manage_options')) {
            return true;
        }
        foreach (AVPVH_Roles::ALL_ROLES as $role) {
            if (AVPVH_Roles::current_user_has_role($role)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The section's pages when the current viewer may not see them, else none.
     *
     * @return int[]
     */
    public static function restricted_ids_for_current_user(): array {
        return self::current_user_may_read() ? [] : self::page_ids();
    }

    public static function is_restricted_page(int $page_id): bool {
        return $page_id > 0 && in_array($page_id, self::restricted_ids_for_current_user(), true);
    }

    /**
     * A Navigation block link (or submenu, with everything in it) to a page of
     * the section renders as nothing for everyone outside the bestuur.
     *
     * @param array<string, mixed> $block
     */
    public static function filter_navigation_block(string $content, array $block): string {
        $attrs = (array) ($block['attrs'] ?? []);
        $is_page = ($attrs['type'] ?? '') === 'page' || ($attrs['kind'] ?? '') === 'post-type';
        return $is_page && self::is_restricted_page((int) ($attrs['id'] ?? 0)) ? '' : $content;
    }

    /**
     * Menu links to the section are left out for everyone outside the bestuur,
     * with the items below them (WordPress would show those at the top level).
     *
     * @param array<int, object> $items
     * @return array<int, object>
     */
    public static function filter_menu_items(array $items): array {
        $restricted = self::restricted_ids_for_current_user();
        if (!$restricted) {
            return $items;
        }
        $removed = [];
        foreach ($items as $item) {
            if (($item->object ?? '') === 'page' && in_array((int) ($item->object_id ?? 0), $restricted, true)) {
                $removed[(int) ($item->ID ?? 0)] = true;
            }
        }
        // Menu items come parents first, so one pass reaches every descendant.
        foreach ($items as $item) {
            if (isset($removed[(int) ($item->menu_item_parent ?? 0)])) {
                $removed[(int) ($item->ID ?? 0)] = true;
            }
        }
        return array_filter($items, static fn($item): bool => !isset($removed[(int) ($item->ID ?? 0)]));
    }
}
