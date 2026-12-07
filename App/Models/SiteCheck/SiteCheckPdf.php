<?php

namespace App\Models\SiteCheck;

use Throwable;

/**
 * Текст из PDF без внешних программ и библиотек — для политик и согласий, которые сайты публикуют в PDF.
 * Умеет: сжатые потоки (FlateDecode), объекты внутри потоков объектов (PDF 1.5+), шрифты с картой ToUnicode
 * (так сохраняют Word, LibreOffice, браузеры), простые шрифты с кодировкой WinAnsi/cp1251 и /Differences.
 * Порядок страниц — по дереву /Pages. Сканы без текстового слоя не распознаются.
 */
class SiteCheckPdf
{
    /** Объекты документа: номер => [словарь (строка), поток или null, поток уже декодирован]. */
    private static array $objects = [];

    /** Разобранные шрифты: номер объекта => [ширина кода, карта код => строка, однобайтовая карта, ширины глифов]. */
    private static array $fonts = [];

    /**
     * Ответ с PDF → тот же ответ, где body — текст PDF как простая HTML-страница, чтобы его читали те же
     * функции, что и обычные страницы. Если PDF обрезан лимитом загрузки — докачиваем целиком. Не PDF — как есть.
     */
    public static function convertResponse(?array $response, string $url, int $maxBytes): ?array
    {
        if (null === $response || !self::isPdf($response['body'])) {
            return $response;
        }
        if (strlen($response['body']) >= $maxBytes && $maxBytes < SiteCheck::BODY_PDF) {
            $full = SiteCheckHttp::tryFetch($url, SiteCheck::BODY_PDF);
            if (null !== $full && self::isPdf($full['body'])) {
                $response = $full;
            }
        }
        $text = self::text($response['body']);
        if ('' === $text) {
            $response['headers']['x-pdf'] = ['no-text'];
            $response['body'] = '<!doctype html><html><body data-pdf="0"></body></html>';
            return $response;
        }
        $paragraphs = '';
        foreach (preg_split('/\n{2,}/', $text) as $paragraph) {
            $paragraphs .= '<p>' . nl2br(htmlspecialchars(trim($paragraph), ENT_QUOTES, 'UTF-8')) . "</p>\n";
        }
        $response['headers']['x-pdf'] = ['text'];
        $response['body'] = "<!doctype html><html><head><meta charset=\"utf-8\"><title>PDF</title></head><body data-pdf=\"1\">\n" . $paragraphs . '</body></html>';
        return $response;
    }

    /** Похоже ли тело ответа на PDF. */
    private static function isPdf(string $body): bool
    {
        return 0 === strncmp(ltrim(substr($body, 0, 1024)), '%PDF', 4);
    }

    /** Текст PDF (абзацы через пустую строку) или '', если текста нет или формат не разобран. */
    private static function text(string $data): string
    {
        self::$objects = [];
        self::$fonts = [];
        try {
            self::loadObjects($data);
            $pagesText = [];
            foreach (array_slice(self::pages($data), 0, SiteCheck::PDF_MAX_PAGES) as $page) {
                $fonts = self::pageFonts($page['resources']);
                $pageText = '';
                foreach ($page['contents'] as $contentNumber) {
                    $stream = self::stream($contentNumber);
                    if (null !== $stream) {
                        $pageText .= self::contentText($stream, $fonts, $page['resources'], 0);
                    }
                }
                $pagesText[] = trim($pageText);
            }
        } catch (Throwable $exception) {
            return '';
        }
        $text = implode("\n\n", array_filter($pagesText, 'strlen'));
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", (string) $text);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $text));
    }

    // ------------------------------------------------------------ объекты

