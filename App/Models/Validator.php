<?php

declare(strict_types=1);

namespace App\Models;

class Validator extends Base
{
    public static function extractValidDomain(string $rawInput, bool $allowSubdomains = true, bool $stripWww = true): ?array
    {
        // 1. Очистка от пробелов и управляющих символов (защита от инъекций в заголовки и XSS)
        $input = trim($rawInput);
        if ($input === '' || preg_match('/[\x00-\x1F\x7F]/', $input)) {
            return null;
        }

        // 2. Если пользователь ввёл "site.ru/page" без протокола — подставляем https:// для корректного парсинга
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $input)) {
            // Отсекаем опасные схемы без слэшей (например, javascript:alert(1) или data:text/html)
            if (preg_match('~^(javascript|data|vbscript|file):~i', $input)) {
                return null;
            }
            $input = 'https://' . ltrim($input, '/');
        }

        // 3. Разбираем URL
        $parts = parse_url($input);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        // 4. Белый список схем
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        // 5. Конвертация кириллицы/Unicode в Punycode (требует ext-intl)
        $host = mb_strtolower($parts['host'], 'UTF-8');
        // Убираем завершающую точку (FQDN), если есть
        $host = rtrim($host, '.');

        $asciiHost = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($asciiHost === false) {
            return null;
        }

        // 6. Собираем URL обратно с ASCII-хостом и проверяем стандартным фильтром
        $normalizedUrl = $scheme . '://' . $asciiHost . ($parts['path'] ?? '');
        if (filter_var($normalizedUrl, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        // 7. Строгая проверка самого домена (отсекает IP-адреса, localhost и некорректные символы)
        if (filter_var($asciiHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        // Проверяем, что есть хотя бы одна точка (отсекаем "localhost" или "intranet")
        if (!str_contains($asciiHost, '.')) {
            return null;
        }

        if (filter_var($asciiHost, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        // Опционально убираем www.
        if ($stripWww && str_starts_with($asciiHost, 'www.')) {
            $asciiHost = substr($asciiHost, 4);
        }

        $rootUtf8 = idn_to_utf8($asciiHost, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($rootUtf8 === false) {
            $rootUtf8 = $asciiHost;
        }

        return ['ascii'=>$asciiHost,'utf8'=>$rootUtf8];
    }
}