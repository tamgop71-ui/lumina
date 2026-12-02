<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function aiStatePath(): string {
    return DATA_DIR . '/ai_state.json';
}

function loadAiState(): array {
    $f = aiStatePath();
    if (!is_file($f)) return ['history' => []];
    $raw = @file_get_contents($f);
    $d = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($d) ? $d : ['history' => []];
}

function saveAiState(array $st): void {
    $tmp = aiStatePath() . '.' . getmypid() . '.tmp';
    $json = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, aiStatePath());
    }
}

function clearAiHistory(int $vkId): void {
    $st = loadAiState();
    unset($st['history'][(string)$vkId]);
    saveAiState($st);
}

/**
 * Определение активного AI-провайдера (Groq / OpenRouter / Custom / Pollinations Free Fallback)
 */
function resolveAiEndpoint(): array {
    $key = AI_API_KEY;
    $url = AI_API_URL;
    $model = AI_MODEL;

    if ($key !== '') {
        if ($url === '') {
            if (str_starts_with($key, 'sk-or-')) {
                $url = 'https://openrouter.ai/api/v1/chat/completions';
                if ($model === '') $model = 'openai/gpt-4o-mini';
            } elseif (str_starts_with($key, 'gsk_')) {
                $url = 'https://api.groq.com/openai/v1/chat/completions';
                if ($model === '') $model = 'llama-3.3-70b-versatile';
            } else {
                $url = 'https://api.openai.com/v1/chat/completions';
                if ($model === '') $model = 'gpt-4o-mini';
            }
        } elseif ($model === '') {
            $model = 'gpt-4o-mini';
        }
        return ['url' => $url, 'key' => $key, 'model' => $model, 'name' => 'API (' . $model . ')'];
    }

    // Бесплатный резервный шлюз (без ключа)
    return [
        'url'   => 'https://text.pollinations.ai/openai',
        'key'   => '',
        'model' => ($model !== '' ? $model : 'openai'),
        'name'  => 'Free AI Gateway',
    ];
}

function aiChatRequest(array $messages, int $maxTokens = 1400, float $temperature = 0.7): array {
    $ep = resolveAiEndpoint();

    $payload = [
        'model'       => $ep['model'],
        'messages'    => $messages,
        'max_tokens'  => $maxTokens,
        'temperature' => $temperature,
    ];

    $headers = ['Content-Type: application/json'];
    if ($ep['key'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $ep['key'];
    }
    if (str_contains($ep['url'], 'openrouter.ai')) {
        $headers[] = 'HTTP-Referer: https://vk.com';
        $headers[] = 'X-Title: LUMINA Forum Bot';
    }

    $ch = curl_init($ep['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT        => 28,
        CURLOPT_NOSIGNAL       => 1,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);

    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
        return ['ok' => false, 'error' => "HTTP {$httpCode} {$err}", 'provider' => $ep['name']];
    }

    $json = json_decode((string)$raw, true);
    $content = trim((string)($json['choices'][0]['message']['content'] ?? ''));
    if ($content === '') {
        return ['ok' => false, 'error' => 'Пустой ответ от ИИ-сервера', 'provider' => $ep['name']];
    }

    return ['ok' => true, 'text' => $content, 'provider' => $ep['name']];
}

// ==========================================================
// РЕЖИМ 1: ИИ-ПОМОЩНИК ПО ХОСТИНГАМ И XENFORO
// ==========================================================

function getAiAssistantKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🎨 ИИ Баннер + Ник', 'payload' => ['cmd' => '!дизайн'], 'color' => 'positive'],
            ['label' => '📚 Гайды хостингов', 'payload' => ['cmd' => '!гайды'], 'color' => 'primary'],
        ],
        [
            ['label' => '🗑 Сбросить диалог', 'payload' => ['cmd' => '!ии_сброс'], 'color' => 'secondary'],
            ['label' => '🏠 Главное меню', 'payload' => ['cmd' => '!меню'], 'color' => 'secondary'],
        ],
    ]);
}

