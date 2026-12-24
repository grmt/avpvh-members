<?php
declare(strict_types=1);

/**
 * Ad-hoc checks for AVPVH_DB::can_delete_identity(), the one rule behind
 * "Verwijder" on Ledendetail and on the member's own profile page.
 *
 * Run:
 *   php scripts/test-identity-delete-rule.php
 */

define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-db.php';

function check(string $label, mixed $actual, mixed $expected): void {
    echo ($actual === $expected ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
    if ($actual !== $expected) {
        echo '  expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL;
        exit(1);
    }
}

$identity = fn(int $id, bool $verified, bool $primary = false): object => (object) ['id' => $id, 'verified_at' => $verified ? '2026-01-01 00:00:00' : null, 'is_primary' => $primary ? 1 : 0];
$can = [AVPVH_DB::class, 'can_delete_identity'];

$one_verified = [$identity(1, true), $identity(2, false)];
check('unverified next to the only verified one can go', $can($one_verified, 2), true);
check('the only verified one stays', $can($one_verified, 1), false);
check('a verified one can go while another verified one remains', $can([$identity(1, true), $identity(2, true)], 1), true);
check('unverified when none is verified can go', $can([$identity(1, false)], 1), true);
$with_primary = [$identity(1, true, true), $identity(2, true), $identity(3, false)];
check('the primary one stays, even with another verified one', $can($with_primary, 1), false);
check('a verified non-primary one can go next to a verified primary', $can($with_primary, 2), true);
check('an unverified primary one stays too', $can([$identity(1, false, true), $identity(2, true)], 1), false);
check('a member administrator may remove the primary one', $can($with_primary, 1, true), true);
check('a member administrator may remove the only verified one', $can($one_verified, 1, true), true);
$with_alias = [$identity(1, true, true), (object) ['id' => 2, 'verified_at' => '2026-01-01', 'is_primary' => 0, 'alias_of' => 1]];
check('not even an administrator removes a parent before its alias', $can($with_alias, 1, true), false);
check('an administrator still cannot remove an unknown id', $can($one_verified, 9, true), false);
check('unknown id is refused', $can($one_verified, 9), false);

echo "Identity delete rule tests: OK\n";
