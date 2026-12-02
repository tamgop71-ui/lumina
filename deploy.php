<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function deployFilePath(): string {
    return DATA_DIR . '/deploy.json';
}

function getDefaultDeployState(): array {
    return [
        'zip_source' => '',
        'zip_value'  => '',
        'sql_source' => '',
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
        ['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
    ]]);
}

/**
 * Запуск мастера заливки форума с опциональным созданием суперадмина XF 2.2
 */
function startDeploySession(int $vkId): void {
    $src = getDeploySources();
    $archiveName = ($src['zip_source'] === 'bundled') ? BUNDLED_FORUM_LABEL : basename($src['zip_value'] ?: 'forum.zip');

    updateDeploy(function (array &$st) use ($vkId): void {
        $st['sessions'][(string)$vkId] = [
            'mode'        => 'deploy',
            'step'        => 'domain',
            'domain'      => '',
            'ftp_host'    => '',
            'ftp_port'    => 21,
            'ftp_user'    => '',
            'ftp_pass'    => '',
            'ftp_path'    => '/',
            'use_db'      => false,
            'db_host'     => 'localhost',
            'db_name'     => '',
            'db_user'     => '',
            'db_pass'     => '',
            'admin_user'  => '',
            'admin_pass'  => '',
            'admin_email' => '',
            'updated_at'  => time(),
        ];
    });

    $msg = "🚀 Автозаливка форума ({$archiveName})\n"
         . "━━━━━━━━━━━━━━━━━━\n"
         . "Файлы заливаются напрямую в www/домен (без public), с авто-распаковкой и настройкой БД/админки.\n\n"
         . "Шаг 1 из 6 — Введите **домен** (например: `whg129899.samp.date` или `myforum.ru`):";

    sendMessage($vkId, $msg, cancelButtonKb());
}

/**
 * Отдельный запуск мастера выдачи полного доступа в админ-панель XF через БД (после заливки / при подключении к БД)
 */
