<?php

namespace App\Models\SiteCheck;

use Exception;

/**
 * Проверка безопасности сайта по внешним признакам.
 * Все запросы пассивные: GET с ограничением объёма ответа, по одному запросу на путь.
 * Первые пять пунктов — базовые (HTTPS, сертификат, заголовки, раскрытие версий, cookie),
 * остальные шесть — расширенные (служебные файлы, админки, security.txt, CORS, код страницы, почта домена).
 */
class SiteCheckSecurity
{
    /** Служебные файлы: путь => [название, признак реального содержимого, критичность]. */
    private const SERVICE_FILES = [
        '/.env'              => ['Файл .env с настройками', '/^[A-Z0-9_]+\s*=/m', 'fail'],
        '/.git/HEAD'         => ['Репозиторий .git', '/^ref:\s|^[0-9a-f]{40}/m', 'fail'],
        '/.git/config'       => ['Настройки .git', '/\[core\]/', 'fail'],
        '/.svn/entries'      => ['Репозиторий .svn', '/\A\d+\s*\R\s*\R?dir\b/', 'fail'],
        '/.DS_Store'         => ['Файл .DS_Store', '/Bud1/', 'warn'],
        '/backup.zip'        => ['Архив backup.zip', '/^PK/', 'fail'],
        '/backup.tar.gz'     => ['Архив backup.tar.gz', "/^\x1f\x8b/", 'fail'],
        '/db.sql'            => ['Дамп базы db.sql', '/(CREATE TABLE|INSERT INTO)/i', 'fail'],
        '/dump.sql'          => ['Дамп базы dump.sql', '/(CREATE TABLE|INSERT INTO)/i', 'fail'],
        '/config.php.bak'    => ['Бэкап config.php.bak', '/<\?php|define\(/', 'fail'],
        '/wp-config.php.bak' => ['Бэкап wp-config.php.bak', '/DB_PASSWORD/', 'fail'],
        '/wp-config.php~'    => ['Копия wp-config.php~', '/DB_PASSWORD/', 'fail'],
        '/phpinfo.php'       => ['Страница phpinfo.php', '/phpinfo\(\)|PHP Version/i', 'fail'],
        '/info.php'          => ['Страница info.php', '/phpinfo\(\)|PHP Version/i', 'fail'],
        '/server-status'     => ['Статус Apache server-status', '/Apache Server Status/i', 'warn'],
    ];

    /** Служебные адреса, которые сами по себе HTML-страницы (остальные файлы с HTML — заглушки «не найдено»). */
    private const SERVICE_PAGES = ['/phpinfo.php', '/info.php', '/server-status'];

    /** Админ-панели: путь => [название, признак страницы, критичность, вид, «доступна/доступен»]. */
    private const ADMIN_PANELS = [
        '/phpmyadmin/'    => ['Панель phpMyAdmin', '/phpMyAdmin/i', 'fail', 'db', 'доступна'],
        '/pma/'           => ['Панель phpMyAdmin', '/phpMyAdmin/i', 'fail', 'db', 'доступна'],
        '/adminer.php'    => ['Панель Adminer', '/Adminer/i', 'fail', 'db', 'доступна'],
        '/wp-login.php'   => ['Вход в WordPress', '/user_login|wp-submit/i', 'warn', 'wp', 'доступен'],
        '/administrator/' => ['Админка Joomla', '/joomla|mod-login/i', 'warn', 'cms', 'доступна'],
        '/bitrix/admin/'  => ['Админка 1С-Битрикс', '/bitrix/i', 'warn', 'cms', 'доступна'],
    ];

    /** Каталоги, где проверяется листинг файлов. */
    private const LISTING_DIRECTORIES = ['/wp-content/uploads/', '/uploads/', '/upload/', '/files/'];

    /** Заголовки безопасности: имя => назначение. */
    private const SECURITY_HEADERS = [
        'Strict-Transport-Security' => 'HSTS — запрет открытия сайта по HTTP',
        'Content-Security-Policy'   => 'CSP — защита от XSS и внедрения скриптов',
        'X-Frame-Options'           => 'Защита от кликджекинга (встраивания в iframe)',
        'X-Content-Type-Options'    => 'Запрет подмены MIME-типов',
        'Referrer-Policy'           => 'Контроль утечки адресов страниц',
        'Permissions-Policy'        => 'Ограничение доступа к камере, микрофону, геолокации',
    ];

    /** Селекторы DKIM, которые проверяются в DNS. */
    private const DKIM_SELECTORS = ['default', 'mail', 'dkim', 'google', 'selector1', 'selector2', 'k1', 'yandex', 'mx', 'smtp'];

