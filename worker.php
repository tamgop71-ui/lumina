<?php
declare(strict_types=1);

@set_time_limit(0);
@ini_set('memory_limit', '192M');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/deploy.php';

file_put_contents('php://stderr', "[LUMINA WORKER] Started (broadcast_interval=" . DEFAULT_BROADCAST_INTERVAL_SEC . "s, deploy_queue=ON)." . PHP_EOL);

while (true) {
    @file_put_contents('/tmp/worker_hb.txt', (string)time());

    // 1. Обработка очереди автозаливки форумов на хостинг клиентов
    try {
        processNextDeployJob();
    } catch (Throwable $e) {
        file_put_contents('php://stderr', "[DEPLOY WORKER ERR] " . $e->getMessage() . PHP_EOL);
    }

    // 2. Плановая рассылка по беседам раз в 1.5 часа
    try {
        $state = loadState();
        if (!empty($state['broadcast_enabled']) && !empty($state['chats'])) {
            $interval = max(60, (int)($state['broadcast_interval_sec'] ?? DEFAULT_BROADCAST_INTERVAL_SEC));
            $lastSent = (int)($state['last_broadcast_at'] ?? 0);
            $now = time();

            if ($lastSent === 0) {
                if ((string)(getenv('BROADCAST_ON_START') ?: '1') === '1') {
                    runBroadcast(false);
                } else {
                    updateState(function (array &$s) use ($now): void {
                        if ((int)($s['last_broadcast_at'] ?? 0) === 0) {
                            $s['last_broadcast_at'] = $now;
                        }
                    });
                }
            } elseif (($now - $lastSent) >= $interval) {
                runBroadcast(false);
            }
        }
    } catch (Throwable $e) {
        file_put_contents('php://stderr', "[LUMINA WORKER ERR] " . $e->getMessage() . PHP_EOL);
    }

    sleep(4);
}
