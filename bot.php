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
    exit('LUMINA Auto-Deploy Bot is running.');
}

$data = json_decode($rawInput, true);
if (!is_array($data) || empty($data['type'])) {
    http_response_code(200);
    exit('ok');
}

if ($data['type'] === 'confirmation') {
    exit(VK_CONFIRMATION_TOKEN);
}

if (VK_SECRET_KEY !== '' && (($data['secret'] ?? '') !== VK_SECRET_KEY)) {
    http_response_code(403);
    exit('invalid secret');
}

if ($data['type'] !== 'message_new') {
    exit('ok');
}

$msg    = $data['object']['message'] ?? [];
$peerId = (int)($msg['peer_id'] ?? 0);
$fromId = (int)($msg['from_id'] ?? 0);
$text   = trim((string)($msg['text'] ?? ''));

if ($peerId <= 0 || $fromId <= 0 || !isOwner($fromId)) {
    exit('ok');
}

$isButtonCmd = false;
if (!empty($msg['payload'])) {
    $payload = json_decode((string)$msg['payload'], true);
    if (!empty($payload['cmd']) && is_string($payload['cmd'])) {
        $text = trim($payload['cmd']);
        $isButtonCmd = true;
    }
}

$cleanText = (string)preg_replace('/^(?:\[club\d+\|[^\]]+\]|@club\d+)\s*,?\s*/iu', '', $text);

if ($peerId < 2000000000 && $cleanText !== '' && hasActiveDeploySession($fromId)) {
    $isDeployCtrl = in_array(mb_strtolower($cleanText), ['!заливка_отмена', '!заливка_без_бд', '!пропустить_админку'], true);
    $isEscapeCmd  = !$isButtonCmd && !$isDeployCtrl && preg_match('/^[!\/\.](статус|помощь|меню|заливка|админка)/iu', $cleanText);
    if (!$isEscapeCmd && handleDeploySessionInput($fromId, $cleanText)) {
        exit('ok');
    }
}

if ($cleanText !== '' && preg_match('/^[!\/\.]?(залить|тест|админка|admin|статус|status|помощь|help|меню|начать|start|привет|заливка|deploy)(?:\s+(.*))?$/isu', $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    switch ($cmd) {
        case 'залить':
        case 'тест':
            startDeploySession($fromId);
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Мастер заливки открыт у вас в ЛС.");
            }
            exit('ok');

        case 'админка':
        case 'admin':
            startAdminGrantSession($fromId, cleanDomainInput($args));
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Мастер выдачи полного доступа в админку открыт у вас в ЛС.");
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
                "✦ ── LUMINA • КОМАНДЫ БОТА ── ✦\n\n"
                . "🚀 !залить — залить XenForo 2.2.0 (в www/домен, без public)\n"
                . "👑 !админка [домен] — выдать полный доступ в АЦ через БД\n"
                . "📊 !статус — состояние архива, очереди и история\n"
                . "📦 !заливка архив [URL / .zip / сброс]\n"
                . "🗄 !заливка дамп [URL / .sql / сброс]\n"
                . "❌ !заливка_отмена — отменить текущий шаг",
                getMainMenuKeyboard()
            );
            exit('ok');

        default:
            sendMessage(
                $peerId,
                "✦ ── LUMINA • АВТОУСТАНОВКА XF 2.2.0 ── ✦\n\n"
                . "🔒 Режим теста: доступ только у вас (ID {$fromId})\n"
                . "📂 Заливка в www/домен (без public) + настройка БД и суперадмина\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Выберите действие кнопкой ниже:",
                getMainMenuKeyboard()
            );
            exit('ok');
    }
}

if ($peerId < 2000000000) {
    sendMessage(
        $peerId,
        "Нажмите «🚀 Залить XenForo 2.2.0» или «👑 Выдать админку (БД)».",
        getMainMenuKeyboard()
    );
}

exit('ok');
