<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore

/**
 * English versions of Dutch pages (privacy statement, articles of
 * association, rules of procedure): a visitor who chose a language other
 * than Dutch or Limburgish sees the English page's title and content at the
 * Dutch page's address. The link is the post meta META on the Dutch page,
 * holding the ID of its English page; the English page carries its own
 * disclaimer.
 */
class AVPVH_Page_Translations {

    public const META = 'avpvh_english_page';

    /** Locales that read the Dutch page itself. */
    private const DUTCH_READERS = ['nl_NL', 'li_NL'];

    public function __construct() {
        // Before do_blocks (9), so the English blocks are rendered as usual.
        add_filter('the_content', [$this, 'filter_content'], 1);
        add_filter('the_title', [$this, 'filter_title'], 10, 2);
        add_filter('single_post_title', [$this, 'filter_document_title'], 10, 2);
    }

    /** The published English page for $post_id when this visitor gets it, or null. */
    public static function english_for(int $post_id): ?WP_Post {
        if (in_array(determine_locale(), self::DUTCH_READERS, true)) {
            return null;
        }
        $english_id = (int) get_post_meta($post_id, self::META, true);
        $english    = $english_id > 0 ? get_post($english_id) : null;
        return $english instanceof WP_Post && $english->post_status === 'publish' ? $english : null;
    }

    public function filter_content(string $content): string {
        $post_id = (int) get_the_ID();
        if (!is_singular() || $post_id === 0 || $post_id !== (int) get_queried_object_id()) {
            return $content;
        }
        $english = self::english_for($post_id);
        return $english ? $english->post_content : $content;
    }

    public function filter_title(string $title, int $post_id = 0): string {
        if (is_admin() || $post_id === 0 || !is_singular() || $post_id !== (int) get_queried_object_id()) {
            return $title;
        }
        $english = self::english_for($post_id);
        return $english ? $english->post_title : $title;
    }

    /** The page title in the browser tab. */
    public function filter_document_title(string $title, WP_Post $post): string {
        $english = self::english_for((int) $post->ID);
        return $english ? $english->post_title : $title;
    }
}