    /**
     * Полная проверка безопасности.
     *
     * @return array host, finalUrl, score, checkedAt, durationMs, checks
     */
    public static function run(string $url): array
    {
        $host = SiteCheckHttp::normalizeHost($url);
        SiteCheckHttp::resolvePublicIp($host);
        $started = microtime(true);

        // Базовые пункты
        $checks = [self::checkHttps($host), self::checkCertificate($host)];
        $headers = null;
        $finalUrl = null;
        $isHttps = false;
        foreach (['https', 'http'] as $scheme) {
            try {
                $response = SiteCheckHttp::fetch($scheme . '://' . $host . '/', false, SiteCheck::BODY_DEFAULT);
                $finalUrl = $response['url'];
                $headers = $response['headers'];
                $isHttps = 0 === strpos($finalUrl, 'https://');
                break;
            } catch (SiteCheckException $exception) {
                throw $exception;
            } catch (Exception $exception) {
                continue;
            }
        }
        if (null === $headers) {
            throw new SiteCheckException('Сайт не отвечает');
        }
        $checks[] = self::checkHeaders($headers);
        $checks[] = self::checkDisclosure($headers);
        $checks[] = self::checkCookies($headers, $isHttps);

        // Расширенные пункты
        $baseUrl = SiteCheckHttp::baseUrl($host);
        $home = SiteCheckHttp::tryFetch($baseUrl . '/', SiteCheck::BODY_PAGE);
        $homeHtml = '';
        $homeHeaders = [];
        if (null !== $home) {
            $homeHtml = $home['body'];
            $homeHeaders = $home['headers'];
        }
        $checks[] = self::checkFiles($baseUrl);
        $checks[] = self::checkAdmin($baseUrl, false);
        $checks[] = self::checkWellKnown($baseUrl);
        $checks[] = self::checkCors($baseUrl);
        $checks[] = self::checkPage($baseUrl, $homeHtml, $homeHeaders);
        $checks[] = self::checkMail($host);

        $report = [
            'host'       => SiteCheckHttp::hostToUtf8($host),
            'finalUrl'   => $finalUrl,
            'score'      => 0,
            'checkedAt'  => SiteCheck::formatDate(SiteCheck::DATE_FORMAT),
            'durationMs' => (int) ((microtime(true) - $started) * 1000),
            'checks'     => $checks,
        ];
        return SiteCheck::scoreReport($report);
    }

    // ------------------------------------------------------------ базовые пункты

    private static function checkHttps(string $host): array
    {
        $items = [];
        $httpsWorks = false;
        try {
            $response = SiteCheckHttp::fetch('https://' . $host . '/', false, SiteCheck::BODY_DEFAULT);
            $httpsWorks = true;
            $items[] = SiteCheck::makeItem(true, 'Сайт отвечает по HTTPS (код ' . $response['status'] . ')');
        } catch (Exception $exception) {
            $items[] = SiteCheck::makeItem(false, 'Сайт не отвечает по HTTPS');
        }

        $redirectWorks = false;
        try {
            $response = SiteCheckHttp::fetch('http://' . $host . '/', false, SiteCheck::BODY_DEFAULT);
            $redirectWorks = 0 === strpos($response['url'], 'https://');
            if ($redirectWorks) {
                $firstStatus = '-';
                if ($response['chain']) {
                    $firstStatus = $response['chain'][0]['status'];
                }
                $items[] = SiteCheck::makeItem(true, 'HTTP перенаправляет на HTTPS (код ' . $firstStatus . ')');
            } else {
                $items[] = SiteCheck::makeItem(false, 'HTTP-версия открывается без перенаправления на HTTPS');
            }
        } catch (Exception $exception) {
            $items[] = SiteCheck::makeItem(null, 'HTTP-версия недоступна (порт 80 закрыт)');
            $redirectWorks = $httpsWorks;
        }

        $advice = 'Включите HTTPS и постоянный редирект 301 с http:// на https://.';
        if ($httpsWorks && $redirectWorks) {
            return SiteCheck::makeCheck('https', 'HTTPS и перенаправление', 'ok', 'Соединение шифруется, HTTP перенаправляется на HTTPS', $items, $advice);
        }
        if ($httpsWorks) {
            return SiteCheck::makeCheck('https', 'HTTPS и перенаправление', 'warn', 'HTTPS есть, но посетители могут попасть на незащищённую версию', $items, $advice);
        }
        return SiteCheck::makeCheck('https', 'HTTPS и перенаправление', 'fail', 'Данные посетителей передаются без шифрования', $items, $advice);
    }