function handleAiAssistantQuestion(int $peerId, int $vkId, string $question): void {
    uiRender($peerId, "✦ ── ИИ-ПОМОЩНИК LUMINA ── ✦\n\n⏳ Думаю над ответом...\n❓ Вопрос: " . mb_substr($question, 0, 180));

    $st = loadAiState();
    $hist = $st['history'][(string)$vkId] ?? [];
    $hist = array_slice($hist, -6);

    $sysPrompt = "Ты — технический ИИ-помощник проекта LUMINA. "
        . "Ты отлично разбираешься в XenForo 2.2 (установка, плагины, стили, extra.less, права, ошибки PHP 7.4/8.0/8.2, .htaccess, MySQL), "
        . "а также во всех популярных хостингах (BeenHost / HG Panel, Beget, Timeweb, REG.RU, ISPmanager, Maze-Host, Cloudflare, FTP/SFTP). "
        . "Отвечай кратко, по делу, на русском языке, без лишней воды и БЕЗ сложного Markdown (ВКонтакте не рендерит **жирный** и ```блоки```, используй чистый текст, нумерацию и эмодзи).";

    $msgs = [['role' => 'system', 'content' => $sysPrompt]];
    foreach ($hist as $h) {
        $msgs[] = $h;
    }
    $msgs[] = ['role' => 'user', 'content' => $question];

    $res = aiChatRequest($msgs, 1100, 0.55);

    if ($res['ok']) {
        $ans = cleanVkText($res['text']);
        $hist[] = ['role' => 'user', 'content' => mb_substr($question, 0, 400)];
        $hist[] = ['role' => 'assistant', 'content' => mb_substr($ans, 0, 700)];
        $st['history'][(string)$vkId] = array_slice($hist, -6);
        saveAiState($st);

        $out = "✦ ── ИИ-ПОМОЩНИК LUMINA ── ✦\n\n"
             . "❓ " . mb_substr($question, 0, 160) . "\n"
             . "━━━━━━━━━━━━━━━━━━━━━━\n"
             . $ans . "\n\n"
             . "💬 Напишите следующий вопрос прямо в чат (режим ИИ активен).";
        uiRender($peerId, $out, getAiAssistantKeyboard());
    } else {
        $hint = (AI_API_KEY === '')
            ? "\n\n💡 Совет: добавьте бесплатный ключ Groq (gsk_...) или OpenRouter (sk-or-...) в переменную AI_API_KEY на BotHost — ответы станут мгновенными (0.5 сек) и без сбоев."
            : "";
        uiRender(
            $peerId,
            "✦ ── ИИ-ПОМОЩНИК LUMINA ── ✦\n\n"
            . "⚠ ИИ-шлюз временно не ответил ({$res['error']}).{$hint}\n\n"
            . "Пока можете открыть готовые 📚 Гайды по хостингам или попробовать отправить вопрос ещё раз.",
            getAiAssistantKeyboard()
        );
    }
}

// ==========================================================
// РЕЖИМ 2: ИИ-ГЕНЕРАТОР БАННЕРОВ РОЛЕЙ + CSS ЦВЕТА НИКА (ВСЁ В ОДНОМ)
// ==========================================================

function getDesignMenuKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🔥 Огненный Админ', 'payload' => ['cmd' => '!дизайн_пресет fire'], 'color' => 'negative'],
            ['label' => '❄️ Зимний Основатель', 'payload' => ['cmd' => '!дизайн_пресет ice'], 'color' => 'primary'],
        ],
        [
            ['label' => '💜 Неон Киберпанк', 'payload' => ['cmd' => '!дизайн_пресет neon'], 'color' => 'primary'],
            ['label' => '👑 Золотой VIP', 'payload' => ['cmd' => '!дизайн_пресет gold'], 'color' => 'positive'],
        ],
        [
            ['label' => '🏠 Главное меню', 'payload' => ['cmd' => '!меню'], 'color' => 'secondary'],
        ],
    ]);
}

function getDesignAfterKeyboard(): string {
    return makeInlineKeyboard([
        [
            ['label' => '🔥 Огненный', 'payload' => ['cmd' => '!дизайн_пресет fire'], 'color' => 'negative'],
            ['label' => '❄️ Зимний', 'payload' => ['cmd' => '!дизайн_пресет ice'], 'color' => 'primary'],
            ['label' => '💜 Неон', 'payload' => ['cmd' => '!дизайн_пресет neon'], 'color' => 'primary'],
        ],
        [
            ['label' => '👑 Золотой VIP', 'payload' => ['cmd' => '!дизайн_пресет gold'], 'color' => 'positive'],
            ['label' => '🏠 Главное меню', 'payload' => ['cmd' => '!меню'], 'color' => 'secondary'],
        ],
    ]);
}

