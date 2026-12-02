<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function deployFilePath(): string {
    return DATA_DIR . '/deploy.json';
}

function getDefaultDeployState(): array {
    return [
        'zip_source' => '',   // 'local' | 'url' | '' (пусто -> встроенный assets/forum.zip)
        'zip_value'  => '',
        'sql_source' => '',   // 'local' | 'url' | ''
        'sql_value'  => '',
        'sessions'   => [],
        'queue'      => [],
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
 * Определяет текущий источник архива форума и SQL-дампа.
 * По умолчанию сразу использует встроенный assets/forum.zip (xenforo 2.2.0.zip).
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
    } elseif ($zipVal === '' && is_file(BUNDLED_FORUM_ZIP)) {
        $zipType = 'bundled';
        $zipVal  = BUNDLED_FORUM_ZIP;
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

function startDeploySession(int $vkId): void {
    $src = getDeploySources();
    $archiveName = ($src['zip_source'] === 'bundled') ? BUNDLED_FORUM_LABEL : basename($src['zip_value'] ?: 'forum.zip');

    updateDeploy(function (array &$st) use ($vkId): void {
        $st['sessions'][(string)$vkId] = [
            'step'       => 'domain',
            'domain'     => '',
            'ftp_host'   => '',
            'ftp_port'   => 21,
            'ftp_user'   => '',
            'ftp_pass'   => '',
            'ftp_path'   => '/',
            'use_db'     => false,
            'db_host'    => 'localhost',
            'db_name'    => '',
            'db_user'    => '',
            'db_pass'    => '',
            'updated_at' => time(),
        ];
    });

    $msg = "🚀 Автозаливка форума ({$archiveName})\n"
         . "━━━━━━━━━━━━━━━━━━\n"
         . "Бот зальёт архив по FTP и автоматически распакует его на хостинге за ~20–30 секунд. Пароли стираются сразу после завершения.\n\n"
         . "Шаг 1 из 5 — Введите **домен** (например: `myforum.ru` или `forum.site.ru`):";

    sendMessage($vkId, $msg, cancelButtonKb());
}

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
        if ($code === 67) break;
    }

    return ['ok' => false, 'error' => $lastErr, 'items' => []];
}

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

