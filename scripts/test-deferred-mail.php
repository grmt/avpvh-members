<?php
declare(strict_types=1);

/**
 * AVPVH_Deferred_Mail: answer the browser first, then deliver in the same
 * request (PHP-FPM) or queue the job for WP-Cron. Each path ends in exit, so
 * the stubs throw to hand control back to the test.
 */
define('ABSPATH', __DIR__ . '/');
ini_set('error_log', '/dev/null');

final class Deferred_Exit extends Error {}

function wp_safe_redirect(string $url): void {
    $GLOBALS['events'][] = ['redirect', $url];
    if (!empty($GLOBALS['redirect_exits'])) {
        throw new Deferred_Exit('redirect');
    }
}
function wp_schedule_single_event(int $when, string $hook, array $args): bool {
    $GLOBALS['events'][] = ['schedule', $hook, $args];
    if (!empty($GLOBALS['schedule_exits'])) {
        throw new Deferred_Exit('schedule');
    }
    return $GLOBALS['schedule_ok'];
}
function check(string $label, bool $ok): void { echo ($ok ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL; if (!$ok) { exit(1); } }

require_once dirname(__DIR__) . '/includes/class-deferred-mail.php';

function run_deferred(): array {
    $GLOBALS['events'] = [];
    $deliver = static function (string $job): void {
        $GLOBALS['events'][] = ['deliver', $job];
        throw new Deferred_Exit('deliver');
    };
    try {
        AVPVH_Deferred_Mail::redirect('https://fixture.example.invalid/profiel/', 'fixture_hook', 'job-1', $deliver);
    } catch (Deferred_Exit) {
        return $GLOBALS['events'];
    }
    throw new RuntimeException('redirect() returned');
}

// Without PHP-FPM: queue the job first, then answer.
$redirect_exits = true;
$schedule_ok = true;
check('without fastcgi_finish_request the job is queued before the redirect', run_deferred() === [
    ['schedule', 'fixture_hook', ['job-1']],
    ['redirect', 'https://fixture.example.invalid/profiel/'],
]);
$schedule_ok = false;
check('a failed schedule still answers the browser', array_column(run_deferred(), 0) === ['schedule', 'redirect']);

// With PHP-FPM (declared only now, so the cases above ran without it).
if (!function_exists('fastcgi_finish_request')) {
    function fastcgi_finish_request(): bool { return $GLOBALS['fastcgi_ok']; }
}
$redirect_exits = false;
$schedule_ok = true;
$fastcgi_ok = true;
check('with PHP-FPM the browser is answered first and the mail is sent in the same request', run_deferred() === [
    ['redirect', 'https://fixture.example.invalid/profiel/'],
    ['deliver', 'job-1'],
]);
$fastcgi_ok = false;
$schedule_exits = true;
check('when the response cannot be finished early the job goes to WP-Cron instead', run_deferred() === [
    ['redirect', 'https://fixture.example.invalid/profiel/'],
    ['schedule', 'fixture_hook', ['job-1']],
]);
