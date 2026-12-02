<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

$envOwners = trim((string)(getenv('OWNER_VK_ID') ?: '831772755'));
$ownerIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/[\s,;]+/', $envOwners)),
    fn($id) => $id > 0
)));
if (empty($ownerIds)) {
    $ownerIds = [831772755];
}
define('BOT_OWNER_IDS', $ownerIds);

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

function getMainMenuKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🚀 Залить XenForo 2.2.0', 'payload' => ['cmd' => '!залить'], 'color' => 'positive'],
        ],
        [
            ['label' => '👑 Выдать админку (БД)', 'payload' => ['cmd' => '!админка'], 'color' => 'primary'],
            ['label' => '📊 Статус', 'payload' => ['cmd' => '!статус'], 'color' => 'secondary'],
        ],
    ]);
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
        CURLOPT_TIMEOUT           => 6,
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
            CURLOPT_TIMEOUT           => 6,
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

function sendMessage(int $peerId, string $text, ?string $keyboard = null, array $extra = []): array {
    $params = [
        'peer_id'          => $peerId,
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
    return vkApi('messages.send', $params);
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
