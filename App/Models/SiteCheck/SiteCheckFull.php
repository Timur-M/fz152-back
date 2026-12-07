<?php

namespace App\Models\SiteCheck;

use DOMDocument;
use DOMXPath;

/**
 * Полная проверка 152-ФЗ. К пяти пунктам экспресс-проверки по главной добавляются:
 * внутренние страницы с формами и карта сайта, содержание политики и её сверка с сайтом,
 * документ согласия, формы на всех страницах, формы Битрикс24, сторонние скрипты,
 * трансграничная передача, публикация данных людей, админка, реестр Роскомнадзора.
 */
class SiteCheckFull
{
    /** Ссылки на страницы, где обычно есть формы: контакты, заказ, регистрация, реквизиты. */
    private const PAGE_KEYWORDS = '/контакт|contact|kontakt|обратн|callback|feedback|заказ|order|zakaz|корзин|cart|basket|регистрац|register|signup|запис|zapis|заявк|zayavk|оформ|ваканс|vacanc|career|резюме|расч[её]т|калькул|calc|реквизит|rekviz|о компании|company|about/u';

    /** Поля форм: какие персональные данные они собирают. */
    private const FIELD_PATTERNS = [
        'имя'                     => '/name=["\'][^"\']*(name|fio|имя)|autocomplete=["\'](given-|family-)?name/i',
        'номер телефона'          => '/type=["\']tel["\']|name=["\'][^"\']*(phone|tel)/i',
        'адрес электронной почты' => '/type=["\']email["\']|name=["\'][^"\']*mail/i',
        'адрес доставки'          => '/name=["\'][^"\']*(address|adres|city|street)/i',
        'текст сообщения'         => '/<textarea/i',
    ];

    /** Сервисы, упоминание которых ищется в политике и согласии: название => шаблон. */
    private const SERVICE_MENTIONS = [
        'Яндекс Метрика'      => '/метрик/u',
        'Top.Mail.Ru'         => '/top\.?mail|топ@?мейл|mail\.ru|ооо «?вк»?|vk company/u',
        'Пиксель VK'          => '/\bvk\b|\bвк\b|вконтакте/u',
        'Roistat'             => '/roistat|ройстат|бизнес-аналитика/u',
        'Calltouch'           => '/calltouch|коллтач/u',
        'CoMagic / UIS'       => '/comagic|uiscom|\buis\b|юаис/u',
        'Callibri'            => '/callibri|каллибри/u',
        'Яндекс SmartCaptcha' => '/smartcaptcha|smart captcha|яндекс\.?облак|yandex cloud|капч/u',
        'Telegram'            => '/telegram|телеграм/u',
    ];

    /** Обязательные разделы политики (ст. 18.1): название => признак в тексте. */
    private const POLICY_SECTIONS = [
        'Указан оператор и его ИНН/ОГРН'            => '/инн|огрн/u',
        'Указаны цели обработки'                    => '/цел[ьи]/u',
        'Перечислены обрабатываемые данные'         => '/(e-?mail|почт|телефон|имя)/u',
        'Указаны сроки хранения'                    => '/срок/u',
        'Описаны права субъекта'                    => '/прав[ао]? (субъект|пользовател)|вправе|(субъект|пользовател)[а-я]*(?: персональных данных)? (?:имеют|имеет) прав/u',
        'Описан порядок отзыва согласия'            => '/отзыв|отозвать/u',
        'Упомянуты cookie'                          => '/cookie|куки/u',
        'Указано, передаются ли данные за рубеж'    => '/трансгранич/u',
        'Указано место хранения (локализация в РФ)' => '/территори[ия] российской|на территории рф|в российской федерации/u',
    ];

    /** Признаки пересылки заявок в Telegram. */
    private const TELEGRAM_SIGNS = '/wpcf7tg|cf7-?telegram|cf7tg|contact-form-7-telegram|tg_sending|api\.telegram\.org\/bot/i';

    /** Страны, которые ищутся в разделе о трансграничной передаче. */
    private const COUNTRIES = [
        'Казахстан'  => '/казахстан/u',
        'Беларусь'   => '/беларус|белорус/u',
        'Армения'    => '/армени/u',
        'Узбекистан' => '/узбекистан/u',
        'Киргизия'   => '/киргиз|кыргыз/u',
        'Корея'      => '/коре[яи]/u',
        'Китай'      => '/китай|китае|кнр\b/u',
        'ОАЭ'        => '/оаэ|эмират/u',
        'Турция'     => '/турци/u',
        'США'        => '/сша\b|соединённых штат|соединенных штат/u',
        'Германия'   => '/германи/u',
        'Нидерланды' => '/нидерланд/u',
        'Япония'     => '/япони/u',
        'Грузия'     => '/грузи[яи]/u',
        'Израиль'    => '/израил/u',
    ];