function handleDeploySessionInput(int $vkId, string $text): bool {
    if (!hasActiveDeploySession($vkId)) {
        return false;
    }

    $trimText = trim($text);
    $lower = mb_strtolower($trimText);

    if ($lower === '!заливка_отмена' || $lower === 'отмена') {
        clearDeploySession($vkId);
        sendMessage($vkId, "❌ Заливка отменена. Все введённые данные удалены.", getMainMenuKeyboard());
        return true;
    }

    $d = loadDeploy();
    $s = $d['sessions'][(string)$vkId];
    $step = (string)($s['step'] ?? 'domain');

    switch ($step) {
        case 'domain':
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠️ Некорректный домен. Введите адрес сайта, например: `myforum.ru`", cancelButtonKb());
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
                . "Шаг 2 из 5 — Введите **FTP-хост (сервер / IP)** от хостинга.\n"
                . "Например: `ftp.myforum.ru` или `91.123.45.67` (если порт не 21 — `host:2121`):",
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
            sendMessage($vkId, "✅ FTP-логин: {$trimText}\n\nШаг 4 из 5 — Введите **FTP-пароль**:", cancelButtonKb());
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

            $check = ftpListDirectory($host, $port, $user, $trimText, '/');
            if (!$check['ok']) {
                updateDeploy(function (array &$st) use ($vkId): void {
                    $st['sessions'][(string)$vkId]['step'] = 'ftp_host';
                    $st['sessions'][(string)$vkId]['updated_at'] = time();
                });
                sendMessage(
                    $vkId,
                    "❌ Не удалось подключиться к FTP ({$host}:{$port}):\n{$check['error']}\n\n"
                    . "Проверьте данные и введите **FTP-хост** заново:",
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
                ? "Подключён SQL-дамп — если укажете данные БД, бот сам пропишет `src/config.php` и импортирует базу."
                : "Если укажете данные MySQL-базы, бот сразу создаст `src/config.php` (или нажмите «Только файлы», чтобы пройти стандартный `/install/` XenForo в браузере).";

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
                . "• Нажмите **«⚡ Только файлы»** для мгновенной заливки XenForo 2.2.0;\n"
                . "• ИЛИ отправьте данные БД одной строкой через `|`:\n`localhost | имя_бд | логин | пароль`",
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
                        "⚠️ Неверный формат БД. Отправьте 4 параметра через `|`:\n`localhost | имя_бд | логин | пароль`\nИли нажмите «⚡ Только файлы».",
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

            $jobId = 'dep_' . time() . '_' . bin2hex(random_bytes(3));
            updateDeploy(function (array &$st) use ($vkId, $s, $jobId, $useDb, $dbHost, $dbName, $dbUser, $dbPass): void {
                $st['queue'][] = [
                    'id'         => $jobId,
                    'vk_id'      => $vkId,
                    'domain'     => (string)($s['domain'] ?? ''),
                    'ftp_host'   => (string)($s['ftp_host'] ?? ''),
                    'ftp_port'   => (int)($s['ftp_port'] ?? 21),
                    'ftp_user'   => (string)($s['ftp_user'] ?? ''),
                    'ftp_pass'   => (string)($s['ftp_pass'] ?? ''),
                    'ftp_path'   => (string)($s['ftp_path'] ?? '/'),
                    'use_db'     => $useDb,
                    'db_host'    => $dbHost,
                    'db_name'    => $dbName,
                    'db_user'    => $dbUser,
                    'db_pass'    => $dbPass,
                    'status'     => 'queued',
                    'created_at' => time(),
                ];
                unset($st['sessions'][(string)$vkId]);
            });

            $modeTxt = $useDb ? "XenForo 2.2.0 + настройка БД ({$dbName})" : "Только файлы XenForo 2.2.0";
            sendMessage(
                $vkId,
                "⏳ Задача `{$jobId}` запущена!\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "🌐 Домен: {$s['domain']}\n"
                . "📁 Папка: {$s['ftp_path']}\n"
                . "⚙️ Режим: {$modeTxt}\n\n"
                . "Загружаю архив на хостинг и распаковываю — обычно это занимает 15–35 секунд. Отчёт придёт сюда."
            );
            return true;
    }

    return false;
}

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

\$isJson  = ((\$_GET['json'] ?? '') === '1');
\$steps   = [];
\$errors  = [];
\$dir     = __DIR__;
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
            \$steps[] = 'Архив XenForo 2.2.0 успешно распакован (ZipArchive).';
        } else {
            \$errors[] = 'Не удалось открыть forum.zip через ZipArchive.';
        }
    } elseif (class_exists('PharData')) {
        try {
            \$phar = new PharData(\$zipPath);
            \$phar->extractTo(\$dir, null, true);
            \$extracted = true;
            \$steps[] = 'Архив XenForo 2.2.0 успешно распакован (PharData).';
        } catch (Throwable \$e) {
            \$errors[] = 'PharData ошибка: ' . \$e->getMessage();
        }
    } else {
        \$errors[] = 'На хостинге отключено расширение PHP ZipArchive.';
    }

    // Если файлы оказались внутри upload/ — поднимаем в корень
    if (\$extracted && !is_file(\$dir . '/index.php') && is_dir(\$dir . '/upload') && is_file(\$dir . '/upload/index.php')) {
        \$uDir = \$dir . '/upload';
        foreach (scandir(\$uDir) as \$entry) {
            if (\$entry === '.' || \$entry === '..') continue;
            @rename(\$uDir . '/' . \$entry, \$dir . '/' . \$entry);
        }
        @rmdir(\$uDir);
        \$steps[] = 'Файлы перенесены из подпапки upload/ в корень.';
    }

    // Выставляем права записи на data/ и internal_data/ (требование установщика XenForo 2.2)
    if (\$extracted) {
        if (is_dir(\$dir . '/data')) @chmod(\$dir . '/data', 0777);
        if (is_dir(\$dir . '/internal_data')) @chmod(\$dir . '/internal_data', 0777);
        \$steps[] = 'Права записи (0777) для data/ и internal_data/ выставлены.';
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
            \$errors[] = 'Не удалось записать src/config.php.';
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
                \$steps[] = "Дамп БД импортирован (запросов: {\$count}).";
            }
            \$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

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
\$nextUrl = (\$DOMAIN !== '') ? ('https://' . \$DOMAIN . (\$USE_DB && \$HAS_SQL ? '/' : '/install/')) : '/install/';