function startAdminGrantSession(int $vkId, string $prefillDomain = ''): void {
    updateDeploy(function (array &$st) use ($vkId, $prefillDomain): void {
        $st['sessions'][(string)$vkId] = [
            'mode'        => 'grant_admin',
            'step'        => ($prefillDomain !== '' ? 'db_creds' : 'admin_domain'),
            'domain'      => $prefillDomain,
            'ftp_host'    => '',
            'ftp_port'    => 21,
            'ftp_user'    => '',
            'ftp_pass'    => '',
            'ftp_path'    => '/',
            'use_db'      => true,
            'db_host'     => 'localhost',
            'db_name'     => '',
            'db_user'     => '',
            'db_pass'     => '',
            'admin_user'  => '',
            'admin_pass'  => '',
            'admin_email' => '',
            'updated_at'  => time(),
        ];
    });

    if ($prefillDomain !== '') {
        sendMessage(
            $vkId,
            "👑 Выдача полного доступа в админ-панель XenForo для `{$prefillDomain}`\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "Введите данные БД одной строкой через `|`:\n"
            . "`хост | имя_бд | пользователь | пароль`\n"
            . "(пример: `localhost | xf_db | xf_user | Pass123`)",
            cancelButtonKb()
        );
    } else {
        sendMessage(
            $vkId,
            "👑 Выдача полного доступа в админ-панель XenForo\n"
            . "━━━━━━━━━━━━━━━━━━\n"
            . "Шаг 1 из 3 — Введите **домен** форума (например: `myforum.ru`):",
            cancelButtonKb()
        );
    }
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

/**
 * Подбор путей вида www/домен (без public/public_html) с учётом структуры хостинга
 */
function detectLikelyWebRoots(string $host, int $port, string $user, string $pass, string $domain, array $rootItems): array {
    $candidates = [];
    $lowerMap = [];
    foreach ($rootItems as $item) {
        $lowerMap[mb_strtolower($item)] = $item;
    }

    if (isset($lowerMap['www'])) {
        $wwwFolder = '/' . $lowerMap['www'];
        $sub = ftpListDirectory($host, $port, $user, $pass, $wwwFolder);
        if ($sub['ok'] && !empty($sub['items'])) {
            foreach ($sub['items'] as $sItem) {
                if (str_contains(mb_strtolower($sItem), mb_strtolower($domain))) {
                    $candidates[] = $wwwFolder . '/' . $sItem;
                }
            }
            if (empty($candidates)) {
                $candidates[] = $wwwFolder . '/' . $sub['items'][0];
            }
        }
        $candidates[] = $wwwFolder . '/' . $domain;
        $candidates[] = $wwwFolder;
    }

    if (isset($lowerMap[mb_strtolower($domain)])) {
        $candidates[] = '/' . $lowerMap[mb_strtolower($domain)];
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
        sendMessage($vkId, "❌ Действие отменено. Все введённые данные удалены.", getMainMenuKeyboard());
        return true;
    }

    $d = loadDeploy();
    $s = $d['sessions'][(string)$vkId];
    $mode = (string)($s['mode'] ?? 'deploy');
    $step = (string)($s['step'] ?? 'domain');

    // --- Режим отдельной выдачи админки по БД ---
    if ($mode === 'grant_admin') {
        if ($step === 'admin_domain') {
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠️ Некорректный домен. Введите адрес сайта, например: `myforum.ru`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dom): void {
                $st['sessions'][(string)$vkId]['domain'] = $dom;
                $st['sessions'][(string)$vkId]['step'] = 'db_creds';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "✅ Домен: `{$dom}`\n\n"
                . "Шаг 2 из 3 — Введите данные БД одной строкой через `|`:\n"
                . "`хост | имя_бд | логин | пароль`\n"
                . "(пример: `localhost | xf_db | xf_user | Pass123`)",
                cancelButtonKb()
            );
            return true;
        }

        if ($step === 'db_creds') {
            $parts = array_map('trim', explode('|', $trimText, 4));
            if (count($parts) < 4 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
                sendMessage($vkId, "⚠️ Формат: `хост | имя_бд | логин | пароль`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $parts): void {
                $st['sessions'][(string)$vkId]['db_host'] = $parts[0];
                $st['sessions'][(string)$vkId]['db_name'] = $parts[1];
                $st['sessions'][(string)$vkId]['db_user'] = $parts[2];
                $st['sessions'][(string)$vkId]['db_pass'] = $parts[3];
                $st['sessions'][(string)$vkId]['step'] = 'admin_account';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "✅ БД сохранена: `{$parts[1]}`\n\n"
                . "Шаг 3 из 3 — Введите **ник** и **пароль** для аккаунта с полным доступом в админку через `|`:\n"
                . "`ник | пароль | email (необязательно)`\n"
                . "(пример: `Admin | SuperPass123! | admin@{$s['domain']}`)",
                cancelButtonKb()
            );
            return true;
        }

        if ($step === 'admin_account') {
            $parts = array_map('trim', explode('|', $trimText, 3));
            $aUser = $parts[0] ?? '';
            $aPass = $parts[1] ?? '';
            $aMail = trim((string)($parts[2] ?? ''));
            if ($aUser === '' || mb_strlen($aPass) < 4) {
                sendMessage($vkId, "⚠️ Укажите ник и пароль (минимум 4 символа) через `|`: `ник | пароль`", cancelButtonKb());
                return true;
            }
            if ($aMail === '') {
                $cleanSlug = preg_replace('/[^a-z0-9]/i', '', $aUser) ?: 'admin';
                $dom = (string)($s['domain'] ?: 'forum.local');
                $aMail = strtolower($cleanSlug) . '@' . $dom;
            }

            $jobId = 'adm_' . time() . '_' . bin2hex(random_bytes(3));
            updateDeploy(function (array &$st) use ($vkId, $s, $jobId, $aUser, $aPass, $aMail): void {
                $st['queue'][] = [
                    'id'          => $jobId,
                    'kind'        => 'grant_admin',
                    'vk_id'       => $vkId,
                    'domain'      => (string)($s['domain'] ?? ''),
                    'ftp_host'    => '',
                    'ftp_port'    => 21,
                    'ftp_user'    => '',
                    'ftp_pass'    => '',
                    'ftp_path'    => '/',
                    'use_db'      => true,
                    'db_host'     => (string)($s['db_host'] ?? 'localhost'),
                    'db_name'     => (string)($s['db_name'] ?? ''),
                    'db_user'     => (string)($s['db_user'] ?? ''),
                    'db_pass'     => (string)($s['db_pass'] ?? ''),
                    'admin_user'  => $aUser,
                    'admin_pass'  => $aPass,
                    'admin_email' => $aMail,
                    'status'      => 'queued',
                    'created_at'  => time(),
                ];
                unset($st['sessions'][(string)$vkId]);
            });

            sendMessage(
                $vkId,
                "⏳ Задача `{$jobId}` поставлена в очередь!\n"
                . "Подключаюсь к БД `{$s['db_name']}` и прописываю суперадмина `{$aUser}` с полным доступом..."
            );
            return true;
        }
    }

    // --- Основной мастер заливки форума ---
    switch ($step) {
        case 'domain':
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠️ Некорректный домен. Введите адрес сайта, например: `whg129899.samp.date`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dom): void {
                $st['sessions'][(string)$vkId]['domain'] = $dom;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_host';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "✅ Домен: `{$dom}`\n\n"
                . "Шаг 2 из 6 — Введите **FTP-хост** (если порт не 21 — сразу с портом, например `ftp.hostgta.net:2345`):",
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
                sendMessage($vkId, "⚠️ Неверный формат FTP-хоста. Пример: `ftp.hostgta.net:2345`", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $hostRaw, $port): void {
                $st['sessions'][(string)$vkId]['ftp_host'] = $hostRaw;
                $st['sessions'][(string)$vkId]['ftp_port'] = $port;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_user';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "✅ FTP-хост: `{$hostRaw}:{$port}`\n\nШаг 3 из 6 — Введите **FTP-логин**:", cancelButtonKb());
            return true;

        case 'ftp_user':
            if ($trimText === '' || preg_match('/\s/', $trimText)) {
                sendMessage($vkId, "⚠️ Логин не должен содержать пробелы. Введите **FTP-логин**:", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $trimText): void {
                $st['sessions'][(string)$vkId]['ftp_user'] = $trimText;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_pass';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "✅ FTP-логин: `{$trimText}`\n\nШаг 4 из 6 — Введите **FTP-пароль**:", cancelButtonKb());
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
                    "❌ Не удалось подключиться к FTP (`{$host}:{$port}`):\n{$check['error']}\n\n"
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
                ['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
            ];

            $preview = empty($check['items']) ? '(пусто)' : implode(', ', array_slice($check['items'], 0, 12));
            sendMessage(
                $vkId,
                "✅ Подключение к FTP успешно!\n"
                . "📂 В корне найдено: {$preview}\n\n"
                . "Шаг 5 из 6 — Выберите папку сайта (обычно `/www/{$dom}` без `public`):",
                makeInlineKeyboard($btnRows)
            );
            return true;

        case 'ftp_path':
            $path = '/' . trim($trimText, '/');
            updateDeploy(function (array &$st) use ($vkId, $path): void {
                $st['sessions'][(string)$vkId]['ftp_path'] = $path;
                $st['sessions'][(string)$vkId]['step'] = 'db_ask';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });

            $kb = makeInlineKeyboard([
                [
                    ['label' => '⚡ Только файлы (пропустить БД)', 'payload' => ['cmd' => '!заливка_без_бд'], 'color' => 'secondary'],
                ],
                [
                    ['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
                ],
            ]);

            sendMessage(
                $vkId,
                "✅ Папка установки: `{$path}`\n\n"
                . "Шаг 6 из 6 — База данных MySQL и аккаунт суперадмина:\n"
                . "• Отправьте данные БД через `|`:\n`хост | имя_бд | логин | пароль`\n"
                . "  (бот сам пропишет `src/config.php`, импортирует SQL если задан и предложит создать аккаунт с **полным доступом в админку**)\n"
                . "• Либо нажмите **«⚡ Только файлы (пропустить БД)»** — тогда после заливки можно будет в любой момент выдать админку через `!админка`.",
                $kb
            );
            return true;

        case 'db_ask':
            if ($lower === '!заливка_без_бд' || $lower === 'пропустить') {
                $jobId = 'dep_' . time() . '_' . bin2hex(random_bytes(3));
                updateDeploy(function (array &$st) use ($vkId, $s, $jobId): void {
                    $st['queue'][] = [
                        'id'          => $jobId,
                        'kind'        => 'deploy',
                        'vk_id'       => $vkId,
                        'domain'      => (string)($s['domain'] ?? ''),
                        'ftp_host'    => (string)($s['ftp_host'] ?? ''),
                        'ftp_port'    => (int)($s['ftp_port'] ?? 21),
                        'ftp_user'    => (string)($s['ftp_user'] ?? ''),
                        'ftp_pass'    => (string)($s['ftp_pass'] ?? ''),
                        'ftp_path'    => (string)($s['ftp_path'] ?? '/'),
                        'use_db'      => false,
                        'db_host'     => 'localhost',
                        'db_name'     => '',
                        'db_user'     => '',
                        'db_pass'     => '',
                        'admin_user'  => '',
                        'admin_pass'  => '',
                        'admin_email' => '',
                        'status'      => 'queued',
                        'created_at'  => time(),
                    ];
                    unset($st['sessions'][(string)$vkId]);
                });

                sendMessage(
                    $vkId,
                    "⏳ Задача `{$jobId}` поставлена в очередь!\n"
                    . "🌐 Домен: `{$s['domain']}` | 📁 Папка: `{$s['ftp_path']}`\n"
                    . "Режим: **только файлы XenForo 2.2.0**.\n\n"
                    . "💡 После заливки при подключении к БД можно в любой момент выдать полный доступ в админку командой `!админка`."
                );
                return true;
            }

            $parts = array_map('trim', explode('|', $trimText, 4));
            if (count($parts) < 4 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
                sendMessage(
                    $vkId,
                    "⚠️ Формат БД: `хост | имя_бд | логин | пароль`\nИли нажмите **«⚡ Только файлы (пропустить БД)»**.",
                    makeInlineKeyboard([
                        [['label' => '⚡ Только файлы (пропустить БД)', 'payload' => ['cmd' => '!заливка_без_бд'], 'color' => 'secondary']],
                        [['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative']],
                    ])
                );
                return true;
            }

            updateDeploy(function (array &$st) use ($vkId, $parts): void {
                $st['sessions'][(string)$vkId]['use_db'] = true;
                $st['sessions'][(string)$vkId]['db_host'] = $parts[0];
                $st['sessions'][(string)$vkId]['db_name'] = $parts[1];
                $st['sessions'][(string)$vkId]['db_user'] = $parts[2];
                $st['sessions'][(string)$vkId]['db_pass'] = $parts[3];
                $st['sessions'][(string)$vkId]['step'] = 'admin_setup';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });

            $kbAdmin = makeInlineKeyboard([
                [
                    ['label' => '⏭ Пропустить админку сейчас', 'payload' => ['cmd' => '!пропустить_админку'], 'color' => 'secondary'],
                ],
                [
                    ['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
                ],
            ]);

            sendMessage(
                $vkId,
                "✅ БД указана: `{$parts[1]}`\n\n"
                . "👑 **Аккаунт с полным доступом в админ-панель XenForo:**\n"
                . "Введите ник и пароль через `|` — бот сам пропишет их в БД с правами суперадмина (все права АЦ + супермодератор):\n"
                . "`ник | пароль | email (необязательно)`\n"
                . "(пример: `Admin | MyPass123! | admin@{$s['domain']}`)\n\n"
                . "Или нажмите **«⏭ Пропустить админку сейчас»** (выдать можно будет позже через `!админка`).",
                $kbAdmin
            );
            return true;

        case 'admin_setup':
            $aUser = '';
            $aPass = '';
            $aMail = '';

            if ($lower !== '!пропустить_админку' && $lower !== 'пропустить') {
                $parts = array_map('trim', explode('|', $trimText, 3));
                $aUser = $parts[0] ?? '';
                $aPass = $parts[1] ?? '';
                $aMail = trim((string)($parts[2] ?? ''));
                if ($aUser === '' || mb_strlen($aPass) < 4) {
                    sendMessage(
                        $vkId,
                        "⚠️ Укажите `ник | пароль` (пароль от 4 символов) или нажмите **«⏭ Пропустить админку сейчас»**.",
                        makeInlineKeyboard([
                            [['label' => '⏭ Пропустить админку сейчас', 'payload' => ['cmd' => '!пропустить_админку'], 'color' => 'secondary']],
                            [['label' => '❌ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative']],
                        ])
                    );
                    return true;
                }
                if ($aMail === '') {
                    $cleanSlug = preg_replace('/[^a-z0-9]/i', '', $aUser) ?: 'admin';
                    $dom = (string)($s['domain'] ?: 'forum.local');
                    $aMail = strtolower($cleanSlug) . '@' . $dom;
                }
            }

            $jobId = 'dep_' . time() . '_' . bin2hex(random_bytes(3));
            updateDeploy(function (array &$st) use ($vkId, $s, $jobId, $aUser, $aPass, $aMail): void {
                $st['queue'][] = [
                    'id'          => $jobId,
                    'kind'        => 'deploy',
                    'vk_id'       => $vkId,
                    'domain'      => (string)($s['domain'] ?? ''),
                    'ftp_host'    => (string)($s['ftp_host'] ?? ''),
                    'ftp_port'    => (int)($s['ftp_port'] ?? 21),
                    'ftp_user'    => (string)($s['ftp_user'] ?? ''),
                    'ftp_pass'    => (string)($s['ftp_pass'] ?? ''),
                    'ftp_path'    => (string)($s['ftp_path'] ?? '/'),
                    'use_db'      => true,
                    'db_host'     => (string)($s['db_host'] ?? 'localhost'),
                    'db_name'     => (string)($s['db_name'] ?? ''),
                    'db_user'     => (string)($s['db_user'] ?? ''),
                    'db_pass'     => (string)($s['db_pass'] ?? ''),
                    'admin_user'  => $aUser,
                    'admin_pass'  => $aPass,
                    'admin_email' => $aMail,
                    'status'      => 'queued',
                    'created_at'  => time(),
                ];
                unset($st['sessions'][(string)$vkId]);
            });

            $admInfo = ($aUser !== '')
                ? "👑 Суперадмин: `{$aUser}` (полный доступ в АЦ)"
                : "👑 Суперадмин: пропущен (можно выдать позже через `!админка`)";

            sendMessage(
                $vkId,
                "⏳ Задача `{$jobId}` запущена!\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "🌐 Домен: `{$s['domain']}` | 📁 Папка: `{$s['ftp_path']}`\n"
                . "🗄 БД: `{$s['db_name']}`\n"
                . "{$admInfo}\n\n"
                . "Заливаю архив, распаковываю и настраиваю БД/админку..."
            );
            return true;
    }

    return false;
}

/**
 * Генерация одноразового самоудаляющегося PHP-скрипта для хостинга клиента:
 * - распаковка forum.zip + перенос из upload/ + права на data/internal_data
 * - создание src/config.php + импорт forum.sql (если есть)
 * - создание/выдача аккаунта с полным доступом в админ-панель XenForo 2.2 (xf_user, xf_user_authenticate, xf_admin, xf_moderator)
 * - самоудаление после выполнения
 */
function buildRemoteRunnerPhpScript(string $token, array $job, bool $hasSqlFile): string {
    $tExp       = var_export($token, true);
    $domExp     = var_export((string)($job['domain'] ?? ''), true);
    $useDbExp   = !empty($job['use_db']) ? 'true' : 'false';
    $dbHostExp  = var_export((string)($job['db_host'] ?? 'localhost'), true);
    $dbNameExp  = var_export((string)($job['db_name'] ?? ''), true);
    $dbUserExp  = var_export((string)($job['db_user'] ?? ''), true);
    $dbPassExp  = var_export((string)($job['db_pass'] ?? ''), true);
    $hasSqlExp  = $hasSqlFile ? 'true' : 'false';
    $admUserExp = var_export((string)($job['admin_user'] ?? ''), true);
    $admPassExp = var_export((string)($job['admin_pass'] ?? ''), true);
    $admMailExp = var_export((string)($job['admin_email'] ?? ''), true);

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
\$ADM_USER       = {$admUserExp};
\$ADM_PASS       = {$admPassExp};
\$ADM_EMAIL      = {$admMailExp};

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

// 1. Распаковка forum.zip (если архив загружен)
if (is_file(\$zipPath)) {
    \$extracted = false;
    if (class_exists('ZipArchive')) {
        \$zip = new ZipArchive();
        if (\$zip->open(\$zipPath) === true) {
            \$zip->extractTo(\$dir);
            \$zip->close();
            \$extracted = true;
            \$steps[] = 'Архив XenForo 2.2.0 распакован (ZipArchive).';
        } else {
            \$errors[] = 'Не удалось открыть forum.zip через ZipArchive.';
        }
    } elseif (class_exists('PharData')) {
        try {
            \$phar = new PharData(\$zipPath);
            \$phar->extractTo(\$dir, null, true);
            \$extracted = true;
            \$steps[] = 'Архив XenForo 2.2.0 распакован (PharData).';
        } catch (Throwable \$e) {
            \$errors[] = 'PharData ошибка: ' . \$e->getMessage();
        }
    } else {
        \$errors[] = 'На хостинге отключено расширение ZipArchive.';
    }

    if (\$extracted && !is_file(\$dir . '/index.php') && is_dir(\$dir . '/upload') && is_file(\$dir . '/upload/index.php')) {
        \$uDir = \$dir . '/upload';
        foreach (scandir(\$uDir) as \$entry) {
            if (\$entry === '.' || \$entry === '..') continue;
            @rename(\$uDir . '/' . \$entry, \$dir . '/' . \$entry);
        }
        @rmdir(\$uDir);
        \$steps[] = 'Файлы перенесены из подпапки upload/ в корень.';
    }

    if (\$extracted) {
        if (is_dir(\$dir . '/data')) @chmod(\$dir . '/data', 0777);
        if (is_dir(\$dir . '/internal_data')) @chmod(\$dir . '/internal_data', 0777);
        \$steps[] = 'Права записи (0777) для data/ и internal_data/ выставлены.';
    }
}

// 2. Запись src/config.php, импорт SQL и выдача суперадмина в БД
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

    try {
        \$dsn = "mysql:host={\$DB_HOST};dbname={\$DB_NAME};charset=utf8mb4";
        \$pdo = new PDO(\$dsn, \$DB_USER, \$DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        if (\$HAS_SQL && is_file(\$sqlPath)) {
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
        }

        // Выдача аккаунта с полным доступом в админ-панель XenForo 2.2
        if (\$ADM_USER !== '' && \$ADM_PASS !== '') {
            \$hasUsersTable = (bool)\$pdo->query("SHOW TABLES LIKE 'xf_user'")->fetchColumn();
            if (!\$hasUsersTable) {
                \$errors[] = 'Таблица xf_user ещё не создана в БД. Сначала выполните установку/импорт БД форума, затем запустите выдачу админки.';
            } else {
                \$nowTs = time();
                \$salt = hash('sha256', random_bytes(24));
                \$passHash = hash('sha256', hash('sha256', \$ADM_PASS) . \$salt);
                \$authBlob = serialize([
                    'hashFunc' => 'sha256',
                    'hash'     => \$passHash,
                    'salt'     => \$salt,
                ]);

                // Определяем permission_combination_id для группы администраторов (3)
                \$permCombId = 0;
                try {
                    \$stPerm = \$pdo->prepare("SELECT permission_combination_id FROM xf_permission_combination WHERE user_group_id = 3 AND active = 1 LIMIT 1");
                    \$stPerm->execute();
                    \$permCombId = (int)\$stPerm->fetchColumn();
                } catch (Throwable \$ignore) {}

                \$stmtFind = \$pdo->prepare("SELECT user_id FROM xf_user WHERE username = ? LIMIT 1");
                \$stmtFind->execute([\$ADM_USER]);
                \$targetUserId = (int)\$stmtFind->fetchColumn();

                if (\$targetUserId > 0) {
                    \$sqlUpd = "UPDATE xf_user SET user_group_id = 3, is_staff = 1, is_admin = 1, user_state = 'valid'"
                        . (\$permCombId > 0 ? ", permission_combination_id = {\$permCombId}" : "")
                        . " WHERE user_id = ?";
                    \$pdo->prepare(\$sqlUpd)->execute([\$targetUserId]);
                } else {
                    \$cols = ['username', 'email', 'user_group_id', 'is_staff', 'is_admin', 'user_state', 'register_date', 'last_activity'];
                    \$vals = [\$ADM_USER, \$ADM_EMAIL, 3, 1, 1, 'valid', \$nowTs, \$nowTs];
                    if (\$permCombId > 0) {
                        \$cols[] = 'permission_combination_id';
                        \$vals[] = \$permCombId;
                    }
                    \$placeholders = implode(',', array_fill(0, count(\$cols), '?'));
                    \$pdo->prepare("INSERT INTO xf_user (" . implode(',', \$cols) . ") VALUES ({$placeholders})")->execute(\$vals);
                    \$targetUserId = (int)\$pdo->lastInsertId();
                }

                // Записываем пароль по схеме XF:Core
                \$hasAuthTable = (bool)\$pdo->query("SHOW TABLES LIKE 'xf_user_authenticate'")->fetchColumn();
                if (\$hasAuthTable && \$targetUserId > 0) {
                    \$pdo->prepare("REPLACE INTO xf_user_authenticate (user_id, scheme_class, data) VALUES (?, 'XF:Core', ?)")
                        ->execute([\$targetUserId, \$authBlob]);
                }

                // Собираем все права администратора из xf_admin_permission
                \$allPerms = [];
                try {
                    \$allPerms = \$pdo->query("SELECT admin_permission_id FROM xf_admin_permission")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                } catch (Throwable \$ignore) {}
                if (empty(\$allPerms)) {
                    \$allPerms = [
                        'activitySummary','addOn','advertising','attachment','ban','bbCodeSmilie','cron',
                        'help','import','language','navigation','node','notice','option','payment','reaction',
                        'rebuildCache','style','tags','thread','trophy','upgradeXenForo','user','userField',
                        'userGroup','userUpgrade','viewLogs','viewStatistics','warning','widget'
                    ];
                }

                \$pdo->prepare("REPLACE INTO xf_admin (user_id, is_super_admin, extra_user_group_ids, permission_cache, last_login) VALUES (?, 1, ?, ?, 0)")
                    ->execute([\$targetUserId, serialize([3]), serialize(\$allPerms)]);

                // Выдаём права супермодератора для полного управления разделами/темами/пользователями
                try {
                    \$pdo->prepare("REPLACE INTO xf_moderator (user_id, is_super_moderator, extra_user_group_ids) VALUES (?, 1, ?)")
                        ->execute([\$targetUserId, serialize([4])]);
                } catch (Throwable \$ignore) {}

                // Сбрасываем кэш прав/опций, чтобы админка и форум подхватили изменения сразу
                try {
                    \$pdo->exec("DELETE FROM xf_data_registry WHERE data_key IN ('options', 'permissions')");
                } catch (Throwable \$ignore) {}

                \$steps[] = "Суперадмин «{$ADM_USER}» (ID #{$targetUserId}) создан/обновлён с ПОЛНЫМ доступом в АЦ (" . count(\$allPerms) . " прав).";
            }
        }
    } catch (Throwable \$e) {
        \$errors[] = 'Ошибка MySQL: ' . \$e->getMessage();
    }
}

// 3. Самоудаление временных файлов
if (is_file(\$zipPath)) @unlink(\$zipPath);
if (is_file(\$sqlPath)) @unlink(\$sqlPath);
@unlink(__FILE__);

\$ok = empty(\$errors);
\$nextUrl = (\$DOMAIN !== '') ? ('https://' . \$DOMAIN . (\$ADM_USER !== '' ? '/admin.php' : '/install/')) : '/admin.php';

if (\$isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => \$ok, 'steps' => \$steps, 'errors' => \$errors, 'next_url' => \$nextUrl], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
\$title = \$ok ? '✅ Готово! Операция выполнена' : '⚠️ Выполнено с ошибками';
echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>LUMINA Auto-Deploy</title>'
   . '<style>body{background:#0f111a;color:#e6e8f0;font-family:system-ui,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px}'
   . '.card{background:#181c2c;border:1px solid #2b324d;border-radius:16px;padding:28px;max-width:580px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.4)}'
   . 'h2{margin-top:0}li{margin:8px 0}.btn{display:inline-block;margin-top:16px;padding:12px 20px;background:#6366f1;color:#fff;text-decoration:none;border-radius:10px;font-weight:600}</style>'
   . '</head><body><div class="card"><h2>' . \$title . '</h2><ul>';
foreach (\$steps as \$st) echo '<li>✅ ' . htmlspecialchars(\$st) . '</li>';
foreach (\$errors as \$er) echo '<li>❌ ' . htmlspecialchars(\$er) . '</li>';
echo '</ul><p style="opacity:.75;font-size:14px">Временный скрипт автоматически удалён.</p>';
if (\$ok) echo '<a class="btn" href="' . htmlspecialchars(\$nextUrl) . '">Открыть форум / админку →</a>';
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

/**
 * Вызов удалённого скрипта по HTTP(S) с проверкой на HTML-заглушки/Cloudflare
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
            $trimRaw = ltrim((string)$raw);
            if ($trimRaw !== '' && ($trimRaw[0] === '{' || $trimRaw[0] === '[')) {
                $json = json_decode($trimRaw, true);
                if (is_array($json) && array_key_exists('ok', $json)) {
                    return ['called' => true, 'data' => $json];
                }
            }
            $lastErr = 'Хостинг/Cloudflare вернул HTML-страницу вместо JSON (нужен одноразовый переход по ссылке)';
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

    $kind   = (string)($job['kind'] ?? 'deploy');
    $vkId   = (int)$job['vk_id'];
    $jobId  = (string)$job['id'];
    $domain = (string)$job['domain'];
    $host   = (string)$job['ftp_host'];
    $port   = (int)($job['ftp_port'] ?? 21);
    $user   = (string)$job['ftp_user'];
    $pass   = (string)$job['ftp_pass'];
    $path   = (string)($job['ftp_path'] ?? '/');
    $useDb  = !empty($job['use_db']);
    $admUser = (string)($job['admin_user'] ?? '');

    file_put_contents('php://stderr', "[DEPLOY START] id={$jobId} kind={$kind} domain={$domain}" . PHP_EOL);

    $finalStatus = 'error';
    $finalNote   = '';

    // Режим А: выдача полного доступа в админку напрямую по MySQL из контейнера бота
    if ($kind === 'grant_admin') {
        $dbHost  = (string)($job['db_host'] ?? 'localhost');
        $dbName  = (string)($job['db_name'] ?? '');
        $dbUser  = (string)($job['db_user'] ?? '');
        $dbPass  = (string)($job['db_pass'] ?? '');
        $admPass = (string)($job['admin_pass'] ?? '');
        $admMail = (string)($job['admin_email'] ?? '');

        try {
            $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);

            $hasUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'xf_user'")->fetchColumn();
            if (!$hasUsersTable) {
                throw new RuntimeException("Таблица xf_user не найдена в БД `{$dbName}`. Сначала выполните установку или импорт БД форума.");
            }

            $nowTs = time();
            $salt = hash('sha256', random_bytes(24));
            $passHash = hash('sha256', hash('sha256', $admPass) . $salt);
            $authBlob = serialize([
                'hashFunc' => 'sha256',
                'hash'     => $passHash,
                'salt'     => $salt,
            ]);

            $permCombId = 0;
            try {
                $stPerm = $pdo->prepare("SELECT permission_combination_id FROM xf_permission_combination WHERE user_group_id = 3 AND active = 1 LIMIT 1");
                $stPerm->execute();
                $permCombId = (int)$stPerm->fetchColumn();
            } catch (Throwable $ignore) {}

            $stmtFind = $pdo->prepare("SELECT user_id FROM xf_user WHERE username = ? LIMIT 1");
            $stmtFind->execute([$admUser]);
            $targetUserId = (int)$stmtFind->fetchColumn();

            if ($targetUserId > 0) {
                $sqlUpd = "UPDATE xf_user SET user_group_id = 3, is_staff = 1, is_admin = 1, user_state = 'valid'"
                    . ($permCombId > 0 ? ", permission_combination_id = {$permCombId}" : "")
                    . " WHERE user_id = ?";
                $pdo->prepare($sqlUpd)->execute([$targetUserId]);
            } else {
                $cols = ['username', 'email', 'user_group_id', 'is_staff', 'is_admin', 'user_state', 'register_date', 'last_activity'];
                $vals = [$admUser, $admMail, 3, 1, 1, 'valid', $nowTs, $nowTs];
                if ($permCombId > 0) {
                    $cols[] = 'permission_combination_id';
                    $vals[] = $permCombId;
                }
                $placeholders = implode(',', array_fill(0, count($cols), '?'));
                $pdo->prepare("INSERT INTO xf_user (" . implode(',', $cols) . ") VALUES ({$placeholders})")->execute($vals);
                $targetUserId = (int)$pdo->lastInsertId();
            }

            $hasAuthTable = (bool)$pdo->query("SHOW TABLES LIKE 'xf_user_authenticate'")->fetchColumn();
            if ($hasAuthTable && $targetUserId > 0) {
                $pdo->prepare("REPLACE INTO xf_user_authenticate (user_id, scheme_class, data) VALUES (?, 'XF:Core', ?)")
                    ->execute([$targetUserId, $authBlob]);
            }

            $allPerms = [];
            try {
                $allPerms = $pdo->query("SELECT admin_permission_id FROM xf_admin_permission")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Throwable $ignore) {}
            if (empty($allPerms)) {
                $allPerms = [
                    'activitySummary','addOn','advertising','attachment','ban','bbCodeSmilie','cron',
                    'help','import','language','navigation','node','notice','option','payment','reaction',
                    'rebuildCache','style','tags','thread','trophy','upgradeXenForo','user','userField',
                    'userGroup','userUpgrade','viewLogs','viewStatistics','warning','widget'
                ];
            }

            $pdo->prepare("REPLACE INTO xf_admin (user_id, is_super_admin, extra_user_group_ids, permission_cache, last_login) VALUES (?, 1, ?, ?, 0)")
                ->execute([$targetUserId, serialize([3]), serialize($allPerms)]);

            try {
                $pdo->prepare("REPLACE INTO xf_moderator (user_id, is_super_moderator, extra_user_group_ids) VALUES (?, 1, ?)")
                    ->execute([$targetUserId, serialize([4])]);
            } catch (Throwable $ignore) {}

            try {
                $pdo->exec("DELETE FROM xf_data_registry WHERE data_key IN ('options', 'permissions')");
            } catch (Throwable $ignore) {}

            $finalStatus = 'done';
            $finalNote   = "Выдан суперадмин «{$admUser}» (ID #{$targetUserId})";
            sendMessage(
                $vkId,
                "👑 Полный доступ в админ-панель XenForo выдан!\n"
                . "━━━━━━━━━━━━━━━━━━\n"
                . "🌐 Домен: `{$domain}`\n"
                . "👤 Ник: `{$admUser}` (ID #{$targetUserId})\n"
                . "🔑 Пароль: `{$admPass}`\n"
                . "🛡 Права: суперадминистратор (все права АЦ + супермодератор)\n\n"
                . "👉 Вход в АЦ: https://{$domain}/admin.php\n"
                . "🔒 Пароли удалены из памяти бота.",
                getMainMenuKeyboard()
            );
        } catch (Throwable $e) {
            $finalNote = 'Ошибка выдачи админки: ' . $e->getMessage();
            sendMessage(
                $vkId,
                "❌ Не удалось выдать доступ в админку через БД:\n{$e->getMessage()}\n\n"
                . "Если MySQL закрыт для внешних подключений, используйте команду `!админка_скрипт {$domain}` — бот зальёт одноразовый PHP-скрипт на хостинг.",
                getMainMenuKeyboard()
            );
        }
    } else {
        // Режим Б: заливка и распаковка форума по FTP + опционально БД и суперадмин
        $sources  = getDeploySources();
        $zipLocal = resolveDeployArtifact($sources['zip_source'], $sources['zip_value'], 'lumina_forum.zip');
        $sqlLocal = ($useDb && $sources['sql_ready'])
            ? resolveDeployArtifact($sources['sql_source'], $sources['sql_value'], 'lumina_forum.sql')
            : null;

        if (!$zipLocal) {
            $finalNote = 'Архив форума не найден (assets/forum.zip отсутствует).';
            sendMessage($vkId, "❌ Ошибка: архив форума не найден на сервере бота.", getMainMenuKeyboard());
        } else {
            $upZip = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.zip', $zipLocal);
            if (!$upZip['ok']) {
                $finalNote = 'Ошибка загрузки forum.zip по FTP: ' . $upZip['error'];
                sendMessage($vkId, "❌ Ошибка загрузки `forum.zip` по FTP:\n{$upZip['error']}\n\nПароли удалены.", getMainMenuKeyboard());
            } else {
                $sqlUploaded = false;
                if ($sqlLocal !== null) {
                    $upSql = ftpUploadFile($host, $port, $user, $pass, $path, 'forum.sql', $sqlLocal);
                    $sqlUploaded = !empty($upSql['ok']);
                }

                $token      = bin2hex(random_bytes(16));
                $unpackFile = 'lumina_unpack_' . substr($token, 0, 8) . '.php';
                $tmpUnpack  = '/tmp/' . $unpackFile;
                @file_put_contents($tmpUnpack, buildRemoteRunnerPhpScript($token, $job, $sqlUploaded));

                $upScript = ftpUploadFile($host, $port, $user, $pass, $path, $unpackFile, $tmpUnpack);
                @unlink($tmpUnpack);

                if (!$upScript['ok']) {
                    $finalNote = 'Ошибка загрузки скрипта: ' . $upScript['error'];
                    sendMessage($vkId, "❌ Архив залит, но не удалось загрузить скрипт: {$upScript['error']}.", getMainMenuKeyboard());
                } else {
                    $trig = triggerRemoteUnpacker($domain, $unpackFile, $token);
                    if ($trig['called']) {
                        $resData = $trig['data'];
                        if (!empty($resData['ok'])) {
                            $finalStatus = 'done';
                            $nextUrl = (string)($resData['next_url'] ?? "https://{$domain}/install/");
                            $stepsTxt = implode("\n", array_map(fn($x) => "• ✅ {$x}", (array)($resData['steps'] ?? [])));
                            $admBlock = ($admUser !== '')
                                ? "\n👑 Суперадмин: `{$admUser}` | Пароль: `{$job['admin_pass']}`"
                                : "\n💡 Чтобы выдать аккаунт с полным доступом в АЦ после установки БД — напишите `!админка`";

                            sendMessage(
                                $vkId,
                                "🎉 XenForo 2.2.0 залит и настроен!\n"
                                . "━━━━━━━━━━━━━━━━━━\n"
                                . "🌐 Домен: https://{$domain}\n"
                                . "📁 Папка: `{$path}`\n"
                                . "{$stepsTxt}{$admBlock}\n\n"
                                . "👉 Перейти: {$nextUrl}\n"
                                . "🔒 Временные файлы и пароли удалены.",
                                getMainMenuKeyboard()
                            );
                            $finalNote = 'Успешно выполнено автоматически';
                        } else {
                            $errsTxt = implode("\n", array_map(fn($x) => "• ❌ {$x}", (array)($resData['errors'] ?? [])));
                            $finalNote = 'Скрипт вернул ошибки: ' . implode('; ', (array)($resData['errors'] ?? []));
                            sendMessage($vkId, "⚠️ Выполнено с ошибками:\n{$errsTxt}", getMainMenuKeyboard());
                        }
                    } else {
                        // Хостинг/защита вернули не JSON -> выдаём одноразовую ссылку в браузере (сразу с выполненной логикой распаковки/БД/админки)
                        $finalStatus = 'done';
                        $manualLink = "https://{$domain}/{$unpackFile}?token={$token}";
                        $finalNote = 'Файлы залиты, выдана одноразовая ссылка распаковки';
                        $admHint = ($admUser !== '')
                            ? "\n👑 Аккаунт суперадмина `{$admUser}` (пароль: `{$job['admin_pass']}`) пропишется в БД автоматически при открытии ссылки."
                            : "";

                        sendMessage(
                            $vkId,
                            "📦 `forum.zip` и скрипт настройки залиты в `{$path}`!\n"
                            . "━━━━━━━━━━━━━━━━━━\n"
                            . "Сервер вернул не JSON ({$trig['error']}).\n"
                            . "👉 Нажмите кнопку ниже **1 раз** — архив распакуется в браузере, применятся настройки БД/админки и скрипт сам удалит временные файлы:{$admHint}",
                            makeInlineKeyboard([[
                                ['type' => 'open_link', 'link' => $manualLink, 'label' => '🚀 Распаковать и настроить'],
                            ]])
                        );
                    }
                }
            }
        }
    }

    // Обязательно затираем пароли после выполнения
    updateDeploy(function (array &$st) use ($jobId, $finalStatus, $finalNote): void {
        foreach ($st['queue'] as $i => $item) {
            if (($item['id'] ?? '') === $jobId) {
                $st['queue'][$i]['status']     = $finalStatus;
                $st['queue'][$i]['ftp_pass']   = '***WIPED***';
                $st['queue'][$i]['db_pass']    = '***WIPED***';
                $st['queue'][$i]['admin_pass'] = '***WIPED***';
                $st['queue'][$i]['finished_at']= time();
                $st['queue'][$i]['note']       = $finalNote;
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
        : '⚪ Не задан';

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
        $lines[] = "\n🕒 Последние задачи:";
        foreach ($recent as $r) {
            $ic = ($r['status'] ?? '') === 'done' ? '✅' : (($r['status'] ?? '') === 'error' ? '❌' : '⏳');
            $dt = date('d.m H:i', (int)($r['created_at'] ?? time()));
            $kindLbl = (($r['kind'] ?? 'deploy') === 'grant_admin') ? '👑 админка' : '🚀 заливка';
            $lines[] = "{$ic} [{$dt}] {$kindLbl} — {$r['domain']}";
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
        sendMessage($peerId, "⚠️ Прикрепите `.zip` с текстом `!заливка архив`, укажите URL или напишите `!заливка архив сброс`.");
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
        sendMessage($peerId, "⚠️ Прикрепите `.sql` с текстом `!заливка дамп`, укажите URL или напишите `!заливка дамп сброс`.");
        return;
    }

    sendDeployStatus($peerId);
}