    /** TLS-соединение с сайтом: [cert — разобранный сертификат, protocol — версия TLS] или null. */
    private static function tlsConnect(string $ip, string $host, bool $verify): ?array
    {
        $context = stream_context_create(['ssl' => [
            'peer_name'         => $host,
            'SNI_enabled'       => true,
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'allow_self_signed' => !$verify,
            'capture_peer_cert' => true,
        ]]);
        $address = $ip;
        if (false !== strpos($ip, ':')) {
            $address = '[' . $ip . ']';
        }
        // @ — при ошибке TLS функция пишет предупреждение; ошибку разбираем по результату
        $socket = @stream_socket_client('ssl://' . $address . ':443', $errorNumber, $errorText, SiteCheck::HTTP_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return null;
        }
        $params = stream_context_get_params($socket);
        $meta = stream_get_meta_data($socket);
        fclose($socket);

        $certificate = null;
        if (isset($params['options']['ssl']['peer_certificate'])) {
            $certificate = openssl_x509_parse($params['options']['ssl']['peer_certificate']);
        }
        $protocol = '';
        if (isset($meta['crypto']['protocol'])) {
            $protocol = $meta['crypto']['protocol'];
        }
        return ['cert' => $certificate, 'protocol' => $protocol];
    }

    private static function checkCertificate(string $host): array
    {
        $title = 'SSL-сертификат';
        $ip = SiteCheckHttp::resolvePublicIp($host);
        $connection = self::tlsConnect($ip, $host, true);

        if (null === $connection) {
            $raw = self::tlsConnect($ip, $host, false);
            if (null === $raw) {
                return SiteCheck::makeCheck('cert', $title, 'fail', 'Не удалось установить защищённое соединение',
                    [SiteCheck::makeItem(false, 'Порт 443 недоступен или TLS не настроен')],
                    'Настройте TLS-сертификат на сервере.');
            }
            $reason = 'сертификат не доверен браузерами или выдан для другого домена';
            if (!empty($raw['cert']['validTo_time_t']) && $raw['cert']['validTo_time_t'] < time()) {
                $reason = 'срок действия истёк ' . SiteCheck::formatDate('d.m.Y', (int) $raw['cert']['validTo_time_t']);
            }
            return SiteCheck::makeCheck('cert', $title, 'fail', 'Браузеры покажут предупреждение «Небезопасно»',
                [SiteCheck::makeItem(false, 'Сертификат не прошёл проверку: ' . $reason)],
                "Установите действительный сертификат (например, бесплатный Let's Encrypt) с полной цепочкой.");
        }

        $certificate = $connection['cert'];
        $validTo = time();
        if (isset($certificate['validTo_time_t'])) {
            $validTo = (int) $certificate['validTo_time_t'];
        }
        $daysLeft = (int) floor(($validTo - time()) / 86400);
        $issuer = 'неизвестно';
        if (isset($certificate['issuer']['O'])) {
            $issuer = $certificate['issuer']['O'];
        } elseif (isset($certificate['issuer']['CN'])) {
            $issuer = $certificate['issuer']['CN'];
        }
        $protocol = 'неизвестен';
        if ('' !== $connection['protocol']) {
            $protocol = $connection['protocol'];
        }
        $isModern = in_array($protocol, ['TLSv1.2', 'TLSv1.3'], true);

        $items = [
            SiteCheck::makeItem(true, 'Сертификат действителен, выдан: ' . $issuer),
            SiteCheck::makeItem($daysLeft > 14, 'Истекает ' . SiteCheck::formatDate('d.m.Y', $validTo) . ' (осталось ' . $daysLeft . ' дн.)'),
            SiteCheck::makeItem($isModern, 'Протокол соединения: ' . $protocol),
        ];
        $advice = 'Настройте автопродление сертификата и отключите TLS 1.0/1.1.';
        if ($daysLeft <= 14 || !$isModern) {
            return SiteCheck::makeCheck('cert', $title, 'warn', 'Сертификат скоро истечёт или используется устаревший протокол', $items, $advice);
        }
        return SiteCheck::makeCheck('cert', $title, 'ok', 'Сертификат действителен и корректно настроен', $items, $advice);
    }

