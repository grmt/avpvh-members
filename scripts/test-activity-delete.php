<?php
/**
 * Tests AVPVH_DB::get_activity_delete_blockers() / delete_activity_if_unused()
 * with an in-memory fake $wpdb and filter stubs; no database, no real data.
 * Run: php scripts/test-activity-delete.php
 */

define('ABSPATH', __DIR__ . '/');
$GLOBALS['filters'] = [];
$GLOBALS['actions'] = [];
const THREE_PARTICIPANTS = '3 deelnemers';
const TWO_RATES = '2 tarieven';

function __($s) { return $s; }
function _n(...$args) { return $args[2] === 1 ? $args[0] : $args[1]; }
function add_filter($name, $fn) { $GLOBALS['filters'][$name][] = $fn; }
function has_filter($name) { return !empty($GLOBALS['filters'][$name]); }
function apply_filters($name, $value, ...$args) {
    foreach ($GLOBALS['filters'][$name] ?? [] as $fn) { $value = $fn($value, ...$args); }
    return $value;
}
function do_action($name, ...$args) { $GLOBALS['actions'][] = [$name, $args]; }

class Fake_Wpdb {
    public $prefix = 'wp_';
    public int $insert_id = 0;
    public array $activities = [];
    public array $activity_types = [];
    public array $participation = [];
    public array $deleted = [];
    public array $inserted = [];
    public function prepare($sql, ...$args) { return [$sql, $args]; }
    public function get_var($q) {
        if (is_array($q)) {
            [$sql, $args] = $q;
            if (str_contains($sql, 'avm_activity_participation')) {
                return count(array_filter($this->participation, fn($p) => $p === $args[0]));
            }
            if (str_contains($sql, 'avm_activities WHERE name')) {
                foreach ($this->activities as $a) {
                    if ($a->name === $args[0] && (int) $a->year === (int) $args[1]) {
                        return $a->id;
                    }
                }
            }
        }
        return null;
    }
    public function get_results($q) {
        $sql = is_array($q) ? $q[0] : (string) $q;
        if (str_contains($sql, 'registration_open = 1')) {
            return array_values(array_filter($this->activities, fn($a) => !empty($a->registration_open)));
        }
        if (str_contains($sql, 'FROM wp_avm_activity_types')) {
            return $this->activity_types;
        }
        return [];
    }
    public function get_row($q) {
        [, $args] = $q;
        return $this->activities[$args[0]] ?? null;
    }
    public function insert($table, $data) {
        $this->insert_id++;
        $this->inserted[] = [$table, $data];
        $this->activities[$this->insert_id] = (object) (['id' => $this->insert_id] + $data);
        return 1;
    }
    public function delete($table, $where) {
        $this->deleted[] = [$table, $where['id']];
        unset($this->activities[$where['id']]);
        return 1;
    }
}
function current_time(string $type): string { return '2026-03-05'; }

$wpdb = new Fake_Wpdb();
require_once __DIR__ . '/../includes/class-db.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) { $failures++; }
}
function reset_fixture(): void {
    global $wpdb;
    $wpdb->activities = [
        1 => (object) ['id' => 1, 'name' => 'T-shirt', 'year' => 2026, 'type_name' => ''],
        2 => (object) ['id' => 2, 'name' => 'Kamp', 'year' => 2026, 'type_name' => 'Kamp'],
    ];
    $wpdb->participation = [2, 2, 2];
    $wpdb->deleted = [];
    $GLOBALS['actions'] = [];
}

// Without avpvh-bookkeeping loaded: only participation counts.
reset_fixture();
check('unused activity has no blockers', AVPVH_DB::get_activity_delete_blockers(1) === []);
check('participants block', AVPVH_DB::get_activity_delete_blockers(2) === [THREE_PARTICIPANTS]);
check('blocked delete returns reasons', AVPVH_DB::delete_activity_if_unused(2) === [THREE_PARTICIPANTS]);
check('blocked delete deletes nothing', $wpdb->deleted === [] && isset($wpdb->activities[2]));
check('unused delete succeeds', AVPVH_DB::delete_activity_if_unused(1) === []);
check('only the activity row is deleted', $wpdb->deleted === [['wp_avm_activities', 1]]);
check('avpvh_activity_deleted fired', ($GLOBALS['actions'][0][0] ?? '') === 'avpvh_activity_deleted' && $GLOBALS['actions'][0][1][0] === 1);
check('missing activity is reported, not deleted', AVPVH_DB::delete_activity_if_unused(99) === ['Activiteit niet gevonden.'] && count($wpdb->deleted) === 1);

