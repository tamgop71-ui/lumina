<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/deploy.php';

function shopFilePath(): string {
    return DATA_DIR . '/shop.json';
}

function getDefaultShopState(): array {
    return [
        'next_product_id'   => 3,
        'products'          => [
            '1' => [
                'id'             => 1,
                'name'           => 'Тестовый плагин LUMINA',
                'price'          => 1,
                'description'    => 'Тестовый товар за 1 ₽ для проверки оплаты через ЮMoney и автоматической выдачи плагина.',
                'delivery_type'  => 'text',
                'delivery_value' => "✅ Тестовая оплата прошла успешно!\n\nЧтобы вместо этого текста покупателю автоматически приходил готовый .zip-архив плагина, прикрепите файл в ЛС бота с командой:\n!товар файл 1",
                'file_name'      => '',
                'active'         => true,
            ],
            '2' => [
                'id'             => 2,
                'name'           => 'Форум под ключ (автозаливка)',
                'price'          => 100,
                'description'    => 'После оплаты бот сам запросит данные FTP и установит готовый форум на ваш хостинг за 30 секунд.',
                'delivery_type'  => 'autodeploy',
                'delivery_value' => 'autodeploy',
                'file_name'      => '',
                'active'         => true,
            ],
        ],
        'sbp'               => [
            'phone'     => '',
            'bank'      => '',
            'recipient' => '',
        ],
        'orders'            => [],
        'sales_total_count' => 0,
        'sales_total_rub'   => 0.0,
    ];
}

function loadShop(): array {
    $file = shopFilePath();
    if (!is_file($file)) {
        $def = getDefaultShopState();
        saveShop($def);
        return $def;
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return getDefaultShopState();
    }
    return array_merge(getDefaultShopState(), $data);
}