    private static function loadObjects(string $raw): void
    {
        if (preg_match_all('/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $raw, $matches, PREG_OFFSET_CAPTURE)) {
            $count = count($matches[0]);
            for ($i = 0; $i < $count; $i++) {
                $number = (int) $matches[1][$i][0];
                $start = $matches[0][$i][1] + strlen($matches[0][$i][0]);
                if ($i + 1 < $count) {
                    $end = $matches[0][$i + 1][1];
                } else {
                    $end = strlen($raw);
                }
                $body = substr($raw, $start, $end - $start);
                $dictionary = $body;
                $stream = null;
                if (preg_match('/\bstream\r?\n/', $body, $streamMatch, PREG_OFFSET_CAPTURE)) {
                    $streamStart = $streamMatch[0][1];
                    $dictionary = substr($body, 0, $streamStart);
                    $data = substr($body, $streamStart + strlen($streamMatch[0][0]));
                    $length = self::dictionaryInt($dictionary, 'Length');
                    if ($length && $length <= strlen($data)) {
                        $data = substr($data, 0, $length);
                    } else {
                        $endStream = strrpos($data, 'endstream');
                        if (false !== $endStream) {
                            $data = rtrim(substr($data, 0, $endStream), "\r\n");
                        }
                    }
                    $stream = $data;
                } else {
                    $endObject = strrpos($body, 'endobj');
                    if (false !== $endObject) {
                        $dictionary = substr($body, 0, $endObject);
                    }
                }
                self::$objects[$number] = [$dictionary, $stream, false];
            }
        }

        // Объекты внутри потоков объектов (/Type /ObjStm)
        foreach (array_keys(self::$objects) as $number) {
            $dictionary = self::$objects[$number][0];
            if (!preg_match('#/Type\s*/ObjStm\b#', $dictionary)) {
                continue;
            }
            $stream = self::stream($number);
            if (null === $stream) {
                continue;
            }
            $objectCount = self::dictionaryInt($dictionary, 'N');
            $first = self::dictionaryInt($dictionary, 'First');
            $head = preg_split('/\s+/', trim(substr($stream, 0, $first)));
            $list = [];
            for ($k = 0; $k + 1 < count($head) && $k / 2 < $objectCount; $k += 2) {
                $list[] = [(int) $head[$k], (int) $head[$k + 1]];
            }
            foreach ($list as $index => $entry) {
                $from = $first + $entry[1];
                if (isset($list[$index + 1])) {
                    $to = $first + $list[$index + 1][1];
                } else {
                    $to = strlen($stream);
                }
                if (!isset(self::$objects[$entry[0]])) {
                    self::$objects[$entry[0]] = [substr($stream, $from, $to - $from), null, true];
                }
            }
        }
    }

    private static function dictionaryInt(string $dictionary, string $key): int
    {
        if (preg_match('#/' . $key . '\s+(\d+)\s+(\d+)\s+R#', $dictionary, $match)) {
            if (isset(self::$objects[(int) $match[1]])) {
                return (int) trim(self::$objects[(int) $match[1]][0]);
            }
            return 0;
        }
        if (preg_match('#/' . $key . '\s+(\d+)#', $dictionary, $match)) {
            return (int) $match[1];
        }
        return 0;
    }

    /** Декодированный поток объекта или null. */
    private static function stream(int $number): ?string
    {
        if (!isset(self::$objects[$number]) || null === self::$objects[$number][1]) {
            return null;
        }
        if (true === self::$objects[$number][2]) {
            return self::$objects[$number][1];
        }
        $dictionary = self::$objects[$number][0];
        $data = self::$objects[$number][1];
        if (preg_match('#/Filter\s*(\[[^\]]*\]|/\w+)#', $dictionary, $filterMatch)) {
            preg_match_all('#/(\w+)#', $filterMatch[1], $filters);
            foreach ($filters[1] as $filter) {
                if ('FlateDecode' === $filter || 'Fl' === $filter) {
                    $decoded = @gzuncompress($data);
                    if (false === $decoded) {
                        $decoded = @gzinflate(substr($data, 2));
                    }
                    if (false === $decoded) {
                        $data = null;
                        break;
                    }
                    $data = $decoded;
                } elseif ('ASCIIHexDecode' === $filter || 'AHx' === $filter) {
                    $hex = preg_replace('/[^0-9a-f]/i', '', $data);
                    if (strlen($hex) % 2) {
                        $hex .= '0';
                    }
                    $data = (string) hex2bin($hex);
                } else {
                    $data = null; // картинки (DCT, JBIG2 …) и редкие фильтры — текст в них не ищем
                    break;
                }
            }
        }
        self::$objects[$number][1] = $data;
        self::$objects[$number][2] = true;
        return $data;
    }

    /** Значение ключа словаря: «N 0 R», имя, число или вложенный словарь/массив (как текст). */
    private static function get(?string $dictionary, string $key): ?string
    {
        if (null === $dictionary || !preg_match('#/' . $key . '(?![\w.+-])\s*#', $dictionary, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $i = $match[0][1] + strlen($match[0][0]);
        if ('<<' === substr($dictionary, $i, 2)) {
            return self::balanced($dictionary, $i, '<<', '>>');
        }
        if ($i < strlen($dictionary) && '[' === $dictionary[$i]) {
            return self::balanced($dictionary, $i, '[', ']');
        }
        if (preg_match('#\G(\d+\s+\d+\s+R|/[^\s/<>\[\]()]+|[-+]?[\d.]+|true|false)#', $dictionary, $value, 0, $i)) {
            return $value[1];
        }
        return null;
    }

    private static function balanced(string $text, int $start, string $open, string $close): string
    {
        $depth = 0;
        $length = strlen($text);
        $openLength = strlen($open);
        $closeLength = strlen($close);
        for ($j = $start; $j < $length; $j++) {
            if ('(' === $text[$j]) { // строки внутри словаря могут содержать скобки
                $j = self::skipString($text, $j);
                continue;
            }
            if (substr($text, $j, $openLength) === $open) {
                $depth++;
                $j += $openLength - 1;
            } elseif (substr($text, $j, $closeLength) === $close) {
                $depth--;
                $j += $closeLength - 1;
                if (0 === $depth) {
                    return substr($text, $start, $j - $start + 1);
                }
            }
        }
        return substr($text, $start);
    }

    private static function skipString(string $text, int $start): int
    {
        $depth = 0;
        $length = strlen($text);
        for ($j = $start; $j < $length; $j++) {
            $char = $text[$j];
            if ('\\' === $char) {
                $j++;
            } elseif ('(' === $char) {
                $depth++;
            } elseif (')' === $char) {
                $depth--;
                if (0 === $depth) {
                    return $j;
                }
            }
        }
        return $length;
    }

    /** Разыменовать «N 0 R» в содержимое объекта; прямое значение вернуть как есть. */
    private static function dereference(?string $value): ?string
    {
        if (null !== $value && preg_match('#^(\d+)\s+\d+\s+R$#', trim($value), $match)) {
            if (isset(self::$objects[(int) $match[1]])) {
                return self::$objects[(int) $match[1]][0];
            }
            return '';
        }
        return $value;
    }

    private static function referenceNumber(?string $value): int
    {
        if (null !== $value && preg_match('#^(\d+)\s+\d+\s+R$#', trim($value), $match)) {
            return (int) $match[1];
        }
        return 0;
    }

    // ------------------------------------------------------------ страницы и шрифты

    /** Страницы по порядку: [contents => номера потоков, resources => словарь ресурсов]. */
    private static function pages(string $raw): array
    {
        $root = 0;
        if (preg_match_all('#/Root\s+(\d+)\s+\d+\s+R#', $raw, $rootMatches)) {
            $root = (int) end($rootMatches[1]);
        }
        $pagesReference = null;
        if ($root && isset(self::$objects[$root])) {
            $pagesReference = self::get(self::$objects[$root][0], 'Pages');
        }
        $pages = [];
        $seen = [];
        if (null !== $pagesReference) {
            self::walk(self::referenceNumber($pagesReference), null, $pages, $seen, 0);
        }
        if (!$pages) { // дерево не разобрали — берём все объекты /Type /Page как есть
            foreach (self::$objects as $number => $object) {
                if (preg_match('#/Type\s*/Page(?![s\w])#', $object[0])) {
                    self::walk($number, null, $pages, $seen, 0);
                }
            }
        }
        return $pages;
    }

    private static function walk(int $number, ?string $resources, array &$pages, array &$seen, int $depth): void
    {
        if (!$number || isset($seen[$number]) || $depth > 30 || !isset(self::$objects[$number])) {
            return;
        }
        $seen[$number] = 1;
        $dictionary = self::$objects[$number][0];
        $own = self::get($dictionary, 'Resources');
        if (null !== $own) {
            $resources = self::dereference($own); // ресурсы наследуются от родителя
        }
        if (preg_match('#/Type\s*/Pages\b#', $dictionary)) {
            preg_match_all('#(\d+)\s+\d+\s+R#', (string) self::get($dictionary, 'Kids'), $kids);
            foreach ($kids[1] as $kid) {
                self::walk((int) $kid, $resources, $pages, $seen, $depth + 1);
            }
            return;
        }
        $contents = (string) self::get($dictionary, 'Contents');
        $contentsNumber = self::referenceNumber($contents);
        if ($contentsNumber && isset(self::$objects[$contentsNumber]) && null === self::$objects[$contentsNumber][1]) {
            $contents = (string) self::$objects[$contentsNumber][0]; // ссылка на массив потоков
        }
        preg_match_all('#(\d+)\s+\d+\s+R#', $contents, $contentMatches);
        $pages[] = [
            'contents'  => array_map('intval', $contentMatches[1]),
            'resources' => (string) $resources,
        ];
    }

    /** Шрифты из словаря ресурсов: имя (F1) => описание шрифта. */
    private static function pageFonts(string $resources): array
    {
        $fontDictionary = self::dereference(self::get($resources, 'Font'));
        $fonts = [];
        if (!$fontDictionary || !preg_match_all('#/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R#', $fontDictionary, $matches, PREG_SET_ORDER)) {
            return $fonts;
        }
        foreach ($matches as $match) {
            $fonts[$match[1]] = self::font((int) $match[2]);
        }
        return $fonts;
    }

    private static function font(int $number): array
    {
        if (isset(self::$fonts[$number])) {
            return self::$fonts[$number];
        }
        $dictionary = '';
        if (isset(self::$objects[$number])) {
            $dictionary = self::$objects[$number][0];
        }
        $width = 1;
        if (preg_match('#/Subtype\s*/Type0\b#', $dictionary)) {
            $width = 2;
        }
        $map = [];
        $toUnicode = self::referenceNumber(self::get($dictionary, 'ToUnicode'));
        if ($toUnicode) {
            $cmap = self::stream($toUnicode);
            if (null !== $cmap) {
                $parsed = self::cmap($cmap);
                $map = $parsed[0];
                if ($parsed[1]) {
                    $width = $parsed[1];
                }
            }
        }

        // Простой шрифт: кодировка и /Differences (для кодов, которых нет в ToUnicode)
        $single = [];
        if (1 === $width) {
            $encoding = self::dereference(self::get($dictionary, 'Encoding'));
            $baseEncoding = 'WinAnsiEncoding';
            if ($encoding && preg_match('#^/(\w+)#', trim($encoding), $encodingMatch)) {
                $baseEncoding = $encodingMatch[1];
            } elseif ($encoding && preg_match('#/BaseEncoding\s*/(\w+)#', $encoding, $encodingMatch)) {
                $baseEncoding = $encodingMatch[1];
            }
            // MacRoman есть не во всех сборках mbstring (иначе PHP 8 бросает ValueError) — тогда Windows-1252
            $macEncoding = 'Windows-1252';
            if (in_array('macintosh', mb_list_encodings(), true)) {
                $macEncoding = 'macintosh';
            }
            for ($code = 32; $code < 256; $code++) {
                if ('MacRomanEncoding' === $baseEncoding) {
                    $single[$code] = (string) mb_convert_encoding(chr($code), 'UTF-8', $macEncoding);
                } elseif ($code >= 192 || 168 === $code || 184 === $code) {
                    // у русских PDF без ToUnicode старшая половина почти всегда cp1251
                    $single[$code] = (string) mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1251');
                } else {
                    $single[$code] = (string) mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252');
                }
            }
            if ($encoding && preg_match('#/Differences\s*\[([^\]]*)\]#', $encoding, $differences)) {
                $code = 0;
                preg_match_all('#(\d+)|/([^\s/\[\]]+)#', $differences[1], $tokens, PREG_SET_ORDER);
                foreach ($tokens as $token) {
                    if ('' !== $token[1]) {
                        $code = (int) $token[1];
                        continue;
                    }
                    $char = self::glyph($token[2]);
                    if (null !== $char) {
                        $single[$code] = $char;
                    }
                    $code++;
                }
            }
        }
        self::$fonts[$number] = [$width, $map, $single, self::widths($dictionary, $width)];
        return self::$fonts[$number];
    }

    /** Ширины глифов в тысячных кегля: [код => ширина, ширина по умолчанию]. */
    private static function widths(string $dictionary, int $bytes): array
    {
        $widths = [];
        if (2 === $bytes) {
            $descendant = self::dereference(self::get($dictionary, 'DescendantFonts'));
            $cidFont = '';
            if ($descendant && preg_match('#(\d+)\s+\d+\s+R#', $descendant, $match)) {
                if (isset(self::$objects[(int) $match[1]])) {
                    $cidFont = self::$objects[(int) $match[1]][0];
                }
            } elseif ($descendant) {
                $cidFont = $descendant;
            }
            $defaultWidth = self::get($cidFont, 'DW');
            $array = self::dereference(self::get($cidFont, 'W'));
            if ($array && preg_match_all('#\[[^\[\]]*\]|[-+]?[\d.]+#', trim($array, "[] \r\n"), $tokenMatches)) {
                $tokens = $tokenMatches[0];
                $count = count($tokens);
                for ($i = 0; $i < $count;) {
                    if (!isset($tokens[$i + 1])) {
                        break;
                    }
                    $firstCode = (int) $tokens[$i];
                    if ('[' === $tokens[$i + 1][0]) {
                        // «c [w1 w2 …]» — ширины подряд идущих кодов
                        preg_match_all('#[-+]?[\d.]+#', $tokens[$i + 1], $valueMatches);
                        foreach ($valueMatches[0] as $offset => $value) {
                            $widths[$firstCode + $offset] = (float) $value;
                        }
                        $i += 2;
                    } elseif (isset($tokens[$i + 2])) {
                        // «c1 c2 w» — одна ширина для диапазона кодов
                        for ($code = $firstCode; $code <= (int) $tokens[$i + 1] && $code - $firstCode < 65536; $code++) {
                            $widths[$code] = (float) $tokens[$i + 2];
                        }
                        $i += 3;
                    } else {
                        break;
                    }
                }
            }
            $default = 1000.0;
            if (null !== $defaultWidth) {
                $default = (float) $defaultWidth;
            }
            return [$widths, $default];
        }
        $firstChar = (int) self::get($dictionary, 'FirstChar');
        $array = self::dereference(self::get($dictionary, 'Widths'));
        if ($array && preg_match_all('#[-+]?[\d.]+#', $array, $valueMatches)) {
            foreach ($valueMatches[0] as $offset => $value) {
                $widths[$firstChar + $offset] = (float) $value;
            }
        }
        $default = 500.0;
        if ($widths) {
            $default = array_sum($widths) / count($widths);
        }
        return [$widths, $default];
    }

    /** Имя глифа → символ: uniXXXX, afii10017–afii10097 (кириллица), несколько частых знаков. */
    private static function glyph(string $name): ?string
    {
        if (preg_match('/^uni([0-9A-F]{4})/i', $name, $match)) {
            return mb_chr(hexdec($match[1]), 'UTF-8');
        }
        if (preg_match('/^afii(\d{5})$/', $name, $match)) {
            $number = (int) $match[1];
            if (10023 === $number) {
                return 'Ё';
            }
            if (10071 === $number) {
                return 'ё';
            }
            if ($number >= 10017 && $number <= 10049) { // А–Я: afii10023 — Ё, остальные по алфавиту
                if ($number <= 10022) {
                    return mb_substr('АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', $number - 10017, 1);
                }
                return mb_substr('АБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', $number - 10018, 1);
            }
            if ($number >= 10065 && $number <= 10097) { // а–я: afii10071 — ё
                if ($number <= 10070) {
                    return mb_substr('абвгдежзийклмнопрстуфхцчшщъыьэюя', $number - 10065, 1);
                }
                return mb_substr('абвгдежзийклмнопрстуфхцчшщъыьэюя', $number - 10066, 1);
            }
            if (61352 === $number) {
                return '№';
            }
            return null;
        }
        $names = [
            'space' => ' ', 'quotedblleft' => '“', 'quotedblright' => '”', 'guillemotleft' => '«', 'guillemotright' => '»',
            'endash' => '–', 'emdash' => '—', 'bullet' => '•', 'numero' => '№', 'period' => '.', 'comma' => ',',
            'hyphen' => '-', 'quoteright' => '’', 'quotesingle' => "'", 'quotedbl' => '"',
        ];
        if (isset($names[$name])) {
            return $names[$name];
        }
        return null;
    }

    /** UTF-16BE в шестнадцатеричном виде → строка UTF-8. */
    private static function utf16Hex(string $hex): string
    {
        if ('' === $hex) {
            return '';
        }
        if (strlen($hex) % 4) {
            $hex = str_pad($hex, (int) (ceil(strlen($hex) / 4) * 4), '0', STR_PAD_LEFT);
        }
        return (string) mb_convert_encoding(hex2bin($hex), 'UTF-8', 'UTF-16BE');
    }

    /** Карта ToUnicode: [код (строка байт) => текст, ширина кода в байтах]. */
    private static function cmap(string $source): array
    {
        $map = [];
        $width = 0;
        if (preg_match('/begincodespacerange\s*<([0-9a-f]+)>/i', $source, $match)) {
            $width = (int) (strlen($match[1]) / 2);
        }
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $source, $blocks)) {
            foreach ($blocks[1] as $block) {
                preg_match_all('/<([0-9a-f]+)>\s*<([0-9a-f]*)>/i', $block, $pairs, PREG_SET_ORDER);
                foreach ($pairs as $pair) {
                    $code = $pair[1];
                    if (strlen($code) % 2) {
                        $code = '0' . $code;
                    }
                    $map[hex2bin($code)] = self::utf16Hex($pair[2]);
                    if (!$width) {
                        $width = (int) (strlen($pair[1]) / 2);
                    }
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $source, $blocks)) {
            foreach ($blocks[1] as $block) {
                preg_match_all('/<([0-9a-f]+)>\s*<([0-9a-f]+)>\s*(<[0-9a-f]*>|\[[^\]]*\])/i', $block, $ranges, PREG_SET_ORDER);
                foreach ($ranges as $range) {
                    $low = hexdec($range[1]);
                    $high = hexdec($range[2]);
                    $codeLength = strlen($range[1]);
                    if (!$width) {
                        $width = (int) ($codeLength / 2);
                    }
                    if ($high < $low || $high - $low > 65535) {
                        continue;
                    }
                    if ('[' === $range[3][0]) {
                        // Диапазон со списком значений: каждому коду — своя строка
                        preg_match_all('/<([0-9a-f]*)>/i', $range[3], $values);
                        foreach ($values[1] as $offset => $destination) {
                            $map[hex2bin(str_pad(dechex($low + $offset), $codeLength, '0', STR_PAD_LEFT))] = self::utf16Hex($destination);
                        }
                        continue;
                    }
                    // Диапазон с начальным значением: коды идут подряд
                    $destination = trim($range[3], '<>');
                    if (strlen($destination) < 4) {
                        $destination = str_pad($destination, 4, '0', STR_PAD_LEFT);
                    }
                    $base = hexdec(substr($destination, -4));
                    $prefix = substr($destination, 0, -4);
                    for ($code = $low; $code <= $high; $code++) {
                        $key = hex2bin(str_pad(dechex($code), $codeLength, '0', STR_PAD_LEFT));
                        $map[$key] = self::utf16Hex($prefix . str_pad(dechex($base + $code - $low), 4, '0', STR_PAD_LEFT));
                    }
                }
            }
        }
        return [$map, $width];
    }

    // ------------------------------------------------------------ содержимое страницы

    /** Ширина строки в тысячных кегля, число пробелов и число символов (для смещения позиции текста). */
    private static function advance(string $bytes, ?array $font): array
    {
        if (null === $font) {
            return [strlen($bytes) * 500.0, substr_count($bytes, ' '), strlen($bytes)];
        }
        $width = $font[0];
        $glyphWidths = $font[3][0];
        $defaultWidth = $font[3][1];
        $sum = 0.0;
        $spaces = 0;
        $count = 0;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i += $width) {
            if (2 === $width) {
                $second = 0;
                if ($i + 1 < $length) {
                    $second = ord($bytes[$i + 1]);
                }
                $code = (ord($bytes[$i]) << 8) + $second;
            } else {
                $code = ord($bytes[$i]);
            }
            if (isset($glyphWidths[$code])) {
                $sum += $glyphWidths[$code];
            } else {
                $sum += $defaultWidth;
            }
            if (1 === $width && 32 === $code) {
                $spaces++;
            }
            $count++;
        }
        return [$sum, $spaces, $count];
    }

    /** Байты строки PDF → текст по шрифту. */
    private static function decode(string $bytes, ?array $font): string
    {
        if (null === $font) {
            return (string) preg_replace('/[^\x20-\x7E]/', '', $bytes);
        }
        $width = $font[0];
        $map = $font[1];
        $single = $font[2];
        $out = '';
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i += $width) {
            $code = substr($bytes, $i, $width);
            if (isset($map[$code])) {
                $out .= $map[$code];
            } elseif (1 === $width && isset($single[ord($code)])) {
                $out .= $single[ord($code)];
            }
        }
        return $out;
    }