// avpvh-bookkeeping loaded but without the filter: never delete.
define('AVBK_PLUGIN_DIR', '/fixture/');
reset_fixture();
$blockers = AVPVH_DB::get_activity_delete_blockers(1);
check('old bookkeeping blocks', count($blockers) === 1 && str_contains($blockers[0], 'avpvh-bookkeeping'));
check('old bookkeeping: nothing deleted', AVPVH_DB::delete_activity_if_unused(1) !== [] && $wpdb->deleted === []);

// avpvh-bookkeeping answering the filter.
add_filter('avpvh_activity_delete_blockers', function ($blockers, $activity_id) {
    if ($activity_id === 1) { $blockers[] = TWO_RATES; }
    return $blockers;
});
reset_fixture();
check('filter receives activity id and adds reason', AVPVH_DB::get_activity_delete_blockers(1) === [TWO_RATES]);
check('filter reasons block the delete', AVPVH_DB::delete_activity_if_unused(1) === [TWO_RATES] && $wpdb->deleted === []);
check('reasons combine', AVPVH_DB::get_activity_delete_blockers(2) === [THREE_PARTICIPANTS]);
$wpdb->activities[3] = (object) ['id' => 3, 'name' => 'Leeg', 'year' => 2026, 'type_name' => ''];
check('bookkeeping says unused: deleted', AVPVH_DB::delete_activity_if_unused(3) === [] && $wpdb->deleted === [['wp_avm_activities', 3]]);

// Activity registration & default_show_on_site helpers
$wpdb->activity_types = [
    (object) ['id' => 2, 'name' => 'Weekend'],
    (object) ['id' => 7, 'name' => 'Contributie'],
];
check('default_show_on_site is true for Weekend, false for Contributie and unknown/zero',
    AVPVH_DB::default_show_on_site(2) && !AVPVH_DB::default_show_on_site(7) && !AVPVH_DB::default_show_on_site(99) && !AVPVH_DB::default_show_on_site(0));
check('is_registration_open respects flag, deadline and end_date',
    AVPVH_DB::is_registration_open((object) ['registration_open' => 1, 'registration_deadline' => '2026-03-10', 'end_date' => '2026-03-22'], '2026-03-05')
    && !AVPVH_DB::is_registration_open((object) ['registration_open' => 0, 'end_date' => '2026-03-22'], '2026-03-05')
    && !AVPVH_DB::is_registration_open((object) ['registration_open' => 1, 'registration_deadline' => '2026-03-01', 'end_date' => '2026-03-22'], '2026-03-05')
    && !AVPVH_DB::is_registration_open((object) ['registration_open' => 1, 'end_date' => '2026-03-04'], '2026-03-05'));
$wpdb->activities = [
    10 => (object) ['id' => 10, 'name' => 'Open weekend', 'year' => 2026, 'registration_open' => 1, 'registration_deadline' => '2026-03-10', 'end_date' => '2026-03-22'],
    11 => (object) ['id' => 11, 'name' => 'Verlopen weekend', 'year' => 2026, 'registration_open' => 1, 'registration_deadline' => '2026-03-01', 'end_date' => '2026-03-22'],
];
check('get_registration_activities returns only currently open activities',
    array_map(fn($a) => $a->id, AVPVH_DB::get_registration_activities('2026-03-05')) === [10]);
$new_id = AVPVH_DB::get_or_create_activity('Herfstweekend', 2026, 'Weert', '2026-10-02', '2026-10-04', 2, ['show_on_site' => 1, 'registration_open' => 1, 'registration_deadline' => '2026-09-20']);
check('get_or_create_activity persists extra registration and agenda fields',
    $new_id > 0 && $wpdb->activities[$new_id]->show_on_site === 1 && $wpdb->activities[$new_id]->registration_open === 1 && $wpdb->activities[$new_id]->registration_deadline === '2026-09-20');

echo $failures ? "$failures FAILED\n" : "All passed\n";
exit($failures ? 1 : 0);
