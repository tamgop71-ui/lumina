<?php
declare(strict_types=1);

@set_time_limit(0);
@ini_set('memory_limit', '192M');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/deploy.php';

$pdoOk = extension_loaded('pdo_mysql') ? 'OK' : 'MISSING';
$zipOk = is_file(BUNDLED_FORUM_ZIP) ? 'OK' : 'MISSING';
file_put_contents('php://stderr', "[LUMINA PRO WORKER] Started (owner-only, bundled={$zipOk}, pdo_mysql={$pdoOk})." . PHP_EOL);

while (true) {
    @file_put_contents('/tmp/worker_hb.txt', (string)time());

    try {
        processNextDeployJob();
    } catch (Throwable $e) {
        file_put_contents('php://stderr', "[DEPLOY WORKER ERR] " . $e->getMessage() . PHP_EOL);
    }

    sleep(2);
}