    private static function checkHeaders(array $headers): array
    {
        $items = [];
        $present = 0;
        foreach (self::SECURITY_HEADERS as $name => $description) {
            $value = SiteCheckHttp::header($headers, $name);
            // Запрет встраивания можно задать и через frame-ancestors в CSP
            $cspValue = (string) SiteCheckHttp::header($headers, 'Content-Security-Policy');
            if ('X-Frame-Options' === $name && !$value && false !== strpos($cspValue, 'frame-ancestors')) {
                $value = 'frame-ancestors в CSP';
            }
            if ($value) {
                $present++;
                $items[] = SiteCheck::makeItem(true, $name . ': есть — ' . $description);
            } else {
                $items[] = SiteCheck::makeItem(false, $name . ': отсутствует — ' . $description);
            }
        }
        $total = count(self::SECURITY_HEADERS);
        if ($present >= 5) {
            $status = 'ok';
        } elseif ($present >= 3) {
            $status = 'warn';
        } else {
            $status = 'fail';
        }
        return SiteCheck::makeCheck('headers', 'Заголовки безопасности', $status, 'Настроено ' . $present . ' из ' . $total . ' ключевых заголовков', $items,
            'Добавьте недостающие заголовки в конфигурацию веб-сервера (nginx/Apache) или CDN.');
    }

    private static function checkDisclosure(array $headers): array
    {
        $items = [];
        $leaks = 0;
        foreach (['Server', 'X-Powered-By', 'X-AspNet-Version', 'X-AspNetMvc-Version', 'X-Generator'] as $name) {
            $value = SiteCheckHttp::header($headers, $name);
            if (!$value) {
                continue;
            }
            $hasVersion = (bool) preg_match('/\d+\.\d+/', $value);
            $isLeak = $hasVersion || 'Server' !== $name;
            if ($hasVersion) {
                $note = 'раскрыта версия ПО';
            } elseif ($isLeak) {
                $note = 'раскрыта технология';
            } else {
                $note = 'без версии';
            }
            if ($isLeak) {
                $leaks++;
            }
            $items[] = SiteCheck::makeItem(!$isLeak, $name . ': ' . $value . ' — ' . $note);
        }
        if (!$items) {
            $items[] = SiteCheck::makeItem(true, 'Сервер не сообщает о своём ПО и версиях');
        }
        $advice = 'Скройте версии: server_tokens off (nginx), ServerTokens Prod (Apache), expose_php = Off.';
        if (0 === $leaks) {
            return SiteCheck::makeCheck('disclosure', 'Раскрытие информации о сервере', 'ok', 'Версии ПО скрыты', $items, $advice);
        }
        $status = 'fail';
        if (1 === $leaks) {
            $status = 'warn';
        }
        return SiteCheck::makeCheck('disclosure', 'Раскрытие информации о сервере', $status, 'Сервер подсказывает злоумышленникам, какие уязвимости искать', $items, $advice);
    }

    private static function checkCookies(array $headers, bool $isHttps): array
    {
        $cookies = [];
        if (isset($headers['set-cookie'])) {
            $cookies = $headers['set-cookie'];
        }
        if (!$cookies) {
            return SiteCheck::makeCheck('cookies', 'Безопасность cookie', 'ok', 'На главной странице cookie не устанавливаются',
                [SiteCheck::makeItem(true, 'Сайт не выдаёт cookie при первом заходе')],
                'При появлении cookie выставляйте флаги Secure, HttpOnly и SameSite.');
        }
        $items = [];
        $bad = 0;
        foreach (array_slice($cookies, 0, 8) as $cookie) {
            $name = trim(explode('=', $cookie, 2)[0]);
            $low = strtolower($cookie);
            $missing = [];
            foreach (['Secure' => '; secure', 'HttpOnly' => '; httponly', 'SameSite' => 'samesite='] as $flag => $needle) {
                $notRequired = 'Secure' === $flag && !$isHttps; // без HTTPS флаг Secure ставить некуда
                if (false === strpos($low, $needle) && !$notRequired) {
                    $missing[] = $flag;
                }
            }
            if ($missing) {
                $bad++;
                $items[] = SiteCheck::makeItem(false, $name . ': нет флагов ' . implode(', ', $missing));
            } else {
                $items[] = SiteCheck::makeItem(true, $name . ': все флаги на месте');
            }
        }
        if (0 === $bad) {
            $status = 'ok';
            $summary = 'Все cookie защищены флагами';
        } else {
            $status = 'fail';
            if ($bad < count($items)) {
                $status = 'warn';
            }
            $summary = 'Проблемы у ' . $bad . ' из ' . count($items) . ' cookie';
        }
        return SiteCheck::makeCheck('cookies', 'Безопасность cookie', $status, $summary, $items,
            'Добавьте cookie флаги Secure, HttpOnly и SameSite=Lax/Strict — это защищает сессии от кражи.');
    }

    // ------------------------------------------------------------ расширенные пункты