function saveShop(array $shop): void {
    $file = shopFilePath();
    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($shop, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

function updateShop(callable $mutator): array {
    $lockFile = DATA_DIR . '/shop.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp) @flock($fp, LOCK_EX);

    $shop = loadShop();
    $res = $mutator($shop);
    if (is_array($res)) {
        $shop = $res;
    }
    saveShop($shop);

    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
    return $shop;
}

function formatPriceRub(float|int $price): string {
    $f = (float)$price;
    if (abs($f - round($f)) < 0.001) {
        return number_format($f, 0, '.', ' ') . ' ₽';
    }
    return number_format($f, 2, '.', ' ') . ' ₽';
}


function getSbpConfig(?array $shop = null): array {
    $shop = $shop ?? loadShop();
    $saved = is_array($shop['sbp'] ?? null) ? $shop['sbp'] : [];
    $phone = trim((string)($saved['phone'] ?? ''));
    $bank  = trim((string)($saved['bank'] ?? ''));
    $recip = trim((string)($saved['recipient'] ?? ''));

    if ($phone === '') $phone = SBP_PHONE;
    if ($bank === '')  $bank  = SBP_BANK;
    if ($recip === '') $recip = SBP_RECIPIENT;

    return [
        'enabled'   => ($phone !== '' && $bank !== ''),
        'phone'     => $phone,
        'bank'      => $bank,
        'recipient' => $recip,
    ];
}

function buildYooMoneyUrl(float $sum, string $label, string $paymentType = 'AC'): string {
    return 'https://yoomoney.ru/quickpay/confirm?' . http_build_query([
        'receiver'     => YOOMONEY_WALLET,
        'quickpay-form'=> 'button',
        'paymentType'  => $paymentType, // AC = банковская карта РФ, PC = кошелёк ЮMoney
        'sum'          => number_format($sum, 2, '.', ''),
        'label'        => $label,
    ]);
}

function getDeliveryBadge(array $p): string {
    return match ($p['delivery_type'] ?? 'text') {
        'local_file' => '📦 Файл: ' . ($p['file_name'] ?: 'plugin.zip'),
        'vk_doc'     => '📦 Документ ВК',
        'url'        => '🔗 Ссылка на скачивание',
        'autodeploy' => '🚀 Автозаливка форума на хостинг',
        default      => '📝 Текстовая выдача',
    };
}

/**
 * Показ каталога плагинов (работает и в ЛС, и в беседе)
 */
function showShopCatalog(int $peerId): void {
    $shop = loadShop();
    $active = array_filter($shop['products'] ?? [], fn($p) => !empty($p['active']));

    if (empty($active)) {
        sendMessage($peerId, "🛒 В магазине LUMINA пока нет доступных плагинов.\nПо индивидуальному заказу пишите в ЛС сообщества: https://m.vk.ru/club243796188");
        return;
    }

    $lines = [
        "🛒 Магазин готовых плагинов LUMINA",
        "━━━━━━━━━━━━━━━━━━",
        "Выберите нужный плагин кнопкой ниже — после оплаты бот мгновенно пришлёт файл в ЛС:",
        "",
    ];

    $btnRows = [];
    foreach ($active as $p) {
        $id = (int)$p['id'];
        $name = (string)$p['name'];
        $priceStr = formatPriceRub((float)$p['price']);
        $lines[] = "🔹 #{$id} {$name} — {$priceStr}";
        if (!empty($p['description'])) {
            $lines[] = "    └ " . mb_substr((string)$p['description'], 0, 120);
        }
        $btnRows[] = [[
            'label'   => "🛒 {$name} ({$priceStr})",
            'payload' => ['cmd' => "!купить {$id}"],
            'color'   => 'primary',
        ]];
    }

    // Лимит VK API: максимум 6 строк в inline-клавиатуре
    $btnRows = array_slice($btnRows, 0, 6);
    sendMessage($peerId, implode("\n", $lines), makeInlineKeyboard($btnRows));
}

/**
 * Создание заказа и отправка ссылки на оплату (строго в ЛС покупателю, чтобы гарантировать доставку!)
 */
function startProductCheckout(int $peerId, int $fromId, int $productId): void {
    $shop = loadShop();
    $hasYooMoney = (YOOMONEY_WALLET !== '' && YOOMONEY_SECRET !== '');
    $sbp = getSbpConfig($shop);
    if (!$hasYooMoney && !$sbp['enabled']) {
        sendMessage($peerId, "⚠️ Способы оплаты временно не настроены (администратор должен указать СБП через !сбп или переменные ЮMoney).");
        return;
    }
    $prod = $shop['products'][(string)$productId] ?? null;
    if (!$prod || empty($prod['active'])) {
        sendMessage($peerId, "⚠️ Плагин #{$productId} не найден или снят с продажи. Откройте каталог: !магазин");
        return;
    }

    $price = max(1.0, (float)$prod['price']);
    $label = 'lumina_' . $productId . '_' . $fromId . '_' . bin2hex(random_bytes(4));

    updateShop(function (array &$s) use ($label, $productId, $prod, $price, $fromId, $peerId): void {
        // Чистим старые неоплаченные заказы старше 48 часов, чтобы файл не разрастался
        $cutoff = time() - 172800;
        foreach ($s['orders'] as $k => $ord) {
            if (($ord['status'] ?? '') === 'pending' && (int)($ord['created_at'] ?? 0) < $cutoff) {
                unset($s['orders'][$k]);
            }
        }
        $s['orders'][$label] = [
            'label'          => $label,
            'product_id'     => $productId,
            'product_name'   => (string)$prod['name'],
            'price'          => $price,
            'buyer_vk_id'    => $fromId,
            'source_peer_id' => $peerId,
            'status'         => 'pending',
            'created_at'     => time(),
            'paid_at'        => 0,
            'operation_id'   => '',
            'paid_amount'    => 0.0,
        ];
    });

    $priceStr = formatPriceRub($price);
    $kbRows = [];

    if ($sbp['enabled']) {
        $kbRows[] = [
            ['label' => "⚡ Оплатить по СБП ({$priceStr})", 'payload' => ['cmd' => "!сбп_оплата {$label}"], 'color' => 'positive'],
        ];
    }
    if ($hasYooMoney) {
        $urlCard   = buildYooMoneyUrl($price, $label, 'AC');
        $urlWallet = buildYooMoneyUrl($price, $label, 'PC');
        $kbRows[] = [
            ['type' => 'open_link', 'link' => $urlCard, 'label' => "💳 Картой онлайн ({$priceStr})"],
        ];
        $kbRows[] = [
            ['type' => 'open_link', 'link' => $urlWallet, 'label' => "🟣 ЮMoney ({$priceStr})"],
        ];
    }
    $kbRows[] = [
        ['label' => '🔄 Проверить оплату', 'payload' => ['cmd' => "!заказ {$label}"], 'color' => 'secondary'],
        ['label' => '⬅️ Каталог', 'payload' => ['cmd' => '!магазин'], 'color' => 'secondary'],
    ];

    $kb = makeInlineKeyboard($kbRows);

    $text = "🧾 Заказ на покупку плагина\n"
          . "━━━━━━━━━━━━━━━━━━\n"
          . "📦 Товар: {$prod['name']}\n"
          . (!empty($prod['description']) ? "📝 Описание: {$prod['description']}\n" : "")
          . "💰 К оплате: {$priceStr}\n"
          . "🆔 Номер заказа: {$label}\n\n"
          . "Нажмите кнопку оплаты ниже. Сразу после подтверждения платежа бот **автоматически отправит готовый плагин** в этот диалог!";

    // Если нажали в беседе — шлём ссылку на оплату в ЛС (заодно проверяем, открыто ли ЛС!)
    if ($peerId > 2000000000) {
        $dmRes = sendMessage($fromId, $text, $kb);
        if (isset($dmRes['error'])) {
            $errCode = (int)($dmRes['error']['error_code'] ?? 0);
            sendMessage(
                $peerId,
                "⚠️ [id{$fromId}|Покупатель], я не смог отправить ссылку на оплату вам в ЛС (запрет на сообщения от группы, код {$errCode}).\n"
                . "📩 Напишите любое сообщение (например «Привет») в личку нашего сообщества — https://m.vk.ru/club243796188 — и нажмите кнопку покупки снова!",
                makeInlineKeyboard([[
                    ['type' => 'open_link', 'link' => 'https://m.vk.ru/club243796188', 'label' => '📩 Открыть ЛС сообщества'],
                ]])
            );
            return;
        }
        sendMessage($peerId, "📩 [id{$fromId}|Ссылка на оплату] «{$prod['name']}» ({$priceStr}) отправлена вам в ЛС сообщества!");
        return;
    }

    // Если уже в ЛС — просто отвечаем здесь
    sendMessage($peerId, $text, $kb);
}

/**
 * Проверка статуса заказа покупателем
 */
function checkOrderStatus(int $peerId, int $fromId, string $label): void {
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord || ((int)$ord['buyer_vk_id'] !== $fromId && !isOwner($fromId))) {
        sendMessage($peerId, "⚠️ Заказ «{$label}» не найден.");
        return;
    }
    $st = (string)($ord['status'] ?? 'pending');
    if ($st === 'paid') {
        sendMessage($peerId, "✅ Заказ {$label} («{$ord['product_name']}») уже оплачен и выдан вам в ЛС!");
    } elseif ($st === 'sbp_checking') {
        sendMessage($peerId, "⏳ Ваш перевод по СБП по заказу {$label} проверяется администратором.\nКак только он нажмёт подтверждение, бот сразу пришлёт готовый плагин!");
    } elseif ($st === 'rejected') {
        sendMessage($peerId, "❌ Заказ {$label} был отклонён (перевод не найден). Если вы оплатили — напишите в ЛС сообщества и прикрепите чек.");
    } else {
        sendMessage($peerId, "⏳ Заказ {$label} пока ожидает оплаты.\nВыберите удобный способ оплаты кнопкой выше.");
    }
}

/**
 * Автоматическая выдача оплаченного плагина покупателю в ЛС + уведомление владельцам
 */

/**
 * Показ реквизитов СБП для конкретного заказа
 */
function showSbpPaymentDetails(int $peerId, int $fromId, string $label): void {
    $shop = loadShop();
    $sbp = getSbpConfig($shop);
    if (!$sbp['enabled']) {
        sendMessage($peerId, "⚠️ Оплата по СБП сейчас не настроена.");
        return;
    }
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord || ((int)$ord['buyer_vk_id'] !== $fromId && !isOwner($fromId))) {
        sendMessage($peerId, "⚠️ Заказ «{$label}» не найден. Откройте каталог: !магазин");
        return;
    }
    if (($ord['status'] ?? '') === 'paid') {
        sendMessage($peerId, "✅ Этот заказ уже оплачен и выдан!");
        return;
    }

    $priceStr = formatPriceRub((float)$ord['price']);
    $shortCode = strtoupper(substr(md5($label), 0, 6));
    $recipLine = $sbp['recipient'] !== '' ? "👤 Получатель: {$sbp['recipient']}\n" : "";

    $text = "⚡ Оплата по СБП (без комиссии)\n"
          . "━━━━━━━━━━━━━━━━━━\n"
          . "📦 Товар: {$ord['product_name']}\n"
          . "💰 Сумма перевода: {$priceStr}\n"
          . "📱 Номер телефона: {$sbp['phone']}\n"
          . "🏦 Банк: {$sbp['bank']}\n"
          . $recipLine
          . "💬 Комментарий (по желанию): {$shortCode}\n\n"
          . "1️⃣ Переведите ровно {$priceStr} по СБП на указанный номер.\n"
          . "2️⃣ Нажмите кнопку «✅ Я оплатил» ниже — администратор проверит перевод и бот сразу скинет готовый плагин!";

    $kb = makeInlineKeyboard([
        [
            ['label' => '✅ Я оплатил', 'payload' => ['cmd' => "!сбп_оплатил {$label}"], 'color' => 'positive'],
        ],
        [
            ['label' => '⬅️ Каталог', 'payload' => ['cmd' => '!магазин'], 'color' => 'secondary'],
        ],
    ]);

    sendMessage($peerId, $text, $kb);
}

