<?php

namespace App\Models\SiteCheck;

use Exception;
use RuntimeException;

/**
 * Скачивание страниц проверяемого сайта.
 * Перед каждым запросом адрес проверяется на публичность, чтобы через проверку нельзя было
 * достучаться до внутренней сети (защита от SSRF). Объём ответа ограничен, редиректы — вручную.
 */
class SiteCheckHttp
{
    /** Страницы, скачанные во время текущей проверки: адрес => ответ или null. Живёт только в памяти процесса. */
    private static array $pageCache = [];

    /** Очистить кэш страниц: вызывается в начале каждой проверки. */
    public static function resetCache(): void
    {
        self::$pageCache = [];
    }

    /** Домен из того, что ввёл пользователь: «Пример.рф/путь» → «xn--e1afmkfd.xn--p1ai». */
    public static function normalizeHost(string $raw): string
    {
        $raw = trim($raw);
        if ('' === $raw) {
            throw new SiteCheckException('Укажите адрес сайта');
        }
        if (!preg_match('~^https?://~i', $raw)) {
            $raw = 'http://' . $raw;
        }
        $host = parse_url($raw, PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            throw new SiteCheckException('Некорректный адрес сайта');
        }
        $host = rtrim(mb_strtolower($host, 'UTF-8'), '.');

        // Кириллический домен — в punycode
        if (preg_match('/[^\x20-\x7e]/', $host)) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (false === $ascii || '' === $ascii) {
                throw new SiteCheckException('Некорректный адрес сайта');
            }
            $host = $ascii;
        }

