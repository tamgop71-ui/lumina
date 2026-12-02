<?php
declare(strict_types=1);

@set_time_limit(0);
@ini_set('memory_limit', '192M');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/deploy.php';

file_put_contents('php://stderr', "[LUMINA DEPLOY WORKER] Started (owner-only test mode, bundled=" . (is_file(BUNDLED_FORUM_ZIP) ? 'OK' : 'MISSING') . ")." . PHP_EOL);

while (true) {
    @file_put_contents('/tmp/worker_hb.txt', (string)time());

    try {
        processNextDeployJob();
    } catch (Throwable $e) {
        file_put_contents('php://stderr', "[DEPLOY WORKER ERR] " . $e->getMessage() . PHP_EOL);
    }

    sleep(2);
}