if (\$isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => \$ok, 'steps' => \$steps, 'errors' => \$errors, 'next_url' => \$nextUrl], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
\$title = \$ok ? '✅ XenForo 2.2.0 успешно распакован!' : '⚠️ Распаковка завершена с ошибками';
echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>LUMINA Auto-Deploy</title>'
   . '<style>body{background:#0f111a;color:#e6e8f0;font-family:system-ui,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px}'
   . '.card{background:#181c2c;border:1px solid #2b324d;border-radius:16px;padding:28px;max-width:560px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.4)}'
   . 'h2{margin-top:0}li{margin:8px 0}.btn{display:inline-block;margin-top:16px;padding:12px 20px;background:#6366f1;color:#fff;text-decoration:none;border-radius:10px;font-weight:600}</style>'
   . '</head><body><div class="card"><h2>' . \$title . '</h2><ul>';
foreach (\$steps as \$st) echo '<li>✅ ' . htmlspecialchars(\$st) . '</li>';
foreach (\$errors as \$er) echo '<li>❌ ' . htmlspecialchars(\$er) . '</li>';
echo '</ul><p style="opacity:.75;font-size:14px">Временные файлы и распаковщик автоматически удалены.</p>';
if (\$ok) echo '<a class="btn" href="' . htmlspecialchars(\$nextUrl) . '">Открыть установщик форума →</a>';
echo '</div></body></html>';
PHP;
}

function resolveDeployArtifact(string $sourceType, string $sourceVal, string $tmpName): ?string {
    if ($sourceType === 'bundled' && $sourceVal !== '') {
        return is_file($sourceVal) ? $sourceVal : null;
    }
    if ($sourceType === 'local' && $sourceVal !== '') {
        $p = DEPLOY_DIR . '/' . basename($sourceVal);
        return is_file($p) ? $p : null;
    }
    if ($sourceType === 'url' && $sourceVal !== '') {
        $cachePath = '/tmp/' . $tmpName;
        if (is_file($cachePath) && (time() - (int)@filemtime($cachePath)) < 1800 && (int)@filesize($cachePath) > 0) {
            return $cachePath;
        }
        if (downloadFileBinary($sourceVal, $cachePath)) {
            return $cachePath;
        }
    }
    return null;
}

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
            $lastErr = 'Сервер вернул не JSON (возможно, Cloudflare или защита хостинга).';
        } else {
            $lastErr = "HTTP {$httpCode} {$err}";
        }
    }
    return ['called' => false, 'error' => $lastErr];
}