    /** Литерал строки PDF «(…)» с экранированием → байты. */
    private static function literal(string $text): string
    {
        $escapes = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];
        $out = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ('\\' !== $char) {
                $out .= $char;
                continue;
            }
            $i++;
            $next = '';
            if ($i < $length) {
                $next = $text[$i];
            }
            if (isset($escapes[$next])) {
                $out .= $escapes[$next];
            } elseif ($next >= '0' && $next <= '7' && '' !== $next) {
                $octal = $next;
                while (strlen($octal) < 3 && $i + 1 < $length && $text[$i + 1] >= '0' && $text[$i + 1] <= '7') {
                    $i++;
                    $octal .= $text[$i];
                }
                $out .= chr(octdec($octal) & 255);
            } elseif ("\r" === $next || "\n" === $next) {
                // перенос строки после «\» — продолжение строки
                if ("\r" === $next && $i + 1 < $length && "\n" === $text[$i + 1]) {
                    $i++;
                }
            } else {
                $out .= $next;
            }
        }
        return $out;
    }

    /**
     * Разбор потока содержимого страницы. Позиция текста считается по матрицам (Tm, Td, TD, T*) и ширинам глифов:
     * новая строка — если сменилась координата y, пробел — если между кусками текста заметный зазор.
     * Word, например, кладёт каждый кусок строки в отдельный блок со своими координатами.
     */
    private static function contentText(string $source, array $fonts, string $resources, int $depth): string
    {
        $length = strlen($source);
        $i = 0;
        $operands = []; // операнды текущего оператора: [тип, значение]
        $font = null;
        $out = '';
        $line = '';
        $fontSize = 12.0;
        $charSpacing = 0.0;
        $wordSpacing = 0.0;
        $leading = 0.0;
        $lineMatrix = [1.0, 0.0, 0.0]; // [масштаб, x начала строки, y]
        $x = 0.0;
        $y = 0.0;
        $lastX = null; // где закончился предыдущий кусок текста
        $lastY = null;

        // Вывод куска текста: перевод строки или пробел по координатам, затем сдвиг позиции на ширину текста
        $show = function (string $bytes) use (&$font, &$fontSize, &$charSpacing, &$wordSpacing, &$lineMatrix, &$x, &$y, &$lastX, &$lastY, &$line, &$out) {
            $scale = 1.0;
            if ($lineMatrix[0]) {
                $scale = abs($lineMatrix[0]);
            }
            $em = $fontSize * $scale;
            $text = self::decode($bytes, $font);
            if (null !== $lastY && abs($y - $lastY) > max(1.0, 0.4 * $em)) {
                $out .= rtrim($line) . "\n";
                $line = '';
            } elseif (null !== $lastX && '' !== $line && ' ' !== substr($line, -1) && '' !== $text && ' ' !== $text[0]) {
                $gap = $x - $lastX;
                if ($gap > 0.18 * $em || $gap < -0.5 * $em) {
                    $line .= ' ';
                }
            }
            $line .= $text;
            $advance = self::advance($bytes, $font);
            $x += ($advance[0] / 1000.0 * $fontSize + $charSpacing * $advance[2] + $wordSpacing * $advance[1]) * $scale;
            $lastX = $x;
            $lastY = $y;
        };

        while ($i < $length) {
            $char = $source[$i];
            if (ctype_space($char)) {
                $i++;
                continue;
            }
            if ('%' === $char) { // комментарий до конца строки
                $end = strpos($source, "\n", $i);
                if (false === $end) {
                    $i = $length;
                } else {
                    $i = $end + 1;
                }
                continue;
            }
            if ('(' === $char) {
                $end = self::skipString($source, $i);
                $operands[] = ['s', self::literal(substr($source, $i + 1, $end - $i - 1))];
                $i = $end + 1;
                continue;
            }
            $nextChar = '';
            if ($i + 1 < $length) {
                $nextChar = $source[$i + 1];
            }
            if ('<' === $char && '<' !== $nextChar) { // строка в шестнадцатеричном виде
                $end = strpos($source, '>', $i);
                if (false === $end) {
                    $end = $length;
                }
                $hex = preg_replace('/[^0-9a-f]/i', '', substr($source, $i + 1, $end - $i - 1));
                if (strlen($hex) % 2) {
                    $hex .= '0';
                }
                $operands[] = ['s', (string) hex2bin($hex)];
                $i = $end + 1;
                continue;
            }
            if ('<' === $char) { // словарь (у BDC и т. п.)
                $dictionary = self::balanced($source, $i, '<<', '>>');
                $operands[] = ['d', $dictionary];
                $i += max(2, strlen($dictionary));
                continue;
            }
            if ('[' === $char) {
                $operands[] = ['[', null];
                $i++;
                continue;
            }
            if (']' === $char) {
                $array = [];
                while ($operands) {
                    $operand = array_pop($operands);
                    if ('[' === $operand[0]) {
                        break;
                    }
                    array_unshift($array, $operand);
                }
                $operands[] = ['a', $array];
                $i++;
                continue;
            }
            if ('/' === $char) {
                preg_match('#\G/[^\s/<>\[\]()%{}]*#', $source, $nameMatch, 0, $i);
                $operands[] = ['n', substr($nameMatch[0], 1)];
                $i += strlen($nameMatch[0]);
                continue;
            }
            if (preg_match('#\G[-+]?(?:\d+\.?\d*|\.\d+)#', $source, $numberMatch, 0, $i)) {
                $operands[] = ['f', (float) $numberMatch[0]];
                $i += strlen($numberMatch[0]);
                continue;
            }
            if (preg_match('#\G[^\s/<>\[\]()%{}]+#', $source, $operatorMatch, 0, $i)) {
                $operator = $operatorMatch[0];
                $i += strlen($operator);
            } else {
                $operator = $char;
                $i++;
            }

            // Число среди операндов: 1 — последний операнд, 2 — предпоследний и т. д.
            $count = count($operands);
            $number = function (int $back) use ($operands, $count): float {
                if (isset($operands[$count - $back]) && 'f' === $operands[$count - $back][0]) {
                    return (float) $operands[$count - $back][1];
                }
                return 0.0;
            };
            switch ($operator) {
                case 'BI': // встроенная картинка: пропускаем до EI
                    if (preg_match('/\sEI(?=[\s\/]|$)/', $source, $endMatch, PREG_OFFSET_CAPTURE, $i)) {
                        $i = $endMatch[0][1] + 3;
                    } else {
                        $i = $length;
                    }
                    break;
                case 'BT':
                    $lineMatrix = [1.0, 0.0, 0.0];
                    $x = 0.0;
                    $y = 0.0;
                    break;
                case 'Tf':
                    $font = null;
                    $hasFontName = isset($operands[$count - 2]) && 'n' === $operands[$count - 2][0];
                    if ($hasFontName && isset($fonts[$operands[$count - 2][1]])) {
                        $font = $fonts[$operands[$count - 2][1]];
                    }
                    if ($number(1)) {
                        $fontSize = $number(1);
                    }
                    break;
                case 'Tc':
                    $charSpacing = $number(1);
                    break;
                case 'Tw':
                    $wordSpacing = $number(1);
                    break;
                case 'TL':
                    $leading = $number(1);
                    break;
                case 'Tm':
                    $scale = 1.0;
                    if ($number(6)) {
                        $scale = $number(6);
                    }
                    $lineMatrix = [$scale, $number(2), $number(1)];
                    $x = $lineMatrix[1];
                    $y = $lineMatrix[2];
                    break;
                case 'Td':
                case 'TD':
                    if ('TD' === $operator) {
                        $leading = -$number(1);
                    }
                    $lineMatrix[1] += $number(2) * $lineMatrix[0];
                    $lineMatrix[2] += $number(1) * $lineMatrix[0];
                    $x = $lineMatrix[1];
                    $y = $lineMatrix[2];
                    break;
                case 'T*':
                    $lineMatrix[2] -= $leading * $lineMatrix[0];
                    $x = $lineMatrix[1];
                    $y = $lineMatrix[2];
                    break;
                case 'Tj':
                    if ($count && 's' === $operands[$count - 1][0]) {
                        $show($operands[$count - 1][1]);
                    }
                    break;
                case "'":
                case '"':
                    $lineMatrix[2] -= $leading * $lineMatrix[0];
                    $x = $lineMatrix[1];
                    $y = $lineMatrix[2];
                    if ($count && 's' === $operands[$count - 1][0]) {
                        $show($operands[$count - 1][1]);
                    }
                    break;
                case 'TJ':
                    if ($count && 'a' === $operands[$count - 1][0]) {
                        foreach ($operands[$count - 1][1] as $element) {
                            if ('s' === $element[0]) {
                                $show($element[1]);
                            } elseif ('f' === $element[0]) {
                                $scale = 1.0;
                                if ($lineMatrix[0]) {
                                    $scale = abs($lineMatrix[0]);
                                }
                                $x -= $element[1] / 1000.0 * $fontSize * $scale; // отступ внутри строки
                            }
                        }
                    }
                    break;
                case 'Do': // вложенная форма с текстом (колонтитулы, PDF из браузеров)
                    $name = '';
                    if (isset($operands[$count - 1]) && 'n' === $operands[$count - 1][0]) {
                        $name = $operands[$count - 1][1];
                    }
                    $xObjects = self::dereference(self::get($resources, 'XObject'));
                    $reference = 0;
                    if ($xObjects && '' !== $name) {
                        $reference = self::referenceNumber(self::get($xObjects, preg_quote($name, '#')));
                    }
                    if ($reference && $depth < 3 && isset(self::$objects[$reference]) && preg_match('#/Subtype\s*/Form\b#', self::$objects[$reference][0])) {
                        $formStream = self::stream($reference);
                        $formResources = self::get(self::$objects[$reference][0], 'Resources');
                        if (null !== $formResources) {
                            $formResources = (string) self::dereference($formResources);
                        } else {
                            $formResources = $resources;
                        }
                        if (null !== $formStream) {
                            $out .= rtrim($line) . "\n" . self::contentText($formStream, self::pageFonts($formResources), $formResources, $depth + 1) . "\n";
                            $line = '';
                            $lastX = null;
                            $lastY = null;
                        }
                    }
                    break;
            }
            $operands = [];
        }
        return $out . $line;
    }
}