/**
 * Покупатель нажал «Я оплатил» — отправляем заявку владельцам с кнопками подтверждения в 1 клик
 */
function notifyOwnersSbpPaid(int $peerId, int $fromId, string $label): void {
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord || ((int)$ord['buyer_vk_id'] !== $fromId && !isOwner($fromId))) {
        sendMessage($peerId, "⚠️ Заказ «{$label}» не найден.");
        return;
    }

    $st = (string)($ord['status'] ?? 'pending');
    if ($st === 'paid') {
        sendMessage($peerId, "✅ Заказ {$label} уже оплачен и выдан вам!");
        return;
    }
    if ($st === 'sbp_checking' && (time() - (int)($ord['sbp_notified_at'] ?? 0)) < 180) {
        sendMessage($peerId, "⏳ Заявка по заказу {$label} уже отправлена администратору! Пожалуйста, подождите пару минут.");
        return;
    }

    updateShop(function (array &$s) use ($label): void {
        if (isset($s['orders'][$label])) {
            $s['orders'][$label]['status'] = 'sbp_checking';
            $s['orders'][$label]['sbp_notified_at'] = time();
        }
    });

    $priceStr  = formatPriceRub((float)$ord['price']);
    $shortCode = strtoupper(substr(md5($label), 0, 6));
    $buyerId   = (int)$ord['buyer_vk_id'];

    $adminMsg = "⚡ [СБП] Покупатель сообщил об оплате!\n"
              . "━━━━━━━━━━━━━━━━━━\n"
              . "👤 Покупатель: [id{$buyerId}|vk.com/id{$buyerId}]\n"
              . "📦 Товар: {$ord['product_name']} (#{$ord['product_id']})\n"
              . "💰 Сумма: {$priceStr}\n"
              . "💬 Код комментария: {$shortCode}\n"
              . "🆔 Заказ: {$label}\n\n"
              . "Проверьте поступление {$priceStr} в банке и нажмите кнопку ниже:";

    $adminKb = makeInlineKeyboard([
        [
            ['label' => '✅ Подтвердить и выдать', 'payload' => ['cmd' => "!подтвердить {$label}"], 'color' => 'positive'],
        ],
        [
            ['label' => '❌ Отклонить', 'payload' => ['cmd' => "!отклонить {$label}"], 'color' => 'negative'],
        ],
    ]);

    foreach (BOT_OWNER_IDS as $ownId) {
        sendMessage($ownId, $adminMsg, $adminKb);
    }

    sendMessage(
        $peerId,
        "⏳ Заявка по заказу {$label} отправлена администратору!\n"
        . "Как только поступление {$priceStr} будет подтверждено, бот автоматически пришлёт готовый плагин в этот диалог."
    );
}

