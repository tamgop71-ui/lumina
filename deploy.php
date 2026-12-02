<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ai.php';

function deployFilePath(): string {
    return DATA_DIR . '/deploy.json';
}

function getDefaultDeployState(): array {
    return [
        'zip_source'    => '',
        'zip_value'     => '',
        'sql_source'    => '',
        'sql_value'     => '',
        'last_profiles' => [],   // последние параметры по vk_id (БЕЗ паролей!) для быстрого повтора
        'sessions'      => [],
        'queue'         => [],
        'stats'         => [
            'total_deployed' => 0,
            'total_admins'   => 0,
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

function getMainMenuKeyboard(int $vkId = 0): string {
    $rows = [
        [
            ['label' => '🚀 Залить XenForo 2.2.0', 'payload' => ['cmd' => '!залить'], 'color' => 'positive'],
        ],
    ];
    if ($vkId > 0) {
        $d = loadDeploy();
        $prof = $d['last_profiles'][(string)$vkId] ?? null;
        if (is_array($prof) && !empty($prof['domain']) && !empty($prof['ftp_host'])) {
            $rows[] = [
                ['label' => '⚡ Повтор: ' . mb_substr((string)$prof['domain'], 0, 26), 'payload' => ['cmd' => '!повтор'], 'color' => 'primary'],
            ];
        }
    }
    $rows[] = [
        ['label' => '👑 Админка (БД)', 'payload' => ['cmd' => '!админка'], 'color' => 'primary'],
        ['label' => '🗄 Тест БД', 'payload' => ['cmd' => '!бд'], 'color' => 'secondary'],
    ];
    $rows[] = [
        ['label' => '📚 Гайды хостингов', 'payload' => ['cmd' => '!гайды'], 'color' => 'primary'],
        ['label' => '🤖 ИИ-Помощник', 'payload' => ['cmd' => '!ии'], 'color' => 'positive'],
    ];
    $rows[] = [
        ['label' => '🎨 ИИ Баннер + Ник', 'payload' => ['cmd' => '!дизайн'], 'color' => 'positive'],
        ['label' => '📊 Статус', 'payload' => ['cmd' => '!статус'], 'color' => 'secondary'],
    ];
    return makeInlineKeyboard($rows);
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
        ['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
    ]]);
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

function parseDbInputLine(string $raw): ?array {
    $parts = array_map('trim', explode('|', $raw, 4));
    if (count($parts) < 4 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
        return null;
    }
    $dbHostRaw = $parts[0];
    $dbPort = 3306;
    if (preg_match('/^(.+):(\d{1,5})$/', $dbHostRaw, $hm)) {
        $dbHostRaw = trim($hm[1]);
        $pVal = (int)$hm[2];
        if ($pVal > 0 && $pVal <= 65535) $dbPort = $pVal;
    }
    return [
        'host' => $dbHostRaw,
        'port' => $dbPort,
        'name' => $parts[1],
        'user' => $parts[2],
        'pass' => $parts[3],
    ];
}

function openForumPdo(string $host, int $port, string $name, string $user, string $pass): PDO {
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('Расширение PHP pdo_mysql не установлено в контейнере (нужен Rebuild с новым Dockerfile).');
    }
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 8,
    ]);
}

function grantXenForoSuperAdminOnPdo(PDO $pdo, string $admUser, string $admPass, string $admMail): array {
    $hasUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'xf_user'")->fetchColumn();
    if (!$hasUsersTable) {
        throw new RuntimeException('Таблица xf_user ещё не создана в БД. Сначала завершите установку или импортируйте дамп форума.');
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

    return ['user_id' => $targetUserId, 'perms_count' => count($allPerms)];
}

// ==========================================================
// FTP ХЕЛПЕРЫ + АВТО-ОПРЕДЕЛЕНИЕ РАБОЧЕГО WEB-ROOT (PROBE)
// ==========================================================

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

function ftpDeleteFile(string $host, int $port, string $user, string $pass, string $remoteDir, string $remoteFileName): void {
    $dir = '/' . trim($remoteDir, '/');
    $remotePath = ($dir === '/' ? '' : $dir) . '/' . ltrim($remoteFileName, '/');
    $url = "ftp://{$host}:{$port}/";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_USERPWD        => "{$user}:{$pass}",
        CURLOPT_QUOTE          => ["DELE {$remotePath}"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_NOSIGNAL       => 1,
        CURLOPT_FTP_USE_EPSV   => true,
        CURLOPT_USE_SSL        => CURLUSESSL_TRY,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

/**
 * Подбор путей вида /www/<домен> (без public/public_html)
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

/**
 * Живая проверка: какая именно папка на FTP реально отдаёт сайт https://<domain>/
 * Загружает 90-байтовый самоудаляющийся probe-скрипт и проверяет HTTP/HTTPS ответ.
 */
function probeLiveWebRoot(string $host, int $port, string $user, string $pass, string $domain, string $preferredPath): array {
    $cleanDom = trim(preg_replace('#^https?://#i', '', $domain), '/');
    $tryPaths = array_values(array_unique([
        '/' . trim($preferredPath, '/'),
        '/www/' . $cleanDom,
        '/',
    ]));

    $token = bin2hex(random_bytes(8));
    $probeFile = 'lumina_probe_' . substr($token, 0, 6) . '.php';
    $expected = 'LUMINA_PROBE_OK:' . $token;
    $probePhp = "<?php header('Content-Type: text/plain'); echo " . var_export($expected, true) . "; @unlink(__FILE__);";
    $tmpProbe = '/tmp/' . $probeFile;
    @file_put_contents($tmpProbe, $probePhp);

    $result = [
        'verified' => false,
        'path'     => '/' . trim($preferredPath, '/'),
        'scheme'   => 'https',
        'note'     => 'Не удалось автоматически подтвердить HTTP-доступ к папке',
    ];

    foreach ($tryPaths as $candPath) {
        $up = ftpUploadFile($host, $port, $user, $pass, $candPath, $probeFile, $tmpProbe);
        if (!$up['ok']) {
            continue;
        }

        $matched = false;
        foreach (['https', 'http'] as $scheme) {
            $u = "{$scheme}://{$cleanDom}/{$probeFile}";
            $ch = curl_init($u);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_NOSIGNAL       => 1,
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
            ]);
            $body = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && str_contains($body, $expected)) {
                $result = [
                    'verified' => true,
                    'path'     => $candPath,
                    'scheme'   => $scheme,
                    'note'     => "Подтверждено по {$scheme}://{$cleanDom}/ -> папка {$candPath}",
                ];
                $matched = true;
                break;
            }
        }

        if ($matched) {
            break;
        } else {
            // Удаляем не сработавший probe-файл с этой папки
            ftpDeleteFile($host, $port, $user, $pass, $candPath, $probeFile);
        }
    }

    @unlink($tmpProbe);
    return $result;
}

// ==========================================================
// СТАРТ СЕССИЙ МАСТЕРА (ЗАЛИВКА / ПОВТОР / АДМИНКА / ТЕСТ БД)
// ==========================================================

