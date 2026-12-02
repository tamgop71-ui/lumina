<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

// Настройки ЮMoney (кошелёк 41001... и секретное слово HTTP-уведомлений)
define('YOOMONEY_WALLET', trim((string)(getenv('YOOMONEY_WALLET') ?: '')));
define('YOOMONEY_SECRET', trim((string)(getenv('YOOMONEY_SECRET') ?: '')));

// Настройки СБП (кнопка оплаты с подтверждением в 1 клик, 0% комиссии)
define('SBP_PHONE', trim((string)(getenv('SBP_PHONE') ?: '')));
define('SBP_BANK', trim((string)(getenv('SBP_BANK') ?: '')));
define('SBP_RECIPIENT', trim((string)(getenv('SBP_RECIPIENT') ?: '')));

// Владельцы бота (могут управлять рассылкой, триггерами и магазином)
$envOwners = trim((string)(getenv('OWNER_VK_ID') ?: '831772755,749573883'));
$ownerIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/[\s,;]+/', $envOwners)),
    fn($id) => $id > 0
)));
if (empty($ownerIds)) {
    $ownerIds = [831772755, 749573883];
}
define('BOT_OWNER_IDS', $ownerIds);

// Интервал рассылки по умолчанию: 1.5 часа = 90 минут = 5400 секунд
define('DEFAULT_BROADCAST_INTERVAL_SEC', max(60, (int)(getenv('BROADCAST_INTERVAL_SEC') ?: 5400)));
// Анти-спам задержка на срабатывание триггера в одном чате (секунд)
define('DEFAULT_TRIGGER_COOLDOWN_SEC', max(5, (int)(getenv('TRIGGER_COOLDOWN_SEC') ?: 120)));

// Каталоги хранения состояния и файлов плагинов
define('DATA_DIR', '/app/data');
define('PLUGINS_DIR', DATA_DIR . '/plugins');
define('DEPLOY_DIR', DATA_DIR . '/deploy');
define('FORUM_ZIP_URL', trim((string)(getenv('FORUM_ZIP_URL') ?: '')));
define('FORUM_SQL_URL', trim((string)(getenv('FORUM_SQL_URL') ?: '')));
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0777, true);
}
if (!is_dir(PLUGINS_DIR)) {
    @mkdir(PLUGINS_DIR, 0777, true);
}
if (!is_dir(DEPLOY_DIR)) {
    @mkdir(DEPLOY_DIR, 0777, true);
}

define('DEFAULT_PROMO_TEXT', <<<'TXT'
Запусти современный форум уже сегодня вместе с LUMINA 🚀
Качественный внешний вид и удобный функционал — лицо любого проекта. Мы берем на себя всю техническую рутину и дизайн по максимально доступным ценам.
Что мы предлагаем:
💎 Создание форума под ключ — 100 руб. (установка, базовая настройка, готовность к работе)
🎨 Стиль на заказ — 150 руб. (современный дизайн под тематику твоего проекта)
⚙️ Плагин на заказ — 200 руб. (нужный функционал, которого нет в паблике)
Дополнительная помощь — 50 руб.:
— Настройка прав, разделов и категорий с нуля;
— Создание стильных красок (ролей) для администрации и игроков/пользователей;
— Помощь в доработке и настройке уже существующего форума.
Не трать время на сложные мануалы — доверь работу нам.
👉 Ждем тебя в ЛС сообщества для обсуждения заказа!

Сообщество: https://m.vk.ru/club243796188
ТГК: https://t.me/luminaforum
TXT
);

define('DEFAULT_TRIGGERS', [
    'сделать форум',
    'куплю форум',
    'купить форум',
    'разработать форум',
    'ищу форум',
    'нужен форум',
    'создать форум',
    'заказать форум',
    'сделает форум',
    'сделайте форум',
    'форум под ключ',
    'форум сделать',
    'настроить форум',
    'настройка форума',
    'помощь с форумом',
    'стиль форума',
    'стиль для форума',
    'стиль на форум',
    'дизайн форума',
    'краски для форума',
    'краски на форум',
    'разработчик форума',
    'плагин',
    'нужен плагин',
    'сделать плагин',
    'написать плагин',
    'куплю плагин',
    'ищу плагин',
    'xenforo',
    'ксенфоро',
]);