    private static function checkFiles(string $baseUrl): array
    {
        $items = [];
        $worst = 'ok';
        foreach (self::SERVICE_FILES as $path => $file) {
            $response = SiteCheckHttp::tryFetch($baseUrl . $path, SiteCheck::BODY_PROBE);
            if (null === $response || 200 !== $response['status'] || !preg_match($file[1], $response['body'])) {
                continue;
            }
            // Страницы-заглушки «не найдено» с кодом 200 отсекаем: служебные файлы не начинаются с HTML
            $isHtmlPage = preg_match('/^\s*<(!doctype|html|head|body)/i', $response['body']);
            $isServicePage = in_array($path, self::SERVICE_PAGES, true);
            if ($isServicePage || !$isHtmlPage) {
                $items[] = SiteCheck::makeItem(false, $file[0] . ' открыт: ' . $path);
                if ('fail' === $file[2] || 'fail' === $worst) {
                    $worst = 'fail';
                } else {
                    $worst = 'warn';
                }
            }
        }
        if (!$items) {
            $items[] = SiteCheck::makeItem(true, 'Проверено ' . count(self::SERVICE_FILES) . ' путей — служебные файлы и бэкапы недоступны');
        }
        $summary = 'В открытом доступе лежат файлы, через которые можно получить пароли или данные';
        if ('ok' === $worst) {
            $summary = 'Служебные файлы закрыты';
        }
        return SiteCheck::makeCheck('files', 'Открытые служебные файлы и бэкапы', $worst, $summary, $items,
            'Удалите файлы из публичной папки сайта или запретите доступ: location ~ /\. { deny all; } (nginx), RedirectMatch 404 /\..* (Apache).');
    }

    private static function checkWellKnown(string $baseUrl): array
    {
        $items = [];
        $response = SiteCheckHttp::tryFetch($baseUrl . '/.well-known/security.txt', SiteCheck::BODY_PROBE);
        $hasSecurityTxt = null !== $response && 200 === $response['status'] && preg_match('/^Contact:/mi', $response['body']);
        if ($hasSecurityTxt) {
            $items[] = SiteCheck::makeItem(true, 'Есть security.txt с контактом для сообщений об уязвимостях');
        } else {
            $items[] = SiteCheck::makeItem(null, 'Нет /.well-known/security.txt — исследователям некуда сообщать об уязвимостях');
        }

        $hidden = [];
        $response = SiteCheckHttp::tryFetch($baseUrl . '/robots.txt', SiteCheck::BODY_PANEL);
        if (null !== $response && 200 === $response['status'] && preg_match_all('/^Disallow:\s*(\S*(admin|panel|backup|private|secret|manager|cpanel|bitrix\/admin)\S*)/mi', $response['body'], $matches)) {
            $hidden = array_slice(array_unique($matches[1]), 0, 5);
        }
        $advice = 'Добавьте /.well-known/security.txt с Contact: и не перечисляйте адреса админок в robots.txt.';
        if ($hidden) {
            $items[] = SiteCheck::makeItem(false, 'robots.txt подсказывает служебные разделы: ' . implode(', ', $hidden));
            return SiteCheck::makeCheck('wellknown', 'security.txt и robots.txt', 'warn', 'robots.txt раскрывает адреса служебных разделов', $items, $advice);
        }
        return SiteCheck::makeCheck('wellknown', 'security.txt и robots.txt', 'ok', 'Публичные служебные файлы в порядке', $items, $advice);
    }