/**
 * Владелец подтверждает СБП-оплату в 1 клик — бот сразу выдаёт файл покупателю
 */
function ownerApproveSbpOrder(int $peerId, string $label): void {
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord) {
        sendMessage($peerId, "⚠️ Заказ «{$label}» не найден.");
        return;
    }
    if (($ord['status'] ?? '') === 'paid') {
        sendMessage($peerId, "ℹ️ Заказ {$label} уже был подтверждён и выдан ранее.");
        return;
    }
    $price = (float)$ord['price'];
    $res = deliverPaidOrder($label, 'SBP-' . date('YmdHis'), $price, $price, false);
    if (!empty($res['ok']) && empty($res['already_paid'])) {
        sendMessage($peerId, "✅ Подтверждено! Готовый плагин по заказу {$label} отправлен покупателю.");
    }
}

/**
 * Владелец отклоняет СБП-заявку
 */
function ownerRejectSbpOrder(int $peerId, string $label): void {
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord) {
        sendMessage($peerId, "⚠️ Заказ «{$label}» не найден.");
        return;
    }
    if (($ord['status'] ?? '') === 'paid') {
        sendMessage($peerId, "ℹ️ Нельзя отклонить: заказ {$label} уже оплачен и выдан.");
        return;
    }
    updateShop(function (array &$s) use ($label): void {
        if (isset($s['orders'][$label])) {
            $s['orders'][$label]['status'] = 'rejected';
        }
    });
    $buyerId = (int)$ord['buyer_vk_id'];
    sendMessage(
        $buyerId,
        "❌ Оплата по СБП для заказа {$label} («{$ord['product_name']}») не найдена.\n"
        . "Если вы действительно перевели деньги, просто ответьте сюда в ЛС сообщества и прикрепите скриншот чека — поможем вручную."
    );
    sendMessage($peerId, "❌ Заказ {$label} отклонён, покупатель уведомлён.");
}

function deliverPaidOrder(string $label, string $operationId, float $receivedAmount, float $paidAmount, bool $isSimulated = false): array {
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord) {
        return ['ok' => false, 'error' => 'order_not_found'];
    }
    if (($ord['status'] ?? '') === 'paid') {
        return ['ok' => true, 'already_paid' => true];
    }

    $prodId = (int)$ord['product_id'];
    $buyerId = (int)$ord['buyer_vk_id'];
    $prod = $shop['products'][(string)$prodId] ?? null;

    // Помечаем заказ оплаченным атомарно до отправки файла (защита от двойной выдачи)
    $alreadyPaid = false;
    updateShop(function (array &$s) use ($label, $operationId, $paidAmount, &$alreadyPaid): void {
        if (!isset($s['orders'][$label])) return;
        if (($s['orders'][$label]['status'] ?? '') === 'paid') {
            $alreadyPaid = true;
            return;
        }
        $s['orders'][$label]['status'] = 'paid';
        $s['orders'][$label]['paid_at'] = time();
        $s['orders'][$label]['operation_id'] = $operationId;
        $s['orders'][$label]['paid_amount'] = $paidAmount;
        $s['sales_total_count'] = (int)($s['sales_total_count'] ?? 0) + 1;
        $s['sales_total_rub'] = (float)($s['sales_total_rub'] ?? 0.0) + $paidAmount;
    });

    if ($alreadyPaid) {
        return ['ok' => true, 'already_paid' => true];
    }

    $deliveryOk = false;
    $deliveryErr = '';

    $header = "🎉 Оплата заказа {$label} подтверждена!\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "📦 Плагин: {$ord['product_name']}\n"
            . "💰 Оплачено: " . formatPriceRub($paidAmount) . "\n\n";

    if (!$prod) {
        $res = sendMessage($buyerId, $header . "⚠️ Товар был изменён в базе. Напишите в ЛС сообщества с номером заказа {$label}, администратор выдаст файл вручную.");
        $deliveryOk = empty($res['error']);
        $deliveryErr = (string)($res['error']['error_msg'] ?? '');
    } else {
        $dType = (string)($prod['delivery_type'] ?? 'text');
        $dVal  = (string)($prod['delivery_value'] ?? '');

        if ($dType === 'local_file') {
            $localPath = PLUGINS_DIR . '/' . basename($dVal);
            $fileName  = (string)($prod['file_name'] ?: basename($dVal));
            $up = uploadDocToVkMessage($buyerId, $localPath, $fileName);
            if (!empty($up['attachment'])) {
                $res = sendMessage($buyerId, $header . "📎 Ваш готовый плагин прикреплён ниже. Спасибо за покупку в LUMINA!", null, [
                    'attachment' => $up['attachment'],
                ]);
                $deliveryOk = empty($res['error']);
                $deliveryErr = (string)($res['error']['error_msg'] ?? '');
            } else {
                $deliveryErr = (string)($up['error'] ?? 'upload failed');
                sendMessage($buyerId, $header . "⚠️ Не удалось прикрепить файл автоматически. Администратор уже получил уведомление и пришлёт вам плагин в ближайшее время!");
            }
        } elseif ($dType === 'vk_doc' && $dVal !== '') {
            $res = sendMessage($buyerId, $header . "📎 Ваш готовый плагин прикреплён ниже. Спасибо за покупку в LUMINA!", null, [
                'attachment' => $dVal,
            ]);
            $deliveryOk = empty($res['error']);
            $deliveryErr = (string)($res['error']['error_msg'] ?? '');
        } elseif ($dType === 'autodeploy') {
            $res = sendMessage($buyerId, $header . "🚀 Запускаю пошаговый мастер автоматической установки форума на ваш хостинг...");
            $deliveryOk = empty($res['error']);
            $deliveryErr = (string)($res['error']['error_msg'] ?? '');
            if ($deliveryOk) {
                startDeploySession($buyerId, $label, (string)$ord['product_name']);
            }
        } elseif ($dType === 'url' && $dVal !== '') {
            $res = sendMessage($buyerId, $header . "🔗 Ссылка на скачивание плагина:\n{$dVal}\n\nСпасибо за покупку в LUMINA!");
            $deliveryOk = empty($res['error']);
            $deliveryErr = (string)($res['error']['error_msg'] ?? '');
        } else {
            $res = sendMessage($buyerId, $header . ($dVal !== '' ? $dVal : 'Спасибо за покупку в LUMINA!'));
            $deliveryOk = empty($res['error']);
            $deliveryErr = (string)($res['error']['error_msg'] ?? '');
        }
    }

    // Уведомляем владельцев бота о продаже
    $simTag = $isSimulated ? " [ТЕСТОВАЯ СИМУЛЯЦИЯ]" : "";
    $statusLine = $deliveryOk ? "✅ Плагин выдан покупателю в ЛС" : "⚠️ Ошибка выдачи: {$deliveryErr}";
    $ownerMsg = "💰 Новая продажа в LUMINA!{$simTag}\n"
              . "━━━━━━━━━━━━━━━━━━\n"
              . "👤 Покупатель: [id{$buyerId}|vk.com/id{$buyerId}]\n"
              . "📦 Товар: {$ord['product_name']} (#{$prodId})\n"
              . "💵 Оплачено: " . formatPriceRub($paidAmount) . " (на кошелёк: " . formatPriceRub($receivedAmount) . ")\n"
              . "🆔 Заказ: {$label}\n"
              . "🧾 Операция ЮMoney: {$operationId}\n"
              . $statusLine;

    foreach (BOT_OWNER_IDS as $ownId) {
        sendMessage($ownId, $ownerMsg);
    }

    file_put_contents('php://stderr', "[SHOP PAID] label={$label} buyer={$buyerId} prod={$prodId} paid={$paidAmount} delivered=" . ($deliveryOk ? '1' : '0') . PHP_EOL);
    return ['ok' => true, 'delivered' => $deliveryOk, 'error' => $deliveryErr];
}