function cleanVkText(string $s): string {
    $s = str_replace(["```css", "```less", "```html", "```php", "```"], "", $s);
    $s = preg_replace('/\*\*([^*]+)\*\*/u', '$1', $s);
    return trim((string)$s);
}

/**
 * Умный локальный процедурный генератор-резерв (если ИИ-шлюз недоступен — всегда выдаёт шикарный рабочий CSS)
 */
function generateLocalDesignFallback(string $prompt): string {
    $low = mb_strtolower($prompt);

    // Определяем название роли (до первой запятой или первые 2 слова)
    $parts = preg_split('/[,;|—\-]+/u', trim($prompt));
    $roleName = trim((string)($parts[0] ?? 'Администратор'));
    if (mb_strlen($roleName) > 24 || $roleName === '') {
        $roleName = 'Администратор';
    }

    // Генерируем безопасное имя CSS-класса
    $slug = preg_replace('/[^a-z0-9]+/i', '-', translitRuToEn($roleName));
    $slug = trim((string)$slug, '-');
    if ($slug === '') $slug = 'role';
    $cls = 'lumina-banner-' . strtolower(substr($slug, 0, 16));
    $anim = 'luminaFlow_' . substr(md5($cls), 0, 5);

    // Палитры по ключевым словам
    $palettes = [
        'fire'   => ['c1' => '#ff2a5f', 'c2' => '#ff7b00', 'c3' => '#ffd000', 'glow' => 'rgba(255, 65, 54, 0.65)',  'bg' => 'rgba(255, 42, 95, 0.16)',  'icon' => '🔥'],
        'ice'    => ['c1' => '#00d2ff', 'c2' => '#3a7bd5', 'c3' => '#a8edea', 'glow' => 'rgba(0, 210, 255, 0.65)',  'bg' => 'rgba(0, 210, 255, 0.15)',  'icon' => '❄️'],
        'neon'   => ['c1' => '#b721ff', 'c2' => '#21d4fd', 'c3' => '#ff00c8', 'glow' => 'rgba(183, 33, 255, 0.7)',  'bg' => 'rgba(183, 33, 255, 0.16)', 'icon' => '⚡'],
        'gold'   => ['c1' => '#f7971e', 'c2' => '#ffd200', 'c3' => '#fff3b0', 'glow' => 'rgba(255, 210, 0, 0.65)',  'bg' => 'rgba(255, 200, 0, 0.15)',  'icon' => '👑'],
        'green'  => ['c1' => '#00f260', 'c2' => '#0575e6', 'c3' => '#38ef7d', 'glow' => 'rgba(0, 242, 96, 0.6)',    'bg' => 'rgba(0, 242, 96, 0.14)',   'icon' => '💎'],
        'pink'   => ['c1' => '#ff4ecd', 'c2' => '#ff85a2', 'c3' => '#ffc3a0', 'glow' => 'rgba(255, 78, 205, 0.65)', 'bg' => 'rgba(255, 78, 205, 0.15)', 'icon' => '🌸'],
    ];

    $pick = 'neon';
    if (preg_match('/огн|красн|кров|fire|red|админ/u', $low)) $pick = 'fire';
    elseif (preg_match('/зим|лед|лёд|син|голуб|снег|ice|blue|winter/u', $low)) $pick = 'ice';
    elseif (preg_match('/золот|vip|вип|желт|жёлт|gold|корон/u', $low)) $pick = 'gold';
    elseif (preg_match('/зелен|зелён|изумруд|токс|green|модер/u', $low)) $pick = 'green';
    elseif (preg_match('/розов|сакур|pink|нежно/u', $low)) $pick = 'pink';

    $p = $palettes[$pick];

    return "1) Настройки группы в АЦ XenForo:\n"
         . "• Текст баннера: {$p['icon']} {$roleName}\n"
         . "• Оформление баннера: Другой, использующий собственное имя CSS-класса\n"
         . "• Имя класса: {$cls}\n\n"
         . "2) Вставьте в поле «CSS для имени пользователя» (цвет ника):\n"
         . "font-weight: 700;\n"
         . "background: linear-gradient(90deg, {$p['c1']}, {$p['c2']}, {$p['c3']}, {$p['c1']});\n"
         . "background-size: 250% auto;\n"
         . "-webkit-background-clip: text;\n"
         . "-webkit-text-fill-color: transparent;\n"
         . "text-shadow: 0 0 12px {$p['glow']};\n"
         . "animation: {$anim} 4s linear infinite;\n\n"
         . "3) Вставьте в шаблон extra.less (баннер роли + анимация):\n"
         . ".{$cls} {\n"
         . "  display: inline-block;\n"
         . "  padding: 4px 12px;\n"
         . "  border-radius: 8px;\n"
         . "  font-weight: 700;\n"
         . "  font-size: 11px;\n"
         . "  letter-spacing: .5px;\n"
         . "  text-transform: uppercase;\n"
         . "  color: #fff;\n"
         . "  background: linear-gradient(135deg, {$p['c1']}, {$p['c2']}, {$p['c3']});\n"
         . "  background-size: 220% 220%;\n"
         . "  border: 1px solid rgba(255,255,255,.25);\n"
         . "  box-shadow: 0 0 14px {$p['glow']};\n"
         . "  animation: {$anim} 4s ease infinite;\n"
         . "}\n"
         . "@keyframes {$anim} {\n"
         . "  0% { background-position: 0% 50%; }\n"
         . "  50% { background-position: 100% 50%; }\n"
         . "  100% { background-position: 0% 50%; }\n"
         . "}";
}