    /**
     * Открытые админки и листинг каталогов. Используется и в полной проверке 152-ФЗ ($forPersonalData = true):
     * там пункт называется иначе и совет ссылается на ст. 19 152-ФЗ.
     */
    public static function checkAdmin(string $baseUrl, bool $forPersonalData): array
    {
        $items = [];
        $worst = 'ok';
        $kinds = [];
        $openPaths = [];
        foreach (self::ADMIN_PANELS as $path => $panel) {
            $response = SiteCheckHttp::tryFetch($baseUrl . $path, SiteCheck::BODY_PANEL);
            if (null !== $response && 200 === $response['status'] && preg_match($panel[1], $response['body'])) {
                $items[] = SiteCheck::makeItem(false, $panel[0] . ' ' . $panel[4] . ' всем: ' . $path);
                if ('fail' === $panel[2] || 'fail' === $worst) {
                    $worst = 'fail';
                } else {
                    $worst = 'warn';
                }
                $kinds[$panel[3]] = true;
                $openPaths[] = $path;
            }
        }
        foreach (self::LISTING_DIRECTORIES as $directory) {
            $response = SiteCheckHttp::tryFetch($baseUrl . $directory, SiteCheck::BODY_PANEL);
            if (null !== $response && 200 === $response['status'] && preg_match('/<title>Index of|Directory listing for/i', $response['body'])) {
                $items[] = SiteCheck::makeItem(false, 'Включён листинг каталога: ' . $directory . ' — видны все загруженные файлы');
                $worst = 'fail';
                $kinds['listing'] = true;
                $openPaths[] = $directory;
            }
        }
        if (!$items) {
            $items[] = SiteCheck::makeItem(true, 'Админ-панели баз данных закрыты, листинг каталогов выключен');
        }

        $tips = [];
        if (isset($kinds['db'])) {
            $tips[] = 'Уберите phpMyAdmin/Adminer из публичного доступа или закройте их по IP.';
        }
        if (isset($kinds['wp'])) {
            $tips[] = 'Закройте /wp-login.php и /wp-admin/ по IP или дополнительным паролем (basic auth), включите двухфакторную аутентификацию и ограничение попыток входа.';
        } elseif (isset($kinds['cms'])) {
            $cmsPaths = array_diff($openPaths, ['/phpmyadmin/', '/pma/', '/adminer.php']);
            $tips[] = 'Закройте вход в админку (' . implode(', ', $cmsPaths) . ') по IP или дополнительным паролем и включите двухфакторную аутентификацию.';
        }
        if (isset($kinds['listing'])) {
            $tips[] = 'Выключите листинг каталогов: Options -Indexes (Apache) или autoindex off (nginx).';
        }
        if ($forPersonalData && $tips) {
            $tips[] = 'Это мера защиты по ст. 19 152-ФЗ: доступ к системе с персональными данными должен быть ограничен.';
        }

        $title = 'Админки и листинг каталогов';
        if ($forPersonalData) {
            $title = 'Доступ к админке сайта';
        }
        $summary = 'Найдены открытые админки или списки файлов';
        if ('ok' === $worst) {
            $summary = 'Админки и каталоги закрыты';
        }
        $check = SiteCheck::makeCheck('admin', $title, $worst, $summary, $items, implode(' ', $tips));
        $check['flags'] = array_keys($kinds);
        $check['open'] = $openPaths;
        return $check;
    }

    private static function checkCors(string $baseUrl): array
    {
        $items = [];
        $worst = 'ok';
        foreach (['/', '/wp-json/', '/api/'] as $path) {
            $response = SiteCheckHttp::tryFetch($baseUrl . $path, SiteCheck::BODY_CORS, ['Origin: https://evil.example']);
            if (null === $response || $response['status'] >= 400) {
                continue;
            }
            $allowOrigin = SiteCheckHttp::header($response['headers'], 'Access-Control-Allow-Origin');
            $withCredentials = 'true' === strtolower((string) SiteCheckHttp::header($response['headers'], 'Access-Control-Allow-Credentials'));
            if ('https://evil.example' === $allowOrigin) {
                $text = $path . ': сервер разрешает запросы с любого сайта (отражает Origin)';
                if ($withCredentials) {
                    $text .= ' вместе с cookie';
                    $worst = 'fail';
                } else {
                    $worst = 'warn';
                }
                $items[] = SiteCheck::makeItem(false, $text);
            } elseif ('*' === $allowOrigin && $withCredentials) {
                $items[] = SiteCheck::makeItem(false, $path . ': Access-Control-Allow-Origin: * вместе с Allow-Credentials');
                $worst = 'fail';
            }
        }
        if (!$items) {
            $items[] = SiteCheck::makeItem(true, 'CORS не открывает данные посторонним сайтам');
        }
        $summary = 'Чужие сайты могут читать ответы вашего сервера';
        if ('ok' === $worst) {
            $summary = 'CORS настроен безопасно';
        }
        return SiteCheck::makeCheck('cors', 'Настройки CORS', $worst, $summary, $items,
            'Разрешайте в Access-Control-Allow-Origin только свои домены и не отражайте присланный Origin.');
    }

