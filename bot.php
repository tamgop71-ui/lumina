<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/deploy.php';

$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');

if ($path === '/health' || $path === '/ping') {
    http_response_code(200);
    header('Content-Type: text/plain');
    exit('ok');
}

$rawInput = (string)file_get_contents('php://input');
if ($rawInput === '') {
    http_response_code(200);
    exit('LUMINA Auto-Deploy Test Bot is running.');
}

$data = json_decode($rawInput, true);
if (!is_array($data) || empty($data['type'])) {
    http_response_code(200);
    exit('ok');
}

// 1. Подтверждение сервера Callback API
if ($data['type'] === 'confirmation') {
    exit(VK_CONFIRMATION_TOKEN);
}

// 2. Проверка секретного ключа
if (VK_SECRET_KEY !== '' && (($data['secret'] ?? '') !== VK_SECRET_KEY)) {
    http_response_code(403);
    exit('invalid secret');
}

// 3. Обработка входящих сообщений
if ($data['type'] !== 'message_new') {
    exit('ok');
}

$msg    = $data['object']['message'] ?? [];
$peerId = (int)($msg['peer_id'] ?? 0);
$fromId = (int)($msg['from_id'] ?? 0);
$text   = trim((string)($msg['text'] ?? ''));

// ЖЁСТКАЯ БЛОКИРОВКА: бот отвечает ТОЛЬКО владельцу (для тестов, больше никому)
if ($peerId <= 0 || $fromId <= 0 || !isOwner($fromId)) {
    exit('ok');
}

// Обработка payload кнопок
$isButtonCmd = false;
if (!empty($msg['payload'])) {
    $payload = json_decode((string)$msg['payload'], true);
    if (!empty($payload['cmd']) && is_string($payload['cmd'])) {
        $text = trim($payload['cmd']);
        $isButtonCmd = true;
    }
}

$cleanText = (string)preg_replace('/^(?:\[club\d+\|[^\]]+\]|@club\d+)\s*,?\s*/iu', '', $text);

// Если владелец сейчас проходит мастер автозаливки в ЛС — перехватываем ввод
if ($peerId < 2000000000 && $cleanText !== '' && hasActiveDeploySession($fromId)) {
    $isDeployCtrl = in_array(mb_strtolower($cleanText), ['!заливка_отмена', '!заливка_без_бд'], true);
    $isEscapeCmd  = !$isButtonCmd && !$isDeployCtrl && preg_match('/^[!\/\.](статус|помощь|меню|заливка)/iu', $cleanText);
    if (!$isEscapeCmd && handleDeploySessionInput($fromId, $cleanText)) {
        exit('ok');
    }
}

// Команды владельца
if ($cleanText !== '' && preg_match('/^[!\/\.]?(залить|тест|статус|status|помощь|help|меню|начать|start|привет|заливка|deploy)(?:\s+(.*))?$/isu', $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    switch ($cmd) {
        case 'залить':
        case 'тест':
            startDeploySession($fromId);
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Мастер заливки XenForo 2.2.0 открыт у вас в ЛС (чтобы не светить FTP-пароли в беседе).");
            }
            exit('ok');

        case 'статус':
        case 'status':
            sendDeployStatus($peerId);
            exit('ok');

        case 'заливка':
        case 'deploy':
            $p = preg_split('/\s+/u', $args, 2);
            $sub = mb_strtolower((string)($p[0] ?? ''));
            $val = trim((string)($p[1] ?? ''));
            if (in_array($sub, ['тест', 'test', 'старт', 'start'], true)) {
                startDeploySession($fromId);
                if ($peerId > 2000000000) {
                    sendMessage($peerId, "📩 Мастер заливки открыт у вас в ЛС.");
                }
            } else {
                handleDeployExtraCommand($sub, $val, $peerId, $msg);
            }
            exit('ok');

        case 'помощь':
        case 'help':
            sendMessage(
                $peerId,
                "⚙️ Тестовый бот автозаливки LUMINA (доступ только у вас)\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "• !залить (или кнопка ниже) — запустить заливку XenForo 2.2.0 на хостинг\n"
                . "• !статус — проверить архив, очередь и последние заливки\n"
                . "• !заливка архив [URL или .zip] — заменить архив форума\n"
                . "• !заливка архив сброс — вернуть встроенный XenForo 2.2.0\n"
                . "• !заливка дамп [URL или .sql] — добавить SQL-дамп (или сброс)\n"
                . "• !заливка_отмена — отменить текущий шаг мастера",
                getMainMenuKeyboard()
            );
            exit('ok');

        default:
            sendMessage(
                $peerId,
                "👋 Привет! Тестовый бот автозаливки **XenForo 2.2.0** готов к работе.\n"
                . "🔒 Доступ открыт только для вашего VK ID (`{$fromId}`), оплата отключена.\n\n"
                . "Нажмите кнопку ниже, чтобы залить форум на хостинг:",
                getMainMenuKeyboard()
            );
            exit('ok');
    }
}

// Если владелец написал что-то произвольное в ЛС — подсказываем меню
if ($peerId < 2000000000) {
    sendMessage($peerId, "Нажмите **«🚀 Залить XenForo 2.2.0»** или напишите `!помощь`.", getMainMenuKeyboard());
}

exit('ok');
