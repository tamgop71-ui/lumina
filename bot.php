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
    exit('LUMINA Auto-Deploy PRO Bot is running.');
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

// Доступ строго только для владельца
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
    $isEscapeCmd  = !$isButtonCmd && !$isDeployCtrl && preg_match('/^[!\/\.](статус|помощь|меню|заливка|админка|бд|повтор)/iu', $cleanText);
    if (!$isEscapeCmd && handleDeploySessionInput($fromId, $cleanText)) {
        exit('ok');
    }
}

if ($cleanText !== '' && preg_match('/^[!\/\.]?(залить|повтор|тест|админка|admin|бд|db|статус|status|помощь|help|меню|начать|start|привет|заливка|deploy)(?:\s+(.*))?$/isu', $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    switch ($cmd) {
        case 'залить':
        case 'тест':
            startDeploySession($fromId, false);
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Мастер заливки открыт у вас в ЛС.");
            }
            exit('ok');

        case 'повтор':
            startDeploySession($fromId, true);
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Быстрый повтор открыт у вас в ЛС.");
            }
            exit('ok');

        case 'админка':
        case 'admin':
            startAdminGrantSession($fromId, cleanDomainInput($args));
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Мастер выдачи админки открыт у вас в ЛС.");
            }
            exit('ok');

        case 'бд':
        case 'db':
            startDbTestSession($fromId);
            if ($peerId > 2000000000) {
                sendMessage($peerId, "📩 Проверка БД открыта у вас в ЛС.");
            }
            exit('ok');

        case 'статус':
        case 'status':
            sendDeployStatus($peerId, $fromId);
            exit('ok');

        case 'заливка':
        case 'deploy':
            $p = preg_split('/\s+/u', $args, 2);
            $sub = mb_strtolower((string)($p[0] ?? ''));
            $val = trim((string)($p[1] ?? ''));
            if (in_array($sub, ['тест', 'test', 'старт', 'start'], true)) {
                startDeploySession($fromId, false);
                if ($peerId > 2000000000) {
                    sendMessage($peerId, "📩 Мастер заливки открыт у вас в ЛС.");
                }
            } else {
                handleDeployExtraCommand($sub, $val, $peerId, $fromId, $msg);
            }
            exit('ok');

        case 'помощь':
        case 'help':
            sendMessage(
                $peerId,
                "✦ ── LUMINA • КОМАНДЫ СБОРЩИКА ── ✦\n\n"
                . "🚀 !залить — залить и распаковать XenForo 2.2.0 + БД + суперадмин\n"
                . "⚡ !повтор — быстрый повтор на последний хост (ввести только пароль)\n"
                . "👑 !админка [домен] — выдать полный доступ в АЦ через БД\n"
                . "🗄 !бд — проверить подключение к MySQL за 2 секунды\n"
                . "📊 !статус — архив, драйвер БД, очередь и история\n"
                . "📦 !заливка архив [URL / .zip / сброс]\n"
                . "💾 !заливка дамп [URL / .sql / сброс]\n"
                . "✖ !заливка_отмена — отменить текущий шаг",
                getMainMenuKeyboard($fromId)
            );
            exit('ok');

        default:
            sendMessage(
                $peerId,
                "✦ ── LUMINA • АВТОСБОРЩИК XF 2.2.0 PRO ── ✦\n\n"
                . "🔒 Режим теста: доступ только у вас (ID {$fromId})\n"
                . "📂 Авто-поиск живого корня /www/домен (без public)\n"
                . "⚡ Авто-распаковка, чистка заглушек, .htaccess, БД и суперадмин\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Выберите действие кнопкой ниже:",
                getMainMenuKeyboard($fromId)
            );
            exit('ok');
    }
}

if ($peerId < 2000000000) {
    sendMessage(
        $peerId,
        "Выберите действие кнопкой ниже или напишите !помощь",
        getMainMenuKeyboard($fromId)
    );
}

exit('ok');
