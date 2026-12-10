<?php
declare(strict_types=1);

/** AVPVH_Participation_Deletion: another plugin may refuse, and is told afterwards. Fictional ids only. */
define('ABSPATH', __DIR__ . '/');
class WP_Error {
    public function __construct(private string $code = '', private string $message = '') {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function __(string $text, string $domain = ''): string { return $text; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
    foreach ($GLOBALS['filters'][$hook] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
function do_action(string $hook, mixed ...$args): void { $GLOBALS['actions'][] = [$hook, $args]; }
class AVPVH_DB {
    public static function get_participation_by_id(int $id): ?object { return $GLOBALS['rows'][$id] ?? null; }
    public static function delete_participation(int $id): void { $GLOBALS['deleted'][] = $id; unset($GLOBALS['rows'][$id]); }
}
require_once dirname(__DIR__) . '/includes/class-participation-deletion.php';

$failures = 0;
function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '[ok]   ' : '[FAIL] ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}
function reset_state(): void {
    $GLOBALS['rows'] = [700 => (object) ['id' => 700, 'member_id' => 10, 'activity_id' => 50, 'nights' => 7]];
    $GLOBALS['filters'] = [];
    $GLOBALS['actions'] = [];
    $GLOBALS['deleted'] = [];
}

// 1. Nobody objects: the rows go, then the deleted action carries the ids.
reset_state();
$result = AVPVH_Participation_Deletion::delete(700);
check('deletes when nobody objects', $result === true && $GLOBALS['deleted'] === [700]);
check('fires avpvh_activity_participation_deleted with member, activity and participation id',
    $GLOBALS['actions'] === [['avpvh_activity_participation_deleted', [10, 50, 700]]]);

// 2. A plugin refuses (bookkeeping: money already paid): nothing is deleted or announced.
reset_state();
$GLOBALS['filters']['avpvh_activity_participation_delete_blocked'][] = static function ($blocked, object $participation) {
    return $participation->id === 700 ? new WP_Error('paid', 'Er is al € 140,00 betaald.') : $blocked;
};
$result = AVPVH_Participation_Deletion::delete(700);
check('a refusing plugin stops the delete', is_wp_error($result) && $GLOBALS['deleted'] === []);
check('its message reaches the caller', is_wp_error($result) && $result->get_error_message() === 'Er is al € 140,00 betaald.');
check('no deleted action after a refusal', $GLOBALS['actions'] === []);

// 3. A filter that lets it through (returns the false it got) does not block.
reset_state();
$GLOBALS['filters']['avpvh_activity_participation_delete_blocked'][] = static fn($blocked) => $blocked;
check('a filter returning false does not block', AVPVH_Participation_Deletion::delete(700) === true);

// 4. Unknown id: an error, nothing touched.
reset_state();
$result = AVPVH_Participation_Deletion::delete(999);
check('unknown participation gives an error', is_wp_error($result) && $result->get_error_code() === 'avpvh_participation_missing');
check('unknown participation deletes nothing', $GLOBALS['deleted'] === [] && $GLOBALS['actions'] === []);

echo $failures ? "$failures FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