/**
 * Обработчик входящего HTTP-уведомления (вебхука) от ЮMoney на маршруте /yoomoney
 */
function handleYooMoneyWebhook(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        exit('YooMoney webhook endpoint is active.');
    }

    if (YOOMONEY_SECRET === '') {
        file_put_contents('php://stderr', "[YOOMONEY ERR] YOOMONEY_SECRET is empty!" . PHP_EOL);
        http_response_code(500);
        exit('secret not configured');
    }

    $post = $_POST;
    if (empty($post)) {
        parse_str((string)file_get_contents('php://input'), $post);
    }

    $notificationType = (string)($post['notification_type'] ?? '');
    $operationId      = (string)($post['operation_id'] ?? '');
    $amount           = (string)($post['amount'] ?? '');
    $withdrawAmount   = (string)($post['withdraw_amount'] ?? '');
    $currency         = (string)($post['currency'] ?? '');
    $datetime         = (string)($post['datetime'] ?? '');
    $sender           = (string)($post['sender'] ?? '');
    $codepro          = (string)($post['codepro'] ?? '');
    $label            = trim((string)($post['label'] ?? ''));
    $sha1Hash         = strtolower(trim((string)($post['sha1_hash'] ?? '')));
    $unaccepted       = (string)($post['unaccepted'] ?? 'false');
    $isTest           = (string)($post['test_notification'] ?? 'false') === 'true';

    // 1. Проверка криптографической подписи SHA-1
    $signStr = implode('&', [
        $notificationType,
        $operationId,
        $amount,
        $currency,
        $datetime,
        $sender,
        $codepro,
        YOOMONEY_SECRET,
        $label,
    ]);
    $expectedHash = strtolower(sha1($signStr));

    if ($sha1Hash === '' || !hash_equals($expectedHash, $sha1Hash)) {
        file_put_contents('php://stderr', "[YOOMONEY ERR] Invalid sha1_hash! label={$label} op={$operationId}" . PHP_EOL);
        http_response_code(403);
        exit('invalid signature');
    }

    // 2. Тестовое уведомление из кнопки «Протестировать» в ЮMoney
    if ($isTest || $operationId === 'test-notification' || $label === '') {
        file_put_contents('php://stderr', "[YOOMONEY] Test notification verified OK! amount={$amount}" . PHP_EOL);
        if ($isTest || $operationId === 'test-notification') {
            foreach (BOT_OWNER_IDS as $ownId) {
                sendMessage($ownId, "✅ Тестовое HTTP-уведомление от ЮMoney успешно получено и прошло проверку подписи!\nАвтооплата готова к работе.");
            }
        }
        http_response_code(200);
        exit('ok');
    }

    // 3. Проверка протекции и статуса зачисления
    if ($codepro === 'true' || $unaccepted === 'true') {
        file_put_contents('php://stderr', "[YOOMONEY SKIP] codepro={$codepro} unaccepted={$unaccepted} label={$label}" . PHP_EOL);
        http_response_code(200);
        exit('ok');
    }

    // 4. Поиск заказа и сверка суммы (по withdraw_amount — полная сумма, оплаченная клиентом)
    $shop = loadShop();
    $ord = $shop['orders'][$label] ?? null;
    if (!$ord) {
        file_put_contents('php://stderr', "[YOOMONEY] Unknown order label={$label} amount={$amount}" . PHP_EOL);
        http_response_code(200);
        exit('ok');
    }

    $receivedNum = (float)$amount;
    $paidNum = ($withdrawAmount !== '' && (float)$withdrawAmount > 0) ? (float)$withdrawAmount : $receivedNum;
    $expectedPrice = (float)$ord['price'];

    // Допуск 0.05 ₽ на копейки и комиссию, если withdraw_amount не передан
    if ($paidNum + 0.05 < $expectedPrice) {
        file_put_contents('php://stderr', "[YOOMONEY UNDERPAID] label={$label} paid={$paidNum} expected={$expectedPrice}" . PHP_EOL);
        foreach (BOT_OWNER_IDS as $ownId) {
            sendMessage($ownId, "⚠️ Неполная оплата по заказу {$label}: пришло {$paidNum} ₽ вместо {$expectedPrice} ₽ (покупатель vk.com/id{$ord['buyer_vk_id']}).");
        }
        http_response_code(200);
        exit('ok');
    }

    deliverPaidOrder($label, $operationId, $receivedNum, $paidNum, false);
    http_response_code(200);
    exit('ok');
}