        if (strlen($host) > 253 || false === strpos($host, '.') || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            throw new SiteCheckException('Некорректный адрес сайта');
        }
        return $host;
    }

    /** Домен в punycode (xn--…) — кириллицей для показа людям. */
    public static function hostToUtf8(string $host): string
    {
        if (false === stripos($host, 'xn--')) {
            return $host;
        }
        $unicode = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (false === $unicode || '' === $unicode) {
            return $host;
        }
        return $unicode;
    }

    /** Публичный ли IP: частные, зарезервированные, 100.64.0.0/10 (CGNAT) и 0.0.0.0/8 — нет. */
    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if (($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000) || 0 === ($long >> 24)) {
                return false;
            }
        }
        return true;
    }

    /** IP домена; исключение, если домена нет в DNS или хотя бы один его адрес внутренний. */
    public static function resolvePublicIp(string $host): string
    {
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            // @ — dns_get_record пишет предупреждение, если записи нет; отсутствие записи разбираем ниже
            foreach ((array) @dns_get_record($host, DNS_A) as $record) {
                if (!empty($record['ip'])) {
                    $ips[] = $record['ip'];
                }
            }
            foreach ((array) @dns_get_record($host, DNS_AAAA) as $record) {
                if (!empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
            if (!$ips) {
                $ips = (array) @gethostbynamel($host);
            }
        }
        $ips = array_filter($ips);
        if (!$ips) {
            throw new SiteCheckException('Домен не найден в DNS');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new SiteCheckException('Проверка внутренних адресов запрещена');
            }
        }
        return reset($ips);
    }

    /**
     * GET с ручным следованием редиректам. Соединение идёт на заранее проверенный IP (CURLOPT_RESOLVE),
     * чтобы DNS нельзя было подменить между проверкой адреса и запросом.
     *
     * @return array url (итоговый адрес), status, headers (имя в нижнем регистре => [значения]), chain, body
     */
    public static function fetch(string $url, bool $verifySsl, int $maxBytes, array $extraHeaders = []): array
    {
        $chain = [];
        for ($step = 0; $step <= SiteCheck::MAX_REDIRECTS; $step++) {
            $parts = parse_url($url);
            if (!is_array($parts) || empty($parts['host'])) {
                throw new RuntimeException('Некорректный адрес: ' . $url);
            }
            $scheme = 'http';
            if (isset($parts['scheme'])) {
                $scheme = strtolower($parts['scheme']);
            }
            $host = $parts['host'];
            if (isset($parts['port'])) {
                $port = (int) $parts['port'];
            } elseif ('https' === $scheme) {
                $port = 443;
            } else {
                $port = 80;
            }
            $ip = self::resolvePublicIp($host);
            $ipForCurl = $ip;
            if (false !== strpos($ip, ':')) {
                $ipForCurl = '[' . $ip . ']';
            }

            $headers = [];
            $size = 0;
            $body = '';
            $sslVerifyHost = 0;
            if ($verifySsl) {
                $sslVerifyHost = 2;
            }
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . $ipForCurl],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT        => SiteCheck::HTTP_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => SiteCheck::HTTP_CONNECT_TIMEOUT,
                CURLOPT_USERAGENT      => SiteCheck::USER_AGENT,
                CURLOPT_HTTPHEADER     => array_merge(['Accept: text/html,*/*'], $extraHeaders),
                CURLOPT_ENCODING       => '', // gzip и br curl распакует сам
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $sslVerifyHost,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => function ($handle, $line) use (&$headers) {
                    $trimmed = trim($line);
                    if (0 === strpos($trimmed, 'HTTP/')) {
                        $headers = []; // новый ответ, например после 100 Continue
                    } elseif ('' !== $trimmed && false !== strpos($trimmed, ':')) {
                        $pair = explode(':', $trimmed, 2);
                        $headers[strtolower(trim($pair[0]))][] = trim($pair[1]);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION  => function ($handle, $data) use (&$size, &$body, $maxBytes) {
                    $size += strlen($data);
                    if ($size > $maxBytes) {
                        return 0; // дальше лимита тело не читаем
                    }
                    $body .= $data;
                    return strlen($data);
                },
            ]);
            curl_exec($handle);
            $errorNumber = curl_errno($handle);
            $errorText = curl_error($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            // CURLE_WRITE_ERROR — это мы сами прервали чтение тела по лимиту
            if (0 !== $errorNumber && CURLE_WRITE_ERROR !== $errorNumber) {
                throw new RuntimeException($errorText);
            }

            $chain[] = ['url' => $url, 'status' => $status];
            $isRedirect = in_array($status, [301, 302, 303, 307, 308], true);
            if ($isRedirect && !empty($headers['location'][0])) {
                $url = self::absoluteUrl($headers['location'][0], $url);
                if (!preg_match('~^https?://~i', $url)) {
                    break;
                }
                continue;
            }
            return [
                'url'     => $url,
                'status'  => $status,
                'headers' => $headers,
                'chain'   => $chain,
                'body'    => $body,
            ];
        }
        throw new SiteCheckException('Слишком много перенаправлений');
    }

    /** GET без исключений и без проверки сертификата: ответ как у fetch или null. */
    public static function tryFetch(string $url, int $maxBytes, array $extraHeaders = []): ?array
    {
        try {
            return self::fetch($url, false, $maxBytes, $extraHeaders);
        } catch (Exception $exception) {
            return null;
        }
    }

    /** Страница сайта с кэшем на время проверки. PDF сразу превращается в текст. */
    public static function page(string $url, int $maxBytes = SiteCheck::BODY_PAGE): ?array
    {
        if (!array_key_exists($url, self::$pageCache)) {
            $response = self::tryFetch($url, $maxBytes);
            self::$pageCache[$url] = SiteCheckPdf::convertResponse($response, $url, $maxBytes);
        }
        return self::$pageCache[$url];
    }

    /** Адрес сайта со схемой: https, если сайт по нему отвечает, иначе http. */
    public static function baseUrl(string $host): string
    {
        $response = self::tryFetch('https://' . $host . '/', 256);
        if (null !== $response && $response['status'] > 0) {
            return 'https://' . $host;
        }
        return 'http://' . $host;
    }

    /** Первое значение заголовка ответа или null. */
    public static function header(array $headers, string $name): ?string
    {
        $name = strtolower($name);
        if (isset($headers[$name][0])) {
            return $headers[$name][0];
        }
        return null;
    }

    /** Хост адреса в нижнем регистре без www. */
    public static function hostWithoutWww(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /** Путь адреса для отчёта: «/contacts/» или «/». */
    public static function urlPath(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ('' === $path) {
            return '/';
        }
        return $path;
    }

    /** Абсолютный адрес ссылки относительно страницы: «../a» + «https://site.ru/b/c» → «https://site.ru/a». */
    public static function absoluteUrl(string $relative, string $base): string
    {
        if ('' === $base) {
            return $relative;
        }
        $baseParts = parse_url($base);
        if (!$baseParts) {
            return $relative;
        }
        $relativeParts = parse_url($relative);
        if (!$relativeParts) {
            return $relative;
        }
        if (!empty($relativeParts['scheme'])) {
            return $relative; // уже абсолютный
        }
        $scheme = 'http';
        if (isset($baseParts['scheme'])) {
            $scheme = $baseParts['scheme'];
        }
        if (0 === strpos($relative, '//')) {
            return $scheme . ':' . $relative; // «//host/path»
        }

        $absolute = $scheme . '://';
        if (isset($baseParts['user'])) {
            $absolute .= $baseParts['user'];
            if (isset($baseParts['pass'])) {
                $absolute .= ':' . $baseParts['pass'];
            }
            $absolute .= '@';
        }
        if (isset($baseParts['host'])) {
            $absolute .= $baseParts['host'];
        }
        if (isset($baseParts['port'])) {
            $absolute .= ':' . $baseParts['port'];
        }

        $basePath = '/';
        if (isset($baseParts['path'])) {
            $basePath = $baseParts['path'];
        }
        $path = '';
        if (isset($relativeParts['path'])) {
            $path = $relativeParts['path'];
        }
        if ('' === $path) {
            $path = $basePath;
        } elseif ('/' !== $path[0]) {
            $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        }

        // «./» и «../»
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('.' !== $segment) {
                $segments[] = $segment;
            }
        }
        $path = implode('/', $segments);
        if ('' === $path || '/' !== $path[0]) {
            $path = '/' . $path;
        }

        $absolute .= $path;
        if (isset($relativeParts['query'])) {
            $absolute .= '?' . $relativeParts['query'];
        }
        return $absolute;
    }
}
