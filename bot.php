<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/shop.php';

$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');

if ($path === '/health' || $path === '/ping') {
    http_response_code(200);
    header('Content-Type: text/plain');
    exit('ok');
}

// Маршрут для HTTP-уведомлений (вебхука) от ЮMoney
if ($path === '/yoomoney' || $path === '/yoomoney/') {
    handleYooMoneyWebhook();
    exit('ok');
}

$rawInput = (string)file_get_contents('php://input');
if ($rawInput === '') {
    http_response_code(200);
    exit('LUMINA Forum Bot is running.');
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
$cmid   = (int)($msg['conversation_message_id'] ?? 0);
$text   = trim((string)($msg['text'] ?? ''));

if ($peerId <= 0) {
    exit('ok');
}

// 3.1. Системные события беседы (приглашение / исключение самого бота)
if (!empty($msg['action']['type'])) {
    $actType = (string)$msg['action']['type'];
    $actMemberId = (int)($msg['action']['member_id'] ?? 0);

    if ($actType === 'chat_invite_user' && $actMemberId < 0 && $peerId > 2000000000) {
        registerChatIfNew($peerId);
        sendMessage($peerId, "✅ Бот LUMINA подключён к беседе!\nРассылка, триггеры и автомагазин плагинов активны.", getPromoKeyboard());
        exit('ok');
    }
    if ($actType === 'chat_kick_user' && $actMemberId < 0 && $peerId > 2000000000) {
        removeChatFromState($peerId);
        exit('ok');
    }
    exit('ok');
}

// Игнорируем сообщения от сообществ/ботов
if ($fromId <= 0) {
    exit('ok');
}

// Автоматически запоминаем каждую беседу, где есть бот
if ($peerId > 2000000000) {
    registerChatIfNew($peerId);
}

// 3.2. Обработка нажатий на inline-кнопки (payload)
$isButtonCmd = false;
if (!empty($msg['payload'])) {
    $payload = json_decode((string)$msg['payload'], true);
    if (!empty($payload['cmd']) && is_string($payload['cmd'])) {
        $text = trim($payload['cmd']);
        $isButtonCmd = true;
    }
}

// Убираем ведущее упоминание группы (@club... / [club...|...]), если команду вызвали через @
$cleanText = (string)preg_replace('/^(?:\[club\d+\|[^\]]+\]|@club\d+)\s*,?\s*/iu', '', $text);

// 3.2.5. Если пользователь в ЛС проходит мастер автозаливки форума — обрабатываем его шаг
if ($peerId < 2000000000 && $cleanText !== '' && hasActiveDeploySession($fromId)) {
    // Разрешаем владельцу вызывать админ-команды, кроме кнопок самой заливки
    $isDeployCtrl = in_array(mb_strtolower($cleanText), ['!заливка_отмена', '!заливка_без_бд'], true);
    $isOtherAdminCmd = isOwner($fromId) && !$isButtonCmd && !$isDeployCtrl && preg_match('/^[!\/\.](статус|помощь|заливка|товар|товары|магазин|сбп)/iu', $cleanText);
    if (!$isOtherAdminCmd && handleDeploySessionInput($fromId, $cleanText, $isButtonCmd)) {
        exit('ok');
    }
}

// 3.3. Публичные команды автомагазина (доступны всем пользователям!)
if ($cleanText !== '' && preg_match('/^[!\/\.]?(магазин|плагины|каталог|shop|купить|buy|заказ|order|сбп_оплата|сбп_оплатил)(?:\s+(.*))?$/isu', $cleanText, $sm)) {
    $sCmd  = mb_strtolower($sm[1]);
    $sArgs = trim((string)($sm[2] ?? ''));

    // Если в беседе кто-то просто написал слово "плагины" без префикса и не кнопкой — пусть отработает триггер, а не команда
    $hasPrefix = preg_match('/^[!\/\.]/u', $cleanText) === 1;
    if ($isButtonCmd || $hasPrefix || $peerId < 2000000000) {
        if (in_array($sCmd, ['магазин', 'плагины', 'каталог', 'shop'], true)) {
            showShopCatalog($peerId);
            exit('ok');
        }
        if (in_array($sCmd, ['купить', 'buy'], true)) {
            $prodId = (int)$sArgs;
            if ($prodId <= 0) {
                showShopCatalog($peerId);
            } else {
                startProductCheckout($peerId, $fromId, $prodId);
            }
            exit('ok');
        }
        if (in_array($sCmd, ['заказ', 'order'], true) && $sArgs !== '') {
            checkOrderStatus($peerId, $fromId, $sArgs);
            exit('ok');
        }
        if ($sCmd === 'сбп_оплата' && $sArgs !== '') {
            showSbpPaymentDetails($peerId, $fromId, $sArgs);
            exit('ok');
        }
        if ($sCmd === 'сбп_оплатил' && $sArgs !== '') {
            notifyOwnersSbpPaid($peerId, $fromId, $sArgs);
            exit('ok');
        }
    }
}

// Если в ЛС сообщества человек нажал «Начать» или написал «Привет» — показываем приветствие с кнопкой магазина
if ($peerId < 2000000000 && !$isButtonCmd && preg_match('/^(начать|start|привет|меню)$/iu', $cleanText)) {
    sendMessage($peerId, DEFAULT_PROMO_TEXT, getPromoKeyboard());
    exit('ok');
}

// 3.4. Команды управления (только для владельцев бота)
if (isOwner($fromId) && $cleanText !== '' && preg_match('/^[!\/\.]([\wа-яё]+)(?:\s+(.*))?$/isu', $cleanText, $m)) {
    $cmd  = mb_strtolower($m[1]);
    $args = trim((string)($m[2] ?? ''));

    // Сначала проверяем команды магазина и автозаливки
    if (handleShopAdminCommand($cmd, $args, $peerId, $fromId, $msg)) {
        exit('ok');
    }
    if (handleDeployAdminCommand($cmd, $args, $peerId, $fromId, $msg)) {
        exit('ok');
    }

    switch ($cmd) {
        case 'помощь':
        case 'help':
            sendMessage(
                $peerId,
                "⚙️ Команды управления ботом LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Рассылка и триггеры:\n"
                . "• !статус — состояние рассылки, ЮMoney и чаты\n"
                . "• !рассылка вкл / выкл / сейчас\n"
                . "• !интервал [минуты] — интервал рассылки (сейчас 90)\n"
                . "• !чат вкл / выкл | !чаты\n"
                . "• !триггеры | !триггер +фраза | !триггер -фраза\n"
                . "• !кд [секунды] | !текст [новый / сброс]\n\n"
                . "🛒 Автомагазин (СБП + ЮMoney):\n"
                . "• !сбп [+7... | Банк | Имя] — настроить реквизиты СБП\n"
                . "• !магазин — открыть витрину (как у покупателя)\n"
                . "• !товары — список всех товаров и их ID\n"
                . "• !товар +Название | Цена | Описание — добавить\n"
                . "• !товар файл [ID] (+ прикрепить .zip) — привязать файл\n"
                . "• !товар цена [ID] [сумма] — изменить цену\n"
                . "• !товар вкл / выкл / удалить [ID]\n"
                . "• !заказы — последние заказы и выручка\n"
                . "• !тестоплата [ID] — проверить автовыдачу без списания\n\n"
                . "🚀 Автозаливка форума на хостинг:\n"
                . "• !заливка — статус архива, дампа БД и очереди\n"
                . "• !заливка архив [URL] (или .zip) — задать архив форума\n"
                . "• !заливка дамп [URL] (или .sql) — задать дамп БД\n"
                . "• !заливка выдать [vk_id] / !заливка тест"
            );
            exit('ok');

        case 'статус':
        case 'status':
            $s = loadState();
            $shop = loadShop();
            $totalChats = count($s['chats']);
            $activeChats = count(array_filter($s['chats'], fn($c) => !empty($c['enabled'])));
            $intMin = (int)round(((int)$s['broadcast_interval_sec']) / 60);
            $lastTs = (int)($s['last_broadcast_at'] ?? 0);
            $nextIn = $lastTs > 0 ? max(0, ($lastTs + (int)$s['broadcast_interval_sec']) - time()) : 0;
            $nextMin = (int)ceil($nextIn / 60);
            $onOff = !empty($s['broadcast_enabled']) ? '🟢 ВКЛЮЧЕНА' : '🔴 ВЫКЛЮЧЕНА';
            $ymStatus = (YOOMONEY_WALLET !== '' && YOOMONEY_SECRET !== '') ? '🟢 Подключён' : '🔴 Не настроен';
            $sbpCfg = getSbpConfig($shop);
            $sbpStatus = $sbpCfg['enabled'] ? ('🟢 ' . $sbpCfg['bank']) : '🔴 Не настроен';

            sendMessage(
                $peerId,
                "📊 Статус бота LUMINA:\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "📢 Авто-рассылка: {$onOff}\n"
                . "⏱ Интервал: {$intMin} мин. (следующая через ~{$nextMin} мин.)\n"
                . "💬 Активных бесед: {$activeChats} из {$totalChats}\n"
                . "⚡ Триггеров: " . count($s['triggers']) . " (КД: {$s['trigger_cooldown_sec']} сек.)\n"
                . "⚡ СБП: {$sbpStatus} | 💳 ЮMoney: {$ymStatus}\n"
                . "🛒 Товаров: " . count($shop['products'] ?? []) . " | Продаж: " . (int)($shop['sales_total_count'] ?? 0) . " (" . formatPriceRub((float)($shop['sales_total_rub'] ?? 0)) . ")\n"
                . "📈 Рассылок: " . (int)($s['stats']['broadcasts_sent'] ?? 0) . " | Триггеров: " . (int)($s['stats']['triggers_fired'] ?? 0)
            );
            exit('ok');

        case 'рассылка':
        case 'broadcast':
            $sub = mb_strtolower($args);
            if (in_array($sub, ['сейчас', 'now', 'старт', 'go'], true)) {
                $res = runBroadcast(true);
                sendMessage($peerId, "✅ Рассылка выполнена!\n📤 Отправлено: {$res['sent']} | Ошибок: {$res['failed']}");
                exit('ok');
            }
            if (in_array($sub, ['вкл', 'on', '1'], true)) {
                updateState(function (array &$s): void { $s['broadcast_enabled'] = true; });
                sendMessage($peerId, "🟢 Авто-рассылка ВКЛЮЧЕНА.");
                exit('ok');
            }
            if (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateState(function (array &$s): void { $s['broadcast_enabled'] = false; });
                sendMessage($peerId, "🔴 Авто-рассылка ВЫКЛЮЧЕНА.");
                exit('ok');
            }
            sendMessage($peerId, "⚠️ Использование: !рассылка вкл / выкл / сейчас");
            exit('ok');

        case 'интервал':
        case 'interval':
            $mins = (int)$args;
            if ($mins < 5 || $mins > 1440) {
                sendMessage($peerId, "⚠️ Укажите интервал в минутах от 5 до 1440. Пример: !интервал 90");
                exit('ok');
            }
            updateState(function (array &$s) use ($mins): void {
                $s['broadcast_interval_sec'] = $mins * 60;
            });
            sendMessage($peerId, "⏱ Интервал авто-рассылки изменён на {$mins} мин.");
            exit('ok');

        case 'чат':
        case 'chat':
            if ($peerId <= 2000000000) {
                sendMessage($peerId, "ℹ️ Команда работает внутри беседы.");
                exit('ok');
            }
            $sub = mb_strtolower($args);
            if (in_array($sub, ['вкл', 'on', '1'], true)) {
                updateState(function (array &$s) use ($peerId): void {
                    $s['chats'][(string)$peerId] = ['enabled' => true, 'added_at' => time()];
                });
                sendMessage($peerId, "🟢 Рассылка в этой беседе ВКЛЮЧЕНА.");
            } elseif (in_array($sub, ['выкл', 'off', '0'], true)) {
                updateState(function (array &$s) use ($peerId): void {
                    $s['chats'][(string)$peerId] = ['enabled' => false, 'added_at' => time()];
                });
                sendMessage($peerId, "🔴 Рассылка в этой беседе ВЫКЛЮЧЕНА.");
            } else {
                sendMessage($peerId, "⚠️ Использование: !чат вкл / выкл");
            }
            exit('ok');

        case 'чаты':
        case 'chats':
            $s = loadState();
            if (empty($s['chats'])) {
                sendMessage($peerId, "💬 Бот ещё не добавлен ни в одну беседу.");
                exit('ok');
            }
            $lines = ["💬 Беседы бота (" . count($s['chats']) . "):"];
            foreach ($s['chats'] as $pidStr => $c) {
                $st = !empty($c['enabled']) ? '🟢' : '🔴';
                $short = (int)$pidStr - 2000000000;
                $lines[] = "{$st} #{$short} (peer_id: {$pidStr})";
            }
            sendMessage($peerId, implode("\n", $lines));
            exit('ok');

        case 'триггеры':
        case 'triggers':
            $s = loadState();
            $list = implode(', ', array_map(fn($t) => "«{$t}»", $s['triggers']));
            sendMessage($peerId, "⚡ Активные триггеры (" . count($s['triggers']) . "):\n{$list}\n\nДобавить: !триггер +фраза\nУдалить: !триггер -фраза");
            exit('ok');

        case 'триггер':
        case 'trigger':
            if (preg_match('/^\+\s*(.+)$/u', $args, $tm)) {
                $phrase = mb_strtolower(trim($tm[1]));
                if ($phrase !== '') {
                    updateState(function (array &$s) use ($phrase): void {
                        if (!in_array($phrase, $s['triggers'], true)) {
                            $s['triggers'][] = $phrase;
                        }
                    });
                    sendMessage($peerId, "✅ Триггер «{$phrase}» добавлен.");
                    exit('ok');
                }
            } elseif (preg_match('/^-\s*(.+)$/u', $args, $tm)) {
                $phrase = mb_strtolower(trim($tm[1]));
                updateState(function (array &$s) use ($phrase): void {
                    $s['triggers'] = array_values(array_filter(
                        $s['triggers'],
                        fn($t) => mb_strtolower((string)$t) !== $phrase
                    ));
                });
                sendMessage($peerId, "🗑 Триггер «{$phrase}» удалён.");
                exit('ok');
            }
            sendMessage($peerId, "⚠️ Формат:\n• !триггер +фраза\n• !триггер -фраза");
            exit('ok');

        case 'кд':
        case 'cd':
            $sec = (int)$args;
            if ($sec < 5 || $sec > 3600) {
                sendMessage($peerId, "⚠️ Укажите задержку в секундах от 5 до 3600. Пример: !кд 120");
                exit('ok');
            }
            updateState(function (array &$s) use ($sec): void {
                $s['trigger_cooldown_sec'] = $sec;
            });
            sendMessage($peerId, "⏱ Задержка между ответами на триггеры установлена: {$sec} сек.");
            exit('ok');

        case 'текст':
        case 'text':
            if ($args === '') {
                sendMessage($peerId, "⚠️ Использование: !текст [новый текст рассылки] или !текст сброс");
                exit('ok');
            }
            $newText = (mb_strtolower($args) === 'сброс') ? DEFAULT_PROMO_TEXT : $args;
            updateState(function (array &$s) use ($newText): void {
                $s['promo_text'] = $newText;
            });
            sendMessage($peerId, "✅ Текст рассылки и автоответа обновлён!");
            exit('ok');
    }
}

// 3.5. Проверка триггеров в обычных сообщениях (отвечаем reply на сообщение с триггером)
if ($text !== '' && !$isButtonCmd) {
    $state = loadState();
    $matched = matchTriggerPhrase($text, (array)($state['triggers'] ?? DEFAULT_TRIGGERS));
    if ($matched !== null) {
        $cdSec = (int)($state['trigger_cooldown_sec'] ?? DEFAULT_TRIGGER_COOLDOWN_SEC);
        if (!isTriggerOnCooldown($peerId, $cdSec)) {
            markTriggerCooldown($peerId);
            $promo = (string)($state['promo_text'] ?? DEFAULT_PROMO_TEXT);
            replyToMessage($peerId, $cmid, $promo, getPromoKeyboard());
            updateState(function (array &$s): void {
                $s['stats']['triggers_fired'] = (int)($s['stats']['triggers_fired'] ?? 0) + 1;
            });
            file_put_contents('php://stderr', "[TRIGGER] peer={$peerId} from={$fromId} matched=\"{$matched}\"" . PHP_EOL);
        }
    }
}

exit('ok');