/**
 * Админ-команды управления товарами и заказами (только для владельцев бота)
 */
function handleShopAdminCommand(string $cmd, string $args, int $peerId, int $fromId, array $msg): bool {
    switch ($cmd) {
        case 'сбп':
        case 'sbp':
            if ($args === '') {
                $sbp = getSbpConfig();
                $st = $sbp['enabled'] ? '🟢 ВКЛЮЧЁН' : '🔴 НЕ НАСТРОЕН';
                sendMessage(
                    $peerId,
                    "⚡ Настройки СБП: {$st}\n"
                    . "━━━━━━━━━━━━━━━━━━\n"
                    . "📱 Телефон: " . ($sbp['phone'] !== '' ? $sbp['phone'] : '—') . "\n"
                    . "🏦 Банк: " . ($sbp['bank'] !== '' ? $sbp['bank'] : '—') . "\n"
                    . "👤 Получатель: " . ($sbp['recipient'] !== '' ? $sbp['recipient'] : '—') . "\n\n"
                    . "Задать / изменить:\n!сбп +79991234567 | Т-Банк | Иван И.\n"
                    . "Отключить: !сбп выкл"
                );
                return true;
            }
            if (in_array(mb_strtolower($args), ['выкл', 'off', 'сброс', 'удалить'], true)) {
                updateShop(function (array &$s): void {
                    $s['sbp'] = ['phone' => '', 'bank' => '', 'recipient' => ''];
                });
                sendMessage($peerId, "🔴 Сохранённые реквизиты СБП очищены (если заданы переменные SBP_PHONE/SBP_BANK на BotHost, будут использоваться они).");
                return true;
            }
            $parts = array_map('trim', explode('|', $args, 3));
            $phone = $parts[0] ?? '';
            $bank  = $parts[1] ?? '';
            $recip = $parts[2] ?? '';
            if ($phone === '' || $bank === '') {
                sendMessage($peerId, "⚠️ Формат: !сбп +79991234567 | Название банка | Получатель (необязательно)\nПример: !сбп +79991234567 | Сбербанк | Андрей Н.");
                return true;
            }
            updateShop(function (array &$s) use ($phone, $bank, $recip): void {
                $s['sbp'] = ['phone' => $phone, 'bank' => $bank, 'recipient' => $recip];
            });
            sendMessage($peerId, "✅ Реквизиты СБП сохранены!\n📱 {$phone} | 🏦 {$bank}" . ($recip !== '' ? " | 👤 {$recip}" : "") . "\nКнопка «⚡ Оплатить по СБП» уже активна в магазине.");
            return true;

        case 'подтвердить':
        case 'approve':
            if ($args === '') {
                sendMessage($peerId, "⚠️ Укажите номер заказа: !подтвердить [label]");
                return true;
            }
            ownerApproveSbpOrder($peerId, trim($args));
            return true;

        case 'отклонить':
        case 'reject':
            if ($args === '') {
                sendMessage($peerId, "⚠️ Укажите номер заказа: !отклонить [label]");
                return true;
            }
            ownerRejectSbpOrder($peerId, trim($args));
            return true;

        case 'товары':
        case 'products':
            $shop = loadShop();
            if (empty($shop['products'])) {
                sendMessage($peerId, "📦 Товаров пока нет. Добавить: !товар +Название | Цена | Описание");
                return true;
            }
            $lines = ["📦 Все товары магазина LUMINA (" . count($shop['products']) . "):"];
            foreach ($shop['products'] as $p) {
                $st = !empty($p['active']) ? '🟢' : '🔴';
                $lines[] = "{$st} #{$p['id']} {$p['name']} — " . formatPriceRub((float)$p['price']) . " | " . getDeliveryBadge($p);
            }
            $lines[] = "\nДобавить: !товар +Название | Цена | Описание";
            $lines[] = "Прикрепить .zip: отправьте файл с текстом !товар файл [ID]";
            $lines[] = "Сменить цену: !товар цена [ID] [сумма]";
            sendMessage($peerId, implode("\n", $lines));
            return true;

        case 'заказы':
        case 'orders':
            $shop = loadShop();
            $orders = array_values($shop['orders'] ?? []);
            usort($orders, fn($a, $b) => (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0));
            $last = array_slice($orders, 0, 10);

            $lines = [
                "💳 Заказы магазина LUMINA",
                "━━━━━━━━━━━━━━━━━━",
                "📊 Всего продаж: " . (int)($shop['sales_total_count'] ?? 0) . " на сумму " . formatPriceRub((float)($shop['sales_total_rub'] ?? 0)),
                "",
            ];
            if (empty($last)) {
                $lines[] = "Заказов пока нет.";
            } else {
                foreach ($last as $o) {
                    $stO = (string)($o['status'] ?? ''); $ic = $stO === 'paid' ? '✅' : ($stO === 'sbp_checking' ? '⚡' : ($stO === 'rejected' ? '❌' : '⏳'));
                    $dt = date('d.m H:i', (int)($o['created_at'] ?? time()));
                    $lines[] = "{$ic} [{$dt}] {$o['product_name']} — " . formatPriceRub((float)$o['price']) . " (id{$o['buyer_vk_id']})";
                }
            }
            sendMessage($peerId, implode("\n", $lines));
            return true;

        case 'тестоплата':
        case 'testpay':
            $pid = max(1, (int)trim($args));
            $shop = loadShop();
            $prod = $shop['products'][(string)$pid] ?? null;
            if (!$prod) {
                sendMessage($peerId, "⚠️ Товар #{$pid} не найден.");
                return true;
            }
            $label = 'test_' . $pid . '_' . $fromId . '_' . bin2hex(random_bytes(3));
            updateShop(function (array &$s) use ($label, $pid, $prod, $fromId, $peerId): void {
                $s['orders'][$label] = [
                    'label'          => $label,
                    'product_id'     => $pid,
                    'product_name'   => (string)$prod['name'],
                    'price'          => (float)$prod['price'],
                    'buyer_vk_id'    => $fromId,
                    'source_peer_id' => $peerId,
                    'status'         => 'pending',
                    'created_at'     => time(),
                    'paid_at'        => 0,
                    'operation_id'   => '',
                    'paid_amount'    => 0.0,
                ];
            });
            deliverPaidOrder($label, 'sim-' . time(), (float)$prod['price'], (float)$prod['price'], true);
            return true;

        case 'товар':
        case 'product':
            // 1. Добавление: !товар +Название | Цена | Описание
            if (str_starts_with($args, '+')) {
                $body = trim(substr($args, 1));
                $parts = array_map('trim', explode('|', $body, 3));
                $name = $parts[0] ?? '';
                $price = isset($parts[1]) ? (float)str_replace([',', ' '], ['.', ''], $parts[1]) : 0.0;
                $desc = $parts[2] ?? '';

                if ($name === '' || $price < 1) {
                    sendMessage($peerId, "⚠️ Формат добавления:\n!товар +Название | Цена | Описание\nПример: !товар +Плагин Anti-Drain | 200 | Защита форума от слива");
                    return true;
                }

                $newId = 0;
                updateShop(function (array &$s) use ($name, $price, $desc, &$newId): void {
                    $newId = (int)($s['next_product_id'] ?? 1);
                    while (isset($s['products'][(string)$newId])) $newId++;
                    $s['next_product_id'] = $newId + 1;
                    $s['products'][(string)$newId] = [
                        'id'             => $newId,
                        'name'           => $name,
                        'price'          => $price,
                        'description'    => $desc,
                        'delivery_type'  => 'text',
                        'delivery_value' => "✅ Спасибо за покупку «{$name}»! Файл скоро будет привязан администратором.",
                        'file_name'      => '',
                        'active'         => true,
                    ];
                });

                sendMessage(
                    $peerId,
                    "✅ Товар #{$newId} «{$name}» (" . formatPriceRub($price) . ") добавлен!\n\n"
                    . "📎 Теперь привяжите к нему файл плагина:\n"
                    . "• Прикрепите .zip-файл к сообщению и напишите: !товар файл {$newId}\n"
                    . "• Или задайте ссылку: !товар ссылка {$newId} https://..."
                );
                return true;
            }

            // 2. Подкоманды редактирования: цена / файл / ссылка / текст / название / описание / вкл / выкл / удалить
            if (!preg_match('/^([а-яёa-z]+)\s+(\d+)(?:\s+(.*))?$/isu', $args, $pm)) {
                sendMessage(
                    $peerId,
                    "⚙️ Управление товарами:\n"
                    . "• !товары — список всех товаров\n"
                    . "• !товар +Название | Цена | Описание — добавить товар\n"
                    . "• !товар цена [ID] [сумма] — изменить цену\n"
                    . "• !товар файл [ID] (+ прикрепить .zip) — привязать файл плагина\n"
                    . "• !товар ссылка [ID] [URL] — привязать ссылку на скачивание\n"
                    . "• !товар текст [ID] [текст] — текстовая выдача\n"
                    . "• !товар автозаливка [ID] — привязать к мастеру автозаливки форума\n"
                    . "• !товар название [ID] [новое] — переименовать\n"
                    . "• !товар описание [ID] [текст] — изменить описание\n"
                    . "• !товар вкл / выкл [ID] — показать/скрыть товар\n"
                    . "• !товар удалить [ID] — удалить товар\n"
                    . "• !заказы — история заказов и выручка\n"
                    . "• !тестоплата [ID] — проверить выдачу товара себе в ЛС"
                );
                return true;
            }

            $sub = mb_strtolower($pm[1]);
            $pid = (int)$pm[2];
            $val = trim((string)($pm[3] ?? ''));
            $shop = loadShop();

            if (!isset($shop['products'][(string)$pid])) {
                sendMessage($peerId, "⚠️ Товар #{$pid} не найден.");
                return true;
            }

            if (in_array($sub, ['цена', 'price'], true)) {
                $newPrice = (float)str_replace([',', ' '], ['.', ''], $val);
                if ($newPrice < 1) {
                    sendMessage($peerId, "⚠️ Цена должна быть не меньше 1 ₽. Пример: !товар цена {$pid} 200");
                    return true;
                }
                updateShop(function (array &$s) use ($pid, $newPrice): void {
                    $s['products'][(string)$pid]['price'] = $newPrice;
                });
                sendMessage($peerId, "✅ Цена товара #{$pid} изменена на " . formatPriceRub($newPrice) . ".");
                return true;
            }

            if (in_array($sub, ['название', 'name'], true) && $val !== '') {
                updateShop(function (array &$s) use ($pid, $val): void {
                    $s['products'][(string)$pid]['name'] = $val;
                });
                sendMessage($peerId, "✅ Товар #{$pid} переименован в «{$val}».");
                return true;
            }

            if (in_array($sub, ['описание', 'desc'], true)) {
                updateShop(function (array &$s) use ($pid, $val): void {
                    $s['products'][(string)$pid]['description'] = $val;
                });
                sendMessage($peerId, "✅ Описание товара #{$pid} обновлено.");
                return true;
            }

            if (in_array($sub, ['ссылка', 'url', 'link'], true) && $val !== '') {
                updateShop(function (array &$s) use ($pid, $val): void {
                    $s['products'][(string)$pid]['delivery_type'] = 'url';
                    $s['products'][(string)$pid]['delivery_value'] = $val;
                });
                sendMessage($peerId, "✅ К товару #{$pid} привязана ссылка на скачивание.");
                return true;
            }

            if (in_array($sub, ['автозаливка', 'заливка', 'autodeploy', 'deploy'], true)) {
                updateShop(function (array &$s) use ($pid): void {
                    $s['products'][(string)$pid]['delivery_type'] = 'autodeploy';
                    $s['products'][(string)$pid]['delivery_value'] = 'autodeploy';
                });
                sendMessage($peerId, "🚀 Товар #{$pid} привязан к автозаливке форума! После оплаты бот сам запустит мастер установки у покупателя в ЛС.");
                return true;
            }

            if (in_array($sub, ['текст', 'text'], true) && $val !== '') {
                updateShop(function (array &$s) use ($pid, $val): void {
                    $s['products'][(string)$pid]['delivery_type'] = 'text';
                    $s['products'][(string)$pid]['delivery_value'] = $val;
                });
                sendMessage($peerId, "✅ Текстовая выдача товара #{$pid} обновлена.");
                return true;
            }

            if (in_array($sub, ['файл', 'file', 'архив'], true)) {
                // Ищем прикреплённый документ в самом сообщении или в ответе (reply_message)
                $doc = null;
                $sources = [$msg];
                if (!empty($msg['reply_message'])) $sources[] = $msg['reply_message'];
                foreach ($sources as $src) {
                    foreach (($src['attachments'] ?? []) as $att) {
                        if (($att['type'] ?? '') === 'doc' && !empty($att['doc']['url'])) {
                            $doc = $att['doc'];
                            break 2;
                        }
                    }
                }
                if (!$doc) {
                    sendMessage($peerId, "⚠️ Прикрепите .zip-файл (как документ) прямо к сообщению с командой:\n!товар файл {$pid}");
                    return true;
                }

                $origTitle = (string)($doc['title'] ?? "plugin_{$pid}.zip");
                $ext = strtolower((string)pathinfo($origTitle, PATHINFO_EXTENSION));
                if ($ext === '') $ext = 'zip';
                $savedName = "prod_{$pid}.{$ext}";
                $destPath  = PLUGINS_DIR . '/' . $savedName;

                if (!downloadFileBinary((string)$doc['url'], $destPath)) {
                    sendMessage($peerId, "⚠️ Не удалось скачать прикреплённый файл из ВК. Попробуйте отправить его ещё раз.");
                    return true;
                }

                $sizeKb = round(((int)@filesize($destPath)) / 1024, 1);
                updateShop(function (array &$s) use ($pid, $savedName, $origTitle): void {
                    $s['products'][(string)$pid]['delivery_type'] = 'local_file';
                    $s['products'][(string)$pid]['delivery_value'] = $savedName;
                    $s['products'][(string)$pid]['file_name'] = $origTitle;
                });
                sendMessage($peerId, "✅ Файл «{$origTitle}» ({$sizeKb} КБ) сохранён и привязан к товару #{$pid}!\nТеперь после оплаты бот автоматически отправит этот файл покупателю в ЛС.");
                return true;
            }

            if (in_array($sub, ['вкл', 'on'], true)) {
                updateShop(function (array &$s) use ($pid): void {
                    $s['products'][(string)$pid]['active'] = true;
                });
                sendMessage($peerId, "🟢 Товар #{$pid} включён в магазине.");
                return true;
            }

            if (in_array($sub, ['выкл', 'off'], true)) {
                updateShop(function (array &$s) use ($pid): void {
                    $s['products'][(string)$pid]['active'] = false;
                });
                sendMessage($peerId, "🔴 Товар #{$pid} скрыт из магазина.");
                return true;
            }

            if (in_array($sub, ['удалить', 'del', 'delete'], true)) {
                updateShop(function (array &$s) use ($pid): void {
                    unset($s['products'][(string)$pid]);
                });
                sendMessage($peerId, "🗑 Товар #{$pid} удалён.");
                return true;
            }

            sendMessage($peerId, "⚠️ Неизвестная подкоманда. Введите !товар без параметров для справки.");
            return true;
    }
    return false;
}