function startDeploySession(int $vkId, bool $useLastProfile = false): void {
    $d = loadDeploy();
    $src = getDeploySources($d);
    $archiveName = ($src['zip_source'] === 'bundled') ? BUNDLED_FORUM_LABEL : basename($src['zip_value'] ?: 'forum.zip');
    $prof = $d['last_profiles'][(string)$vkId] ?? null;

    if ($useLastProfile && is_array($prof) && !empty($prof['domain']) && !empty($prof['ftp_host']) && !empty($prof['ftp_user'])) {
        updateDeploy(function (array &$st) use ($vkId, $prof): void {
            $st['sessions'][(string)$vkId] = [
                'mode'        => 'deploy',
                'step'        => 'ftp_pass',
                'domain'      => (string)$prof['domain'],
                'ftp_host'    => (string)$prof['ftp_host'],
                'ftp_port'    => (int)($prof['ftp_port'] ?? 21),
                'ftp_user'    => (string)$prof['ftp_user'],
                'ftp_pass'    => '',
                'ftp_path'    => (string)($prof['ftp_path'] ?? ('/www/' . $prof['domain'])),
                'clean_stubs' => true,
                'use_db'      => false,
                'db_host'     => 'localhost',
                'db_port'     => 3306,
                'db_name'     => '',
                'db_user'     => '',
                'db_pass'     => '',
                'admin_user'  => '',
                'admin_pass'  => '',
                'admin_email' => '',
                'updated_at'  => time(),
            ];
        });

        $msg = "✦ ── LUMINA • БЫСТРЫЙ ПОВТОР ── ✦\n\n"
             . "🌐 Домен: {$prof['domain']}\n"
             . "🔌 FTP: {$prof['ftp_host']}:" . (int)($prof['ftp_port'] ?? 21) . "\n"
             . "👤 Логин: {$prof['ftp_user']}\n"
             . "📦 Архив: {$archiveName}\n\n"
             . "━━━━━━━━━━━━━━━━━━━━━━\n"
             . "Введите только FTP-пароль (пароли не сохраняются в боте):";
        sendMessage($vkId, $msg, cancelButtonKb());
        return;
    }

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
            'clean_stubs' => true,
            'use_db'      => false,
            'db_host'     => 'localhost',
            'db_port'     => 3306,
            'db_name'     => '',
            'db_user'     => '',
            'db_pass'     => '',
            'admin_user'  => '',
            'admin_pass'  => '',
            'admin_email' => '',
            'updated_at'  => time(),
        ];
    });

    $msg = "✦ ── LUMINA • АВТОСБОРЩИК ФОРУМА ── ✦\n\n"
         . "📦 Архив: {$archiveName}\n"
         . "📂 Путь: /www/домен (авто-проверка живого корня)\n"
         . "⚡ Распаковка: полная авто-распаковка + чистка заглушек + .htaccess\n"
         . "👑 Админка: суперадмин в БД с полным доступом\n\n"
         . "━━━━━━━━━━━━━━━━━━━━━━\n"
         . "Шаг 1 из 6 — Введите ваш домен\n"
         . "Пример: whg129899.samp.date";

    sendMessage($vkId, $msg, cancelButtonKb());
}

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
            'db_port'     => 3306,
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
        $msg = "✦ ── ВЫДАЧА АДМИН-ПАНЕЛИ (XF 2.2) ── ✦\n\n"
             . "🌐 Домен: {$prefillDomain}\n"
             . "━━━━━━━━━━━━━━━━━━━━━━\n"
             . "Введите данные MySQL одной строкой через | :\n"
             . "хост | имя_бд | логин | пароль\n\n"
             . "Пример: 2.26.1.227 | whg129899_db | whg129899_user | Pass123";
    } else {
        $msg = "✦ ── ВЫДАЧА АДМИН-ПАНЕЛИ (XF 2.2) ── ✦\n\n"
             . "Создаёт или обновляет аккаунт с полным доступом в АЦ (все 30 прав администратора + супермодератор).\n"
             . "━━━━━━━━━━━━━━━━━━━━━━\n"
             . "Шаг 1 из 3 — Введите домен форума\n"
             . "Пример: whg129899.samp.date";
    }

    sendMessage($vkId, $msg, cancelButtonKb());
}


function startAiChatSession(int $vkId): void {
    updateDeploy(function (array &$st) use ($vkId): void {
        $st['sessions'][(string)$vkId] = [
            'mode'       => 'ai_chat',
            'step'       => 'ask',
            'updated_at' => time(),
        ];
    });
    $ep = resolveAiEndpoint();
    $msg = "✦ ── ИИ-ПОМОЩНИК LUMINA ── ✦\n\n"
         . "🤖 Движок: {$ep['name']}\n"
         . "Помогу с настройкой любого хостинга (BeenHost, Beget, Timeweb, REG.RU, ISPmanager), ошибками XenForo 2.2, PHP, MySQL и .htaccess.\n\n"
         . "━━━━━━━━━━━━━━━━━━━━━━\n"
         . "💬 Напишите ваш вопрос прямо в этот чат:";
    uiRender($vkId, $msg, getAiAssistantKeyboard());
}

function startAiDesignSession(int $vkId): void {
    updateDeploy(function (array &$st) use ($vkId): void {
        $st['sessions'][(string)$vkId] = [
            'mode'       => 'ai_design',
            'step'       => 'prompt',
            'updated_at' => time(),
        ];
    });
    $msg = "✦ ── ИИ-ГЕНЕРАТОР: БАННЕР + НИК ── ✦\n\n"
         . "В одном ответе вы получите:\n"
         . "  • Готовый баннер роли (CSS/LESS для extra.less)\n"
         . "  • Готовый CSS цвета и градиента ника для группы\n"
         . "  • Точное имя класса для вставки в АЦ XenForo\n\n"
         . "━━━━━━━━━━━━━━━━━━━━━━\n"
         . "Выберите готовый стиль кнопкой ниже или напишите своё описание:\n"
         . "Пример: Основатель, неоново-фиолетовый, космос, анимация";
    uiRender($vkId, $msg, getDesignMenuKeyboard());
}

function startDbTestSession(int $vkId): void {
    updateDeploy(function (array &$st) use ($vkId): void {
        $st['sessions'][(string)$vkId] = [
            'mode'       => 'test_db',
            'step'       => 'db_line',
            'updated_at' => time(),
        ];
    });
    sendMessage(
        $vkId,
        "✦ ── ПРОВЕРКА ПОДКЛЮЧЕНИЯ К БД ── ✦\n\n"
        . "Отправьте данные MySQL одной строкой через | :\n"
        . "хост | имя_бд | логин | пароль\n\n"
        . "Пример: 2.26.1.227 | my_db | my_user | Pass123\n"
        . "(Если нестандартный порт — укажите хост:порт)",
        cancelButtonKb()
    );
}

// ==========================================================
// ОБРАБОТКА ВВОДА ВНУТРИ МАСТЕРА
// ==========================================================

