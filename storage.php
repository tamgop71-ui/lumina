<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function stateFilePath(): string {
    return DATA_DIR . '/state.json';
}

function getDefaultState(): array {
    // Поддержка начального списка бесед через переменную TARGET_PEERS="2000000001,2000000002"
    $chats = [];
    $envPeers = trim((string)(getenv('TARGET_PEERS') ?: ''));
    if ($envPeers !== '') {
        foreach (preg_split('/[\s,;]+/', $envPeers) as $raw) {
            if ($raw === '' || !ctype_digit($raw)) continue;
            $pid = (int)$raw;
            if ($pid > 0 && $pid < 2000000000) $pid += 2000000000;
            if ($pid > 2000000000) {
                $chats[(string)$pid] = [
                    'enabled'  => true,
                    'added_at' => time(),
                ];
            }
        }
    }

    return [
        'broadcast_enabled'      => true,
        'broadcast_interval_sec' => DEFAULT_BROADCAST_INTERVAL_SEC,
        'last_broadcast_at'      => 0,
        'trigger_cooldown_sec'   => DEFAULT_TRIGGER_COOLDOWN_SEC,
        'promo_text'             => DEFAULT_PROMO_TEXT,
        'triggers'               => DEFAULT_TRIGGERS,
        'chats'                  => $chats,
        'stats'                  => [
            'broadcasts_sent' => 0,
            'triggers_fired'  => 0,
        ],
    ];
}

function loadState(): array {
    $file = stateFilePath();
    if (!is_file($file)) {
        $def = getDefaultState();
        saveState($def);
        return $def;
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return getDefaultState();
    }
    return array_merge(getDefaultState(), $data);
}

function saveState(array $state): void {
    $file = stateFilePath();
    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

/**
 * Безопасное атомарное обновление состояния под файловой блокировкой
 */
function updateState(callable $mutator): array {
    $lockFile = DATA_DIR . '/state.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp) @flock($fp, LOCK_EX);

    $state = loadState();
    $res = $mutator($state);
    if (is_array($res)) {
        $state = $res;
    }
    saveState($state);

    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
    return $state;
}

function registerChatIfNew(int $peerId): void {
    if ($peerId <= 2000000000) return;
    $state = loadState();
    $key = (string)$peerId;
    if (isset($state['chats'][$key])) return;

    updateState(function (array &$s) use ($key): void {
        if (!isset($s['chats'][$key])) {
            $s['chats'][$key] = [
                'enabled'  => true,
                'added_at' => time(),
            ];
        }
    });
}

function removeChatFromState(int $peerId): void {
    if ($peerId <= 2000000000) return;
    $key = (string)$peerId;
    updateState(function (array &$s) use ($key): void {
        unset($s['chats'][$key]);
    });
}

/**
 * Нормализация текста для надёжного поиска триггеров (регистр + ё->е + пробелы)
 */
function normalizeTextForTrigger(string $text): string {
    $t = mb_strtolower($text);
    $t = str_replace('ё', 'е', $t);
    $t = (string)preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);
    $t = (string)preg_replace('/\s+/u', ' ', $t);
    return trim($t);
}

/**
 * Проверяет, сработал ли какой-либо триггер из списка на текст сообщения
 */
function matchTriggerPhrase(string $text, array $triggers): ?string {
    $norm = normalizeTextForTrigger($text);
    if ($norm === '') return null;
    $padded = ' ' . $norm . ' ';

    foreach ($triggers as $rawTrg) {
        $trg = normalizeTextForTrigger((string)$rawTrg);
        if ($trg === '') continue;

        // Для одиночных слов (например "плагин") ищем по границе слова, чтобы не ловить случайные обрывки,
        // но ловить формы вроде "плагин", "плагины", "плагина", "плагинов"
        if (!str_contains($trg, ' ')) {
            if (preg_match('/(?:^|\s)' . preg_quote($trg, '/') . '/u', $norm)) {
                return (string)$rawTrg;
            }
        } else {
            if (str_contains($padded, ' ' . $trg . ' ') || str_contains($norm, $trg)) {
                return (string)$rawTrg;
            }
        }
    }
    return null;
}

function isTriggerOnCooldown(int $peerId, int $cooldownSec): bool {
    $f = "/tmp/lumina_cd_{$peerId}.txt";
    if (!is_file($f)) return false;
    $last = (int)@file_get_contents($f);
    return (time() - $last) < $cooldownSec;
}

function markTriggerCooldown(int $peerId): void {
    @file_put_contents("/tmp/lumina_cd_{$peerId}.txt", (string)time());
}

/**
 * Рассылка промо-сообщения во все активные беседы
 */
function runBroadcast(bool $manual = false): array {
    $state = loadState();
    $chats = $state['chats'] ?? [];
    $promo = (string)($state['promo_text'] ?? DEFAULT_PROMO_TEXT);
    $kb    = getPromoKeyboard();

    $sent = 0;
    $failed = 0;
    $disabledPeers = [];

    foreach ($chats as $pidStr => $info) {
        if (empty($info['enabled'])) continue;
        $pid = (int)$pidStr;
        if ($pid <= 2000000000) continue;

        $res = sendMessage($pid, $promo, $kb);
        if (empty($res['error'])) {
            $sent++;
        } else {
            $failed++;
            $code = (int)($res['error']['error_code'] ?? 0);
            // 917 / 945 / 7 / 15 — бота кикнули или закрыли доступ к чату
            if (in_array($code, [7, 15, 917, 945], true)) {
                $disabledPeers[] = $pidStr;
            }
            file_put_contents('php://stderr', "[BROADCAST ERR] peer={$pid} code={$code} msg=" . ($res['error']['error_msg'] ?? '') . PHP_EOL);
        }
        usleep(120000); // ~8 сообщений/сек — безопасно для лимитов VK API
    }

    updateState(function (array &$s) use ($sent, $disabledPeers): void {
        $s['last_broadcast_at'] = time();
        $s['stats']['broadcasts_sent'] = (int)($s['stats']['broadcasts_sent'] ?? 0) + $sent;
        foreach ($disabledPeers as $dp) {
            if (isset($s['chats'][$dp])) {
                $s['chats'][$dp]['enabled'] = false;
            }
        }
    });

    file_put_contents('php://stderr', "[BROADCAST] manual=" . ($manual ? '1' : '0') . " sent={$sent} failed={$failed}" . PHP_EOL);
    return ['sent' => $sent, 'failed' => $failed, 'disabled' => count($disabledPeers)];
}