    /** Код главной страницы: смешанный контент, слабая CSP, комментарии, SRI, старые библиотеки, формы, source maps. */
    private static function checkPage(string $baseUrl, string $html, array $headers): array
    {
        $items = [];
        $worst = 'ok';
        $host = (string) parse_url($baseUrl, PHP_URL_HOST);

        // Смешанный контент
        if (0 === strpos($baseUrl, 'https://') && preg_match_all('/<(?:script|img|iframe|link|source|video|audio)[^>]+(?:src|href)=["\'](http:\/\/[^"\']+)/i', $html, $matches)) {
            $example = str_replace([' ', '"', "'", '<', '>'], ['%20', '%22', '%27', '%3C', '%3E'], $matches[1][0]);
            $items[] = SiteCheck::makeItem(false, 'Смешанный контент (ресурсы по http://): ' . count($matches[1]) . ' шт., например ' . $example);
            if ('ok' === $worst) {
                $worst = 'warn';
            }
        }

        // Слабая CSP
        $csp = (string) SiteCheckHttp::header($headers, 'Content-Security-Policy');
        if ('' !== $csp && preg_match("/'unsafe-inline'|'unsafe-eval'|script-src[^;]*\*/", $csp)) {
            $items[] = SiteCheck::makeItem(false, 'CSP ослаблена: unsafe-inline / unsafe-eval / * в script-src');
            if ('ok' === $worst) {
                $worst = 'warn';
            }
        }

        // Комментарии с внутренними данными
        if (preg_match_all('/<!--(.*?)-->/s', $html, $comments)) {
            foreach ($comments[1] as $comment) {
                if (preg_match('/(password|passwd|пароль|api[_-]?key|secret|192\.168\.|10\.\d+\.\d+\.\d+|localhost|TODO|FIXME)/i', $comment)) {
                    $items[] = SiteCheck::makeItem(false, 'В HTML-комментариях есть внутренние данные (пароли, адреса, заметки разработчиков)');
                    if ('ok' === $worst) {
                        $worst = 'warn';
                    }
                    break;
                }
            }
        }

        // Внешние скрипты без SRI
        $withoutIntegrity = [];
        if (preg_match_all('/<script\b[^>]*\bsrc=["\'](https?:)?\/\/([^\/"\']+)[^"\']*["\'][^>]*>/i', $html, $scripts, PREG_SET_ORDER)) {
            foreach ($scripts as $tag) {
                $isOtherHost = 0 !== strcasecmp($tag[2], $host);
                $hasIntegrity = preg_match('/\bintegrity=/i', $tag[0]);
                $isRussianService = preg_match('/(yandex|mc\.yandex|smartcaptcha|vk\.com|mail\.ru)/i', $tag[2]);
                if ($isOtherHost && !$hasIntegrity && !$isRussianService) {
                    $withoutIntegrity[$tag[2]] = true;
                }
            }
        }
        if ($withoutIntegrity) {
            $items[] = SiteCheck::makeItem(false, 'Скрипты со сторонних CDN без integrity (SRI): ' . implode(', ', array_slice(array_keys($withoutIntegrity), 0, 4)));
            if ('ok' === $worst) {
                $worst = 'warn';
            }
        }

        // Устаревшие библиотеки
        if (preg_match('/jquery[.-]?(\d+\.\d+(?:\.\d+)?)(?:\.min)?\.js|jquery\.min\.js\?ver=(\d+\.\d+(?:\.\d+)?)/i', $html, $jquery)) {
            $version = $jquery[1];
            if ('' === $version) {
                $version = $jquery[2];
            }
            if (version_compare($version, '3.5.0', '<')) {
                $items[] = SiteCheck::makeItem(false, 'jQuery ' . $version . ' — есть известные уязвимости XSS (CVE-2020-11022, CVE-2020-11023), обновите до 3.5+');
                if ('ok' === $worst) {
                    $worst = 'warn';
                }
            }
        }
        if (preg_match('/bootstrap[.-]?(\d+\.\d+\.\d+)(?:\.min)?\.js|bootstrap(?:\.bundle)?\.min\.js\?ver=(\d+\.\d+\.\d+)/i', $html, $bootstrap)) {
            $version = $bootstrap[1];
            if ('' === $version) {
                $version = $bootstrap[2];
            }
            $isVulnerable = version_compare($version, '3.4.1', '<')
                || (version_compare($version, '4.0.0', '>=') && version_compare($version, '4.3.1', '<'));
            if ($isVulnerable) {
                $items[] = SiteCheck::makeItem(false, 'Bootstrap ' . $version . ' — известная уязвимость XSS (CVE-2019-8331)');
                if ('ok' === $worst) {
                    $worst = 'warn';
                }
            }
        }

        // Формы: пароль по HTTP и признаки CSRF
        if (preg_match_all('/<form\b[^>]*>(.*?)<\/form>/is', $html, $forms, PREG_SET_ORDER)) {
            foreach ($forms as $form) {
                $hasPassword = preg_match('/type=["\']password["\']/i', $form[1]);
                $sendsOverHttp = 0 === strpos($baseUrl, 'http://') || preg_match('/action=["\']http:\/\//i', $form[0]);
                if ($hasPassword && $sendsOverHttp) {
                    $items[] = SiteCheck::makeItem(false, 'Форма с паролем отправляется без шифрования (HTTP)');
                    $worst = 'fail';
                }
                $isPost = preg_match('/method=["\']post["\']/i', $form[0]);
                $hasToken = preg_match('/name=["\'][^"\']*(csrf|token|nonce|_wpnonce|authenticity)[^"\']*["\']/i', $form[1]);
                $isSearch = preg_match('/type=["\']search["\']/i', $form[1]);
                if ($isPost && !$hasToken && !$isSearch) {
                    $items[] = SiteCheck::makeItem(null, 'POST-форма без видимого CSRF-токена — проверьте защиту на сервере');
                    break;
                }
            }
        }

        // Source maps
        if (preg_match('/sourceMappingURL=\S+\.map/i', $html)) {
            $items[] = SiteCheck::makeItem(false, 'На странице подключены source maps — исходный код фронтенда доступен');
            if ('ok' === $worst) {
                $worst = 'warn';
            }
        }

        if (!$items) {
            $items[] = SiteCheck::makeItem(true, 'Смешанного контента, слабой CSP, утечек в комментариях и устаревших библиотек не найдено');
        }
        $summary = 'В коде страницы есть уязвимые места';
        if ('ok' === $worst) {
            $summary = 'Проблем в коде главной страницы не найдено';
        }
        return SiteCheck::makeCheck('page', 'Код страницы, скрипты и формы', $worst, $summary, $items,
            'Переведите все ресурсы на https, обновите jQuery/Bootstrap, добавьте integrity к скриптам с CDN, уберите комментарии и source maps с рабочего сайта.');
    }