function translitRuToEn(string $s): string {
    $map = [
        'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y',
        'к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
        'х'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya',
    ];
    return strtr(mb_strtolower($s), $map);
}

function handleAiDesignGenerate(int $peerId, string $description): void {
    uiRender($peerId, "✦ ── ИИ-ГЕНЕРАТОР БАННЕРА И НИКА ── ✦\n\n⏳ Генерирую уникальный баннер роли + CSS цвета ника...\n🎨 Запрос: " . mb_substr($description, 0, 160));

    $sysPrompt = "Ты — топ-дизайнер интерфейсов для форумов XenForo 2.2 (в стиле dark-mode, glassmorphism, неон, градиенты, анимации). "
        . "По описанию пользователя сгенерируй ГОТОВЫЙ КОМПЛЕКТ (всё в одном) для XenForo 2.2:\n"
        . "1) Настройки группы в АЦ (текст баннера с подходящим эмодзи и имя CSS-класса вида lumina-banner-...).\n"
        . "2) Готовый CSS для поля «CSS для имени пользователя» (красивый градиентный цвет ника через -webkit-background-clip: text; -webkit-text-fill-color: transparent; text-shadow; animation).\n"
        . "3) Готовый компактный CSS/LESS для шаблона extra.less (сам класс баннера роли с красивым градиентом/стеклом, тенью, обводкой, hover и @keyframes анимацией).\n"
        . "Пиши компактно (до 2400 символов), ЧИСТЫМ текстом без тройных кавычек ``` и без **звёздочек**, чтобы идеально читалось и копировалось прямо из ВКонтакте.";

    $res = aiChatRequest([
        ['role' => 'system', 'content' => $sysPrompt],
        ['role' => 'user', 'content' => "Сделай баннер роли и CSS цвета ника по описанию: {$description}"],
    ], 1300, 0.75);

    if ($res['ok']) {
        $codeBlock = cleanVkText($res['text']);
        $tag = "🤖 Сгенерировано ИИ";
    } else {
        $codeBlock = generateLocalDesignFallback($description);
        $tag = "⚡ Сгенерировано локальным движком LUMINA (ИИ-шлюз занят)";
    }

    $out = "✦ ── ГОТОВЫЙ ДИЗАЙН XENFORO 2.2 ── ✦\n"
         . "{$tag}\n"
         . "━━━━━━━━━━━━━━━━━━━━━━\n"
         . $codeBlock . "\n\n"
         . "━━━━━━━━━━━━━━━━━━━━━━\n"
         . "🎨 Напишите новое описание прямо сюда (например: «Куратор, изумрудный неон, свечение») — сгенерирую новый вариант в этом же сообщении!";

    uiRender($peerId, $out, getDesignAfterKeyboard());
}
