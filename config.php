<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

// Доступ строго только для владельца (по умолчанию 831772755)
$envOwners = trim((string)(getenv('OWNER_VK_ID') ?: '831772755'));
$ownerIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/[\s,;]+/', $envOwners)),
    fn($id) => $id > 0
)));
if (empty($ownerIds)) {
    $ownerIds = [831772755];
}
define('BOT_OWNER_IDS', $ownerIds);

// Настройки ИИ (Groq / OpenRouter / OpenAI / DeepSeek — опционально, без ключа работает резерв)
define('AI_API_KEY', trim((string)(getenv('AI_API_KEY') ?: '')));
define('AI_API_URL', trim((string)(getenv('AI_API_URL') ?: '')));
define('AI_MODEL', trim((string)(getenv('AI_MODEL') ?: '')));

define('DATA_DIR', '/app/data');
define('DEPLOY_DIR', DATA_DIR . '/deploy');
define('BUNDLED_FORUM_ZIP', __DIR__ . '/assets/forum.zip');
define('BUNDLED_FORUM_LABEL', 'xenforo 2.2.0.zip');

define('FORUM_ZIP_URL', trim((string)(getenv('FORUM_ZIP_URL') ?: '')));
define('FORUM_SQL_URL', trim((string)(getenv('FORUM_SQL_URL') ?: '')));

if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0777, true);
}
if (!is_dir(DEPLOY_DIR)) {
    @mkdir(DEPLOY_DIR, 0777, true);
}

function isOwner(int $vkId): bool {
    return in_array($vkId, BOT_OWNER_IDS, true);
}

function makeInlineKeyboard(array $rows): string {
    $vkRows = [];
    foreach ($rows as $row) {
        $vkRow = [];
        foreach ($row as $btn) {
            if (($btn['type'] ?? 'text') === 'open_link') {
                $link = trim((string)$btn['link']);
                if (!preg_match('#^https?://#i', $link)) {
                    $link = 'https://' . ltrim($link, '/');
                }
                $vkRow[] = [
                    'action' => [
                        'type'  => 'open_link',
                        'link'  => $link,
                        'label' => mb_substr((string)$btn['label'], 0, 40),
                    ],
                ];
            } else {
                $item = [
                    'action' => [
                        'type'    => 'text',
                        'label'   => mb_substr((string)$btn['label'], 0, 40),
                        'payload' => json_encode($btn['payload'] ?? [], JSON_UNESCAPED_UNICODE),
                    ],
                ];
                if (!empty($btn['color'])) {
                    $item['color'] = (string)$btn['color'];
                }
                $vkRow[] = $item;
            }
        }
        if (!empty($vkRow)) {
            $vkRows[] = $vkRow;
        }
    }
    return json_encode(['inline' => true, 'buttons' => $vkRows], JSON_UNESCAPED_UNICODE);
}

function vkApi(string $method, array $params = []): array {
    static $ch = null;
    static $lastUsed = 0;

    $params['access_token'] = VK_GROUP_TOKEN;
    $params['v'] = VK_API_VERSION;
    $url = 'https://api.vk.com/method/' . $method;

    $now = time();
    if ($ch === null || ($now - $lastUsed) > 45) {
        if ($ch !== null) curl_close($ch);
        $ch = curl_init();
    }
    $lastUsed = $now;

    curl_setopt_array($ch, [
        CURLOPT_URL               => $url,
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => http_build_query($params),
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_CONNECTTIMEOUT    => 2,
        CURLOPT_TIMEOUT           => 8,
        CURLOPT_NOSIGNAL          => 1,
        CURLOPT_TCP_NODELAY       => 1,
        CURLOPT_DNS_CACHE_TIMEOUT => 3600,
        CURLOPT_IPRESOLVE         => CURL_IPRESOLVE_V4,
        CURLOPT_HTTP_VERSION      => CURL_HTTP_VERSION_2_0,
        CURLOPT_ENCODING          => '',
    ]);

    $res = curl_exec($ch);
    if ($res === false) {
        curl_close($ch);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL               => $url,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => http_build_query($params),
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT    => 3,
            CURLOPT_TIMEOUT           => 8,
            CURLOPT_NOSIGNAL          => 1,
            CURLOPT_IPRESOLVE         => CURL_IPRESOLVE_V4,
        ]);
        $res = curl_exec($ch);
    }

    if ($res === false) {
        return ['error' => ['error_code' => -1, 'error_msg' => 'Network error']];
    }
    return json_decode((string)$res, true) ?? [];
}

// ==========================================================
// SINGLE-MESSAGE UI ENGINE (редактирование 1 сообщения вместо спама)
// ==========================================================

function uiPanelsFilePath(): string {
    return DATA_DIR . '/ui_panels.json';
}