    /** Почта домена: SPF, DMARC, DKIM — защита от рассылки фишинга от имени домена. */
    private static function checkMail(string $host): array
    {
        $domain = (string) preg_replace('/^www\./', '', $host);
        $items = [];
        $worst = 'ok';

        $spf = [];
        foreach (self::dnsTxt($domain) as $record) {
            if (0 === stripos($record, 'v=spf1')) {
                $spf[] = $record;
            }
        }
        if (!$spf) {
            $items[] = SiteCheck::makeItem(false, 'SPF не настроен для ' . $domain);
            $worst = 'fail';
        } else {
            $isWeak = (bool) preg_match('/\+all/i', $spf[0]);
            $text = 'SPF: ' . mb_substr($spf[0], 0, 120);
            if ($isWeak) {
                $text .= ' — «+all» разрешает отправку всем';
                $worst = 'fail';
            }
            $items[] = SiteCheck::makeItem(!$isWeak, $text);
        }

        $dmarc = [];
        foreach (self::dnsTxt('_dmarc.' . $domain) as $record) {
            if (0 === stripos($record, 'v=DMARC1')) {
                $dmarc[] = $record;
            }
        }
        if (!$dmarc) {
            $items[] = SiteCheck::makeItem(false, 'DMARC не настроен');
            $worst = 'fail';
        } else {
            $isNone = (bool) preg_match('/p=none/i', $dmarc[0]);
            $text = 'DMARC: ' . mb_substr($dmarc[0], 0, 120);
            if ($isNone) {
                $text .= ' — политика none только наблюдает, письма-подделки не отклоняются';
                if ('ok' === $worst) {
                    $worst = 'warn';
                }
            }
            $items[] = SiteCheck::makeItem(!$isNone, $text);
        }

        $dkimSelector = '';
        foreach (self::DKIM_SELECTORS as $selector) {
            foreach (self::dnsTxt($selector . '._domainkey.' . $domain) as $record) {
                if (false !== stripos($record, 'p=')) {
                    $dkimSelector = $selector;
                    break 2;
                }
            }
        }
        if ('' !== $dkimSelector) {
            $items[] = SiteCheck::makeItem(true, 'DKIM найден (селектор ' . $dkimSelector . ')');
        } else {
            $items[] = SiteCheck::makeItem(null, 'DKIM не найден по распространённым селекторам — проверьте у почтового провайдера');
        }

        $summary = 'От имени вашего домена можно рассылать фишинг';
        if ('ok' === $worst) {
            $summary = 'Почтовые записи настроены';
        }
        return SiteCheck::makeCheck('mail', 'Почта домена: SPF, DKIM, DMARC', $worst, $summary, $items,
            'Добавьте TXT-записи: SPF (v=spf1 include:… -all), DMARC (v=DMARC1; p=quarantine; rua=mailto:…) и включите DKIM у почтового провайдера.');
    }

    /** TXT-записи имени в DNS. */
    private static function dnsTxt(string $name): array
    {
        $records = [];
        // @ — dns_get_record пишет предупреждение, если записи нет
        foreach ((array) @dns_get_record($name, DNS_TXT) as $record) {
            if (isset($record['txt'])) {
                $records[] = $record['txt'];
            } elseif (isset($record['entries'])) {
                $records[] = implode('', (array) $record['entries']);
            } else {
                $records[] = '';
            }
        }
        return $records;
    }
}