function processNextDeployJob(): void {
    $job = null;

    updateDeploy(function (array &$st) use (&$job): void {
        foreach ($st['queue'] as $idx => $item) {
            if (($item['status'] ?? '') === 'queued') {
                $st['queue'][$idx]['status'] = 'running';
                $job = $item;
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

    file_put_contents('php://stderr', "[DEPLOY START] id={$jobId} domain={$domain} path={$path}" . PHP_EOL);

    $sources  = getDeploySources();
    $zipLocal = resolveDeployArtifact($sources['zip_source'], $sources['zip_value'], 'lumina_forum.zip');
    $sqlLocal = ($useDb && $sources['sql_ready'])
        ? resolveDeployArtifact($sources['sql_source'], $sources['sql_value'], 'lumina_forum.sql')
        : null;

    $finalStatus = 'error';
    $finalNote   = '';

    if (!$zipLocal) {
        $finalNote = 'Архив форума не найден (assets/forum.zip отсутствует).';
        sendMessage($vkId, "❌ Ошибка: архив форума не найден на сервере бота.", getMainMenuKeyboard());
    } else {
        $upZip = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.zip', $zipLocal);
        if (!$upZip['ok']) {
            $finalNote = 'Ошибка загрузки forum.zip по FTP: ' . $upZip['error'];
            sendMessage($vkId, "❌ Ошибка загрузки `forum.zip` по FTP:\n{$upZip['error']}\n\nПроверьте место на диске и права на папку `{$path}`. Пароли удалены.", getMainMenuKeyboard());
        } else {
            $sqlUploaded = false;
            if ($sqlLocal !== null) {
                $upSql = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.sql', $sqlLocal);
                $sqlUploaded = !empty($upSql['ok']);
            }

            $token      = bin2hex(random_bytes(16));
            $unpackFile = 'lumina_unpack_' . substr($token, 0, 8) . '.php';
            $tmpUnpack  = '/tmp/' . $unpackFile;
            @file_put_contents($tmpUnpack, buildUnpackerPhpScript($token, $job, $sqlUploaded));

            $upScript = ftpUploadFile($host, $port, $user, $pass, $path, $unpackFile, $tmpUnpack);
            @unlink($tmpUnpack);

            if (!$upScript['ok']) {
                $finalNote = 'Ошибка загрузки распаковщика: ' . $upScript['error'];
                sendMessage($vkId, "❌ Архив залит, но не удалось загрузить распаковщик: {$upScript['error']}.", getMainMenuKeyboard());
            } else {
                $trig = triggerRemoteUnpacker($domain, $unpackFile, $token);
                if ($trig['called']) {
                    $resData = $trig['data'];
                    if (!empty($resData['ok'])) {
                        $finalStatus = 'done';
                        $nextUrl = (string)($resData['next_url'] ?? "https://{$domain}/install/");
                        $stepsTxt = implode("\n", array_map(fn($x) => "• ✅ {$x}", (array)($resData['steps'] ?? [])));
                        sendMessage(
                            $vkId,
                            "🎉 XenForo 2.2.0 успешно залит и распакован!\n"
                            . "━━━━━━━━━━━━━━━━━━\n"
                            . "🌐 Домен: https://{$domain}\n"
                            . "📁 Папка: {$path}\n"
                            . "{$stepsTxt}\n\n"
                            . "👉 Открыть установщик: {$nextUrl}\n"
                            . "🔒 Временные файлы и пароли удалены.",
                            getMainMenuKeyboard()
                        );
                        $finalNote = 'Успешно распаковано автоматически';
                    } else {
                        $errsTxt = implode("\n", array_map(fn($x) => "• ❌ {$x}", (array)($resData['errors'] ?? [])));
                        $finalNote = 'Распаковщик вернул ошибки: ' . implode('; ', (array)($resData['errors'] ?? []));
                        sendMessage($vkId, "⚠️ Распаковка завершилась с ошибками:\n{$errsTxt}", getMainMenuKeyboard());
                    }
                } else {
                    $finalStatus = 'done';
                    $manualLink = "https://{$domain}/{$unpackFile}?token={$token}";
                    $finalNote = 'Файлы залиты, выдана одноразовая ссылка (' . $trig['error'] . ')';
                    sendMessage(
                        $vkId,
                        "📦 `forum.zip` и распаковщик успешно залиты на хостинг!\n"
                        . "━━━━━━━━━━━━━━━━━━\n"
                        . "Автозапуск по HTTP не сработал ({$trig['error']}).\n"
                        . "👉 Нажмите кнопку ниже **1 раз** — архив распакуется в браузере, и скрипт сам удалит временные файлы:",
                        makeInlineKeyboard([[
                            ['type' => 'open_link', 'link' => $manualLink, 'label' => '🚀 Распаковать XenForo 2.2.0'],
                        ]])
                    );
                }
            }
        }
    }

    // Стираем пароли сразу после выполнения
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
        if (count($st['queue']) > 20) {
            $st['queue'] = array_slice($st['queue'], -20);
        }
        if ($finalStatus === 'done') {
            $st['stats']['total_deployed'] = (int)($st['stats']['total_deployed'] ?? 0) + 1;
        } else {
            $st['stats']['total_failed'] = (int)($st['stats']['total_failed'] ?? 0) + 1;
        }
    });

    file_put_contents('php://stderr', "[DEPLOY END] id={$jobId} status={$finalStatus} note={$finalNote}" . PHP_EOL);
}

function sendDeployStatus(int $peerId): void {
    $d = loadDeploy();
    $src = getDeploySources($d);

    if ($src['zip_source'] === 'bundled' && is_file($src['zip_value'])) {
        $mb = round(((int)filesize($src['zip_value'])) / 1048576, 2);
        $zipInfo = "🟢 Встроенный `" . BUNDLED_FORUM_LABEL . "` ({$mb} МБ)";
    } elseif ($src['zip_source'] === 'local' && is_file(DEPLOY_DIR . '/' . basename($src['zip_value']))) {
        $mb = round(((int)filesize(DEPLOY_DIR . '/' . basename($src['zip_value']))) / 1048576, 2);
        $zipInfo = "🟢 Пользовательский `{$src['zip_value']}` ({$mb} МБ)";
    } elseif ($src['zip_source'] === 'url') {
        $zipInfo = "🟢 По ссылке: {$src['zip_value']}";
    } else {
        $zipInfo = '🔴 Не найден';
    }

    $sqlInfo = $src['sql_ready']
        ? ($src['sql_source'] === 'local' ? "🟢 Локальный ({$src['sql_value']})" : "🟢 URL ({$src['sql_value']})")
        : '⚪ Не задан (только файлы + config.php)';

    $queued = count(array_filter($d['queue'] ?? [], fn($x) => in_array($x['status'] ?? '', ['queued', 'running'], true)));
    $lines = [
        "📊 Статус тестового бота LUMINA Auto-Deploy",
        "━━━━━━━━━━━━━━━━━━",
        "🔒 Доступ: только владелец (ID: " . implode(', ', BOT_OWNER_IDS) . ")",
        "📦 Архив: {$zipInfo}",
        "🗄 SQL-дамп: {$sqlInfo}",
        "⏳ В очереди: {$queued} | ✅ Успешно: " . (int)($d['stats']['total_deployed'] ?? 0) . " | ❌ Ошибок: " . (int)($d['stats']['total_failed'] ?? 0),
    ];

    $recent = array_slice(array_reverse($d['queue'] ?? []), 0, 3);
    if (!empty($recent)) {
        $lines[] = "\n🕒 Последние заливки:";
        foreach ($recent as $r) {
            $ic = ($r['status'] ?? '') === 'done' ? '✅' : (($r['status'] ?? '') === 'error' ? '❌' : '⏳');
            $dt = date('d.m H:i', (int)($r['created_at'] ?? time()));
            $lines[] = "{$ic} [{$dt}] {$r['domain']} ({$r['ftp_path']})";
        }
    }

    sendMessage($peerId, implode("\n", $lines), getMainMenuKeyboard());
}

function handleDeployExtraCommand(string $sub, string $val, int $peerId, array $msg): void {
    if (in_array($sub, ['архив', 'zip'], true)) {
        if (in_array(mb_strtolower($val), ['сброс', 'встроенный', 'reset'], true)) {
            @unlink(DEPLOY_DIR . '/forum.zip');
            @unlink('/tmp/lumina_forum.zip');
            updateDeploy(function (array &$st): void {
                $st['zip_source'] = '';
                $st['zip_value']  = '';
            });
            sendMessage($peerId, "✅ Сброшено на встроенный архив `" . BUNDLED_FORUM_LABEL . "`.", getMainMenuKeyboard());
            return;
        }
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
                return;
            }
            $mb = round(((int)@filesize($dest)) / 1048576, 2);
            updateDeploy(function (array &$st): void {
                $st['zip_source'] = 'local';
                $st['zip_value']  = 'forum.zip';
            });
            sendMessage($peerId, "✅ Новый архив сохранён (`forum.zip`, {$mb} МБ).", getMainMenuKeyboard());
            return;
        }
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['zip_source'] = 'url';
                $st['zip_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.zip');
            sendMessage($peerId, "✅ Прямая ссылка на архив сохранена.", getMainMenuKeyboard());
            return;
        }
        sendMessage($peerId, "⚠️ Использование:\n• Прикрепите `.zip` с текстом `!заливка архив`\n• Или `!заливка архив https://...`\n• Вернуть XenForo 2.2.0: `!заливка архив сброс`");
        return;
    }

    if (in_array($sub, ['дамп', 'sql', 'бд'], true)) {
        if (in_array(mb_strtolower($val), ['сброс', 'удалить', 'off', 'выкл'], true)) {
            @unlink(DEPLOY_DIR . '/forum.sql');
            @unlink('/tmp/lumina_forum.sql');
            updateDeploy(function (array &$st): void {
                $st['sql_source'] = '';
                $st['sql_value']  = '';
            });
            sendMessage($peerId, "🗑 SQL-дамп удалён.", getMainMenuKeyboard());
            return;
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
                sendMessage($peerId, "⚠️ Не удалось скачать прикреплённый `.sql` файл.");
                return;
            }
            $kb = round(((int)@filesize($dest)) / 1024, 1);
            updateDeploy(function (array &$st): void {
                $st['sql_source'] = 'local';
                $st['sql_value']  = 'forum.sql';
            });
            sendMessage($peerId, "✅ SQL-дамп сохранён (`forum.sql`, {$kb} КБ).", getMainMenuKeyboard());
            return;
        }
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['sql_source'] = 'url';
                $st['sql_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.sql');
            sendMessage($peerId, "✅ Ссылка на SQL-дамп сохранена.", getMainMenuKeyboard());
            return;
        }
        sendMessage($peerId, "⚠️ Прикрепите `.sql` с текстом `!заливка дамп`, укажите ссылку или напишите `!заливка дамп сброс`.");
        return;
    }

    sendDeployStatus($peerId);
}
