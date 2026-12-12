<?php
declare(strict_types=1);

/** Address questions use live member names and reveal complete histories only to authorized staff. */
define('ABSPATH', __DIR__ . '/');
define('AVPVH_PLUGIN_DIR', dirname(__DIR__) . '/');
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-address-normalizer.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-avpvh-address-matcher.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-address-cleanup.php';
require_once AVPVH_PLUGIN_DIR . 'includes/class-admin.php';

function __($s, $domain = '') { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_html__($s, $domain = '') { return esc_html($s); }
function esc_attr__($s, $domain = '') { return esc_html($s); }
function esc_html_e($s, $domain = '') { echo esc_html($s); }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function _n($single, $plural, $count, $domain = '') { return $count === 1 ? $single : $plural; }
function wp_date($format, $time) { return gmdate($format, $time); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function avpvh_format_name($m, $style = '') { return trim($m->first_name . ' ' . $m->suffix . ' ' . $m->last_name); }
function add_action(...$args) {}
function add_filter(...$args) {}
function add_menu_page(...$args) {}
function add_submenu_page($parent, $title, $label, $cap, $slug, $callback) {
    $GLOBALS['menus'][$slug] = compact('cap', 'callback');
    return 'hook-' . $slug;
}
function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message, $args['response'] ?? 500); }
class AVPVH_Roles {
    public static bool $members = true;
    public static bool $history = true;
    public static function can_manage_members(): bool { return self::$members; }
    public static function can_view_address_history(): bool { return self::$history; }
    public static function __callStatic($name, $args): bool { return false; }
}
$wpdb = new class {
    public string $prefix = 'wp_';
    public array $rows = [];
    public int $reads = 0;
    public function get_results($sql): array { $this->reads++; return $this->rows; }
};
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { exit(1); }
}
function address(int $id, int $member, ?string $from, ?string $until, string $street = 'Fictieve Laan', array $extra = []): object {
    return (object) ($extra + ['id' => $id, 'member_id' => $member, 'first_name' => 'Fictief', 'suffix' => '', 'last_name' => 'Voorbeeld',
        'status' => 'active', 'street' => $street, 'house_number' => '7', 'house_number_addition' => 'B', 'postal_code' => '1234 AB',
        'city' => 'Teststad', 'country' => 'Nederland', 'valid_from' => $from, 'valid_until' => $until,
        'is_incorrect' => 0, 'incorrect_reason' => '']);
}

$older = address(1, 7, '1990-01-01', '2000-12-31', 'Oude Voorbeeldweg');
$long = address(2, 7, '2001-01-01', '2020-12-31', 'Lange Proefstraat');
$short = address(3, 7, '2010-07-01', '2010-07-10', 'Korte Testlaan');
$recent = address(4, 7, '2021-01-01', null, 'Nieuwe Voorbeeldweg');
$wrong = address(5, 8, null, '1999-12-31', '<script>Bronstraat</script>',
    ['is_incorrect' => 1, 'incorrect_reason' => '<b>Onleesbaar</b>', 'first_name' => '<i>Proefnaam</i>']);
$clean = address(6, 9, '2022-01-01', null);
$wpdb->rows = [$recent, $short, $older, $long, $wrong, $clean];
$cases = AVPVH_Address_Cleanup::find_review_cases();
check('historical overlap and known error are questions; clean member is omitted', array_keys($cases) === [7, 8]);
check('one read obtains names and whole histories', $wpdb->reads === 1);
check('history includes unaffected old and recent addresses in chronological order', array_column($cases[7]['addresses'], 'id') === [1,2,3,4]);
check('enclosed historical period is detected', count($cases[7]['overlaps']) === 1
    && $cases[7]['overlaps'][0]['left']->id === 2 && $cases[7]['overlaps'][0]['right']->id === 3);
