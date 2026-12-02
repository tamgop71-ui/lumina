<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

define('VK_API_VERSION', '5.199');
define('VK_GROUP_TOKEN', trim((string)(getenv('VK_GROUP_TOKEN') ?: '')));
define('VK_CONFIRMATION_TOKEN', trim((string)(getenv('VK_CONFIRMATION_TOKEN') ?: '')));
define('VK_SECRET_KEY', trim((string)(getenv('VK_SECRET_KEY') ?: '')));

// Владельцы бота (могут управлять рассылкой и триггерами)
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

// Каталог хранения состояния (чаты, триггеры, время последней рассылки)
define('DATA_DIR', '/app/data');
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0777, true);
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

function getPromoKeyboard(): string {
    return json_encode([
        'inline' => true,
        'buttons' => [[
            [
                'action' => [
                    'type'  => 'open_link',
                    'link'  => 'https://m.vk.ru/club243796188',
                    'label' => '💬 Заказать в ВК',
                ],
            ],
            [
                'action' => [
                    'type'  => 'open_link',
                    'link'  => 'https://t.me/luminaforum',
                    'label' => '📢 Наш ТГК',
                ],
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE);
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
        CURLOPT_TIMEOUT           => 5,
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
 * Отправка сообщения в ВК (с поддержкой нативного ответа на сообщение через forward)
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