function isOwner(int $vkId): bool {
    return in_array($vkId, BOT_OWNER_IDS, true);
}

function makeInlineKeyboard(array $rows): string {
    $vkRows = [];
    foreach ($rows as $row) {
        $vkRow = [];
        foreach ($row as $btn) {
            if (($btn['type'] ?? 'text') === 'open_link') {
                $vkRow[] = [
                    'action' => [
                        'type'  => 'open_link',
                        'link'  => (string)$btn['link'],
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

function getPromoKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🛒 Купить плагин', 'payload' => ['cmd' => '!магазин'], 'color' => 'positive'],
        ],
        [
            ['type' => 'open_link', 'link' => 'https://m.vk.ru/club243796188', 'label' => '💬 Заказать в ВК'],
            ['type' => 'open_link', 'link' => 'https://t.me/luminaforum', 'label' => '📢 Наш ТГК'],
        ],
    ]);
}

/**
 * Быстрый вызов VK API (HTTP/2 + IPv4 + TCP_NODELAY + авто-повтор)
 */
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

/**
 * Отправка сообщения в ВК
 */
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

/**
 * Нативный ответ (reply) на конкретное сообщение в беседе или ЛС
 */
function replyToMessage(int $peerId, int $cmid, string $text, ?string $keyboard = null): array {
    $extra = [];
    if ($cmid > 0) {
        $extra['forward'] = json_encode([
            'peer_id'                  => $peerId,
            'conversation_message_ids' => [$cmid],
            'is_reply'                 => true,
        ], JSON_UNESCAPED_UNICODE);
    }
    return sendMessage($peerId, $text, $keyboard, $extra);
}

/**
 * Загрузка документа (.zip и др.) на сервер ВК для отправки в сообщении
 */
function uploadDocToVkMessage(int $peerId, string $filePath, string $title): array {
    if (!is_file($filePath) || (int)@filesize($filePath) <= 0) {
        return ['attachment' => null, 'error' => 'Локальный файл плагина не найден на сервере.'];
    }

    $srv = vkApi('docs.getMessagesUploadServer', [
        'type'    => 'doc',
        'peer_id' => $peerId,
    ]);
    $uploadUrl = (string)($srv['response']['upload_url'] ?? '');
    if ($uploadUrl === '') {
        $code = (int)($srv['error']['error_code'] ?? 0);
        $msg  = (string)($srv['error']['error_msg'] ?? 'empty upload_url');
        return ['attachment' => null, 'error' => "docs.getMessagesUploadServer ({$code}): {$msg}"];
    }

    $ch = curl_init($uploadUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => ['file' => new CURLFile($filePath, 'application/octet-stream', $title)],
        CURLOPT_HTTPHEADER     => ['Expect:'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_NOSIGNAL       => 1,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    ]);
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $raw === '') {
        return ['attachment' => null, 'error' => "Ошибка загрузки файла в ВК: {$curlErr}"];
    }

    $up = json_decode((string)$raw, true);
    if (empty($up['file'])) {
        return ['attachment' => null, 'error' => 'Сервер ВК отклонил файл: ' . mb_substr((string)$raw, 0, 200)];
    }

    $saved = vkApi('docs.save', [
        'file'  => $up['file'],
        'title' => $title,
    ]);
    $doc = $saved['response']['doc'] ?? null;
    if (empty($doc['owner_id']) || empty($doc['id'])) {
        $code = (int)($saved['error']['error_code'] ?? 0);
        $msg  = (string)($saved['error']['error_msg'] ?? 'save failed');
        return ['attachment' => null, 'error' => "docs.save ({$code}): {$msg}"];
    }

    $att = "doc{$doc['owner_id']}_{$doc['id']}";
    if (!empty($doc['access_key'])) {
        $att .= "_{$doc['access_key']}";
    }
    return ['attachment' => $att, 'error' => null];
}

/**
 * Скачивание бинарного файла по URL (для сохранения прикреплённого плагина от владельца)
 */
function downloadFileBinary(string $url, string $destPath): bool {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 25,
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