check('unknown start and a known error are retained', count($cases[8]['incorrect']) === 1 && $cases[8]['addresses'][0]->valid_from === null);
check('inclusive dates detect a one-day overlap', count(AVPVH_Address_Cleanup::review_cases([
    address(11, 10, '2000-01-01', '2001-01-01'), address(12, 10, '2001-01-01', null),
])[10]['overlaps']) === 1);
check('consecutive periods have no question', AVPVH_Address_Cleanup::review_cases([
    address(11, 10, '2000-01-01', '2000-12-31'), address(12, 10, '2001-01-01', null),
]) === []);
check('never compare different people', AVPVH_Address_Cleanup::review_cases([
    address(11, 10, null, null), address(12, 11, null, null),
]) === []);

$admin = new AVPVH_Admin();
$admin->register_menus();
check('authorized staff has a reachable menu and callback', $GLOBALS['menus']['avpvh-address-review']['cap'] === 'read'
    && $GLOBALS['menus']['avpvh-address-review']['callback'] === [$admin, 'render_address_review']);
$_GET = ['member_id' => '7'];
ob_start();
$admin->render_address_review();
$html = (string) ob_get_clean();
if (getenv('AVPVH_ADDRESS_REVIEW_TEST_DUMP')) {
    file_put_contents(getenv('AVPVH_ADDRESS_REVIEW_TEST_DUMP'), $html);
}
check('questions have visible names and complete history', str_contains($html, 'Fictief  Voorbeeld')
    && str_contains($html, 'Oude Voorbeeldweg') && str_contains($html, 'Nieuwe Voorbeeldweg')
    && str_contains($html, 'Korte Testlaan') && str_contains($html, 'Lange Proefstraat'));
check('names, addresses and notes are escaped', str_contains($html, '&lt;i&gt;Proefnaam&lt;/i&gt;')
    && str_contains($html, '&lt;script&gt;Bronstraat&lt;/script&gt;') && str_contains($html, '&lt;b&gt;Onleesbaar&lt;/b&gt;'));
check('direct question link opens the requested history only', str_contains($html, 'id="persoon-7" open')
    && !str_contains($html, 'id="persoon-8" open'));
check('edit links expand the existing history section', str_contains($html, 'page=avpvh-member-detail&amp;id=7&amp;tab=contact&amp;section=addresses#avpvh-address-history'));
$document = new DOMDocument();
@$document->loadHTML($html);
$xpath = new DOMXPath($document);
check('native question control contains every history row', $xpath->query("//details[@id='persoon-7']/summary")->length === 1
    && $xpath->query("//details[@id='persoon-7']//tbody/tr")->length === 4);
check('only involved rows are highlighted', $xpath->query("//details[@id='persoon-7']//tr[@class='avpvh-address-review-attention']")->length === 2);
check('viewing questions offers no write form or inline script', !str_contains($html, '<form') && !str_contains($html, '<script'));

function render_page(): string {
    ob_start();
    try { include AVPVH_PLUGIN_DIR . 'admin/address-review.php'; return (string) ob_get_clean(); }
    catch (Throwable $e) { ob_end_clean(); throw $e; }
}
$_GET = ['member_id' => '99'];
$html = render_page();
check('resolved or missing question still links to that history', str_contains($html, 'Voor deze persoon staat geen adresvraag meer open.')
    && str_contains($html, 'id=99&amp;tab=contact&amp;section=addresses#avpvh-address-history'));
$wpdb->rows = [$clean];
$_GET = [];
check('resolved cases disappear and empty state is clear', str_contains(render_page(), 'Er staan geen adresvragen open.'));
$wpdb->rows = [$wrong];
check('single person count is readable', str_contains(render_page(), '1 persoon met een adresvraag.'));
foreach ([[false,true], [true,false], [false,false]] as [$members,$history]) {
    AVPVH_Roles::$members = $members;
    AVPVH_Roles::$history = $history;
    $reads = $wpdb->reads;
    $denied = false;
    try { render_page(); } catch (RuntimeException $e) { $denied = $e->getCode() === 403; }
    check('both permissions required before reading personal data: ' . (int) $members . '/' . (int) $history, $denied && $wpdb->reads === $reads);
    $admin->register_menus();
    check('unauthorized menu is not available through read capability', $GLOBALS['menus']['avpvh-address-review']['cap'] === 'manage_options');
}
echo "Address review tests: OK\n";
