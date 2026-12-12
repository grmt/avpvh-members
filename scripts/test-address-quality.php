<?php
declare(strict_types=1);

/** Known incorrect source addresses survive flags, profile saves and corrections. */
define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-avpvh-address-normalizer.php';
require_once dirname(__DIR__) . '/includes/class-avpvh-address-matcher.php';
require_once dirname(__DIR__) . '/includes/class-db.php';

function current_time(string $format): string { return '2026-06-15'; }
function wp_date(string $format, int $timestamp): string { return gmdate($format, $timestamp); }
function get_current_user_id(): int { return 99; }
function wp_json_encode(mixed $value): string { return (string) json_encode($value); }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function check(string $label, bool $ok): void {
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) { exit(1); }
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public int $insert_id = 20;
    public array $rows = [];
    public array $audit = [];
    public bool $fail_update = false;
    public function prepare(string $sql, mixed ...$args): array { return [$sql, $args]; }
    public function get_var(array $query): string { return '1'; }
    public function get_row(array $query): ?object {
        [$sql, $args] = $query;
        if (str_contains($sql, 'WHERE id = %d AND member_id = %d')) {
            $row = $this->rows[$args[0]] ?? null;
            return $row && $row->member_id === $args[1] ? clone $row : null;
        }
        $rows = $this->get_results($query);
        return $rows[0] ?? null;
    }
    public function get_results(array $query): array {
        $rows = array_filter($this->rows, fn($r) => $r->member_id === $query[1][0]
            && ($r->valid_from === null || $r->valid_from <= current_time('Y-m-d'))
            && ($r->valid_until === null || $r->valid_until >= current_time('Y-m-d')));
        usort($rows, fn($a, $b) => strcmp((string) $b->valid_from, (string) $a->valid_from) ?: $b->id <=> $a->id);
        return array_map(fn($r) => clone $r, $rows);
    }
    public function update(string $table, array $fields, array $where, mixed ...$formats): int|false {
        if ($this->fail_update) { return false; }
        $row = $this->rows[$where['id']] ?? null;
        if (!$row || (isset($where['member_id']) && $row->member_id !== $where['member_id'])) { return 0; }
        foreach ($fields as $field => $value) { $row->$field = $value; }
        return 1;
    }
    public function insert(string $table, array $fields, mixed ...$formats): int {
        if (str_ends_with($table, 'audit_log')) {
            $this->audit[] = $fields;
        } else {
            $this->insert_id++;
            $this->rows[$this->insert_id] = (object) ($fields + ['id' => $this->insert_id,
                'valid_until' => null, 'is_incorrect' => 0, 'incorrect_reason' => '']);
        }
        return 1;
    }
    public function delete(string $table, array $where, mixed ...$formats): int { unset($this->rows[$where['id']]); return 1; }
};

$wpdb->rows[10] = (object) ['id' => 10, 'member_id' => 7, 'street' => 'Fictieve Proefstraat',
    'house_number' => '8', 'house_number_addition' => '', 'postal_code' => '1234 AB', 'city' => 'Teststad',
    'country' => 'Nederland', 'valid_from' => '2000-01-01', 'valid_until' => null, 'member_entered' => 0,
    'is_incorrect' => 0, 'incorrect_reason' => ''];
$source = clone $wpdb->rows[10];
check('admin can mark a known wrong address', AVPVH_DB::update_address(10, 7, '2000-01-01', null, true, '<b>Straat onleesbaar</b>'));
check('flag and sanitized reason stored', $wpdb->rows[10]->is_incorrect === 1 && $wpdb->rows[10]->incorrect_reason === 'Straat onleesbaar');
foreach (['street', 'house_number', 'postal_code', 'city', 'valid_from'] as $field) {
    check('marking preserves source ' . $field, $wpdb->rows[10]->$field === $source->$field);
}
check('quality change is audited for the right record', count($wpdb->audit) === 1
    && json_decode($wpdb->audit[0]['new_value'], true) === ['id' => 10, 'is_incorrect' => 1, 'reason' => 'Straat onleesbaar']);
check('wrong member cannot change the flag', !AVPVH_DB::update_address(10, 8, '2000-01-01', null, false));
check('ordinary date edit keeps the quality warning', AVPVH_DB::update_address(10, 7, '2000-01-01', null)
    && $wpdb->rows[10]->is_incorrect === 1 && count($wpdb->audit) === 1);
check('wrong latest address is not returned as reliable', AVPVH_DB::current_address(7) === null);
AVPVH_DB::confirm_address(10, 7);
check('board confirmation cannot override a known error', $wpdb->rows[10]->is_incorrect === 1 && AVPVH_DB::current_address(7) === null);

$fields = array_intersect_key((array) $source, array_flip(['street','house_number','house_number_addition','postal_code','city','country']));
$id = AVPVH_DB::add_member_address(7, $fields, true);
check('unchanged self-service save keeps the original marker', $id === 10 && count($wpdb->rows) === 1 && $wpdb->rows[10]->is_incorrect === 1);
$corrected = $fields;
$corrected['street'] = 'Fictieve Proefstr';
$id = AVPVH_DB::add_member_address(7, $corrected, true);
check('correction creates a new row instead of rewriting the source', $id !== 10 && count($wpdb->rows) === 2
    && $wpdb->rows[10]->street === $source->street && $wpdb->rows[10]->incorrect_reason === 'Straat onleesbaar');
check('source closes before correction, marker retained', $wpdb->rows[10]->valid_until === '2026-06-14' && $wpdb->rows[10]->is_incorrect === 1);
check('new self-service address still needs board confirmation', $wpdb->rows[$id]->member_entered === 1
    && !AVPVH_DB::addresses_grant_household($wpdb->rows[$id], $source));

// Even when source and correction start today, neither is lost or backdated.
$wpdb->rows = [10 => clone $source];
$wpdb->rows[10]->valid_from = '2026-06-15';
$wpdb->rows[10]->is_incorrect = 1;
$wpdb->rows[10]->incorrect_reason = 'Bronfout';
$id = AVPVH_DB::add_member_address(7, $corrected, true);
check('same-day correction retains the marked source', count($wpdb->rows) === 2 && $wpdb->rows[10]->street === $source->street
    && $wpdb->rows[10]->incorrect_reason === 'Bronfout' && $wpdb->rows[10]->valid_until === null);
check('latest same-day row is selected', AVPVH_DB::current_address(7)?->id === $id);
$wpdb->rows[$id]->is_incorrect = 1;
$wpdb->rows[10]->is_incorrect = 0;
check('known wrong latest row never falls back to an older row', AVPVH_DB::current_address(7) === null);
$wpdb->rows[10]->is_incorrect = 1;
$wpdb->fail_update = true;
$audit_count = count($wpdb->audit);
check('failed persistence never reports success or writes audit', !AVPVH_DB::update_address(10, 7, '2026-06-15', null, false)
    && $wpdb->rows[10]->is_incorrect === 1 && count($wpdb->audit) === $audit_count);
$wpdb->fail_update = false;
check('admin can clear a resolved error and its reason', AVPVH_DB::update_address(10, 7, '2026-06-15', null, false)
    && $wpdb->rows[10]->is_incorrect === 0 && $wpdb->rows[10]->incorrect_reason === '');
echo "Address quality tests: OK\n";
