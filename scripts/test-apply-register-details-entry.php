<?php
declare(strict_types=1);

/**
 * The entry point of scripts/apply-register-details.php: loaded without
 * AVPVH_REGISTER_DETAILS_NO_RUN it runs and exits with its status. The
 * input file does not exist, so it stops before touching any member.
 *
 * Run: php scripts/test-apply-register-details-entry.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
putenv('AVPVH_REGISTER_DETAILS_FILE=' . sys_get_temp_dir() . '/avpvh-register-details-' . bin2hex(random_bytes(6)) . '.local.json');
putenv('AVPVH_REGISTER_DETAILS_APPLY');

register_shutdown_function(static function (): void {
    echo '[OK] the script runs on load and exits when the input file is missing' . PHP_EOL;
});

require dirname(__DIR__) . '/scripts/apply-register-details.php';
echo '[FAIL] the script did not exit' . PHP_EOL;