function handleDeploySessionInput(int $vkId, string $text): bool {
    if (!hasActiveDeploySession($vkId)) {
        return false;
    }

    $trimText = trim($text);
    $lower = mb_strtolower($trimText);

    if ($lower === '!заливка_отмена' || $lower === 'отмена') {
        clearDeploySession($vkId);
        sendMessage($vkId, "✖ Действие отменено. Все введённые данные удалены.", getMainMenuKeyboard($vkId));
        return true;
    }

    $d = loadDeploy();
    $s = $d['sessions'][(string)$vkId];
    $mode = (string)($s['mode'] ?? 'deploy');
    $step = (string)($s['step'] ?? 'domain');

    // --- Режим 0: ИИ-Помощник и ИИ-Генератор баннеров/ников ---
    if ($mode === 'ai_chat') {
        updateDeploy(function (array &$st) use ($vkId): void {
            if (isset($st['sessions'][(string)$vkId])) {
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            }
        });
        handleAiAssistantQuestion($vkId, $vkId, $trimText);
        return true;
    }

    if ($mode === 'ai_design') {
        updateDeploy(function (array &$st) use ($vkId): void {
            if (isset($st['sessions'][(string)$vkId])) {
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            }
        });
        handleAiDesignGenerate($vkId, $trimText);
        return true;
    }

    // --- Режим 1: Тест БД ---
    if ($mode === 'test_db') {
        $dbInfo = parseDbInputLine($trimText);
        if (!$dbInfo) {
            sendMessage($vkId, "⚠ Формат: хост | имя_бд | логин | пароль", cancelButtonKb());
            return true;
        }
        clearDeploySession($vkId);
        try {
            $pdo = openForumPdo($dbInfo['host'], $dbInfo['port'], $dbInfo['name'], $dbInfo['user'], $dbInfo['pass']);
            $ver = (string)$pdo->query("SELECT VERSION()")->fetchColumn();
            $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $hasXf = in_array('xf_user', $tables, true);
            $xfStatus = $hasXf ? '🟢 Таблицы XenForo найдены (можно выдавать !админка)' : '⚪ База пустая (готова к установке XenForo)';
            sendMessage(
                $vkId,
                "✦ ── ПОДКЛЮЧЕНИЕ К БД УСПЕШНО ── ✦\n\n"
                . "🟢 Сервер: {$dbInfo['host']}:{$dbInfo['port']}\n"
                . "🗄 База: {$dbInfo['name']}\n"
                . "⚙ Версия MySQL: {$ver}\n"
                . "📋 Таблиц в базе: " . count($tables) . "\n"
                . "{$xfStatus}",
                getMainMenuKeyboard($vkId)
            );
        } catch (Throwable $e) {
            sendMessage(
                $vkId,
                "✦ ── ОШИБКА ПОДКЛЮЧЕНИЯ К БД ── ✦\n\n"
                . "🔴 Сервер: {$dbInfo['host']}:{$dbInfo['port']}\n"
                . "🗄 База: {$dbInfo['name']}\n"
                . "📋 Причина: {$e->getMessage()}\n\n"
                . "💡 Если в хосте указан localhost — с внешнего бота он недоступен, используйте IP хостинга (например 2.26.1.227) или передавайте localhost при заливке форума (скрипт на хостинге подключится локально).",
                getMainMenuKeyboard($vkId)
            );
        }
        return true;
    }

    // --- Режим 2: Выдача админки по БД (с авто-поддержкой локального fallback через FTP) ---
    if ($mode === 'grant_admin') {
        if ($step === 'admin_domain') {
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠ Некорректный домен. Пример: whg129899.samp.date", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dom): void {
                $st['sessions'][(string)$vkId]['domain'] = $dom;
                $st['sessions'][(string)$vkId]['step'] = 'db_creds';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "🟢 Домен: {$dom}\n\n"
                . "Шаг 2 из 3 — Введите данные базы MySQL через | :\n"
                . "хост | имя_бд | логин | пароль\n\n"
                . "Пример: localhost | xf_db | xf_user | Pass123",
                cancelButtonKb()
            );
            return true;
        }

        if ($step === 'db_creds') {
            $dbInfo = parseDbInputLine($trimText);
            if (!$dbInfo) {
                sendMessage($vkId, "⚠ Формат: хост | имя_бд | логин | пароль", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dbInfo): void {
                $st['sessions'][(string)$vkId]['db_host'] = $dbInfo['host'];
                $st['sessions'][(string)$vkId]['db_port'] = $dbInfo['port'];
                $st['sessions'][(string)$vkId]['db_name'] = $dbInfo['name'];
                $st['sessions'][(string)$vkId]['db_user'] = $dbInfo['user'];
                $st['sessions'][(string)$vkId]['db_pass'] = $dbInfo['pass'];
                $st['sessions'][(string)$vkId]['step'] = 'admin_account';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "🟢 База: {$dbInfo['name']} ({$dbInfo['host']}:{$dbInfo['port']})\n\n"
                . "Шаг 3 из 3 — Введите ник и пароль для суперадмина через | :\n"
                . "ник | пароль | email (необязательно)\n\n"
                . "Пример: Admin | SuperPass123! | admin@{$s['domain']}",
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
                sendMessage($vkId, "⚠ Укажите ник и пароль (от 4 символов) через | : ник | пароль", cancelButtonKb());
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
                    'db_port'     => (int)($s['db_port'] ?? 3306),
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
                "⏳ Задача {$jobId} запущена\n\n"
                . "🌐 Домен: {$s['domain']}\n"
                . "🗄 База: {$s['db_name']}\n"
                . "👑 Суперадмин: {$aUser}\n\n"
                . "Подключаюсь к БД и выдаю полный доступ..."
            );
            return true;
        }
    }

    // --- Режим 3: Основной мастер заливки форума ---
    switch ($step) {
        case 'domain':
            $dom = cleanDomainInput($trimText);
            if ($dom === '') {
                sendMessage($vkId, "⚠ Некорректный домен. Пример: whg129899.samp.date", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $dom): void {
                $st['sessions'][(string)$vkId]['domain'] = $dom;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_host';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage(
                $vkId,
                "🟢 Домен: {$dom}\n\n"
                . "Шаг 2 из 6 — Введите FTP-хост\n"
                . "Если порт не 21 — сразу с портом, например: ftp.hostgta.net:2345",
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
                sendMessage($vkId, "⚠ Неверный формат FTP-хоста. Пример: ftp.hostgta.net:2345", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $hostRaw, $port): void {
                $st['sessions'][(string)$vkId]['ftp_host'] = $hostRaw;
                $st['sessions'][(string)$vkId]['ftp_port'] = $port;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_user';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "🟢 FTP-хост: {$hostRaw}:{$port}\n\nШаг 3 из 6 — Введите FTP-логин:", cancelButtonKb());
            return true;

        case 'ftp_user':
            if ($trimText === '' || preg_match('/\s/', $trimText)) {
                sendMessage($vkId, "⚠ Логин не должен содержать пробелы. Введите FTP-логин:", cancelButtonKb());
                return true;
            }
            updateDeploy(function (array &$st) use ($vkId, $trimText): void {
                $st['sessions'][(string)$vkId]['ftp_user'] = $trimText;
                $st['sessions'][(string)$vkId]['step'] = 'ftp_pass';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });
            sendMessage($vkId, "🟢 FTP-логин: {$trimText}\n\nШаг 4 из 6 — Введите FTP-пароль:", cancelButtonKb());
            return true;

        case 'ftp_pass':
            if ($trimText === '') {
                sendMessage($vkId, "⚠ Введите FTP-пароль:", cancelButtonKb());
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
                    "🔴 Не удалось подключиться к FTP ({$host}:{$port})\n"
                    . "Причина: {$check['error']}\n\n"
                    . "Проверьте данные и введите FTP-хост заново:",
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
                ['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
            ];

            $preview = empty($check['items']) ? '(пусто)' : implode(', ', array_slice($check['items'], 0, 12));
            sendMessage(
                $vkId,
                "🟢 Подключение к FTP успешно\n"
                . "📂 В корне: {$preview}\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Шаг 5 из 6 — Выберите папку сайта (обычно /www/{$dom} без public)\n"
                . "💡 Бот дополнительно сам проверит, что выбранная папка реально открывается по домену!",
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
                    ['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
                ],
            ]);

            sendMessage(
                $vkId,
                "🟢 Папка установки: {$path}\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "Шаг 6 из 6 — База данных MySQL\n\n"
                . "▸ Отправьте данные БД через | :\n"
                . "  хост | имя_бд | логин | пароль\n"
                . "  (бот запишет src/config.php, импортирует SQL если задан и предложит создать суперадмина)\n\n"
                . "▸ Или нажмите «⚡ Только файлы» — тогда админку можно выдать позже через !админка",
                $kb
            );
            return true;

        case 'db_ask':
            if ($lower === '!заливка_без_бд' || $lower === 'пропустить') {
                $jobId = 'dep_' . time() . '_' . bin2hex(random_bytes(3));
                updateDeploy(function (array &$st) use ($vkId, $s, $jobId): void {
                    $st['last_profiles'][(string)$vkId] = [
                        'domain'   => (string)($s['domain'] ?? ''),
                        'ftp_host' => (string)($s['ftp_host'] ?? ''),
                        'ftp_port' => (int)($s['ftp_port'] ?? 21),
                        'ftp_user' => (string)($s['ftp_user'] ?? ''),
                        'ftp_path' => (string)($s['ftp_path'] ?? '/'),
                    ];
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
                        'clean_stubs' => true,
                        'use_db'      => false,
                        'db_host'     => 'localhost',
                        'db_port'     => 3306,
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
                    "⏳ Задача {$jobId} запущена\n\n"
                    . "🌐 Домен: {$s['domain']}\n"
                    . "📁 Папка: {$s['ftp_path']}\n"
                    . "⚙ Режим: файлы XenForo 2.2.0 + авто-распаковка + .htaccess\n\n"
                    . "Проверяю корень сайта и начинаю загрузку..."
                );
                return true;
            }

            $dbInfo = parseDbInputLine($trimText);
            if (!$dbInfo) {
                sendMessage(
                    $vkId,
                    "⚠ Формат БД: хост | имя_бд | логин | пароль\nИли нажмите «⚡ Только файлы (пропустить БД)».",
                    makeInlineKeyboard([
                        [['label' => '⚡ Только файлы (пропустить БД)', 'payload' => ['cmd' => '!заливка_без_бд'], 'color' => 'secondary']],
                        [['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative']],
                    ])
                );
                return true;
            }

            $dbCheckNote = '';
            try {
                $testPdo = openForumPdo($dbInfo['host'], $dbInfo['port'], $dbInfo['name'], $dbInfo['user'], $dbInfo['pass']);
                $testPdo = null;
                $dbCheckNote = "🟢 Прямое подключение к MySQL успешно проверено\n";
            } catch (Throwable $e) {
                $dbCheckNote = "ℹ MySQL закрыт извне или локальный ({$dbInfo['host']}) — скрипт на хостинге подключится к нему напрямую\n";
            }

            updateDeploy(function (array &$st) use ($vkId, $dbInfo): void {
                $st['sessions'][(string)$vkId]['use_db'] = true;
                $st['sessions'][(string)$vkId]['db_host'] = $dbInfo['host'];
                $st['sessions'][(string)$vkId]['db_port'] = $dbInfo['port'];
                $st['sessions'][(string)$vkId]['db_name'] = $dbInfo['name'];
                $st['sessions'][(string)$vkId]['db_user'] = $dbInfo['user'];
                $st['sessions'][(string)$vkId]['db_pass'] = $dbInfo['pass'];
                $st['sessions'][(string)$vkId]['step'] = 'admin_setup';
                $st['sessions'][(string)$vkId]['updated_at'] = time();
            });

            $kbAdmin = makeInlineKeyboard([
                [
                    ['label' => '⏭ Пропустить админку сейчас', 'payload' => ['cmd' => '!пропустить_админку'], 'color' => 'secondary'],
                ],
                [
                    ['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative'],
                ],
            ]);

            sendMessage(
                $vkId,
                "{$dbCheckNote}"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "👑 Аккаунт суперадмина с полным доступом\n\n"
                . "Введите ник и пароль через | :\n"
                . "ник | пароль | email (необязательно)\n\n"
                . "Пример: Admin | SuperPass123! | admin@{$s['domain']}\n\n"
                . "Или нажмите «⏭ Пропустить админку сейчас» (выдать можно позже через !админка).",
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
                        "⚠ Укажите ник | пароль (пароль от 4 символов) или нажмите «⏭ Пропустить админку сейчас».",
                        makeInlineKeyboard([
                            [['label' => '⏭ Пропустить админку сейчас', 'payload' => ['cmd' => '!пропустить_админку'], 'color' => 'secondary']],
                            [['label' => '✖ Отменить', 'payload' => ['cmd' => '!заливка_отмена'], 'color' => 'negative']],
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
                $st['last_profiles'][(string)$vkId] = [
                    'domain'   => (string)($s['domain'] ?? ''),
                    'ftp_host' => (string)($s['ftp_host'] ?? ''),
                    'ftp_port' => (int)($s['ftp_port'] ?? 21),
                    'ftp_user' => (string)($s['ftp_user'] ?? ''),
                    'ftp_path' => (string)($s['ftp_path'] ?? '/'),
                ];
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
                    'clean_stubs' => true,
                    'use_db'      => true,
                    'db_host'     => (string)($s['db_host'] ?? 'localhost'),
                    'db_port'     => (int)($s['db_port'] ?? 3306),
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

            $admLine = ($aUser !== '')
                ? "👑 Суперадмин: {$aUser} (полный доступ)"
                : "👑 Суперадмин: пропущен";

            sendMessage(
                $vkId,
                "⏳ Задача {$jobId} запущена\n\n"
                . "🌐 Домен: {$s['domain']}\n"
                . "📁 Папка: {$s['ftp_path']}\n"
                . "🗄 База: {$s['db_name']}\n"
                . "{$admLine}\n\n"
                . "Проверяю корень сайта, заливаю архив и настраиваю БД..."
            );
            return true;
    }

    return false;
}

// ==========================================================
// УДАЛЁННЫЙ САМОУДАЛЯЮЩИЙСЯ СКРИПТ-РАСПАКОВЩИК + ДИАГНОСТИКА + БД
// ==========================================================

function buildRemoteRunnerPhpScript(string $token, array $job, bool $hasSqlFile): string {
    $tExp       = var_export($token, true);
    $domExp     = var_export((string)($job['domain'] ?? ''), true);
    $cleanExp   = !empty($job['clean_stubs']) ? 'true' : 'false';
    $useDbExp   = !empty($job['use_db']) ? 'true' : 'false';
    $dbHostExp  = var_export((string)($job['db_host'] ?? 'localhost'), true);
    $dbPortExp  = (int)($job['db_port'] ?? 3306);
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
\$CLEAN_STUBS    = {$cleanExp};
\$USE_DB         = {$useDbExp};
\$DB_HOST        = {$dbHostExp};
\$DB_PORT        = {$dbPortExp};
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
\$notes   = [];
\$errors  = [];
\$dir     = __DIR__;
\$zipPath = \$dir . '/forum.zip';
\$sqlPath = \$dir . '/forum.sql';

// Диагностика окружения хостинга
\$freeMb = function_exists('disk_free_space') ? round(((float)@disk_free_space(\$dir)) / 1048576, 1) : -1;
\$envInfo = [
    'php'     => PHP_VERSION,
    'free_mb' => \$freeMb,
    'zip'     => class_exists('ZipArchive'),
    'pdo'     => extension_loaded('pdo_mysql'),
];

// 1. Удаление стандартных заглушек хостинга (index.html / index.htm), мешающих XenForo
if (\$CLEAN_STUBS) {
    foreach (['index.html', 'index.htm', 'default.html'] as \$stub) {
        if (is_file(\$dir . '/' . \$stub)) {
            @unlink(\$dir . '/' . \$stub);
            \$steps[] = "Удалена заглушка хостинга {\$stub}.";
        }
    }
}

// 2. Распаковка forum.zip (ZipArchive -> PharData -> unzip CLI)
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
    } elseif (function_exists('exec')) {
        \$out = [];
        \$rc = 1;
        @exec('unzip -o ' . escapeshellarg(\$zipPath) . ' -d ' . escapeshellarg(\$dir) . ' 2>&1', \$out, \$rc);
        if (\$rc === 0) {
            \$extracted = true;
            \$steps[] = 'Архив XenForo 2.2.0 распакован (unzip CLI).';
        } else {
            \$errors[] = 'Ошибка распаковки (unzip CLI): ' . implode(' ', array_slice(\$out, 0, 3));
        }
    } else {
        \$errors[] = 'На хостинге отключены ZipArchive, PharData и exec.';
    }

    if (\$extracted && !is_file(\$dir . '/index.php') && is_dir(\$dir . '/upload') && is_file(\$dir . '/upload/index.php')) {
        \$uDir = \$dir . '/upload';
        foreach (scandir(\$uDir) as \$entry) {
            if (\$entry === '.' || \$entry === '..') continue;
            @rename(\$uDir . '/' . \$entry, \$dir . '/' . \$entry);
        }
        @rmdir(\$uDir);
        \$steps[] = 'Файлы перенесены из подпапки upload/ в корень сайта.';
    }

    if (\$extracted) {
        if (is_dir(\$dir . '/data')) @chmod(\$dir . '/data', 0777);
        if (is_dir(\$dir . '/internal_data')) @chmod(\$dir . '/internal_data', 0777);
        \$steps[] = 'Права записи (0777) для data/ и internal_data/ выставлены.';

        if (!is_file(\$dir . '/.htaccess') && is_file(\$dir . '/htaccess.txt')) {
            if (@copy(\$dir . '/htaccess.txt', \$dir . '/.htaccess')) {
                \$steps[] = 'Создан .htaccess из htaccess.txt (для ЧПУ).';
            }
        }
    }
}

// 3. Настройка src/config.php, импорт SQL и выдача суперадмина в БД
\$adminReady = false;
if (empty(\$errors) && \$USE_DB) {
    if (is_dir(\$dir . '/src')) {
        \$cfgContent = "<?php\n\n"
            . "\$config['db']['host'] = " . var_export(\$DB_HOST, true) . ";\n"
            . "\$config['db']['port'] = " . var_export((string)\$DB_PORT, true) . ";\n"
            . "\$config['db']['username'] = " . var_export(\$DB_USER, true) . ";\n"
            . "\$config['db']['password'] = " . var_export(\$DB_PASS, true) . ";\n"
            . "\$config['db']['dbname'] = " . var_export(\$DB_NAME, true) . ";\n"
            . "\$config['fullUnicode'] = true;\n";
        if (@file_put_contents(\$dir . '/src/config.php', \$cfgContent) !== false) {
            \$steps[] = 'Файл src/config.php записан с параметрами БД.';
        } else {
            \$errors[] = 'Не удалось записать src/config.php.';
        }
    }

    try {
        \$dsn = "mysql:host={\$DB_HOST};port={\$DB_PORT};dbname={\$DB_NAME};charset=utf8mb4";
        \$pdo = new PDO(\$dsn, \$DB_USER, \$DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        \$steps[] = "Подключение к MySQL ({\$DB_NAME}) успешно.";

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

        if (\$ADM_USER !== '' && \$ADM_PASS !== '') {
            \$hasUsersTable = (bool)\$pdo->query("SHOW TABLES LIKE 'xf_user'")->fetchColumn();
            if (!\$hasUsersTable) {
                \$notes[] = "БД пока пустая (таблица xf_user появится после веб-установки /install/). Файл src/config.php уже заполнен — пройдите /install/, а выдать доп. суперадмина можно в любой момент командой !админка.";
            } else {
                \$nowTs = time();
                \$salt = hash('sha256', random_bytes(24));
                \$passHash = hash('sha256', hash('sha256', \$ADM_PASS) . \$salt);
                \$authBlob = serialize([
                    'hashFunc' => 'sha256',
                    'hash'     => \$passHash,
                    'salt'     => \$salt,
                ]);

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
                    \$pdo->prepare("INSERT INTO xf_user (" . implode(',', \$cols) . ") VALUES ({\$placeholders})")->execute(\$vals);
                    \$targetUserId = (int)\$pdo->lastInsertId();
                }

                \$hasAuthTable = (bool)\$pdo->query("SHOW TABLES LIKE 'xf_user_authenticate'")->fetchColumn();
                if (\$hasAuthTable && \$targetUserId > 0) {
                    \$pdo->prepare("REPLACE INTO xf_user_authenticate (user_id, scheme_class, data) VALUES (?, 'XF:Core', ?)")
                        ->execute([\$targetUserId, \$authBlob]);
                }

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

                try {
                    \$pdo->prepare("REPLACE INTO xf_moderator (user_id, is_super_moderator, extra_user_group_ids) VALUES (?, 1, ?)")
                        ->execute([\$targetUserId, serialize([4])]);
                } catch (Throwable \$ignore) {}

                try {
                    \$pdo->exec("DELETE FROM xf_data_registry WHERE data_key IN ('options', 'permissions')");
                } catch (Throwable \$ignore) {}

                \$adminReady = true;
                \$steps[] = "Суперадмин «{\$ADM_USER}» (ID #{\$targetUserId}) создан с полным доступом в АЦ.";
            }
        }
    } catch (Throwable \$e) {
        \$errors[] = 'Ошибка MySQL: ' . \$e->getMessage();
    }
}

// 4. Самоудаление временных файлов
if (is_file(\$zipPath)) @unlink(\$zipPath);
if (is_file(\$sqlPath)) @unlink(\$sqlPath);
@unlink(__FILE__);

\$ok = empty(\$errors);
\$nextUrl = (\$DOMAIN !== '') ? ('https://' . \$DOMAIN . (\$adminReady ? '/admin.php' : '/install/')) : '/install/';

if (\$isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'          => \$ok,
        'steps'       => \$steps,
        'notes'       => \$notes,
        'errors'      => \$errors,
        'env'         => \$envInfo,
        'admin_ready' => \$adminReady,
        'next_url'    => \$nextUrl,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
\$title = \$ok ? '✅ XenForo 2.2.0 готов!' : '⚠️ Выполнено с ошибками';
echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<title>LUMINA Auto-Deploy PRO</title>'
   . '<style>body{background:#0b0e17;color:#e6e9f2;font-family:system-ui,-apple-system,sans-serif;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px}'
   . '.card{background:rgba(24,28,44,.92);border:1px solid #2b324d;border-radius:18px;padding:28px;max-width:600px;width:100%;box-shadow:0 24px 60px rgba(0,0,0,.5)}'
   . 'h2{margin-top:0;font-size:22px}ul{padding-left:18px}li{margin:8px 0;line-height:1.45}'
   . '.meta{font-size:13px;color:#9aa4bf;margin-bottom:14px}.btn{display:inline-block;margin-top:16px;padding:12px 22px;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;text-decoration:none;border-radius:10px;font-weight:600}</style>'
   . '</head><body><div class="card"><h2>' . \$title . '</h2>'
   . '<div class="meta">PHP ' . htmlspecialchars(\$envInfo['php']) . ' • Свободно: ' . (\$freeMb >= 0 ? \$freeMb . ' МБ' : 'н/д') . '</div><ul>';
foreach (\$steps as \$st) echo '<li>✅ ' . htmlspecialchars(\$st) . '</li>';
foreach (\$notes as \$nt) echo '<li>💡 ' . htmlspecialchars(\$nt) . '</li>';
foreach (\$errors as \$er) echo '<li>❌ ' . htmlspecialchars(\$er) . '</li>';
echo '</ul><p style="opacity:.75;font-size:13px">Временный архив и скрипт-распаковщик автоматически удалены.</p>';
if (\$ok) echo '<a class="btn" href="' . htmlspecialchars(\$nextUrl) . '">Открыть форум / установщик →</a>';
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

function triggerRemoteUnpacker(string $domain, string $scheme, string $unpackFile, string $token): array {
    $cleanDom = trim(preg_replace('#^https?://#i', '', $domain), '/');
    $schemes = ($scheme === 'http') ? ['http', 'https'] : ['https', 'http'];
    $lastErr = '';

    foreach ($schemes as $sc) {
        $u = "{$sc}://{$cleanDom}/{$unpackFile}?token=" . urlencode($token) . "&json=1";
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 200,
            CURLOPT_NOSIGNAL       => 1,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => ['Accept: application/json, text/html;q=0.9'],
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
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
                    return ['called' => true, 'data' => $json, 'scheme' => $sc];
                }
            }
            $lastErr = 'Хостинг вернул HTML-страницу вместо JSON (защита или заглушка)';
        } else {
            $lastErr = "HTTP {$httpCode} {$err}";
        }
    }
    return ['called' => false, 'error' => $lastErr];
}

// ==========================================================
// ОБРАБОТЧИК ОЧЕРЕДИ В WORKER.PHP
// ==========================================================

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

    $kind    = (string)($job['kind'] ?? 'deploy');
    $vkId    = (int)$job['vk_id'];
    $jobId   = (string)$job['id'];
    $domain  = (string)$job['domain'];
    $host    = (string)$job['ftp_host'];
    $port    = (int)($job['ftp_port'] ?? 21);
    $user    = (string)$job['ftp_user'];
    $pass    = (string)$job['ftp_pass'];
    $path    = (string)($job['ftp_path'] ?? '/');
    $useDb   = !empty($job['use_db']);
    $admUser = (string)($job['admin_user'] ?? '');

    file_put_contents('php://stderr', "[DEPLOY START] id={$jobId} kind={$kind} domain={$domain}" . PHP_EOL);

    $finalStatus = 'error';
    $finalNote   = '';

    // --- А: Выдача суперадмина напрямую в MySQL ---
    if ($kind === 'grant_admin') {
        $dbHost  = (string)($job['db_host'] ?? 'localhost');
        $dbPort  = (int)($job['db_port'] ?? 3306);
        $dbName  = (string)($job['db_name'] ?? '');
        $dbUser  = (string)($job['db_user'] ?? '');
        $dbPass  = (string)($job['db_pass'] ?? '');
        $admPass = (string)($job['admin_pass'] ?? '');
        $admMail = (string)($job['admin_email'] ?? '');

        try {
            $pdo = openForumPdo($dbHost, $dbPort, $dbName, $dbUser, $dbPass);
            $resAdm = grantXenForoSuperAdminOnPdo($pdo, $admUser, $admPass, $admMail);

            $finalStatus = 'done';
            $finalNote   = "Выдан суперадмин {$admUser} (ID #{$resAdm['user_id']})";
            sendMessage(
                $vkId,
                "✦ ── ПОЛНЫЙ ДОСТУП В АДМИНКУ ВЫДАН ── ✦\n\n"
                . "🌐 Форум: https://{$domain}\n"
                . "👤 Ник: {$admUser} (ID #{$resAdm['user_id']})\n"
                . "🔑 Пароль: {$admPass}\n"
                . "🛡 Права: Суперадминистратор ({$resAdm['perms_count']} прав АЦ + супермодератор)\n\n"
                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                . "🔗 Вход в АЦ: https://{$domain}/admin.php\n"
                . "🔒 Пароли удалены из памяти бота.",
                getMainMenuKeyboard($vkId)
            );
        } catch (Throwable $e) {
            $finalNote = 'Ошибка выдачи админки: ' . $e->getMessage();
            sendMessage(
                $vkId,
                "✦ ── ОШИБКА ПРИ РАБОТЕ С БД ── ✦\n\n"
                . "🗄 База: {$dbName} ({$dbHost}:{$dbPort})\n"
                . "📋 Причина: {$e->getMessage()}\n\n"
                . "💡 Проверьте IP хоста БД (не localhost для внешнего подключения), логин/пароль и наличие таблиц XenForo (xf_user).",
                getMainMenuKeyboard($vkId)
            );
        }
    } else {
        // --- Б: Полная заливка + авто-проверка Web-Root + распаковка + БД + админка ---
        $sources  = getDeploySources();
        $zipLocal = resolveDeployArtifact($sources['zip_source'], $sources['zip_value'], 'lumina_forum.zip');
        $sqlLocal = ($useDb && $sources['sql_ready'])
            ? resolveDeployArtifact($sources['sql_source'], $sources['sql_value'], 'lumina_forum.sql')
            : null;

        if (!$zipLocal) {
            $finalNote = 'Архив форума не найден (assets/forum.zip отсутствует).';
            sendMessage($vkId, "✖ Архив форума не найден на сервере бота.", getMainMenuKeyboard($vkId));
        } else {
            // 1. Умный Probe: проверяем, какая папка реально отдаёт сайт по домену!
            $probe = probeLiveWebRoot($host, $port, $user, $pass, $domain, $path);
            $effectivePath = $probe['path'];
            $scheme = $probe['scheme'];

            if ($probe['verified'] && $effectivePath !== $path) {
                // Обновляем сохранённый профиль на реально подтверждённую папку!
                updateDeploy(function (array &$st) use ($vkId, $effectivePath): void {
                    if (isset($st['last_profiles'][(string)$vkId])) {
                        $st['last_profiles'][(string)$vkId]['ftp_path'] = $effectivePath;
                    }
                });
            }

            // 2. Загружаем forum.zip в подтверждённую папку
            $upZip = ftpUploadFile($host, $port, $user, $pass, $effectivePath, 'forum.zip', $zipLocal);
            if (!$upZip['ok']) {
                $finalNote = 'Ошибка загрузки forum.zip по FTP: ' . $upZip['error'];
                sendMessage(
                    $vkId,
                    "✦ ── ОШИБКА ЗАГРУЗКИ ПО FTP ── ✦\n\n"
                    . "📁 Папка: {$effectivePath}\n"
                    . "📋 Причина: {$upZip['error']}\n\n"
                    . "🔒 Пароли удалены из памяти бота.",
                    getMainMenuKeyboard($vkId)
                );
            } else {
                $sqlUploaded = false;
                if ($sqlLocal !== null) {
                    $upSql = ftpUploadFile($host, $port, $user, $pass, $effectivePath, 'forum.sql', $sqlLocal);
                    $sqlUploaded = !empty($upSql['ok']);
                }

                // 3. Генерируем и загружаем одноразовый распаковщик
                $token      = bin2hex(random_bytes(16));
                $unpackFile = 'lumina_unpack_' . substr($token, 0, 8) . '.php';
                $tmpUnpack  = '/tmp/' . $unpackFile;
                @file_put_contents($tmpUnpack, buildRemoteRunnerPhpScript($token, $job, $sqlUploaded));

                $upScript = ftpUploadFile($host, $port, $user, $pass, $effectivePath, $unpackFile, $tmpUnpack);
                @unlink($tmpUnpack);

                if (!$upScript['ok']) {
                    $finalNote = 'Ошибка загрузки скрипта: ' . $upScript['error'];
                    sendMessage($vkId, "✖ Архив залит, но не удалось загрузить распаковщик: {$upScript['error']}", getMainMenuKeyboard($vkId));
                } else {
                    // 4. Автоматический запуск распаковки!
                    $trig = triggerRemoteUnpacker($domain, $scheme, $unpackFile, $token);
                    if ($trig['called']) {
                        $resData = $trig['data'];
                        $env = is_array($resData['env'] ?? null) ? $resData['env'] : [];
                        $envLine = !empty($env['php'])
                            ? "🖥 Хостинг: PHP {$env['php']}" . (($env['free_mb'] ?? -1) >= 0 ? " | Свободно: {$env['free_mb']} МБ" : "")
                            : "";

                        if (!empty($resData['ok'])) {
                            $finalStatus = 'done';
                            $nextUrl = (string)($resData['next_url'] ?? "{$scheme}://{$domain}/install/");
                            $stepsTxt = implode("\n", array_map(fn($x) => "  • {$x}", (array)($resData['steps'] ?? [])));
                            $notesArr = (array)($resData['notes'] ?? []);
                            $notesTxt = !empty($notesArr) ? ("\n\n💡 Примечание:\n" . implode("\n", array_map(fn($x) => "  • {$x}", $notesArr))) : "";
                            $admBlock = (!empty($resData['admin_ready']) && $admUser !== '')
                                ? "\n👑 Суперадмин: {$admUser} | Пароль: {$job['admin_pass']}"
                                : "";
                            $probeLine = $probe['verified'] ? "🟢 Web-Root подтверждён: {$effectivePath}" : "📁 Папка: {$effectivePath}";

                            sendMessage(
                                $vkId,
                                "✦ ── XENFORO 2.2.0 УСТАНОВЛЕН ── ✦\n\n"
                                . "🌐 Домен: {$scheme}://{$domain}\n"
                                . "{$probeLine}\n"
                                . ($envLine !== '' ? "{$envLine}\n" : "")
                                . $admBlock
                                . "\n\n📋 Выполнено:\n{$stepsTxt}{$notesTxt}\n\n"
                                . "━━━━━━━━━━━━━━━━━━━━━━\n"
                                . "🔗 Открыть: {$nextUrl}\n"
                                . "🔒 Временные файлы и пароли удалены.",
                                makeInlineKeyboard([
                                    [['type' => 'open_link', 'link' => $nextUrl, 'label' => '🌐 Открыть форум / установщик']],
                                    [['label' => '👑 Выдать админку (БД)', 'payload' => ['cmd' => '!админка ' . $domain], 'color' => 'primary']],
                                ])
                            );
                            $finalNote = 'Успешно распаковано автоматически';
                        } else {
                            $errsTxt = implode("\n", array_map(fn($x) => "  • {$x}", (array)($resData['errors'] ?? [])));
                            $finalNote = 'Скрипт вернул ошибки: ' . implode('; ', (array)($resData['errors'] ?? []));
                            sendMessage(
                                $vkId,
                                "✦ ── ВЫПОЛНЕНО С ОШИБКАМИ ── ✦\n\n"
                                . ($envLine !== '' ? "{$envLine}\n\n" : "")
                                . "📋 Детали:\n{$errsTxt}\n\n"
                                . "🔒 Временные файлы и пароли удалены.",
                                getMainMenuKeyboard($vkId)
                            );
                        }
                    } else {
                        $finalStatus = 'done';
                        $manualLink = "{$scheme}://{$domain}/{$unpackFile}?token=" . urlencode($token);
                        $finalNote = 'Файлы залиты, выдана ссылка распаковки (' . $trig['error'] . ')';
                        $admHint = ($admUser !== '')
                            ? "\n👑 Суперадмин {$admUser} пропишется в БД автоматически при открытии ссылки."
                            : "";

                        sendMessage(
                            $vkId,
                            "✦ ── ФАЙЛЫ ЗАЛИТЫ НА ХОСТИНГ ── ✦\n\n"
                            . "📦 Архив forum.zip и скрипт готовы\n"
                            . "📁 Папка: {$effectivePath}\n"
                            . "ℹ Автозапуск по сети заблокирован хостингом: {$trig['error']}{$admHint}\n\n"
                            . "━━━━━━━━━━━━━━━━━━━━━━\n"
                            . "Нажмите кнопку ниже 1 раз — архив распакуется в браузере и удалит временные файлы.\n"
                            . "🔒 Пароли удалены из памяти бота.",
                            makeInlineKeyboard([
                                [['type' => 'open_link', 'link' => $manualLink, 'label' => '⚡ Распаковать форум']],
                                [['label' => '👑 Выдать админку (БД)', 'payload' => ['cmd' => '!админка ' . $domain], 'color' => 'primary']],
                            ])
                        );
                    }
                }
            }
        }
    }

    updateDeploy(function (array &$st) use ($jobId, $kind, $finalStatus, $finalNote): void {
        foreach ($st['queue'] as $i => $item) {
            if (($item['id'] ?? '') === $jobId) {
                $st['queue'][$i]['status']      = $finalStatus;
                $st['queue'][$i]['ftp_pass']    = '***WIPED***';
                $st['queue'][$i]['db_pass']     = '***WIPED***';
                $st['queue'][$i]['admin_pass']  = '***WIPED***';
                $st['queue'][$i]['finished_at'] = time();
                $st['queue'][$i]['note']        = $finalNote;
                break;
            }
        }
        if (count($st['queue']) > 20) {
            $st['queue'] = array_slice($st['queue'], -20);
        }
        if ($finalStatus === 'done') {
            if ($kind === 'grant_admin') {
                $st['stats']['total_admins'] = (int)($st['stats']['total_admins'] ?? 0) + 1;
            } else {
                $st['stats']['total_deployed'] = (int)($st['stats']['total_deployed'] ?? 0) + 1;
            }
        } else {
            $st['stats']['total_failed'] = (int)($st['stats']['total_failed'] ?? 0) + 1;
        }
    });

    file_put_contents('php://stderr', "[DEPLOY END] id={$jobId} status={$finalStatus} note={$finalNote}" . PHP_EOL);
}

// ==========================================================
// СТАТУС И ДОП. КОМАНДЫ
// ==========================================================

function sendDeployStatus(int $peerId, int $vkId): void {
    $d = loadDeploy();
    $src = getDeploySources($d);

    if ($src['zip_source'] === 'bundled' && is_file($src['zip_value'])) {
        $mb = round(((int)filesize($src['zip_value'])) / 1048576, 2);
        $zipInfo = "Встроенный " . BUNDLED_FORUM_LABEL . " ({$mb} МБ)";
    } elseif ($src['zip_source'] === 'local' && is_file(DEPLOY_DIR . '/' . basename($src['zip_value']))) {
        $mb = round(((int)filesize(DEPLOY_DIR . '/' . basename($src['zip_value']))) / 1048576, 2);
        $zipInfo = "Файл {$src['zip_value']} ({$mb} МБ)";
    } elseif ($src['zip_source'] === 'url') {
        $zipInfo = "URL: {$src['zip_value']}";
    } else {
        $zipInfo = 'Не найден';
    }

    $sqlInfo = $src['sql_ready']
        ? ($src['sql_source'] === 'local' ? "Файл {$src['sql_value']}" : "URL: {$src['sql_value']}")
        : 'Не задан';

    $pdoStatus = extension_loaded('pdo_mysql') ? '🟢 Активен' : '🔴 Нет драйвера';
    $queued = count(array_filter($d['queue'] ?? [], fn($x) => in_array($x['status'] ?? '', ['queued', 'running'], true)));

    $lines = [
        "✦ ── LUMINA • СТАТУС СБОРЩИКА ── ✦\n",
        "🔒 Доступ: только владелец (ID " . implode(', ', BOT_OWNER_IDS) . ")",
        "📦 Архив: {$zipInfo}",
        "🗄 SQL-дамп: {$sqlInfo}",
        "🔌 Драйвер MySQL (PDO): {$pdoStatus}",
        "⏳ Очередь: {$queued}  |  🚀 Заливок: " . (int)($d['stats']['total_deployed'] ?? 0) . "  |  👑 Админок: " . (int)($d['stats']['total_admins'] ?? 0) . "  |  ✖ Ошибок: " . (int)($d['stats']['total_failed'] ?? 0),
    ];

    $recent = array_slice(array_reverse($d['queue'] ?? []), 0, 4);
    if (!empty($recent)) {
        $lines[] = "\n━━━━━━━━━━━━━━━━━━━━━━\n🕒 Последние операции:";
        foreach ($recent as $r) {
            $ic = ($r['status'] ?? '') === 'done' ? '🟢' : (($r['status'] ?? '') === 'error' ? '🔴' : '⏳');
            $dt = date('d.m H:i', (int)($r['created_at'] ?? time()));
            $kindLbl = (($r['kind'] ?? 'deploy') === 'grant_admin') ? '👑 Админка' : '🚀 Заливка';
            $lines[] = "  {$ic} [{$dt}] {$kindLbl} — {$r['domain']}";
        }
    }

    sendMessage($peerId, implode("\n", $lines), getMainMenuKeyboard($vkId));
}

function handleDeployExtraCommand(string $sub, string $val, int $peerId, int $vkId, array $msg): void {
    if (in_array($sub, ['архив', 'zip'], true)) {
        if (in_array(mb_strtolower($val), ['сброс', 'встроенный', 'reset'], true)) {
            @unlink(DEPLOY_DIR . '/forum.zip');
            @unlink('/tmp/lumina_forum.zip');
            updateDeploy(function (array &$st): void {
                $st['zip_source'] = '';
                $st['zip_value']  = '';
            });
            sendMessage($peerId, "🟢 Возвращён встроенный архив " . BUNDLED_FORUM_LABEL, getMainMenuKeyboard($vkId));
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
                sendMessage($peerId, "⚠ Не удалось скачать прикреплённый архив из ВК.");
                return;
            }
            $mb = round(((int)@filesize($dest)) / 1048576, 2);
            updateDeploy(function (array &$st): void {
                $st['zip_source'] = 'local';
                $st['zip_value']  = 'forum.zip';
            });
            sendMessage($peerId, "🟢 Архив forum.zip сохранён ({$mb} МБ).", getMainMenuKeyboard($vkId));
            return;
        }
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['zip_source'] = 'url';
                $st['zip_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.zip');
            sendMessage($peerId, "🟢 Ссылка на архив сохранена.", getMainMenuKeyboard($vkId));
            return;
        }
        sendMessage($peerId, "⚠ Прикрепите .zip с текстом !заливка архив, укажите URL или напишите !заливка архив сброс");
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
            sendMessage($peerId, "🟢 SQL-дамп удалён.", getMainMenuKeyboard($vkId));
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
                sendMessage($peerId, "⚠ Не удалось скачать прикреплённый .sql файл.");
                return;
            }
            $kb = round(((int)@filesize($dest)) / 1024, 1);
            updateDeploy(function (array &$st): void {
                $st['sql_source'] = 'local';
                $st['sql_value']  = 'forum.sql';
            });
            sendMessage($peerId, "🟢 SQL-дамп сохранён ({$kb} КБ).", getMainMenuKeyboard($vkId));
            return;
        }
        if (preg_match('#^https?://#i', $val)) {
            updateDeploy(function (array &$st) use ($val): void {
                $st['sql_source'] = 'url';
                $st['sql_value']  = $val;
            });
            @unlink('/tmp/lumina_forum.sql');
            sendMessage($peerId, "🟢 Ссылка на SQL-дамп сохранена.", getMainMenuKeyboard($vkId));
            return;
        }
        sendMessage($peerId, "⚠ Прикрепите .sql с текстом !заливка дамп, укажите URL или напишите !заливка дамп сброс");
        return;
    }

    sendDeployStatus($peerId, $vkId);
}
