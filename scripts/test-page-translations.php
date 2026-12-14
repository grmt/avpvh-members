<?php
declare(strict_types=1);

/**
 * Checks for AVPVH_Page_Translations: which visitors get the English
 * version of a Dutch page, and only for that page itself.
 *
 * Run:
 *   php scripts/test-page-translations.php
 */

define('ABSPATH', __DIR__ . '/');

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

class WP_Post {
    public function __construct(public int $ID, public string $post_title, public string $post_content, public string $post_status = 'publish') {}
}

$test_locale   = 'nl_NL';
$test_singular = true;
$test_admin    = false;
$test_queried  = 3;
$test_current  = 3;
$test_meta     = [3 => '30', 4 => '31', 5 => '99', 6 => '32'];
$test_posts    = [
    3  => new WP_Post(3, 'Privacyverklaring', '<p>Nederlands</p>'),
    30 => new WP_Post(30, 'Privacy statement', '<p>English</p>'),
    31 => new WP_Post(31, 'Draft', '<p>Draft</p>', 'draft'),
    32 => new WP_Post(32, 'Rules', '<p>Rules</p>'),
];
$test_filters = [];

function add_filter(string $hook, callable $cb, int $priority = 10, int $args = 1): void { $GLOBALS['test_filters'][$hook] = $priority; }
function determine_locale(): string { return $GLOBALS['test_locale']; }
function get_post_meta(int $id, string $key, bool $single = false): mixed { return $GLOBALS['test_meta'][$id] ?? ''; }
function get_post(int $id): ?WP_Post { return $GLOBALS['test_posts'][$id] ?? null; }
function is_singular(): bool { return $GLOBALS['test_singular']; }
function is_admin(): bool { return $GLOBALS['test_admin']; }
function get_the_ID(): int|false { return $GLOBALS['test_current']; }
function get_queried_object_id(): int { return $GLOBALS['test_queried']; }

require_once __DIR__ . '/../includes/class-page-translations.php';

$t = new AVPVH_Page_Translations();
check('content is swapped before blocks are rendered', ($test_filters['the_content'] ?? null) === 1);
check('titles are hooked', isset($test_filters['the_title'], $test_filters['single_post_title']));

check('Dutch visitors keep the Dutch page', $t->filter_content('<p>Nederlands</p>') === '<p>Nederlands</p>' && $t->filter_title('Privacyverklaring', 3) === 'Privacyverklaring');
$test_locale = 'li_NL';
check('Limburgish visitors keep the Dutch page', $t->filter_content('<p>Nederlands</p>') === '<p>Nederlands</p>');

foreach (['en_GB', 'en_US', 'de_DE', 'fr_FR', 'lb_LU'] as $locale) {
    $test_locale = $locale;
    check($locale . ' visitors get the English page', $t->filter_content('<p>Nederlands</p>') === '<p>English</p>' && $t->filter_title('Privacyverklaring', 3) === 'Privacy statement');
}
check('also in the browser tab', $t->filter_document_title('Privacyverklaring', $test_posts[3]) === 'Privacy statement');

$test_locale = 'de_DE';
$test_queried = $test_current = 4;
check('an English page that is not published is not shown', $t->filter_content('x') === 'x' && $t->filter_title('x', 4) === 'x');
$test_queried = $test_current = 5;
check('a link to a missing page is ignored', $t->filter_content('x') === 'x');
$test_queried = $test_current = 7;
check('a page without an English version stays as it is', $t->filter_content('x') === 'x' && $t->filter_document_title('x', new WP_Post(7, 'x', '')) === 'x');

$test_queried = 9;
$test_current = 3;
check('another page in a list is left alone', $t->filter_content('x') === 'x' && $t->filter_title('Privacyverklaring', 3) === 'Privacyverklaring');
$test_queried = $test_current = 3;
$test_singular = false;
check('an archive is left alone', $t->filter_content('x') === 'x' && $t->filter_title('x', 3) === 'x');
$test_singular = true;
$test_admin = true;
check('titles in wp-admin stay Dutch', $t->filter_title('Privacyverklaring', 3) === 'Privacyverklaring');
$test_admin = false;
check('a title call without a post is left alone', $t->filter_title('x') === 'x');
$test_current = false;
check('content outside a post is left alone', $t->filter_content('x') === 'x');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
