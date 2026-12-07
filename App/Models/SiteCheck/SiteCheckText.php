<?php

namespace App\Models\SiteCheck;

use DOMDocument;

/**
 * Работа с текстом страниц: разбор HTML, текст без тегов, короткие цитаты, даты,
 * определение вида документа (политика или согласие).
 */
class SiteCheckText
{
    /** Сокращения, после которых точка не заканчивает предложение. */
    private const ABBREVIATIONS = [
        'д', 'к', 'корп', 'стр', 'ул', 'г', 'т', 'ст', 'ч', 'п', 'пп', 'пом', 'эт', 'оф', 'кв', 'ком', 'пр', 'просп',
        'пер', 'наб', 'ш', 'обл', 'р', 'р-н', 'мкр', 'лит', 'вл', 'тел', 'им', 'т.е', 'т.д', 'т.п', 'др', 'руб',
        'коп', 'см', 'рис', 'гл', 'абз', 'пл', 'б-р', 'туп', 'тер', 'с', 'дер', 'пос',
    ];

    /** HTML в DOM без предупреждений о битой разметке. */
    public static function loadDom(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        return $dom;
    }

    /**
     * Убрать теги, не теряя текст. strip_tags() на битой разметке (лишняя кавычка: class="a"") считает остаток
     * страницы значением атрибута и выбрасывает его целиком. Здесь тег — просто «<буква…>» до ближайшей «>».
     */
    public static function stripTags(string $html): string
    {
        $html = preg_replace('#<!--.*?-->#s', ' ', $html);
        $html = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html);
        return (string) preg_replace('#</?[a-z!][^>]*>#i', ' ', $html);
    }

    /** Текст страницы без тегов, скриптов и стилей, пробелы схлопнуты. */
    public static function plain(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html);
        // Блочные теги — граница слов: иначе «cookies</div><div>Правовые» склеится в «cookiesПравовые»
        $html = preg_replace('#<(?:br|hr|/?(?:p|div|li|ul|ol|h[1-6]|td|th|tr|table|section|article|header|footer|blockquote|figure|figcaption|dt|dd|dl|nav|aside|main|button|option|label))\b[^>]*>#i', ' ', $html);
        $text = html_entity_decode(self::stripTags($html), ENT_QUOTES, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Текст HTML-фрагмента (например, текст согласия из настроек формы Битрикс24). */
    public static function fragmentText(string $html): string
    {
        $html = str_replace('&amp;nbsp;', ' ', $html);
        $html = preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', '', $html);
        $text = html_entity_decode(trim(strip_tags($html)), ENT_QUOTES, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Короткая цитата: обрезка по границе слова с «…», чтобы в отчёте не было «согласи». */
    public static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');
        $length = $max;
        if ($space) {
            $length = $space;
        }
        return rtrim(mb_substr($cut, 0, $length), ' ,;:—-«') . '…';
    }

    /** Текст для сравнения: только буквы и цифры в нижнем регистре. */
    public static function normalize(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]/u', '', $text));
    }

    /** Первое предложение строки: режем на «. Заглавная», если перед точкой не сокращение и не инициал. */
    public static function firstSentence(string $text): string
    {
        if (preg_match_all('/([\p{L}.-]*)\.\s+(?=[\p{Lu}«"])/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $word = $match[1][0];
                $isAbbreviation = in_array(mb_strtolower($word), self::ABBREVIATIONS, true);
                $isInitial = 1 === mb_strlen($word) || preg_match('/^\p{Lu}$/u', $word);
                if ($isAbbreviation || $isInitial) {
                    continue;
                }
                return rtrim(substr($text, 0, $match[0][1] + strlen($word)), ' .');
            }
        }
        return $text;
    }

    /** Дата «02.11.2026» или «2026-11-02» → «2026-11-02»; '' — даты нет. */
    public static function parseDate(string $text): string
    {
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', $text, $match)) {
            return $match[1] . '-' . $match[2] . '-' . $match[3];
        }
        if (preg_match('/(\d{2})\.(\d{2})\.(\d{4})/', $text, $match)) {
            return $match[3] . '-' . $match[2] . '-' . $match[1];
        }
        return '';
    }

    /**
     * Что за документ на самом деле: policy — политика, consent — текст согласия, other — ни то ни другое.
     * Не судим по названию ссылки: под «Политикой» на многих сайтах лежит шаблон согласия.
     */
    public static function documentKind(string $text): string
    {
        $low = mb_strtolower($text);
        $policySigns = preg_match_all('/настоящ[а-я]+ политик|политик[а-я]*[^.]{0,80}(разработан|определяет|устанавливает|действует в отношении|применяется)|правов[а-я]+ основани[а-я]* обработки|цел[иь] обработки персональных данных|права субъект[а-я]* персональных данных|категори[а-я]* (субъектов|персональных данных)/u', $low);
        $consentSigns = preg_match_all('/(подтверждаете|подтверждаю|даю|даёте|даете|выражаю|выражаете)\s+(сво[её]\s+|ваше\s+)?согласие|настоящим\s+(я\s+|вы\s+)?(даю|выражаю|подтверждаю|принимаю)|согласие на обработку персональных данных[^.]{0,40}(даётся|дается|действует)/u', $low);
        if ($policySigns >= 2 || ($policySigns && $policySigns >= $consentSigns)) {
            return 'policy';
        }
        if ($consentSigns) {
            return 'consent';
        }
        return 'other';
    }

    /** Признак чужого шаблона в документе: фраза о деятельности, которая вряд ли относится к сайту; '' — не найдено. */
    public static function foreignTemplate(string $text): string
    {
        if (preg_match('/[^.]{0,60}(продаж[а-я]* программного обеспечения|лицензи[а-я]* на программ|реселлер)[^.]{0,40}/iu', $text, $match)) {
            return trim($match[0]);
        }
        return '';
    }
}