    /**
     * Полная проверка.
     *
     * @param string $url      Адрес или домен сайта.
     * @param array  $operator Известные реквизиты оператора: name, inn, ogrn. Пустые дополняются найденными на сайте.
     * @return array Отчёт в формате экспресс-проверки плюс operator, pagesChecked, formsChecked, detected
     *               и _ai_src — исходные тексты для проверки в GigaChat.
     */
    public static function run(string $url, array $operator): array
    {
        $started = microtime(true);
        $host = SiteCheckHttp::normalizeHost($url);
        $baseUrl = SiteCheckHttp::baseUrl($host);
        $home = self::fetchHome($baseUrl);
        $html = '';
        $prefetched = null;
        if (null !== $home) {
            $html = $home['body'];
            $prefetched = ['url' => $home['url'], 'body' => $html];
        }

        // Пять базовых пунктов — по той же копии главной
        $report = SiteCheckExpress::run($host, $prefetched);

        $domSource = $html;
        if ('' === $domSource) {
            $domSource = '<html></html>';
        }
        $dom = SiteCheckText::loadDom($domSource);
        $states = SiteCheckExpress::trackerStates($dom, $html);
        $foreign = array_keys(SiteCheckExpress::foreignFound($html));

        // Страницы: ссылки с главной на контакты, заказ и т. п. плюс карта сайта
        $pages = array_values(array_unique(array_merge(self::findPages($dom, $baseUrl), self::sitemapPages($baseUrl))));
        $pages = array_slice($pages, 0, SiteCheck::MAX_INNER_PAGES);

        $fields = self::detectFields($html);
        $pagesHtml = ['/' => $html];
        foreach ($pages as $pageUrl) {
            $response = SiteCheckHttp::page($pageUrl);
            if (null !== $response && 200 === $response['status']) {
                $fields = array_values(array_unique(array_merge($fields, self::detectFields($response['body']))));
                $pagesHtml[SiteCheckHttp::urlPath($pageUrl)] = $response['body'];
            }
        }
        $telegram = self::checkTelegram($pagesHtml);

        // Политика: текст и реквизиты оператора
        $policyUrl = '';
        $policyLink = SiteCheckExpress::findPolicyLink($dom, $baseUrl);
        if (null !== $policyLink) {
            $policyUrl = $policyLink['url'];
        }
        $policyText = '';
        if ('' !== $policyUrl) {
            $response = SiteCheckHttp::page($policyUrl);
            if (null !== $response && 200 === $response['status']) {
                $policyText = SiteCheckText::plain($response['body']);
            }
        }

        // Реквизиты: сначала из политики, если там нет ИНН — со страниц сайта
        $operatorFound = [];
        $operatorSource = '';
        if ('' !== $policyText) {
            $operatorFound = self::operatorFromText($policyText);
            if ($operatorFound) {
                $operatorSource = 'policy';
            }
        }
        if (empty($operatorFound['inn'])) {
            $siteOperator = self::operatorFromPages($pagesHtml);
            if (!empty($siteOperator['inn'])) {
                $operatorSource = 'site:' . $siteOperator['_path'];
                $operatorFound = array_merge($siteOperator, array_filter($operatorFound));
            }
            unset($operatorFound['_path']);
        }
        // Где найден ИНН, если его не передали в проверку: '' — передан, policy — в политике, site:/путь — на странице
        $innSource = '';
        foreach (['name', 'inn', 'ogrn'] as $key) {
            $given = '';
            if (isset($operator[$key])) {
                $given = trim((string) $operator[$key]);
            }
            if ('' === $given && !empty($operatorFound[$key])) {
                $operator[$key] = $operatorFound[$key];
                if ('inn' === $key) {
                    $innSource = $operatorSource;
                }
            }
        }

        $immediate = array_keys(array_filter($states, function ($state) {
            return 'immediate' === $state;
        }));
        $services = array_keys($states);
        if (preg_match('/smartcaptcha|captcha-api\.yandex/i', $html)) {
            $services[] = 'Яндекс SmartCaptcha';
        }
        if (null !== $telegram) {
            $services[] = 'Telegram';
        }

        // Формы на всех страницах и документ согласия по ссылке из формы
        $scan = self::formsScan($pagesHtml, $baseUrl);
        $consentText = '';
        if ('' !== $scan['consent_url']) {
            $response = SiteCheckHttp::page($scan['consent_url']);
            if (null !== $response && 200 === $response['status']) {
                $consentText = SiteCheckText::plain($response['body']);
            }
        }

        // Формы Битрикс24, документы согласия по всему сайту, сторонние скрипты, формулировки политики
        $extra = SiteCheckExtra::run($pagesHtml, $baseUrl, $policyUrl, $policyText);
        $fields = array_values(array_unique(array_merge($fields, $extra['fields'])));
        $scan['forms'] += count($extra['b24']);
        $b24Consent = SiteCheckExtra::consentFromB24($extra['b24']);
        if (null !== $b24Consent) {
            // «На главной нет форм» — а форма есть, просто встроена скриптом Битрикс24
            foreach ($report['checks'] as $index => $check) {
                $onlyNote = 1 === count($check['items']) && null === $check['items'][0]['ok'];
                if ('consent' === $check['id'] && 'ok' === $check['status'] && $onlyNote) {
                    $report['checks'][$index] = $b24Consent;
                }
            }
        }

        $publish = self::checkPublish($dom, $baseUrl, $policyText);
        $policyIndex = count($report['checks']);
        $report['checks'][] = self::checkPolicyContent($policyUrl, $policyText, [
            'immediate' => $immediate,
            'services'  => $services,
            'publish'   => null !== $publish,
        ]);
        $report['checks'][] = self::checkInnerPages($pages);
        $crossborder = self::checkCrossborder($policyText, $foreign, null !== $telegram);
        $more = [
            self::checkConsentDoc($scan['consent_url'], $consentText, $services),
            $telegram,
            $crossborder,
            self::checkThirdParty($scan),
            self::checkConsentVersion($scan, $consentText),
            self::checkAds($scan),
            self::checkRights($policyText),
            self::checkOrg($policyText),
        ];
        foreach (array_filter(array_merge($more, $extra['checks'])) as $check) {
            $report['checks'][] = $check;
        }
        $webvisor = self::checkWebvisor($html, $states);
        if (null !== $webvisor) {
            $report['checks'][] = $webvisor;
        }
        if (null !== $publish) {
            $report['checks'][] = $publish;
        }
        // Флаги cookie и служебные файлы — техническая безопасность (метод 3); здесь только админки, где вводят данные
        $report['checks'][] = SiteCheckSecurity::checkAdmin($baseUrl, true);
        $report['checks'][] = self::checkRkn($operator, $innSource);
        $report = SiteCheck::scoreReport($report);

        $report['durationMs'] = (int) ((microtime(true) - $started) * 1000);
        $report['operator'] = array_intersect_key($operator, array_flip(['name', 'inn', 'ogrn']));
        $report['pagesChecked'] = count($pagesHtml);
        $report['formsChecked'] = $scan['forms'];

        $countries = [];
        if (null !== $crossborder && isset($crossborder['flags']['countries'])) {
            $countries = $crossborder['flags']['countries'];
        }
        // Сколько обязательных разделов нет в политике; -1 — текст политики не получен
        $policyMissing = -1;
        if ('' !== $policyText) {
            $policyMissing = 9;
            if (isset($report['checks'][$policyIndex]['flags']['missing'])) {
                $policyMissing = (int) $report['checks'][$policyIndex]['flags']['missing'];
            }
        }
        $report['detected'] = [
            'fields'         => $fields,
            'trackers'       => array_keys($states),
            'foreign'        => $foreign,
            'services'       => array_values(array_unique(array_diff($services, array_keys($states)))),
            'telegram'       => null !== $telegram,
            'pages'          => $pages,
            'operator'       => $operatorFound,
            'countries'      => $countries,
            'publish'        => null !== $publish,
            'ads'            => !empty($scan['ads']),
            'policy_missing' => $policyMissing,
        ];

        // Исходные тексты сайта для проверки в GigaChat (метод 4)
        $homeText = '';
        if ('' !== $html) {
            $homeText = SiteCheckText::plain($html);
        }
        $report['_ai_src'] = [
            'policy_url'  => $policyUrl,
            'policy'      => $policyText,
            'consent_url' => $scan['consent_url'],
            'consent'     => $consentText,
            'home'        => $homeText,
            'forms'       => self::formsMarkup($pagesHtml),
        ];
        return $report;
    }

    // ------------------------------------------------------------ страницы сайта

    /**
     * Главная страница. Конструкторы (Tilda и др.) иногда отдают разные версии страницы:
     * в одной блоки со счётчиками есть, в другой нет. Если счётчиков не нашли, страница
     * запрашивается ещё раз и берётся версия, где их больше, — иначе отчёт пропустит нарушение.
     */
    private static function fetchHome(string $baseUrl): ?array
    {
        $countTrackers = function (array $response): int {
            $count = 0;
            foreach (array_keys(SiteCheckExpress::TRACKERS) as $needle) {
                if (false !== stripos($response['body'], $needle)) {
                    $count++;
                }
            }
            return $count;
        };
        $first = SiteCheckHttp::tryFetch($baseUrl . '/', SiteCheck::BODY_HOME);
        if (null === $first || 200 !== $first['status'] || $countTrackers($first) > 0) {
            return $first;
        }
        $second = SiteCheckHttp::tryFetch($baseUrl . '/', SiteCheck::BODY_HOME);
        if (null === $second || 200 !== $second['status']) {
            return $first;
        }
        $firstCount = $countTrackers($first);
        $secondCount = $countTrackers($second);
        if ($secondCount > $firstCount) {
            return $second;
        }
        if ($secondCount === $firstCount && strlen($second['body']) > strlen($first['body'])) {
            return $second;
        }
        return $first;
    }

