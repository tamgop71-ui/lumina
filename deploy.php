<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function deployFilePath(): string {
    return DATA_DIR . '/deploy.json';
}

function getDefaultDeployState(): array {
    return [
        'zip_source' => '',   // 'local' | 'url' | ''
        'zip_value'  => '',   // filename in DEPLOY_DIR or direct URL
        'sql_source' => '',   // 'local' | 'url' | ''
        'sql_value'  => '',   // filename in DEPLOY_DIR or direct URL
        'sessions'   => [],   // active interactive wizards keyed by vk_id
        'queue'      => [],   // background deploy jobs for worker.php
        'stats'      => [
            'total_deployed' => 0,
            'total_failed'   => 0,
        ],
    ];
}

function loadDeploy(): array {
    $file = deployFilePath();
    if (!is_file($file)) {
        $def = getDefaultDeployState();
        saveDeploy($def);
        return $def;
    }
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return getDefaultDeployState();
    }
    return array_merge(getDefaultDeployState(), $data);
}

function saveDeploy(array $d): void {
    $file = deployFilePath();
    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

function updateDeploy(callable $mutator): array {
    $lockFile = DATA_DIR . '/deploy.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp) @flock($fp, LOCK_EX);

    $d = loadDeploy();
    $res = $mutator($d);
    if (is_array($res)) {
        $d = $res;
    }
    saveDeploy($d);

    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
    return $d;
}

/**
 * Определяет текущий источник архива форума и SQL-дампа (из deploy.json или ENV)
 */
function getDeploySources(?array $d = null): array {
    $d = $d ?? loadDeploy();

    $zipType = (string)($d['zip_source'] ?? '');
    $zipVal  = (string)($d['zip_value'] ?? '');
    if ($zipVal === '' && is_file(DEPLOY_DIR . '/forum.zip')) {
        $zipType = 'local';
        $zipVal  = 'forum.zip';
    } elseif ($zipVal === '' && FORUM_ZIP_URL !== '') {
        $zipType = 'url';
        $zipVal  = FORUM_ZIP_URL;
    }

    $sqlType = (string)($d['sql_source'] ?? '');
    $sqlVal  = (string)($d['sql_value'] ?? '');
    if ($sqlVal === '' && is_file(DEPLOY_DIR . '/forum.sql')) {
        $sqlType = 'local';
        $sqlVal  = 'forum.sql';
    } elseif ($sqlVal === '' && FORUM_SQL_URL !== '') {
        $sqlType = 'url';
        $sqlVal  = FORUM_SQL_URL;
    }

    return [
        'zip_ready'  => ($zipType !== '' && $zipVal !== ''),
        'zip_source' => $zipType,
        'zip_value'  => $zipVal,
        'sql_ready'  => ($sqlType !== '' && $sqlVal !== ''),
        'sql_source' => $sqlType,
        'sql_value'  => $sqlVal,
    ];
}

function hasActiveDeploySession(int $vkId): bool {
    $d = loadDeploy();
    $s = $d['sessions'][(string)$vkId] ?? null;
    if (!is_array($s)) return false;
    // Сессия истекает через 2 часа неактивности
    if ((time() - (int)($s['updated_at'] ?? 0)) > 7200) {
        updateDeploy(function (array &$st) use ($vkId): void {
            unset($st['sessions'][(string)$vkId]);
        });
        return false;
    }
    return true;
}

function clearDeploySession(int $vkId): void {
    updateDeploy(function (array &$st) use ($vkId): void {
        unset($st['sessions'][(string)$vkId]);
    });
}

function cancelButtonKb(): string {
    return makeInlineKeyboard([[
        ['label' => '❌ Отменить установку', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
    ]]);
}

/**
 * Запуск пошагового мастера автозаливки в ЛС покупателя
 */
function startDeploySession(int $vkId, string $orderLabel, string $productName = 'Форум под ключ'): void {
    updateDeploy(function (array &$st) use ($vkId, $orderLabel, $productName): void {
        $st['sessions'][(string)$vkId] = [
            'order_label'  => $orderLabel,
            'product_name' => $productName,
            'step'         => 'domain',
            'domain'       => '',
            'ftp_host'     => '',
            'ftp_port'     => 21,
            'ftp_user'     => '',
            'ftp_pass'     => '',
            'ftp_path'     => '/',
            'use_db'       => false,
            'db_host'      => 'localhost',
            'db_name'      => '',
            'db_user'      => '',
            'db_pass'      => '',
            'updated_at'   => time(),
        ];
    });

    $msg = "🚀 Мастер автоматической установки форума LUMINA\n"
         . "━━━━━━━━━━━━━━━━━━\n"
         . "📦 Услуга: {$productName}\n"
         . "🆔 Заказ: {$orderLabel}\n\n"
         . "Бот сам зальёт и распакует файлы на ваш хостинг за ~20–30 секунд. Все пароли автоматически удаляются сразу после установки!\n\n"
         . "Шаг 1 из 5 — Введите ваш **домен** (например: `myforum.ru` или `forum.site.ru`):";

    sendMessage($vkId, $msg, cancelButtonKb());
}

/**
 * Нормализация домена
 */
function cleanDomainInput(string $raw): string {
    $d = trim(mb_strtolower($raw));
    $d = (string)preg_replace('#^https?://#i', '', $d);
    $d = explode('/', $d)[0];
    $d = trim($d, " \t\n\r\0\x0B.");
    if (!preg_match('/^[a-z0-9а-яё.-]+\.[a-zа-яё]{2,}$/iu', $d)) {
        return '';
    }
    return $d;
}

/**
 * FTP: получить список папок/файлов в указанной директории через cURL (с авто-fallback TLS -> plain)
 */
function ftpListDirectory(string $host, int $port, string $user, string $pass, string $path = '/'): array {
    $cleanPath = '/' . trim($path, '/');
    if ($cleanPath !== '/') $cleanPath .= '/';
    $url = "ftp://{$host}:{$port}{$cleanPath}";

    $tryModes = [CURLUSESSL_TRY, CURLUSESSL_NONE];
    $lastErr = '';

    foreach ($tryModes as $sslMode) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_USERPWD        => "{$user}:{$pass}",
            CURLOPT_DIRLISTONLY    => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_NOSIGNAL       => 1,
            CURLOPT_FTP_USE_EPSV   => true,
            CURLOPT_USE_SSL        => $sslMode,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_errno($ch);
        curl_close($ch);

        if ($res !== false) {
            $items = array_values(array_filter(
                array_map('trim', preg_split('/\r\n|\r|\n/', (string)$res)),
                fn($x) => $x !== '' && $x !== '.' && $x !== '..'
            ));
            return ['ok' => true, 'items' => $items, 'ssl_mode' => $sslMode];
        }
        $lastErr = "({$code}) {$err}";
        // Если ошибка авторизации (67) — не тратим время на второй проход
        if ($code === 67) break;
    }

    return ['ok' => false, 'error' => $lastErr, 'items' => []];
}

/**
 * FTP: загрузка локального файла на хостинг через cURL
 */
function ftpUploadFile(string $host, int $port, string $user, string $pass, string $remoteDir, string $remoteFileName, string $localPath): array {
    if (!is_file($localPath)) {
        return ['ok' => false, 'error' => "Локальный файл {$localPath} не найден"];
    }
    $dir = '/' . trim($remoteDir, '/');
    $remotePath = ($dir === '/' ? '' : $dir) . '/' . ltrim($remoteFileName, '/');
    $url = "ftp://{$host}:{$port}{$remotePath}";

    $tryModes = [CURLUSESSL_TRY, CURLUSESSL_NONE];
    $lastErr = '';

    foreach ($tryModes as $sslMode) {
        $fp = @fopen($localPath, 'rb');
        if (!$fp) {
            return ['ok' => false, 'error' => 'Не удалось открыть локальный файл для чтения'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_USERPWD                 => "{$user}:{$pass}",
            CURLOPT_UPLOAD                  => true,
            CURLOPT_INFILE                  => $fp,
            CURLOPT_INFILESIZE              => (int)filesize($localPath),
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
            CURLOPT_RETURNTRANSFER          => true,
            CURLOPT_CONNECTTIMEOUT          => 12,
            CURLOPT_TIMEOUT                 => 300,
            CURLOPT_NOSIGNAL                => 1,
            CURLOPT_FTP_USE_EPSV            => true,
            CURLOPT_USE_SSL                 => $sslMode,
            CURLOPT_SSL_VERIFYPEER          => false,
            CURLOPT_SSL_VERIFYHOST          => 0,
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_errno($ch);
        curl_close($ch);
        @fclose($fp);

        if ($ok !== false) {
            return ['ok' => true];
        }
        $lastErr = "({$code}) {$err}";
        if ($code === 67) break;
    }

    return ['ok' => false, 'error' => $lastErr];
}

/**
 * Подбор наиболее вероятных корневых папок сайта по списку FTP-директорий
 */
function detectLikelyWebRoots(string $host, int $port, string $user, string $pass, string $domain, array $rootItems): array {
    $candidates = [];
    $lowerMap = [];
    foreach ($rootItems as $item) {
        $lowerMap[mb_strtolower($item)] = $item;
    }

    if (isset($lowerMap['public_html'])) {
        $candidates[] = '/' . $lowerMap['public_html'];
    }
    if (isset($lowerMap['htdocs'])) {
        $candidates[] = '/' . $lowerMap['htdocs'];
    }
    if (isset($lowerMap['httpdocs'])) {
        $candidates[] = '/' . $lowerMap['httpdocs'];
    }
    if (isset($lowerMap['www'])) {
        $sub = ftpListDirectory($host, $port, $user, $pass, '/' . $lowerMap['www']);
        if ($sub['ok'] && !empty($sub['items'])) {
            foreach ($sub['items'] as $sItem) {
                if (str_contains(mb_strtolower($sItem), mb_strtolower($domain))) {
                    $candidates[] = '/' . $lowerMap['www'] . '/' . $sItem;
                }
            }
            if (empty($candidates)) {
                $candidates[] = '/' . $lowerMap['www'] . '/' . $sub['items'][0];
            }
        }
        $candidates[] = '/' . $lowerMap['www'];
    }
    if (isset($lowerMap['domains'])) {
        $sub = ftpListDirectory($host, $port, $user, $pass, '/' . $lowerMap['domains']);
        if ($sub['ok'] && !empty($sub['items'])) {
            foreach ($sub['items'] as $sItem) {
                if (str_contains(mb_strtolower($sItem), mb_strtolower($domain))) {
                    $candidates[] = '/' . $lowerMap['domains'] . '/' . $sItem . '/public_html';
                }
            }
        }
    }
    if (isset($lowerMap[mb_strtolower($domain)])) {
        $candidates[] = '/' . $lowerMap[mb_strtolower($domain)] . '/public_html';
    }

    $candidates[] = '/';
    return array_values(array_unique(array_slice($candidates, 0, 4)));
}

/**
 * Обработка сообщений пользователя внутри активного мастера автозаливки
 */
function handleDeploySessionInput(int $vkId, string $text, bool $isButtonCmd): bool {
    if (!hasActiveDeploySession($vkId)) {
        return false;
    }

    $trimText = trim($text);
    $lower = mb_strtolower($trimText);

    if ($lower === '!заливка_отмена' || $lower === 'отмена') {
        clearDeploySession($vkId);
        sendMessage($vkId, "❌ Автоматическая установка отменена. Все введённые данные удалены.\nЕсли передумаете — напишите в ЛС сообщества.");
        return true;
    }

    $d = loadDeploy();
    $s = $d['sessions'][(string)$vkId];
    $step = (string)($s['step'] ?? 'domain');

    switch ($step) {
        case 'domain':
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠️ Некорректный домен. Введите адрес сайта без лишних слов, например: `myforum.ru`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dom): void {
                $st['sessions'][(string)$vkId]['domain'] = $dom;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_host';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "✅ Домен: {$dom}\n\n"
                . "Шаг 2 из 5 — Введите **FTP-хост (сервер / IP)** от вашего хостинга.\n"
                . "Например: `ftp.myforum.ru` или `91.123.45.67` (если порт нестандартный — `host:2121`):",
                cancelButtonKb()
            );
            return true;

        case 'ftp_host':
            $hostRaw = preg_replace('#^ftps?://#i', '', $trimText);
            $hostRaw = trim((string)$hostRaw, " /");
            $port = 21;
            if (str_contains($hostRaw, ':')) {
                [$hPart, $pPart] = explode(':', $hostRaw, 2);
                $hostRaw = trim($hPart);
                $pNum = (int)$pPart;
                if ($pNum > 0 && $pNum <= 65535) $port = $pNum;
            }
            if ($hostRaw === '' || preg_match('/\s/', $hostRaw)) {
                sendMessage($vkId, "⚠️ Неверный формат FTP-хоста. Пример: `91.123.45.67` или `ftp.site.ru`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $hostRaw, $port): void {
                $st['sessions'][(string)$vkId]['ftp_host'] = $hostRaw;
                $st['sessions'][(string)$vkId]['ftp_port'] = $port;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_user';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "✅ FTP-хост: {$hostRaw}:{$port}\n\nШаг 3 из 5 — Введите **FTP-логин**:", cancelButtonKb());
            return true;

        case 'ftp_user':
            if ($trimText === '' || preg_match('/\s/', $trimText)) {
                sendMessage($vkId, "⚠️ Логин не должен содержать пробелы. Введите **FTP-логин** ещё раз:", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $trimText): void {
                $st['sessions'][(string)$vkId]['ftp_user'] = $trimText;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_pass';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "✅ FTP-логин: {$trimText}\n\nШаг 4 из 5 — Введите **FTP-пароль** (будет удалён сразу после установки):", cancelButtonKb());
            return true;

        case 'ftp_pass':
            if ($trimText === '') {
                sendMessage($vkId, "⚠️ Введите **FTP-пароль**:", cancelButtonKb());
                return true;
            }
            $host = (string)$s['ftp_host'];
            $port = (int)($s['ftp_port'] ?? 21);
            $user = (string)$s['ftp_user'];
            $dom  = (string)$s['domain'];

            // Сразу проверяем подключение к FTP и сканируем папки!
            $check = ftpListDirectory($host, $port, $user, $trimText, '/');
            if (!$check['ok']) {
                updateDeploy(function (array &$st) use ($vkId): void {
                    $st['sessions'][(string)$vkId]['step'] = 'ftp_host';
                    $st['sessions'][(string)$vkId]['updated_at'] = time();
                });
                sendMessage(
                    $vkId,
                    "❌ Не удалось подключиться к FTP ({$host}:{$port}):\n{$check['error']}\n\n"
                    . "Проверьте данные и введите **FTP-хост** заново (или нажмите «Отменить установку»):",
                    cancelButtonKb()
                );
                return true;
            }

            $candidates = detectLikelyWebRoots($host, $port, $user, $trimText, $dom, $check['items']);
            updateDeploy(function (array &$st) use ($vkId, $trimText): void {
                $st['sessions'][(string)$vkId]['ftp_pass'] = $trimText;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_path';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });

            $btnRows = [];
            foreach ($candidates as $cand) {
                $btnRows[] = [[
                    'label'   => "📁 {$cand}",
                    'payload' => ['cmd' => $cand],
                    'color'   => 'primary',
                ]];
            }
            $btnRows[] = [
                ['label' => '❌ Отменить установку', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
            ];

            $preview = empty($check['items']) ? '(пусто)' : implode(', ', array_slice($check['items'], 0, 12));
            sendMessage(
                $vkId,
                "✅ Подключение к FTP успешно!\n"
                . "📂 В корне найдено: {$preview}\n\n"
                . "Шаг 5 из 5 — Выберите **корневую папку сайта** кнопкой ниже или напишите путь вручную (например `/www/{$dom}` или `/public_html`):",
                makeInlineKeyboard($btnRows)
            );
            return true;

        case 'ftp_path':
            $path = '/' . trim($trimText, '/');
            $sources = getDeploySources($d);

            updateDeploy(function (array &$st) use ($vkId, $path): void {
                $st['sessions'][(string)$vkId]['ftp_path'] = $path;
                $st['sessions'][(string)$vkId]['step'] = 'db_ask';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });

            $dbNote = $sources['sql_ready']
                ? "У нас подключён готовый дамп базы данных — если укажете данные пустой MySQL-базы, бот сам пропишет `src/config.php` и развернёт готовый форум под ключ!"
                : "Если укажете данные MySQL-базы, бот сразу пропишет `src/config.php` (либо нажмите «Только файлы», чтобы пройти установку в браузере).";

            $kb = makeInlineKeyboard([
                [
                    ['label' => '⚡ Только файлы (пропустить БД)', 'payload' => ['cmd' => '!заливка_без_бд'], 'color' => 'positive'],
                ],
                [
                    ['label' => '❌ Отменить установку', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
                ],
            ]);

            sendMessage(
                $vkId,
                "✅ Папка установки: `{$path}`\n\n"
                . "🗄 База данных MySQL (необязательно):\n{$dbNote}\n\n"
                . "• Нажмите **«⚡ Только файлы»** для мгновенной заливки;\n"
                . "• ИЛИ отправьте данные БД одной строкой через `|`:\n`хост | имя_бд | пользователь | пароль`\n"
                . "(пример: `localhost | u12345_forum | u12345_user | MyPass123`)",
                $kb
            );
            return true;

        case 'db_ask':
            $useDb = false;
            $dbHost = 'localhost';
            $dbName = '';
            $dbUser = '';
            $dbPass = '';

            if ($lower !== '!заливка_без_бд' && $lower !== 'пропустить') {
                $parts = array_map('trim', explode('|', $trimText, 4));
                if (count($parts) < 4 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
                    sendMessage(
                        $vkId,
                        "⚠️ Неверный формат БД. Отправьте 4 параметра через `|`:\n`localhost | имя_бд | логин | пароль`\nИли нажмите кнопку «⚡ Только файлы».",
                        makeInlineKeyboard([
                            [['label' => '⚡ Только файлы (пропустить БД)', 'payload' => ['cmd' => '!заливка_без_бд'], 'color' => 'positive']],
                            [['label' => '❌ Отменить установку', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative']],
                        ])
                    );
                    return true;
                }
                $useDb  = true;
                $dbHost = $parts[0];
                $dbName = $parts[1];
                $dbUser = $parts[2];
                $dbPass = $parts[3];
            }

            // Ставим задачу в фоновую очередь для worker.php и очищаем интерактивную сессию
            $jobId = 'dep_' . time() . '_' . bin2hex(random_bytes(3));
            updateDeploy(function (array &$st) use ($vkId, $s, $jobId, $useDb, $dbHost, $dbName, $dbUser, $dbPass): void {
                $st['queue'][] = [
                    'id'           => $jobId,
                    'vk_id'        => $vkId,
                    'order_label'  => (string)($s['order_label'] ?? ''),
                    'product_name' => (string)($s['product_name'] ?? 'Форум под ключ'),
                    'domain'       => (string)($s['domain'] ?? ''),
                    'ftp_host'     => (string)($s['ftp_host'] ?? ''),
                    'ftp_port'     => (int)($s['ftp_port'] ?? 21),
                    'ftp_user'     => (string)($s['ftp_user'] ?? ''),
                    'ftp_pass'     => (string)($s['ftp_pass'] ?? ''),
                    'ftp_path'     => (string)($s['ftp_path'] ?? '/'),
                    'use_db'       => $useDb,
                    'db_host'      => $dbHost,
                    'db_name'      => $dbName,
                    'db_user'      => $dbUser,
                    'db_pass'      => $dbPass,
                    'status'       => 'queued',
                    'created_at'   => time(),
                ];
                unset($st['sessions'][(string)$vkId]);
            });

            $modeTxt = $useDb ? "Файлы + настройка БД ({$dbName})" : "Только заливка и распаковка файлов";
            sendMessage(
                $vkId,
                "⏳ Задача `{$jobId}` поставлена в очередь!\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "🌐 Домен: {$s['domain']}\n"
                . "📁 Папка: {$s['ftp_path']}\n"
                . "⚙️ Режим: {$modeTxt}\n\n"
                . "Бот уже начинает загрузку на ваш хостинг. Обычно это занимает 15–40 секунд — я пришлю отчёт сюда сразу по завершении!"
            );
            return true;
    }

    return false;
}

/**
 * Генерация одноразового самоудаляющегося PHP-распаковщика для хостинга клиента
 */
function buildUnpackerPhpScript(string $token, array $job, bool $hasSqlFile): string {
    $tExp      = var_export($token, true);
    $domExp    = var_export((string)($job['domain'] ?? ''), true);
    $useDbExp  = !empty($job['use_db']) ? 'true' : 'false';
    $dbHostExp = var_export((string)($job['db_host'] ?? 'localhost'), true);
    $dbNameExp = var_export((string)($job['db_name'] ?? ''), true);
    $dbUserExp = var_export((string)($job['db_user'] ?? ''), true);
    $dbPassExp = var_export((string)($job['db_pass'] ?? ''), true);
    $hasSqlExp = $hasSqlFile ? 'true' : 'false';

    return <<<PHP
<?php
@set_time_limit(300);
@ini_set('memory_limit', '256M');

\$EXPECTED_TOKEN = {$tExp};
\$DOMAIN         = {$domExp};
\$USE_DB         = {$useDbExp};
\$DB_HOST        = {$dbHostExp};
\$DB_NAME        = {$dbNameExp};
\$DB_USER        = {$dbUserExp};
\$DB_PASS        = {$dbPassExp};
\$HAS_SQL        = {$hasSqlExp};

\$got = (string)(\$_GET['token'] ?? '');
if (\$got === '' || !hash_equals(\$EXPECTED_TOKEN, \$got)) {
    http_response_code(403);
    exit('Forbidden');
}

\$isJson = (($_GET['json'] ?? '') === '1');
\$steps  = [];
\$errors = [];
\$dir    = __DIR__;
\$zipPath = \$dir . '/forum.zip';
\$sqlPath = \$dir . '/forum.sql';

// 1. Распаковка forum.zip
if (!is_file(\$zipPath)) {
    \$errors[] = 'Архив forum.zip не найден на хостинге.';
} else {
    \$extracted = false;
    if (class_exists('ZipArchive')) {
        \$zip = new ZipArchive();
        if (\$zip->open(\$zipPath) === true) {
            \$zip->extractTo(\$dir);
            \$zip->close();
            \$extracted = true;
            \$steps[] = 'Архив forum.zip успешно распакован (ZipArchive).';
        } else {
            \$errors[] = 'Не удалось открыть forum.zip через ZipArchive.';
        }
    } elseif (class_exists('PharData')) {
        try {
            \$phar = new PharData(\$zipPath);
            \$phar->extractTo(\$dir, null, true);
            \$extracted = true;
            \$steps[] = 'Архив forum.zip успешно распакован (PharData).';
        } catch (Throwable \$e) {
            \$errors[] = 'PharData ошибка: ' . \$e->getMessage();
        }
    } else {
        \$errors[] = 'На хостинге отключено расширение PHP ZipArchive.';
    }

    // Если файлы оказались внутри подпапки upload/ (частый формат сборок XenForo) — поднимаем на уровень вверх
    if (\$extracted && !is_file(\$dir . '/index.php') && is_dir(\$dir . '/upload') && is_file(\$dir . '/upload/index.php')) {
        \$uDir = \$dir . '/upload';
        foreach (scandir(\$uDir) as \$entry) {
            if (\$entry === '.' || \$entry === '..') continue;
            @rename(\$uDir . '/' . \$entry, \$dir . '/' . \$entry);
        }
        @rmdir(\$uDir);
        \$steps[] = 'Файлы перенесены из подпапки upload/ в корень сайта.';
    }
}

// 2. Запись src/config.php и импорт SQL (если включено)
if (empty(\$errors) && \$USE_DB) {
    if (is_dir(\$dir . '/src')) {
        \$cfgContent = "<?php\n\n"
            . "\$config['db']['host'] = " . var_export(\$DB_HOST, true) . ";\n"
            . "\$config['db']['port'] = '3306';\n"
            . "\$config['db']['username'] = " . var_export(\$DB_USER, true) . ";\n"
            . "\$config['db']['password'] = " . var_export(\$DB_PASS, true) . ";\n"
            . "\$config['db']['dbname'] = " . var_export(\$DB_NAME, true) . ";\n"
            . "\$config['fullUnicode'] = true;\n";
        if (@file_put_contents(\$dir . '/src/config.php', \$cfgContent) !== false) {
            \$steps[] = 'Файл src/config.php создан с вашими данными БД.';
        } else {
            \$errors[] = 'Не удалось записать src/config.php (проверьте права на папку src/).';
        }
    }

    if (\$HAS_SQL && is_file(\$sqlPath)) {
        try {
            \$dsn = "mysql:host={\$DB_HOST};dbname={\$DB_NAME};charset=utf8mb4";
            \$pdo = new PDO(\$dsn, \$DB_USER, \$DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            \$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

            \$fp = fopen(\$sqlPath, 'rb');
            if (\$fp) {
                \$query = '';
                \$count = 0;
                while ((\$line = fgets(\$fp)) !== false) {
                    \$trim = trim(\$line);
                    if (\$trim === '' || str_starts_with(\$trim, '--') || str_starts_with(\$trim, '#')) continue;
                    \$query .= \$line;
                    if (substr(rtrim(\$trim), -1) === ';') {
                        \$pdo->exec(\$query);
                        \$query = '';
                        \$count++;
                    }
                }
                fclose(\$fp);
                \$steps[] = "Дамп БД успешно импортирован (выполнено запросов: {\$count}).";
            }
            \$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

            // Обновляем boardUrl в XenForo, если таблица xf_option существует
            if (\$DOMAIN !== '') {
                try {
                    \$stmt = \$pdo->prepare("UPDATE xf_option SET option_value = ? WHERE option_id = 'boardUrl'");
                    \$stmt->execute(['https://' . \$DOMAIN]);
                } catch (Throwable \$ignore) {}
            }
        } catch (Throwable \$e) {
            \$errors[] = 'Ошибка импорта БД: ' . \$e->getMessage();
        }
    }
}

// 3. Самоудаление временных файлов
@unlink(\$zipPath);
if (is_file(\$sqlPath)) @unlink(\$sqlPath);
@unlink(__FILE__);

\$ok = empty(\$errors);
\$nextUrl = (\$DOMAIN !== '') ? ('https://' . \$DOMAIN . (\$USE_DB && \$HAS_SQL ? '/' : '/install/')) : '/';

if (\$isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => \$ok, 'steps' => \$steps, 'errors' => \$errors, 'next_url' => \$nextUrl], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
\$title = \$ok ? '✅ Форум LUMINA успешно распакован!' : '⚠️ Распаковка завершена с ошибками';
echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>LUMINA Auto-Deploy</title>'
   . '<style>body{background:#0f111a;color:#e6e8f0;font-family:system-ui,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px}'
   . '.card{background:#181c2c;border:1px solid #2b324d;border-radius:16px;padding:28px;max-width:560px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.4)}'
   . 'h2{margin-top:0}li{margin:8px 0}.btn{display:inline-block;margin-top:16px;padding:12px 20px;background:#6366f1;color:#fff;text-decoration:none;border-radius:10px;font-weight:600}</style>'
   . '</head><body><div class="card"><h2>' . \$title . '</h2><ul>';
foreach (\$steps as \$st) echo '<li>✅ ' . htmlspecialchars(\$st) . '</li>';
foreach (\$errors as \$er) echo '<li>❌ ' . htmlspecialchars(\$er) . '</li>';
echo '</ul><p style="opacity:.75;font-size:14px">Временные файлы и распаковщик автоматически удалены.</p>';
if (\$ok) echo '<a class="btn" href="' . htmlspecialchars(\$nextUrl) . '">Перейти на форум →</a>';
echo '</div></body></html>';
PHP;
}

/**
 * Подготовка локального файла (скачивание по URL в /tmp, если источник — прямая ссылка)
 */
function resolveDeployArtifact(string $sourceType, string $sourceVal, string $tmpName): ?string {
    if ($sourceType === 'local' && $sourceVal !== '') {
        $p = DEPLOY_DIR . '/' . basename($sourceVal);
        return is_file($p) ? $p : null;
    }
    if ($sourceType === 'url' && $sourceVal !== '') {
        $cachePath = '/tmp/' . $tmpName;
        // Кэшируем скачанный по URL архив на 30 минут, чтобы не качать повторно при нескольких заказах подряд
        if (is_file($cachePath) && (time() - (int)@filemtime($cachePath)) < 1800 && (int)@filesize($cachePath) > 0) {
            return $cachePath;
        }
        if (downloadFileBinary($sourceVal, $cachePath)) {
            return $cachePath;
        }
    }
    return null;
}

/**
 * HTTP-вызов распаковщика на домене клиента (пробует https, затем http)
 */
function triggerRemoteUnpacker(string $domain, string $unpackFile, string $token): array {
    $urls = [
        "https://{$domain}/{$unpackFile}?token={$token}&json=1",
        "http://{$domain}/{$unpackFile}?token={$token}&json=1",
    ];
    $lastErr = '';
    foreach ($urls as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_NOSIGNAL       => 1,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => 'LUMINA-AutoDeploy/1.0',
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw !== false && $httpCode === 200) {
            $json = json_decode((string)$raw, true);
            if (is_array($json) && array_key_exists('ok', $json)) {
                return ['called' => true, 'data' => $json];
            }
            $lastErr = 'Сервер вернул не JSON (возможно, включён Cloudflare/защита от ботов).';
        } else {
            $lastErr = "HTTP {$httpCode} {$err}";
        }
    }
    return ['called' => false, 'error' => $lastErr];
}

/**
 * Фоновая обработка очереди автозаливки (вызывается из worker.php каждые 4 сек)
 */
function processNextDeployJob(): void {
    $job = null;
    $jobIndex = -1;

    updateDeploy(function (array &$st) use (&$job, &$jobIndex): void {
        foreach ($st['queue'] as $idx => $item) {
            if (($item['status'] ?? '') === 'queued') {
                $st['queue'][$idx]['status'] = 'running';
                $job = $item;
                $jobIndex = $idx;
                break;
            }
        }
    });

    if (!$job) return;

    $vkId   = (int)$job['vk_id'];
    $jobId  = (string)$job['id'];
    $domain = (string)$job['domain'];
    $host   = (string)$job['ftp_host'];
    $port   = (int)($job['ftp_port'] ?? 21);
    $user   = (string)$job['ftp_user'];
    $pass   = (string)$job['ftp_pass'];
    $path   = (string)($job['ftp_path'] ?? '/');
    $useDb  = !empty($job['use_db']);

    file_put_contents('php://stderr', "[DEPLOY START] id={$jobId} vk={$vkId} domain={$domain}" . PHP_EOL);

    $sources = getDeploySources();
    $zipLocal = resolveDeployArtifact($sources['zip_source'], $sources['zip_value'], 'lumina_forum.zip');
    $sqlLocal = ($useDb && $sources['sql_ready'])
        ? resolveDeployArtifact($sources['sql_source'], $sources['sql_value'], 'lumina_forum.sql')
        : null;

    $finalStatus = 'error';
    $finalNote   = '';

    if (!$zipLocal) {
        $finalNote = 'Архив форума (forum.zip) не настроен администратором.';
        sendMessage($vkId, "⚠️ Не удалось начать заливку: администратор ещё не загрузил архив форума. Мы уже уведомили его, скоро всё установим!");
        foreach (BOT_OWNER_IDS as $ownId) {
            sendMessage($ownId, "⚠️ [АВТОЗАЛИВКА] Заказ {$job['order_label']} от vk.com/id{$vkId} не выполнен: не задан архив форума (!заливка архив [URL]).");
        }
    } else {
        // 1. Загружаем forum.zip
        $upZip = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.zip', $zipLocal);
        if (!$upZip['ok']) {
            $finalNote = 'Ошибка загрузки forum.zip по FTP: ' . $upZip['error'];
            sendMessage($vkId, "❌ Ошибка загрузки архива на ваш хостинг:\n{$upZip['error']}\n\nПроверьте свободное место на диске и права на папку `{$path}`. Ваши пароли удалены из памяти бота.");
        } else {
            // 2. Если есть SQL-дамп и клиент указал БД — загружаем forum.sql
            $sqlUploaded = false;
            if ($sqlLocal !== null) {
                $upSql = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.sql', $sqlLocal);
                $sqlUploaded = !empty($upSql['ok']);
            }

            // 3. Создаём и загружаем одноразовый распаковщик
            $token = bin2hex(random_bytes(16));
            $unpackFile = 'lumina_unpack_' . substr($token, 0, 8) . '.php';
            $tmpUnpack = '/tmp/' . $unpackFile;
            @file_put_contents($tmpUnpack, buildUnpackerPhpScript($token, $job, $sqlUploaded));

            $upScript = ftpUploadFile($host, $port, $user, $pass, $path, $unpackFile, $tmpUnpack);
            @unlink($tmpUnpack);

            if (!$upScript['ok']) {
                $finalNote = 'Ошибка загрузки распаковщика: ' . $upScript['error'];
                sendMessage($vkId, "❌ Архив залит, но не удалось загрузить скрипт распаковки: {$upScript['error']}. Вы можете распаковать `forum.zip` вручную в панели хостинга.");
            } else {
                // 4. Пробуем автоматически дёрнуть распаковщик по HTTP(S)
                $trig = triggerRemoteUnpacker($domain, $unpackFile, $token);
                if ($trig['called']) {
                    $resData = $trig['data'];
                    if (!empty($resData['ok'])) {
                        $finalStatus = 'done';
                        $nextUrl = (string)($resData['next_url'] ?? "https://{$domain}/");
                        $stepsTxt = implode("\n", array_map(fn($x) => "• ✅ {$x}", (array)($resData['steps'] ?? [])));
                        sendMessage(
                            $vkId,
                            "🎉 Форум успешно установлен на ваш хостинг!\n"
                            . "━━━━━━━━━━━━━━━━━━\n"
                            . "🌐 Домен: https://{$domain}\n"
                            . "{$stepsTxt}\n\n"
                            . "👉 Перейти: {$nextUrl}\n"
                            . "🔒 Временные файлы и ваши пароли полностью удалены. В целях безопасности рекомендуем сменить FTP-пароль в панели хостинга."
                        );
                        $finalNote = 'Успешно распаковано автоматически';
                    } else {
                        $errsTxt = implode("\n", array_map(fn($x) => "• ❌ {$x}", (array)($resData['errors'] ?? [])));
                        $finalNote = 'Распаковщик вернул ошибки: ' . implode('; ', (array)($resData['errors'] ?? []));
                        sendMessage($vkId, "⚠️ Заливка завершилась с замечаниями:\n{$errsTxt}\n\nЕсли нужна помощь — напишите в ЛС сообщества, донастроим бесплатно.");
                    }
                } else {
                    // Fallback: если Cloudflare / DNS / блок ботов — даём клиенту одноразовую ссылку в браузере
                    $finalStatus = 'done';
                    $manualLink = "https://{$domain}/{$unpackFile}?token={$token}";
                    $finalNote = 'Файлы залиты, выдана одноразовая ссылка распаковки (' . $trig['error'] . ')';
                    sendMessage(
                        $vkId,
                        "📦 Файлы форума успешно загружены на ваш хостинг!\n"
                        . "━━━━━━━━━━━━━━━━━━\n"
                        . "Из-за защиты хостинга/Cloudflare бот не смог запустить распаковку сам.\n"
                        . "👉 Просто нажмите кнопку ниже **1 раз** — сайт мгновенно распакуется, настроит всё и сам удалит временные файлы!\n\n"
                        . "🔒 Ваши пароли уже удалены из памяти бота.",
                        makeInlineKeyboard([[
                            ['type' => 'open_link', 'link' => $manualLink, 'label' => '🚀 Завершить распаковку форума'],
                        ]])
                    );
                }
            }
        }
    }

    // 5. ОБЯЗАТЕЛЬНО стираем пароли из deploy.json и обновляем статистику
    updateDeploy(function (array &$st) use ($jobId, $finalStatus, $finalNote): void {
        foreach ($st['queue'] as $i => $item) {
            if (($item['id'] ?? '') === $jobId) {
                $st['queue'][$i]['status']      = $finalStatus;
                $st['queue'][$i]['ftp_pass']    = '***WIPED***';
                $st['queue'][$i]['db_pass']     = '***WIPED***';
                $st['queue'][$i]['finished_at'] = time();
                $st['queue'][$i]['note']        = $finalNote;
                break;
            }
        }
        // Храним только последние 30 записей истории
        if (count($st['queue']) > 30) {
            $st['queue'] = array_slice($st['queue'], -30);
        }
        if ($finalStatus === 'done') {
            $st['stats']['total_deployed'] = (int)($st['stats']['total_deployed'] ?? 0) + 1;
        } else {
            $st['stats']['total_failed'] = (int)($st['stats']['total_failed'] ?? 0) + 1;
        }
    });

    // Отчёт владельцам бота
    $icon = $finalStatus === 'done' ? '✅' : '❌';
    foreach (BOT_OWNER_IDS as $ownId) {
        sendMessage(
            $ownId,
            "{$icon} [АВТОЗАЛИВКА] Заказ {$job['order_label']}\n"
            . "👤 Клиент: [id{$vkId}|vk.com/id{$vkId}]\n"
            . "🌐 Домен: {$domain} (папка {$path})\n"
            . "📋 Итог: {$finalNote}"
        );
    }
    file_put_contents('php://stderr', "[DEPLOY END] id={$jobId} status={$finalStatus} note={$finalNote}" . PHP_EOL);
}

/**
 * Админ-команды управления автозаливкой (только для владельцев)
 */
function handleDeployAdminCommand(string $cmd, string $args, int $peerId, int $fromId, array $msg): bool {
    if (!in_array($cmd, ['заливка', 'deploy'], true)) {
        return false;
    }

    $parts = preg_split('/\s+/u', trim($args), 2);
    $sub = mb_strtolower((string)($parts[0] ?? ''));
    $val = trim((string)($parts[1] ?? ''));

    if ($sub === '' || $sub === 'статус' || $sub === 'status') {
        $d = loadDeploy();
        $src = getDeploySources($d);
        $zipInfo = $src['zip_ready']
            ? ($src['zip_source'] === 'local' ? "🟢 Локальный ({$src['zip_value']})" : "🟢 URL ({$src['zip_value']})")
            : '🔴 Не задан';
        $sqlInfo = $src['sql_ready']
            ? ($src['sql_source'] === 'local' ? "🟢 Локальный ({$src['sql_value']})" : "🟢 URL ({$src['sql_value']})")
            : '⚪ Не задан (только файлы + config.php)';

        $queued = count(array_filter($d['queue'] ?? [], fn($x) => in_array($x['status'] ?? '', ['queued', 'running'], true)));

        sendMessage(
            $peerId,
            "🚀 Модуль автозаливки форума LUMINA\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "📦 Архив форума: {$zipInfo}\n"
            . "🗄 Дамп БД (.sql): {$sqlInfo}\n"
            . "⏳ В очереди: {$queued} | ✅ Установок: " . (int)($d['stats']['total_deployed'] ?? 0) . " | ❌ Ошибок: " . (int)($d['stats']['total_failed'] ?? 0) . "\n\n"
            . "Команды:\n"
            . "• !заливка архив [прямая_ссылка] (или прикрепите .zip)\n"
            . "• !заливка дамп [прямая_ссылка] (или прикрепите .sql / сброс)\n"
            . "• !заливка выдать [vk_id] — запустить мастер клиенту вручную\n"
            . "• !заливка тест — проверить мастер на себе\n"
            . "• !товар автозаливка [ID] — привязать товар магазина к автозаливке"
        );
        return true;
    }

    if (in_array($sub, ['архив', 'zip'], true)) {
        // 1. Проверяем прикреплённый документ
        $doc = null;
        foreach (($msg['attachments'] ?? []) as $att) {
            if (($att['type'] ?? '') === 'doc' && !empty($att['doc']['url'])) {
                $doc = $att['doc'];
                break;
            }
        }
        if ($doc) {
            $dest = DEPLOY_DIR . '/forum.zip';
            if (!downloadFileBinary((string)$doc['url'], $dest)) {
                sendMessage($peerId, "⚠️ Не удалось скачать прикреплённый архив из ВК.");
                return true;
            }
            $mb = round(((int)@filesize($dest)) / 1048576, 2);
            updateDeploy(function (array &$st): void {
                $st['zip_source'] = 'local';
                $st['zip_value']  = 'forum.zip';
            });
            sendMessage($peerId, "✅ Архив форума сохранён локально (`forum.zip`, {$mb} МБ) и готов к автозаливке!");
            return true;
        }
        // 2. Или прямая ссылка
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['zip_source'] = 'url';
                $st['zip_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.zip');
            sendMessage($peerId, "✅ Прямая ссылка на архив форума сохранена!\nБот будет скачивать и заливать его клиентам автоматически.");
            return true;
        }
        sendMessage($peerId, "⚠️ Прикрепите `.zip`-архив к сообщению с командой `!заливка архив` ИЛИ укажите прямую ссылку:\n`!заливка архив https://site.ru/forum.zip`");
        return true;
    }

    if (in_array($sub, ['дамп', 'sql', 'бд'], true)) {
        if (in_array(mb_strtolower($val), ['сброс', 'удалить', 'off', 'выкл'], true)) {
            @unlink(DEPLOY_DIR . '/forum.sql');
            @unlink('/tmp/lumina_forum.sql');
            updateDeploy(function (array &$st): void {
                $st['sql_source'] = '';
                $st['sql_value']  = '';
            });
            sendMessage($peerId, "🗑 SQL-дамп удалён (бот будет заливать только файлы и настраивать `src/config.php`).");
            return true;
        }
        $doc = null;
        foreach (($msg['attachments'] ?? []) as $att) {
            if (($att['type'] ?? '') === 'doc' && !empty($att['doc']['url'])) {
                $doc = $att['doc'];
                break;
            }
        }
        if ($doc) {
            $dest = DEPLOY_DIR . '/forum.sql';
            if (!downloadFileBinary((string)$doc['url'], $dest)) {
                sendMessage($peerId, "⚠️ Не удалось скачать прикреплённый .sql файл из ВК.");
                return true;
            }
            $kb = round(((int)@filesize($dest)) / 1024, 1);
            updateDeploy(function (array &$st): void {
                $st['sql_source'] = 'local';
                $st['sql_value']  = 'forum.sql';
            });
            sendMessage($peerId, "✅ SQL-дамп сохранён (`forum.sql`, {$kb} КБ)! Теперь при вводе данных БД бот развернёт готовую базу.");
            return true;
        }
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['sql_source'] = 'url';
                $st['sql_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.sql');
            sendMessage($peerId, "✅ Прямая ссылка на SQL-дамп сохранена!");
            return true;
        }
        sendMessage($peerId, "⚠️ Прикрепите `.sql` файл с командой `!заливка дамп`, укажите ссылку `!заливка дамп https://...` или напишите `!заливка дамп сброс`.");
        return true;
    }

    if (in_array($sub, ['тест', 'test'], true)) {
        startDeploySession($fromId, 'test_deploy_' . time(), 'Тестовая автозаливка форума');
        if ($peerId > 2000000000) {
            sendMessage($peerId, "📩 Мастер тестовой автозаливки запущен у вас в ЛС!");
        }
        return true;
    }

    if (in_array($sub, ['выдать', 'start', 'give'], true)) {
        $targetId = (int)preg_replace('/\D+/', '', $val);
        if ($targetId <= 0) {
            sendMessage($peerId, "⚠️ Укажите VK ID клиента. Пример: `!заливка выдать 123456789`");
            return true;
        }
        startDeploySession($targetId, 'manual_' . time(), 'Создание форума под ключ');
        sendMessage($peerId, "✅ Мастер автозаливки запущен в ЛС клиенту [id{$targetId}|vk.com/id{$targetId}]!");
        return true;
    }

    sendMessage($peerId, "⚠️ Неизвестная подкоманда. Введите `!заливка` для списка команд.");
    return true;
}
