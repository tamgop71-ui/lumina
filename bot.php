<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/guides.php';
require_once __DIR__ . '/ai.php';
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
    exit('LUMINA Auto-Deploy v5 AI Bot is running.');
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

// Поддержка message_event (если когда-нибудь включат callback-кнопки)
if ($data['type'] === 'message_event') {
    $ev = $data['object'] ?? [];
    $fromId = (int)($ev['user_id'] ?? 0);
    $peerId = (int)($ev['peer_id'] ?? 0);
    $evId   = (string)($ev['event_id'] ?? '');
    if ($evId !== '' && $fromId > 0 && $peerId > 0) {
        vkApi('messages.sendMessageEventAnswer', [
            'event_id' => $evId,
            'user_id'  => $fromId,
            'peer_id'  => $peerId,
        ]);
    }
    exit('ok');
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

// Навигационные команды всегда работают (даже если открыта сессия ИИ или мастера)
$navRegex = '/^[!\/\.]?(меню|начать|start|привет|помощь|help|статус|status|гайды|гайд|guides|ии|ai|ии_сброс|дизайн|баннер|дизайн_пресет|залить|повтор|админка|admin|бд|db|заливка|deploy|новое)(?:\s+(.*))?$/isu';

$isNavCmd = false;
if ($cleanText !== '' && preg_match($navRegex, $cleanText, $mNav)) {
    $firstWord = mb_strtolower($mNav[1]);
    $hasPrefix = preg_match('/^[!\/\.]/u', $cleanText) === 1;
    // Внутри активного диалога ИИ/мастера срабатываем на навигацию только если есть префикс (!), нажата кнопка или это "меню"
    if ($isButtonCmd || $hasPrefix || !hasActiveDeploySession($fromId) || in_array($firstWord, ['меню', 'отмена'], true)) {
        $isNavCmd = true;
    }
}

// Если это НЕ навигационная команда и есть активная сессия — отдаём в обработчик сессии
if (!$isNavCmd && $peerId < 2000000000 && $cleanText !== '' && hasActiveDeploySession($fromId)) {
    if (handleDeploySessionInput($fromId, $cleanText)) {
        exit('ok');
    }
}

// Если нажаты служебные кнопки мастера (!заливка_отмена, !заливка_без_бд, !пропустить_админку)
if (in_array(mb_strtolower($cleanText), ['!заливка_отмена', '!заливка_без_бд', '!пропустить_админку'], true)) {
    if (handleDeploySessionInput($fromId, $cleanText)) {
        exit('ok');
    }
}

// Обработка команд навигации
if ($isNavCmd && preg_match($navRegex, $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    switch ($cmd) {
        case 'новое':
            // Принудительно создать свежее окно-панель внизу чата
            clearDeploySession($fromId);
            uiRender(
                $peerId,
                "✦ ── LUMINA • ПАНЕЛЬ УПРАВЛЕНИЯ v5 ── ✦\n\n"
                . "🔒 Режим теста: доступ только у вас (ID {$fromId})\n"
                . "✨ Все меню и шаги теперь редактируются в этом одном сообщении!\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Выберите нужный раздел кнопкой ниже:",
                getMainMenuKeyboard($fromId),
                true
            );
            exit('ok');

        case 'залить':
            startDeploySession($fromId, false);
            exit('ok');

        case 'повтор':
            startDeploySession($fromId, true);
            exit('ok');

        case 'админка':
        case 'admin':
            startAdminGrantSession($fromId, cleanDomainInput($args));
            exit('ok');

        case 'бд':
        case 'db':
            startDbTestSession($fromId);
            exit('ok');

        case 'гайды':
        case 'guides':
            clearDeploySession($fromId);
            showGuidesMenu($peerId);
            exit('ok');

        case 'гайд':
            clearDeploySession($fromId);
            showHostGuide($peerId, $args);
            exit('ok');

        case 'ии':
        case 'ai':
            if ($args !== '') {
                updateDeploy(function (array &$st) use ($fromId): void {
                    $st['sessions'][(string)$fromId] = ['mode' => 'ai_chat', 'step' => 'ask', 'updated_at' => time()];
                });
                handleAiAssistantQuestion($peerId, $fromId, $args);
            } else {
                startAiChatSession($fromId);
            }
            exit('ok');

        case 'ии_сброс':
            clearAiHistory($fromId);
            startAiChatSession($fromId);
            exit('ok');

        case 'дизайн':
        case 'баннер':
            if ($args !== '') {
                updateDeploy(function (array &$st) use ($fromId): void {
                    $st['sessions'][(string)$fromId] = ['mode' => 'ai_design', 'step' => 'prompt', 'updated_at' => time()];
                });
                handleAiDesignGenerate($peerId, $args);
            } else {
                startAiDesignSession($fromId);
            }
            exit('ok');

        case 'дизайн_пресет':
            $presets = [
                'fire' => 'Администратор, огненный красно-оранжевый градиент, свечение и плавная анимация',
                'ice'  => 'Основатель, зимний ледяной голубой градиент, эффект стекла и морозное свечение',
                'neon' => 'Разработчик, неоновый фиолетово-бирюзовый киберпанк, яркое свечение',
                'gold' => 'VIP, королевский золотой градиент, блеск и премиальная обводка',
            ];
            $desc = $presets[mb_strtolower($args)] ?? $presets['neon'];
            updateDeploy(function (array &$st) use ($fromId): void {
                $st['sessions'][(string)$fromId] = ['mode' => 'ai_design', 'step' => 'prompt', 'updated_at' => time()];
            });
            handleAiDesignGenerate($peerId, $desc);
            exit('ok');

        case 'статус':
        case 'status':
            clearDeploySession($fromId);
            sendDeployStatus($peerId, $fromId);
            exit('ok');

        case 'заливка':
        case 'deploy':
            clearDeploySession($fromId);
            $p = preg_split('/\s+/u', $args, 2);
            $sub = mb_strtolower((string)($p[0] ?? ''));
            $val = trim((string)($p[1] ?? ''));
            if (in_array($sub, ['тест', 'test', 'старт', 'start'], true)) {
                startDeploySession($fromId, false);
            } else {
                handleDeployExtraCommand($sub, $val, $peerId, $fromId, $msg);
            }
            exit('ok');

        case 'помощь':
        case 'help':
            clearDeploySession($fromId);
            uiRender(
                $peerId,
                "✦ ── LUMINA • СПРАВКА ПО КОМАНДАМ ── ✦\n\n"
                . "🚀 !залить — залить XenForo 2.2.0 + БД + суперадмин\n"
                . "⚡ !повтор — быстрый повтор на последний хост\n"
                . "👑 !админка [домен] — выдать полный доступ в АЦ через БД\n"
                . "🗄 !бд — проверить подключение к MySQL\n"
                . "📚 !гайды — пошаговые гайды по всем хостингам\n"
                . "🤖 !ии [вопрос] — ИИ-помощник по хостам и XenForo\n"
                . "🎨 !дизайн [описание] — ИИ-генератор баннера роли + CSS ника\n"
                . "📊 !статус — архив, драйвер БД и история\n"
                . "🔄 !новое — отправить свежее окно меню внизу чата",
                getMainMenuKeyboard($fromId)
            );
            exit('ok');

        default:
            clearDeploySession($fromId);
            uiRender(
                $peerId,
                "✦ ── LUMINA • ПАНЕЛЬ УПРАВЛЕНИЯ v5 ── ✦\n\n"
                . "🔒 Режим теста: доступ только у вас (ID {$fromId})\n"
                . "✨ Все экраны редактируются в одном сообщении (без спама)\n"
                . "🚀 Автосборщик XenForo 2.2.0 + 📚 Гайды + 🤖 ИИ + 🎨 Дизайнер\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Выберите раздел кнопкой ниже:",
                getMainMenuKeyboard($fromId)
            );
            exit('ok');
    }
}

// Произвольный текст в ЛС без активной сессии -> мягко открываем меню в том же окне
if ($peerId < 2000000000) {
    uiRender(
        $peerId,
        "✦ ── LUMINA • ПАНЕЛЬ УПРАВЛЕНИЯ v5 ── ✦\n\nВыберите раздел кнопкой ниже (или напишите !новое, чтобы обновить окно внизу чата):",
        getMainMenuKeyboard($fromId)
    );
}

exit('ok');