function loadUiPanels(): array {
    $file = uiPanelsFilePath();
    if (!is_file($file)) return [];
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function saveUiPanel(int $peerId, int $cmid, int $msgId): void {
    $lock = DATA_DIR . '/ui_panels.lock';
    $fp = @fopen($lock, 'c+');
    if ($fp) @flock($fp, LOCK_EX);

    $panels = loadUiPanels();
    $panels[(string)$peerId] = [
        'cmid'   => $cmid,
        'msg_id' => $msgId,
        'ts'     => time(),
    ];
    $tmp = uiPanelsFilePath() . '.' . getmypid() . '.tmp';
    $json = json_encode($panels, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, uiPanelsFilePath());
    }

    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

function getUiPanel(int $peerId): ?array {
    $panels = loadUiPanels();
    $p = $panels[(string)$peerId] ?? null;
    if (!is_array($p)) return null;
    // В ВК сообщения можно редактировать в течение 24 часов
    if ((time() - (int)($p['ts'] ?? 0)) > 82800) {
        return null;
    }
    return $p;
}

/**
 * Прямая отправка сообщения (возвращает cmid и message_id)
 */
function sendMessageRaw(int $peerId, string $text, ?string $keyboard = null, array $extra = []): array {
    // Обрезаем до лимита ВК (4096 символов)
    if (mb_strlen($text) > 4050) {
        $text = mb_substr($text, 0, 4040) . "\n…(обрезано)";
    }
    $params = [
        'peer_ids'         => (string)$peerId,
        'message'          => $text,
        'random_id'        => random_int(1, PHP_INT_MAX),
        'dont_parse_links' => 1,
    ];
    if ($keyboard !== null) {
        $params['keyboard'] = $keyboard;
    }
    foreach ($extra as $k => $v) {
        $params[$k] = $v;
    }

    $res = vkApi('messages.send', $params);
    if (!empty($res['response'][0]) && is_array($res['response'][0])) {
        $item = $res['response'][0];
        $cmid  = (int)($item['conversation_message_id'] ?? 0);
        $msgId = (int)($item['message_id'] ?? 0);
        if ($cmid > 0 || $msgId > 0) {
            saveUiPanel($peerId, $cmid, $msgId);
        }
    }
    return $res;
}

/**
 * Умный рендер: редактирует существующее сообщение-панель бота,
 * а если его ещё нет или прошло >24ч — отправляет новое и запоминает его ID.
 */
function uiRender(int $peerId, string $text, ?string $keyboard = null, bool $forceNew = false): array {
    if (mb_strlen($text) > 4050) {
        $text = mb_substr($text, 0, 4040) . "\n…(обрезано)";
    }

    if (!$forceNew) {
        $panel = getUiPanel($peerId);
        if ($panel !== null) {
            $cmid  = (int)($panel['cmid'] ?? 0);
            $msgId = (int)($panel['msg_id'] ?? 0);

            $editParams = [
                'peer_id'                 => $peerId,
                'message'                 => $text,
                'dont_parse_links'        => 1,
                'keep_forward_messages'   => 0,
                'keep_snippets'           => 0,
            ];
            if ($keyboard !== null) {
                $editParams['keyboard'] = $keyboard;
            } else {
                // Очищаем старую клавиатуру, если новая не передана
                $editParams['keyboard'] = json_encode(['inline' => true, 'buttons' => []], JSON_UNESCAPED_UNICODE);
            }

            if ($cmid > 0) {
                $editParams['conversation_message_id'] = $cmid;
            } elseif ($msgId > 0) {
                $editParams['message_id'] = $msgId;
            }

            if (!empty($editParams['conversation_message_id']) || !empty($editParams['message_id'])) {
                $res = vkApi('messages.edit', $editParams);
                if (empty($res['error'])) {
                    return $res;
                }
                // Если cmid не сработал, пробуем message_id (для ЛС)
                if ($cmid > 0 && $msgId > 0) {
                    unset($editParams['conversation_message_id']);
                    $editParams['message_id'] = $msgId;
                    $res2 = vkApi('messages.edit', $editParams);
                    if (empty($res2['error'])) {
                        return $res2;
                    }
                }
            }
        }
    }

    return sendMessageRaw($peerId, $text, $keyboard);
}

/**
 * Алиас sendMessage -> теперь по умолчанию редактирует единое окно бота!
 */
function sendMessage(int $peerId, string $text, ?string $keyboard = null, array $extra = []): array {
    if (!empty($extra)) {
        return sendMessageRaw($peerId, $text, $keyboard, $extra);
    }
    return uiRender($peerId, $text, $keyboard, false);
}

function downloadFileBinary(string $url, string $destPath): bool {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_NOSIGNAL       => 1,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $data = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($data === false || $code < 200 || $code >= 300 || strlen((string)$data) === 0) {
        return false;
    }
    $tmp = $destPath . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $data) !== false) {
        return @rename($tmp, $destPath);
    }
    return false;
}