    /** Внутренние страницы по ссылкам с главной, где обычно есть формы: контакты, заказ, регистрация. */
    private static function findPages(DOMDocument $dom, string $baseUrl): array
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $found = [];
        foreach ($dom->getElementsByTagName('a') as $link) {
            $href = SiteCheckHttp::absoluteUrl($link->getAttribute('href'), $baseUrl . '/');
            $signature = mb_strtolower($link->textContent . ' ' . $href);
            if (parse_url($href, PHP_URL_HOST) !== $host || preg_match('/\.(pdf|jpg|png|zip|docx?)$/i', $href)) {
                continue;
            }
            if (preg_match(self::PAGE_KEYWORDS, $signature)) {
                $found[(string) strtok($href, '#')] = true;
            }
            if (count($found) >= SiteCheck::MAX_LINKED_PAGES) {
                break;
            }
        }
        return array_keys($found);
    }

    /** Внутренние страницы из карты сайта; у индекса карт берётся карта страниц, иначе первая. */
    private static function sitemapPages(string $baseUrl): array
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $urls = [];
        foreach (['/wp-sitemap.xml', '/sitemap.xml', '/sitemap_index.xml'] as $path) {
            $response = SiteCheckHttp::tryFetch($baseUrl . $path, SiteCheck::BODY_PAGE);
            if (null === $response || 200 !== $response['status'] || false === stripos($response['body'], '<loc>')) {
                continue;
            }
            preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $response['body'], $matches);
            $locations = $matches[1];
            if (false !== stripos($response['body'], '<sitemapindex')) {
                $subMap = '';
                foreach ($locations as $location) {
                    if (preg_match('/page|posts-page|pages/i', $location)) {
                        $subMap = $location;
                        break;
                    }
                }
                if ('' === $subMap && isset($locations[0])) {
                    $subMap = $locations[0];
                }
                $locations = [];
                if ('' !== $subMap) {
                    $subResponse = SiteCheckHttp::tryFetch(html_entity_decode($subMap), SiteCheck::BODY_PAGE);
                    if (null !== $subResponse && 200 === $subResponse['status'] && preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $subResponse['body'], $subMatches)) {
                        $locations = $subMatches[1];
                    }
                }
            }
            foreach ($locations as $location) {
                $location = html_entity_decode($location);
                $isOwnPage = parse_url($location, PHP_URL_HOST) === $host
                    && !preg_match('/\.(xml|pdf|jpe?g|png|zip|docx?)$/i', $location)
                    && rtrim($location, '/') !== rtrim($baseUrl, '/');
                if ($isOwnPage) {
                    $urls[(string) strtok($location, '#')] = true;
                }
                if (count($urls) >= SiteCheck::MAX_SITEMAP_PAGES) {
                    break;
                }
            }
            break;
        }
        return array_keys($urls);
    }

    /** Какие персональные данные собирают формы на странице. */
    private static function detectFields(string $html): array
    {
        $fields = [];
        foreach (self::FIELD_PATTERNS as $label => $pattern) {
            if (preg_match($pattern, $html)) {
                $fields[] = $label;
            }
        }
        return $fields;
    }

    // ------------------------------------------------------------ реквизиты оператора

    /** Реквизиты оператора из текста: inn, ogrn, name, address, email (только найденные). */
    private static function operatorFromText(string $text): array
    {
        $operator = [];
        if (preg_match('/ИНН\s*(?:оператора)?\s*[:№]?\s*(\d{12}|\d{10})(?!\d)/u', $text, $match)) {
            $operator['inn'] = $match[1];
        }
        if (preg_match('/ОГРН(?:ИП)?\s*[:№]?\s*(\d{15}|\d{13})(?!\d)/u', $text, $match)) {
            $operator['ogrn'] = $match[1];
        }

        // Наименование: из нескольких организаций в тексте (оператор, хостинг, CRM) берётся та,
        // что стоит ближе всего перед ИНН/ОГРН, — реквизиты обычно идут сразу за наименованием оператора
        $candidates = [];
        if (preg_match_all('/\b(ООО|АО|ПАО|ЗАО|НКО|АНО|ФГУП|МУП)\s*[«"“]([^»"”]{2,80})[»"”]/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $candidates[] = [$match[0][1], $match[1][0] . ' «' . trim($match[2][0]) . '»'];
            }
        }
        if (preg_match_all('/Общество с ограниченной ответственностью\s*[«"“]([^»"”]{2,80})[»"”]/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $candidates[] = [$match[0][1], 'ООО «' . trim($match[1][0]) . '»'];
            }
        }
        if (preg_match_all('/(?:\bИП|Индивидуальн[а-я]+ предпринимател[а-я]+)\s+([А-ЯЁ][а-яё]+(?:\s+[А-ЯЁ][а-яё]+){1,2}|[А-ЯЁ][а-яё]+\s+[А-ЯЁ]\.\s?[А-ЯЁ]\.)/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $candidates[] = [$match[0][1], 'ИП ' . $match[1][0]];
            }
        }
        if ($candidates) {
            usort($candidates, function ($first, $second) {
                return $first[0] - $second[0];
            });
            $pick = $candidates[0][1];
            if (preg_match('/(?:ИНН|ОГРН(?:ИП)?)\s*[:№]?\s*\d{10,15}/u', $text, $anchorMatch, PREG_OFFSET_CAPTURE)) {
                $anchor = $anchorMatch[0][1];
                foreach ($candidates as $candidate) {
                    if ($candidate[0] <= $anchor && $anchor - $candidate[0] < 600) {
                        $pick = $candidate[1];
                    }
                }
            }
            $operator['name'] = $pick;
        }

        // Адрес: фактический или почтовый, иначе юридический, иначе просто «адрес»
        $addressLabels = [
            'фактическ[а-я]* адрес|почтов[а-я]* адрес',
            'юридическ[а-я]* адрес|адрес местонахождения|место нахождения',
            '(?<![а-я-])адрес',
        ];
        foreach ($addressLabels as $label) {
            if (preg_match('/(?:' . $label . ')\s*(?:оператора)?\s*[:—–-]\s*(\d{6}[^;\n]{8,200}|[^;\n]{0,40}г\.\s*[А-ЯЁ][^;\n]{5,200})/iu', $text, $match)) {
                $address = (string) preg_replace('/\s*[,(;]?\s*(?:адрес электронной|электронн[а-я]* почт|e-?mail|тел\.|телефон|ИНН|ОГРН)[\s\S]*$/iu', '', $match[1]);
                $address = (string) preg_replace('/\).*$/u', '', $address);
                $address = (string) preg_replace('/\s+(?:с|для)\s+(?:пометк|отметк)[\s\S]*$/u', '', $address);
                $address = SiteCheckText::firstSentence($address);
                $operator['address'] = rtrim(trim((string) preg_replace('/\s+/u', ' ', $address)), '.,');
                break;
            }
        }
        if (preg_match('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $text, $match)) {
            $operator['email'] = strtolower($match[0]);
        }
        return $operator;
    }

    /**
     * Реквизиты оператора со страниц сайта: сначала «Реквизиты», «О компании», «Контакты», затем остальные (подвал).
     * Берётся ИНН, который встречается на сайте чаще всего, — так не перепутать с ИНН банка или подрядчика.
     * В ответе _path — страница, где найдены реквизиты.
     */
    private static function operatorFromPages(array $pagesHtml): array
    {
        $order = [];
        foreach ($pagesHtml as $path => $html) {
            if (preg_match('/rekviz|реквизит|company|about|o-kompan|kontakt|contact/iu', urldecode((string) $path))) {
                $order[$path] = 0;
            } else {
                $order[$path] = 1;
            }
        }
        asort($order);

        $weights = [];
        $best = [];
        foreach (array_keys($order) as $path) {
            $found = self::operatorFromText(SiteCheckText::plain($pagesHtml[$path]));
            if (empty($found['inn'])) {
                continue;
            }
            $inn = $found['inn'];
            $weight = 1;
            if (0 === $order[$path]) {
                $weight = 3;
            }
            if (!isset($weights[$inn])) {
                $weights[$inn] = 0;
            }
            $weights[$inn] += $weight;
            if (!isset($best[$inn])) {
                $found['_path'] = (string) $path;
                $best[$inn] = $found;
            }
        }
        if (!$weights) {
            return [];
        }
        arsort($weights);
        $operator = $best[array_key_first($weights)];
        unset($operator['email']); // email со страницы контактов — не обязательно адрес для обращений по ПДн
        return $operator;
    }

    // ------------------------------------------------------------ политика

    /**
     * Содержание политики: обязательные разделы и сверка текста с сайтом.
     * В flags: missing — сколько разделов нет, issues — сколько расхождений с сайтом.
     */
    private static function checkPolicyContent(string $policyUrl, string $text, array $context): array
    {
        $title = 'Содержание политики';
        if ('' === $policyUrl) {
            return SiteCheck::makeCheck('policy_content', $title, 'fail', 'Политика не найдена',
                [SiteCheck::makeItem(false, 'Нет ссылки на политику обработки персональных данных')],
                'Опубликуйте политику — готовый текст под ваш сайт есть в разделе «Документы» отчёта.');
        }
        if ('' === $text) {
            return SiteCheck::makeCheck('policy_content', $title, 'fail', 'Страница политики не открывается',
                [SiteCheck::makeItem(false, $policyUrl)], 'Проверьте ссылку на политику.');
        }
        if ('consent' === SiteCheckText::documentKind($text)) {
            $check = SiteCheck::makeCheck('policy_content', $title, 'fail', 'Политики нет: вместо неё опубликован текст согласия',
                [SiteCheck::makeItem(false, 'Документ по ссылке — согласие на обработку, а не политика: в нём нет целей, правовых оснований, сроков, прав субъекта и мер защиты в объёме ст. 18.1')],
                'Опубликуйте полноценную политику — готовый текст под ваш сайт есть в разделе «Документы».');
            $check['flags'] = ['missing' => 9, 'issues' => 0];
            return $check;
        }

        $low = mb_strtolower($text);
        $items = [];
        $missing = 0;
        foreach (self::POLICY_SECTIONS as $label => $pattern) {
            if (!preg_match($pattern, $low)) {
                $missing++;
                $items[] = SiteCheck::makeItem(false, 'Нет раздела: ' . mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1));
            }
        }
        if (0 === $missing) {
            $items[] = SiteCheck::makeItem(true, 'Обязательные разделы на месте: оператор, цели, состав данных, сроки, права, отзыв согласия, cookie, трансграничная передача, локализация');
        }
        // Сверка текста с тем, что на самом деле происходит на сайте
        $issues = self::policyIssues($text, $context);
        $items = array_merge($items, $issues);
        $bad = $missing + count($issues);

        if (0 === $bad) {
            $status = 'ok';
            $summary = 'Политика содержит обязательные разделы и соответствует сайту';
        } elseif (0 === $missing) {
            $status = 'warn';
            $summary = 'Обязательные разделы есть, но текст не соответствует сайту';
        } else {
            $status = 'fail';
            if ($missing <= 2) {
                $status = 'warn';
            }
            $summary = 'Не хватает разделов: ' . $missing;
            if ($issues) {
                $summary .= ', есть расхождения с сайтом';
            }
        }
        if ($issues && 0 === $missing) {
            $advice = 'Приведите политику в соответствие с сайтом: опишите все подключённые сервисы и то, как они на самом деле загружаются. Исправленный текст — в разделе «Документы».';
        } else {
            $advice = 'Дополните политику недостающими разделами — актуальный текст под ваш сайт сформирован в разделе «Документы».';
        }
        $check = SiteCheck::makeCheck('policy_content', $title, $status, $summary, $items, $advice);
        $check['flags'] = ['missing' => $missing, 'issues' => count($issues)];
        return $check;
    }

    /**
     * Расхождения текста политики с сайтом и дефекты текста.
     *
     * @param array $context immediate — счётчики, которые грузятся сразу; services — сервисы на сайте;
     *                       publish — на сайте публикуются данные людей.
     */
    private static function policyIssues(string $text, array $context): array
    {
        $low = mb_strtolower($text);
        $items = [];

        // Обещание загружать аналитику после согласия, а счётчики грузятся сразу
        if ($context['immediate'] && preg_match('/(после|до)\s+(получения\s+|нажатия\s+|выбора\s+)?(согласия|«?принять)|только\s+с\s+(вашего\s+|согласия)/u', $low)) {
            $verb = ' загружается';
            if (count($context['immediate']) > 1) {
                $verb = ' загружаются';
            }
            $items[] = SiteCheck::makeItem(false, 'Политика обещает подключать аналитику только после согласия, а на сайте ' . implode(', ', $context['immediate']) . $verb . ' сразу');
        }
        if (preg_match('/обезличенн[а-я]*\s+(сведени|данн)[а-я]*[^.]{0,80}(ip|cookie|куки)|(ip|cookie|куки)[^.]{0,80}обезличенн/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'IP-адрес и cookie названы «обезличенными» — по 152-ФЗ это персональные данные');
        }
        if (preg_match('/instagram|инстаграм|facebook|фейсбук|\bmeta\b/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Политика упоминает Instagram или Facebook: это передача данных в США, а Meta признана в РФ экстремистской организацией');
        }

        // Каждый подключённый сервис должен быть назван в политике
        foreach ($context['services'] as $service) {
            $pattern = '';
            if (isset(self::SERVICE_MENTIONS[$service])) {
                $pattern = self::SERVICE_MENTIONS[$service];
            }
            if ('' === $pattern && preg_match('/^([a-z0-9-]+)\.[^ ]+ \(сторонний скрипт\)$/', $service, $hostMatch)) {
                $pattern = '/' . preg_quote($hostMatch[1], '/') . '/u';
            }
            if ('' !== $pattern && !preg_match($pattern, $low)) {
                $items[] = SiteCheck::makeItem(false, 'На сайте подключён сервис «' . $service . '», но политика его не упоминает');
            }
        }

        // Противоречие: «не распространяются», а на сайте отзывы и сотрудники
        $noDissemination = self::saysNoDissemination($low);
        if ($context['publish'] && $noDissemination) {
            $items[] = SiteCheck::makeItem(false, 'Политика утверждает, что данные не распространяются, а на сайте публикуются отзывы или сотрудники');
        } elseif ($noDissemination && preg_match('/отзыв[а-я]*[^.]{0,60}(публику|размеща)|(публику|размеща)[а-я]*[^.]{0,60}отзыв/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Политика одновременно говорит о публикации отзывов и о том, что данные не распространяются');
        }

        // Опечатки: слова из смеси латиницы и кириллицы, пустые скобки и запятые перед скобкой
        $typos = [];
        if (preg_match_all('/[a-z]{3,}[а-яё]{2,}|[а-яё]{3,}[a-z]{3,}/iu', $text, $typoMatches)) {
            foreach (array_unique($typoMatches[0]) as $word) {
                if (!preg_match('/^(e?mail|web|ip|id|it)/i', $word)) {
                    $typos[] = '«' . $word . '»';
                }
            }
        }
        if (preg_match_all('/[^\s(]{0,25}(?:,\s*\)|\(\s*\)|\(\s*,)/u', $text, $typoMatches)) {
            foreach (array_unique($typoMatches[0]) as $word) {
                $typos[] = '«' . trim($word) . '»';
            }
        }
        if ($typos) {
            $items[] = SiteCheck::makeItem(false, 'Опечатки и пропуски в тексте: ' . implode(', ', array_slice($typos, 0, 5)));
        }

        // Незаконченная фраза: предложение обрывается на предлоге или союзе.
        // Однобуквенные «к.», «с.», «о.» не берутся — это сокращения; после точки должно начинаться новое предложение
        if (preg_match('/[^.;:\n]{0,40}\s(и|или|а также|в|на|по|для|от|об|при|через|либо|в том числе)\s*[.;](?!\s*[\p{Ll}\d(«"])/u', $text, $unfinished)) {
            $items[] = SiteCheck::makeItem(false, 'Фраза обрывается на полуслове: «…' . trim($unfinished[0]) . '»');
        }

        // Дата предыдущей редакции позже текущей или ещё не наступила
        $current = '';
        if (preg_match('/(?<!предыдущ[а-я]{2} )редакци[яи]\s+(от\s+)?(\d{2}\.\d{2}\.\d{4})/u', $low, $currentMatch)) {
            $current = SiteCheckText::parseDate($currentMatch[2]);
        }
        $previous = '';
        if (preg_match('/предыдущ[а-я]*\s+редакци[а-я]*[^0-9]{0,20}(\d{2}\.\d{2}\.\d{4})/u', $low, $previousMatch)) {
            $previous = SiteCheckText::parseDate($previousMatch[1]);
        }
        if ('' !== $previous) {
            if ('' !== $current && $previous >= $current) {
                $items[] = SiteCheck::makeItem(false, 'Дата предыдущей редакции (' . $previousMatch[1] . ') не раньше текущей (' . $currentMatch[2] . ')');
            } elseif ($previous > SiteCheck::formatDate('Y-m-d')) {
                $items[] = SiteCheck::makeItem(false, 'Дата предыдущей редакции (' . $previousMatch[1] . ') ещё не наступила');
            }
        }
        return $items;
    }

    /**
     * Политика утверждает, что данные не распространяются.
     * «Обязаны не раскрывать и не распространять без согласия» — обязанность из ст. 7, а не отказ от распространения.
     */
    private static function saysNoDissemination(string $low): bool
    {
        $pattern = '/(?:персональн[а-я ]{0,20}данн[а-я]*|данн[а-я]*)[^.]{0,40}не\s+(?:распространя|публику)[^.]{0,80}|распространени[ея][^.]{0,30}не\s+(?:осуществля|производ)[^.]{0,80}/u';
        if (!preg_match_all($pattern, $low, $matches, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        foreach ($matches[0] as $match) {
            $before = mb_scrub(substr($low, max(0, $match[1] - 120), min(120, $match[1])), 'UTF-8');
            $isDuty = preg_match('/без\s+(?:письменного\s+)?согласи|если иное не предусмотрено/u', $match[0])
                || preg_match('/обязан[а-я]*[^.]{0,100}$/u', $before);
            if ($isDuty) {
                continue;
            }
            return true;
        }
        return false;
    }

    // ------------------------------------------------------------ формы и страницы

    /** Нарушения согласия, иностранные сервисы и HTTPS на внутренних страницах. */
    private static function checkInnerPages(array $pages): array
    {
        $items = [];
        $worst = 'ok';
        $seen = 0;
        $forms = 0;
        foreach ($pages as $pageUrl) {
            $response = SiteCheckHttp::page($pageUrl);
            if (null === $response || 200 !== $response['status']) {
                continue;
            }
            $seen++;
            $dom = SiteCheckText::loadDom($response['body']);
            $path = SiteCheckHttp::urlPath($pageUrl);
            $forms += $dom->getElementsByTagName('form')->length;
            $pageChecks = [
                SiteCheckExpress::checkConsent($dom),
                SiteCheckExpress::checkForeign($response['body']),
                SiteCheckExpress::checkHttps($response['url'], $dom),
            ];
            foreach ($pageChecks as $pageCheck) {
                if ('ok' === $pageCheck['status']) {
                    continue;
                }
                $items[] = SiteCheck::makeItem(false, $path . ': ' . $pageCheck['summary']);
                if ('fail' === $pageCheck['status'] || 'fail' === $worst) {
                    $worst = 'fail';
                } else {
                    $worst = 'warn';
                }
            }
        }
        if (0 === $seen) {
            $items[] = SiteCheck::makeItem(null, 'Внутренние страницы не найдены ни по ссылкам с главной, ни в карте сайта');
        } elseif (!$items) {
            $items[] = SiteCheck::makeItem(true, 'Проверено внутренних страниц: ' . $seen . ', форм на них: ' . $forms . ' — нарушений нет');
        } else {
            $items[] = SiteCheck::makeItem(null, 'Всего проверено внутренних страниц: ' . $seen);
        }
        $summary = 'На внутренних страницах есть нарушения';
        if ('ok' === $worst) {
            $summary = 'Внутренние страницы в порядке';
        }
        return SiteCheck::makeCheck('inner', 'Формы на внутренних страницах', $worst, $summary, $items,
            'Исправьте согласие, HTTPS и иностранные сервисы на каждой странице с формой.');
    }

    /**
     * Что есть в формах на всех страницах.
     *
     * @return array forms, pages — сколько форм и страниц с формами; third — [путь => обязательное поле с данными
     *               других людей]; versions — [версия согласия => true]; ads — галочки согласия на рекламу
     *               [path, required, checked]; consent_url, ads_url — ссылки на документы согласия из форм.
     */
    private static function formsScan(array $pagesHtml, string $baseUrl): array
    {
        $scan = [
            'forms'       => 0,
            'pages'       => 0,
            'third'       => [],
            'versions'    => [],
            'ads'         => [],
            'consent_url' => '',
            'ads_url'     => '',
        ];
        foreach ($pagesHtml as $path => $html) {
            if ('' === $html) {
                continue;
            }
            $dom = SiteCheckText::loadDom($html);
            $xpath = new DOMXPath($dom);
            $forms = $dom->getElementsByTagName('form');
            if ($forms->length) {
                $scan['pages']++;
            }
            foreach ($forms as $form) {
                $scan['forms']++;
                foreach ($xpath->query('.//input|.//textarea', $form) as $input) {
                    $name = strtolower($input->getAttribute('name'));
                    $signature = mb_strtolower($name . ' ' . $input->getAttribute('placeholder') . ' ' . $input->getAttribute('aria-label'));
                    $type = strtolower($input->getAttribute('type'));
                    if ('hidden' === $type) {
                        $value = $input->getAttribute('value');
                        if ('' !== $value && preg_match('/consent[-_]?version|soglasie[-_]?version|policy[-_]?version/', $name)) {
                            $scan['versions'][$value] = true;
                        }
                        continue;
                    }
                    if ('checkbox' === $type) {
                        // Подпись галочки — текст ближайшего родителя, где набралось хотя бы 15 символов
                        $label = '';
                        $parent = $input->parentNode;
                        $level = 0;
                        while (null !== $parent && $level < 3 && mb_strlen(trim($label)) < 15) {
                            $label = $parent->textContent;
                            $parent = $parent->parentNode;
                            $level++;
                        }
                        if (preg_match('/ad[-_]?consent|advert|marketing|newsletter|subscri|mailing|рассылк|реклам/u', $signature . ' ' . mb_strtolower($label))) {
                            $scan['ads'][] = [
                                'path'     => (string) $path,
                                'required' => $input->hasAttribute('required'),
                                'checked'  => $input->hasAttribute('checked'),
                            ];
                        }
                        continue;
                    }
                    if ($input->hasAttribute('required') && preg_match('/referal|referr|recommend|рекоменд|кто (вас|нас) (направил|посоветовал)|данные друга|телефон друга|имя друга/u', $signature)) {
                        $fieldLabel = trim($input->getAttribute('placeholder'));
                        if ('' === $fieldLabel) {
                            $fieldLabel = $name;
                        }
                        $scan['third'][$path] = $fieldLabel;
                    }
                }
                foreach ($xpath->query('.//a', $form) as $link) {
                    $href = SiteCheckHttp::absoluteUrl($link->getAttribute('href'), rtrim($baseUrl, '/') . '/');
                    $signature = mb_strtolower($link->textContent . ' ' . $href);
                    if ('' === $scan['ads_url'] && preg_match('/реклам|рассылк|rassylk|reklam|advert|marketing|newsletter/u', $signature)) {
                        $scan['ads_url'] = $href;
                    } elseif ('' === $scan['consent_url'] && preg_match('/согласи|soglasi|consent/u', $signature)) {
                        $scan['consent_url'] = $href;
                    }
                }
            }
        }
        return $scan;
    }

    /** Разметка форм для GigaChat: только значимые атрибуты, не больше AI_MAX_FORMS форм по AI_FORM_CHARS символов. */
    private static function formsMarkup(array $pagesHtml): string
    {
        $forms = [];
        foreach ($pagesHtml as $path => $html) {
            if (!preg_match_all('#<form\b.*?</form>#is', $html, $matches)) {
                continue;
            }
            foreach ($matches[0] as $form) {
                $form = (string) preg_replace('#<(script|style|svg|noscript)\b.*?</\1>#is', '', $form);
                // Остаются name, type, required и т. п.; классы, data-* и стили выбрасываются
                $form = (string) preg_replace_callback('#<([a-z0-9]+)\b([^>]*)>#i', function ($tag) {
                    preg_match_all('#\b(name|type|required|checked|placeholder|href|value|for|action)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?#i', $tag[2], $attributes);
                    $result = '<' . strtolower($tag[1]);
                    if ($attributes[0]) {
                        $result .= ' ' . implode(' ', $attributes[0]);
                    }
                    return $result . '>';
                }, $form);
                $form = (string) preg_replace('/\s+/u', ' ', $form);
                $forms[] = '<!-- страница ' . $path . ' -->' . mb_substr($form, 0, SiteCheck::AI_FORM_CHARS);
                if (count($forms) >= SiteCheck::AI_MAX_FORMS) {
                    break 2;
                }
            }
        }
        return implode("\n\n", array_unique($forms));
    }

    // ------------------------------------------------------------ дополнительные пункты

    /** Пересылка заявок в Telegram — первичная запись данных за рубежом. null — признаков нет. */
    private static function checkTelegram(array $pagesHtml): ?array
    {
        $where = [];
        foreach ($pagesHtml as $path => $html) {
            if (preg_match(self::TELEGRAM_SIGNS, $html)) {
                $where[] = (string) $path;
            }
        }
        if (!$where) {
            return null;
        }
        $pagesList = implode(', ', array_slice($where, 0, 4));
        if (count($where) > 4) {
            $pagesList .= ' и др.';
        }
        return SiteCheck::makeCheck('telegram', 'Пересылка заявок в Telegram', 'warn', 'Заявки с сайта пересылаются в Telegram',
            [
                SiteCheck::makeItem(false, 'Формы отправляют заявки через интеграцию с Telegram (страницы: ' . $pagesList . '). Серверы Telegram находятся за рубежом'),
                SiteCheck::makeItem(null, 'С сайта нельзя проверить, записывается ли заявка сначала в российскую базу (CRM, база сайта) и только потом копия уходит в Telegram'),
            ],
            'Отправляйте в Telegram только уведомление без персональных данных («Новая заявка №…, смотрите в CRM») и убедитесь, что каждая заявка сначала записывается в базу в России.');
    }

    /** Вебвизор Яндекс Метрики и поля форм. null — Вебвизор не включён. */
    private static function checkWebvisor(string $html, array $states): ?array
    {
        if (!isset($states['Яндекс Метрика']) || !preg_match('/webvisor\s*:\s*(true|1)/i', $html)) {
            return null;
        }
        $title = 'Вебвизор и поля форм';
        $advice = 'Добавьте полям с именем, телефоном и email класс ym-disable-keys, чтобы записи Вебвизора не содержали персональных данных.';
        if (preg_match('/ym-disable-keys|ym-hide-content/i', $html)) {
            return SiteCheck::makeCheck('webvisor', $title, 'ok', 'Вебвизор не записывает содержимое полей форм',
                [SiteCheck::makeItem(true, 'Поля форм отмечены классом ym-disable-keys — Вебвизор не сохраняет введённые данные')], $advice);
        }
        return SiteCheck::makeCheck('webvisor', $title, 'warn', 'Вебвизор может записывать то, что посетители вводят в формы',
            [SiteCheck::makeItem(false, 'В Метрике включён Вебвизор, а поля форм не отмечены классом ym-disable-keys')], $advice);
    }

    /** Страницы команды и отзывов — распространение данных (ст. 10.1). null — таких страниц нет. */
    private static function checkPublish(DOMDocument $dom, string $baseUrl, string $policyText): ?array
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $found = [];
        foreach ($dom->getElementsByTagName('a') as $link) {
            $href = SiteCheckHttp::absoluteUrl($link->getAttribute('href'), rtrim($baseUrl, '/') . '/');
            if (parse_url($href, PHP_URL_HOST) !== $host) {
                continue;
            }
            $path = (string) parse_url($href, PHP_URL_PATH);
            $signature = mb_strtolower(trim($link->textContent) . ' ' . $path);
            if (preg_match('/\/(team|komanda|nasha-komanda|sotrudniki|staff|reviews|otzyvy|otzivy|testimonials|residents|rezidenty|members|uchastniki|speakers|spikery|experts|eksperty)\b|^(команда|наша команда|сотрудники|отзывы|отзывы клиентов|резиденты|участники|спикеры|эксперты)\b/u', $signature)) {
                $found[$path] = true;
            }
        }
        if (!$found) {
            return null;
        }
        $title = 'Публикация отзывов и данных людей';
        $items = [
            SiteCheck::makeItem(false, 'Страницы: ' . implode(', ', array_slice(array_keys($found), 0, 4)) . ' — на них публикуют имена, фото и видео людей (сотрудники, клиенты, резиденты, спикеры) — это распространение персональных данных'),
        ];
        $low = mb_strtolower($policyText);
        $described = false;
        if ('' !== $low) {
            $noDissemination = self::saysNoDissemination($low);
            $described = !$noDissemination && preg_match('/10\.1|данные,? разрешенн|данные,? разрешённ|для распространения/u', $low);
            if ($described) {
                $items[] = SiteCheck::makeItem(true, 'Политика описывает распространение данных по ст. 10.1');
            } elseif ($noDissemination) {
                $items[] = SiteCheck::makeItem(false, 'Политика утверждает, что персональные данные не распространяются, — это противоречит публикации на сайте');
            } elseif (!preg_match('/распространени|10\.1/u', $low)) {
                $items[] = SiteCheck::makeItem(false, 'Политика не описывает распространение данных (ст. 10.1)');
            }
        }
        $items[] = SiteCheck::makeItem(null, 'С сайта нельзя проверить, есть ли у оператора отдельные согласия на распространение этих данных');
        if ($described) {
            return SiteCheck::makeCheck('publish', $title, 'manual', 'Проверьте согласия на распространение данных людей, опубликованных на сайте', $items,
                'Убедитесь, что у каждого, чьи имя, фото или должность опубликованы, есть отдельное согласие на распространение (ст. 10.1 152-ФЗ) с перечнем данных, условиями и запретами — оформленное отдельно от других согласий.');
        }
        return SiteCheck::makeCheck('publish', $title, 'warn', 'На сайте публикуются отзывы или данные людей', $items,
            'Получите у сотрудников и клиентов отдельные согласия на распространение (ст. 10.1 152-ФЗ) с перечнем данных и запретами, опишите публикацию в политике и уберите из неё фразу «персональные данные не распространяются».');
    }

    /** Документ согласия по ссылке из формы: обязательные сведения и все получатели данных. null — ссылки нет. */
    private static function checkConsentDoc(string $url, string $text, array $services): ?array
    {
        if ('' === $url) {
            return null;
        }
        $title = 'Согласие: обработчики и получатели';
        if ('' === $text) {
            return SiteCheck::makeCheck('consent_doc', $title, 'warn', 'Документ согласия по ссылке из формы не открывается',
                [SiteCheck::makeItem(false, $url)], 'Проверьте ссылку на документ согласия в формах.');
        }
        $low = mb_strtolower($text);
        $items = [];
        $required = [
            'оператор с ИНН или ОГРН' => '/инн|огрн/u',
            'цели обработки'          => '/цел[ьиея]/u',
            'перечень данных'         => '/перечень|имя|телефон|e-?mail|почт/u',
            'срок действия согласия'  => '/срок|действует (до|в течение)/u',
            'способ отзыва согласия'  => '/отзыв|отозва/u',
        ];
        $missing = 0;
        foreach ($required as $label => $pattern) {
            if (!preg_match($pattern, $low)) {
                $missing++;
                $items[] = SiteCheck::makeItem(false, 'В согласии не указан(а) ' . $label);
            }
        }
        if (0 === $missing) {
            $items[] = SiteCheck::makeItem(true, 'Согласие оформлено отдельным документом: указаны оператор, цели, перечень данных, срок и способ отзыва');
        }

        // Получатели: каждый сервис, которому уходят данные из форм, должен быть назван (счётчики описываются в политике)
        $gaps = 0;
        foreach ($services as $service) {
            if (!isset(self::SERVICE_MENTIONS[$service]) || in_array($service, ['Яндекс Метрика', 'Top.Mail.Ru', 'Пиксель VK'], true)) {
                continue;
            }
            if (preg_match(self::SERVICE_MENTIONS[$service], $low)) {
                continue;
            }
            $gaps++;
            if ('Яндекс SmartCaptcha' === $service) {
                $items[] = SiteCheck::makeItem(false, 'Технические данные посетителя (IP-адрес, сведения о браузере) получает Яндекс SmartCaptcha (ООО «Яндекс.Облако»), но согласие не называет её обработчиком');
            } else {
                $items[] = SiteCheck::makeItem(false, 'Данные из форм получает «' . $service . '», но согласие его не называет');
            }
        }
        if (preg_match('/партн[её]р[а-я]*(?![^.;]{0,80}(ооо|ао|llc|ltd|limited|co\.|inc|gmbh|«))/u', $low)) {
            $gaps++;
            $items[] = SiteCheck::makeItem(false, 'Получатели названы обобщённо («партнёры») — без наименований и адресов');
        }

        if (0 === $missing + $gaps) {
            $status = 'ok';
            $summary = 'Согласие называет оператора и всех получателей';
        } else {
            $status = 'warn';
            if ($missing >= 2) {
                $status = 'fail';
            }
            if ($gaps) {
                $summary = 'Согласие не называет всех, кому передаются данные';
            } else {
                $summary = 'В согласии не хватает обязательных сведений';
            }
        }
        return SiteCheck::makeCheck('consent_doc', $title, $status, $summary, $items,
            'Перечислите в согласии всех, кому поручена обработка или передаются данные: наименования и адреса (CRM, коллтрекинг, мессенджеры, партнёры за рубежом). SmartCaptcha (ООО «Яндекс.Облако») укажите как обработчика технических данных — IP-адреса и сведений о браузере. Список в согласии и в политике должен совпадать.');
    }

    /**
     * Трансграничная передача: что заявлено в политике и что видно на сайте.
     * В flags.countries — страны, названные в политике. null — политики нет или передачи нет ни там, ни там.
     */
    private static function checkCrossborder(string $policyText, array $foreign, bool $telegram): ?array
    {
        if ('' === $policyText) {
            return null;
        }
        $low = mb_strtolower($policyText);
        $abroad = $foreign;
        if ($telegram) {
            $abroad[] = 'Telegram (ОАЭ)';
        }
        $title = 'Трансграничная передача';
        $saysNone = (bool) preg_match('/трансграничн[а-я ]{0,60}не (осуществля|производ|ведётся|ведется)|не (осуществля|производ)[а-я ]{0,40}трансграничн/u', $low);
        $found = [];
        foreach (self::COUNTRIES as $country => $pattern) {
            if (preg_match($pattern, $low)) {
                $found[] = $country;
            }
        }

        if ($saysNone) {
            if ($abroad) {
                return SiteCheck::makeCheck('crossborder', $title, 'warn', 'Политика отрицает передачу за рубеж, а на сайте она есть',
                    [
                        SiteCheck::makeItem(false, 'В политике: «трансграничная передача не осуществляется»'),
                        SiteCheck::makeItem(false, 'На сайте данные уходят за рубеж: ' . implode(', ', $abroad)),
                    ],
                    'Уберите иностранные сервисы. Если передача за рубеж всё же нужна, опишите её в политике и подайте уведомление о трансграничной передаче в Роскомнадзор — но помните, что уведомление не отменяет локализацию: первичный сбор данных россиян — только в базы в России (ч. 5 ст. 18).');
            }
            return SiteCheck::makeCheck('crossborder', $title, 'ok', 'Передачи за рубеж нет — и политика это подтверждает',
                [SiteCheck::makeItem(true, 'Политика указывает, что трансграничная передача не осуществляется, иностранных сервисов на сайте не найдено')], '');
        }
        if (!$found && !preg_match('/трансграничн/u', $low)) {
            if (!$abroad) {
                return null;
            }
            return SiteCheck::makeCheck('crossborder', $title, 'warn', 'Данные уходят за рубеж, а политика об этом молчит',
                [
                    SiteCheck::makeItem(false, 'На сайте: ' . implode(', ', $abroad)),
                    SiteCheck::makeItem(false, 'В политике нет раздела о трансграничной передаче'),
                ],
                'Опишите в политике страны и получателей и подайте уведомление о трансграничной передаче в Роскомнадзор. Сервисы, которые сами собирают данные посетителей за рубежом (например, Google Analytics), уведомление не узаконивает: их нужно убрать или заменить (ч. 5 ст. 18).');
        }

        $items = [];
        $bad = 0;
        if ($found) {
            $items[] = SiteCheck::makeItem(true, 'В политике указаны страны: ' . implode(', ', $found));
        }
        if (preg_match('/уведомлени[а-я]*[^.]{0,80}№\s*\d{4,}/u', $low)) {
            $items[] = SiteCheck::makeItem(true, 'Указан номер уведомления Роскомнадзора о трансграничной передаче');
        } else {
            $bad++;
            $items[] = SiteCheck::makeItem(null, 'Номер уведомления о трансграничной передаче в политике не найден — проверьте, подано ли оно');
        }
        // Получатели: «представительства», «партнёры», «офис» без наименования рядом со страной
        $vague = [];
        foreach ($found as $country) {
            $countryPattern = substr(self::COUNTRIES[$country], 1, -2); // шаблон без «/» в начале и «/u» в конце
            if (preg_match('/(представительств|партн[её]р|офис|филиал|компани)[^.;«"]{0,80}(?:' . $countryPattern . ')/u', $low)) {
                $vague[] = $country;
            }
        }
        if ($vague) {
            $bad++;
            $items[] = SiteCheck::makeItem(false, 'Получатели не названы (только «представительства» или «партнёры»): ' . implode(', ', $vague));
        }
        if ($telegram && !preg_match('/оаэ|эмират|telegram|телеграм/u', $low)) {
            $bad++;
            $items[] = SiteCheck::makeItem(false, 'Заявки пересылаются в Telegram (ОАЭ), но политика эту передачу не описывает');
        }
        foreach ($foreign as $service) {
            $firstWord = explode(' ', $service)[0];
            if (!preg_match('/' . preg_quote(mb_strtolower($firstWord), '/') . '/u', $low)) {
                $bad++;
                $items[] = SiteCheck::makeItem(false, 'На сайте подключён «' . $service . '», но политика не описывает передачу через него');
            }
        }
        if (preg_match('/instagram|инстаграм|facebook|фейсбук/u', $low) && !preg_match('/сша|соединённых штат|соединенных штат/u', $low)) {
            $bad++;
            $items[] = SiteCheck::makeItem(false, 'Политика упоминает Instagram или Facebook (Meta, США), но США среди стран не указаны');
        }
        $status = 'ok';
        $summary = 'Трансграничная передача описана';
        if ($bad) {
            $status = 'warn';
            $summary = 'Получатели за рубежом описаны неполно';
        }
        $check = SiteCheck::makeCheck('crossborder', $title, $status, $summary, $items,
            'Назовите в политике и согласии всех получателей за рубежом: наименование, адрес, цель и состав данных — и сверьте с текстом уведомления в Роскомнадзор. Передавать данные в страны без «адекватной защиты» можно не раньше чем через 10 рабочих дней после уведомления.');
        $check['flags'] = ['countries' => $found];
        return $check;
    }

    /** Обязательные поля с данными других людей (кто порекомендовал, данные друга). null — таких полей нет. */
    private static function checkThirdParty(array $scan): ?array
    {
        if (!$scan['third']) {
            return null;
        }
        $items = [];
        foreach (array_slice($scan['third'], 0, 4, true) as $path => $label) {
            $items[] = SiteCheck::makeItem(false, $path . ': обязательное поле «' . $label . '» — человек, чьи данные вводят, согласия не давал');
        }
        return SiteCheck::makeCheck('third_party', 'Сбор данных третьих лиц', 'warn', 'Формы требуют данные людей, которые не давали согласия', $items,
            'Сделайте поле необязательным и добавьте подсказку «укажите, только если человек согласен». Если данные всё же нужны — уведомите этого человека об обработке (ч. 3 ст. 18 152-ФЗ).');
    }

    /** Версия согласия в формах — доказательство того, на каких условиях оно получено. null — версии в формах нет. */
    private static function checkConsentVersion(array $scan, string $consentText): ?array
    {
        if (!$scan['versions']) {
            return null;
        }
        $versions = array_keys($scan['versions']);
        $items = [SiteCheck::makeItem(true, 'Формы передают версию согласия: ' . implode(', ', array_slice($versions, 0, 3)))];
        $bad = 0;
        if (count($versions) > 1) {
            $bad++;
            $items[] = SiteCheck::makeItem(false, 'На разных формах указаны разные версии согласия');
        }
        $documentDate = '';
        if (preg_match('/(редакци[яи]|версия|действует)\s*(от|с)?\s*(\d{2}\.\d{2}\.\d{4})/u', mb_strtolower($consentText), $match)) {
            $documentDate = SiteCheckText::parseDate($match[3]);
        }
        $formDate = SiteCheckText::parseDate(implode(' ', $versions));
        if ('' !== $documentDate && '' !== $formDate && $formDate < $documentDate) {
            $bad++;
            $items[] = SiteCheck::makeItem(false, 'Версия в формах (' . date('d.m.Y', strtotime($formDate)) . ') старше действующей редакции согласия (' . date('d.m.Y', strtotime($documentDate)) . ')');
        }
        $status = 'ok';
        $summary = 'Версия согласия в формах актуальна';
        if ($bad) {
            $status = 'warn';
            $summary = 'Версия согласия в формах устарела';
        }
        return SiteCheck::makeCheck('consent_proof', 'Доказательство согласия', $status, $summary, $items,
            'Обновляйте версию согласия в формах при каждой новой редакции и храните архив редакций с датами.');
    }

    /** Галочки согласия на рекламную рассылку. null — таких галочек нет. */
    private static function checkAds(array $scan): ?array
    {
        if (!$scan['ads']) {
            return null;
        }
        $required = false;
        $prechecked = false;
        foreach ($scan['ads'] as $checkbox) {
            if ($checkbox['required']) {
                $required = true;
            }
            if ($checkbox['checked']) {
                $prechecked = true;
            }
        }
        $items = [];
        if ($required) {
            $items[] = SiteCheck::makeItem(false, 'Галочка согласия на рекламу обязательна для отправки формы — согласие на рекламу должно быть добровольным');
        } else {
            $items[] = SiteCheck::makeItem(true, 'Галочка согласия на рекламу необязательная');
        }
        if ($prechecked) {
            $items[] = SiteCheck::makeItem(false, 'Галочка согласия на рекламу отмечена заранее');
        } else {
            $items[] = SiteCheck::makeItem(true, 'Галочка не отмечена заранее');
        }
        if ('' !== $scan['ads_url']) {
            $items[] = SiteCheck::makeItem(true, 'Есть отдельный документ согласия на рекламу');
        } else {
            $items[] = SiteCheck::makeItem(null, 'Ссылки на отдельный документ согласия на рекламу рядом с галочкой не найдено');
        }
        $status = 'ok';
        $summary = 'Согласие на рекламу оформлено отдельно и добровольно';
        if ($required || $prechecked) {
            $status = 'warn';
            $summary = 'Согласие на рекламу получено не добровольно';
        }
        return SiteCheck::makeCheck('ads_consent', 'Согласие на рекламу', $status, $summary, $items,
            'Сделайте отдельную необязательную галочку согласия на рекламу, не отмечайте её заранее и дайте ссылку на отдельный документ (ст. 15 152-ФЗ, ст. 18 закона «О рекламе»).');
    }

    /** Права субъектов и сроки ответа — по тексту политики. null — текста политики нет. */
    private static function checkRights(string $policyText): ?array
    {
        if ('' === $policyText) {
            return null;
        }
        $low = mb_strtolower($policyText);
        $required = [
            'ответ на запрос — 10 рабочих дней'                  => '/10\s*(\(десяти\)\s*)?рабочих дней|десяти рабочих дней/u',
            'уничтожение после отзыва согласия — 30 дней'        => '/30\s*(\(тридцати\)\s*)?дней|тридцати дней/u',
            'право отозвать согласие'                            => '/отзыв|отозва/u',
            'право обжаловать действия в Роскомнадзоре или суде' => '/обжал|роскомнадзор|в суд/u',
        ];
        $items = [];
        $missing = 0;
        foreach ($required as $label => $pattern) {
            if (preg_match($pattern, $low)) {
                $items[] = SiteCheck::makeItem(true, 'Указано: ' . $label);
            } else {
                $missing++;
                $items[] = SiteCheck::makeItem(false, 'Не указано: ' . $label);
            }
        }
        $status = 'ok';
        $summary = 'Права субъектов и сроки описаны';
        if ($missing) {
            $status = 'warn';
            $summary = 'Права и сроки описаны не полностью';
        }
        return SiteCheck::makeCheck('rights', 'Права субъектов и сроки', $status, $summary, $items,
            'Укажите в политике права субъекта и сроки: ответ на запрос — 10 рабочих дней (можно продлить на 5), уточнение — 7 рабочих дней, уничтожение после отзыва согласия — 30 дней.');
    }

    /** Ответственный за обработку и порядок действий при утечке — по тексту политики. null — текста политики нет. */
    private static function checkOrg(string $policyText): ?array
    {
        if ('' === $policyText) {
            return null;
        }
        $low = mb_strtolower($policyText);
        $required = [
            'назначен ответственный за организацию обработки'   => '/ответственн[а-я]*\s+(лиц[оа]\s+)?за\s+(организацию\s+)?обработк/u',
            'уведомление Роскомнадзора об инциденте за 24 часа' => '/24\s*час|двадцати четырёх час|двадцати четырех час|сутки|суток/u',
            'отчёт о расследовании инцидента за 72 часа'        => '/72\s*час|семидесяти двух час/u',
        ];
        $items = [];
        $missing = 0;
        foreach ($required as $label => $pattern) {
            if (preg_match($pattern, $low)) {
                $items[] = SiteCheck::makeItem(true, 'Указано: ' . $label);
            } else {
                $missing++;
                $items[] = SiteCheck::makeItem(false, 'Не указано: ' . $label);
            }
        }
        $status = 'ok';
        $summary = 'Ответственный и порядок действий при утечке описаны';
        if ($missing) {
            $status = 'warn';
            $summary = 'Не описаны ответственный или порядок действий при утечке';
        }
        return SiteCheck::makeCheck('org', 'Ответственный и действия при утечке', $status, $summary, $items,
            'Назначьте ответственного за организацию обработки (ст. 22.1) и опишите в политике уведомление Роскомнадзора об утечке: в течение 24 часов и о результатах расследования — в течение 72 часов (ч. 3.1 ст. 21).');
    }

    /**
     * Реестр операторов Роскомнадзора закрыт капчей — пункт всегда для ручной проверки, но с готовой инструкцией.
     *
     * @param string $innSource Где найден ИНН: '' — передан в проверку, policy — в политике, site:/путь — на странице сайта.
     */
    private static function checkRkn(array $operator, string $innSource): array
    {
        $inn = '';
        if (isset($operator['inn'])) {
            $inn = (string) preg_replace('/\D/', '', (string) $operator['inn']);
        }
        $name = '';
        if (isset($operator['name'])) {
            $name = trim((string) $operator['name']);
        }
        $title = 'Реестр операторов Роскомнадзора';
        if ('' === $inn) {
            return SiteCheck::makeCheck('rkn', $title, 'manual', 'ИНН оператора не найден — проверьте запись в реестре вручную',
                [
                    SiteCheck::makeItem(null, 'ИНН не передан в проверку и не найден ни в политике, ни на страницах сайта (контакты, реквизиты, «О компании», подвал)'),
                    SiteCheck::makeItem(null, 'Реестр на pd.rkn.gov.ru закрыт капчей, поэтому автоматически запись не проверяется'),
                ],
                'Найдите оператора в реестре на pd.rkn.gov.ru → «Реестр операторов». Если записи нет — подайте уведомление на Госуслугах.');
        }
        $who = 'ИНН ' . $inn;
        if ('' !== $name) {
            $who = $name . ', ИНН ' . $inn;
        }
        $whereFound = '';
        if (0 === strpos($innSource, 'site:')) {
            $whereFound = ' (реквизиты найдены на странице сайта ' . substr($innSource, 5) . ')';
        } elseif ('' !== $innSource) {
            $whereFound = ' (реквизиты взяты из политики на сайте)';
        }
        return SiteCheck::makeCheck('rkn', $title, 'manual', 'Запись в реестре автоматически не проверяется',
            [
                SiteCheck::makeItem(null, 'Оператор: ' . $who . $whereFound),
                SiteCheck::makeItem(null, 'Реестр на pd.rkn.gov.ru закрыт капчей, поэтому запись нужно найти вручную'),
            ],
            'Найдите ' . $who . ' в реестре операторов на pd.rkn.gov.ru и сверьте сведения: цели, базы данных, трансграничную передачу, ответственного. Если записи нет — подайте уведомление; об изменениях сообщайте не позднее 15-го числа следующего месяца.');
    }
}
