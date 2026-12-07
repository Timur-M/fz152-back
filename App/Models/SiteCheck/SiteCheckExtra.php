<?php

namespace App\Models\SiteCheck;

/**
 * Дополнительные пункты полной проверки 152-ФЗ, которые смотрят на сайт целиком, а не на одну страницу:
 * формы Битрикс24 (их поля и согласие приходят скриптом), реклама внутри обязательного согласия,
 * получатели данных, которых нет в политике, сторонние скрипты рядом с формами,
 * недопустимые формулировки политики и Telegram-бот.
 */
class SiteCheckExtra
{
    /** Известные сервисы: их скрипты на страницах с формами не считаются подозрительными. */
    private const KNOWN_SCRIPT_HOSTS = '/(^|\.)(tildacdn\.(com|net|ru|pro)|tilda\.(ws|cc|ru)|yandex\.(ru|net|com|st)|yastatic\.net|yandexcloud\.net|mail\.ru|vk\.(com|ru)|userapi\.com|bitrix24\.(ru|com|by|kz)|1c-bitrix\.ru|bitrix\.info|jquery\.com|cloudflare\.com|cdnjs\.cloudflare\.com|jsdelivr\.net|unpkg\.com|googleapis\.com|gstatic\.com|google\.com|recaptcha\.net|googletagmanager\.com|google-analytics\.com|roistat\.com|calltouch\.ru|comagic\.ru|uiscom\.ru|callibri\.ru|jivosite\.com|jivo\.ru|envybox\.io|marquiz\.ru|cloudpayments\.ru|tinkoff\.ru|tbank\.ru|yoomoney\.ru|sberbank\.ru|wordpress\.com|wp\.com|gravatar\.com|w\.org|ckeditor\.com|youtube\.com|vimeo\.com|rutube\.ru|smartcaptcha\.yandexcloud\.net)$/i';

    /** Данные, которые согласие не должно перечислять, если форма их не собирает: название => [в согласии, в полях формы]. */
    private const EXCESS_DATA = [
        'паспортные данные'                     => ['/паспорт/u', '/паспорт/u'],
        'уровень дохода'                        => ['/уров[а-я]* дохода|о доход/u', '/доход|зарплат/u'],
        'дату и место рождения'                 => ['/рождени/u', '/рожден/u'],
        'точное местоположение (GPS, Wi-Fi)'    => ['/местонахожд|геолокац|широта|gps/u', '/адрес|город|гео/u'],
        'идентификаторы устройства (IMEI, MAC)' => ['/imei|udid|адрес mac|mac-адрес/u', '/$^/'],
        'данные третьих лиц'                    => ['/о третьих лицах|которое рекомендовало/u', '/рекоменд|друг/u'],
    ];

    /**
     * Все дополнительные пункты.
     *
     * @return array checks — пункты отчёта, b24 — формы Битрикс24, fields — поля этих форм для общего списка данных
     */
    public static function run(array $pagesHtml, string $baseUrl, string $policyUrl, string $policyText): array
    {
        $b24Forms = self::b24Forms($pagesHtml);
        $documents = self::siteDocuments($pagesHtml, $baseUrl);

        $policyUrls = [];
        if ('' !== $policyUrl) {
            $policyUrls[] = rtrim($policyUrl, '/\\');
        }
        $policyUrls = array_values(array_unique(array_filter(array_merge($policyUrls, $documents['policies']))));
        $policies = self::documentTexts(array_slice($policyUrls, 0, 4));
        if ('' !== $policyUrl && '' !== $policyText) {
            $policies[rtrim($policyUrl, '/\\')] = $policyText;
        }
        $consents = self::documentTexts(array_diff($documents['consents'], $policyUrls));

        $b24Texts = [];
        foreach ($b24Forms as $form) {
            foreach ($form['agreements'] as $agreement) {
                $b24Texts[] = $agreement['text'];
            }
        }
        $checks = array_filter([
            self::checkB24Consent($b24Forms, $policies, $baseUrl),
            self::checkConsentAds($consents, $b24Forms),
            self::checkRecipients($consents, $policies),
            self::checkThirdScripts($pagesHtml, $baseUrl, $b24Forms),
            self::checkPolicyWording($policyText),
            self::checkTelegramBot($pagesHtml, array_merge(array_values($consents), array_values($policies), $b24Texts)),
        ]);

        // Поля форм Битрикс24 — в общий список собираемых данных
        $fieldNames = ['name' => 'имя', 'last-name' => 'фамилия', 'second-name' => 'отчество', 'phone' => 'номер телефона', 'email' => 'адрес электронной почты'];
        $fields = [];
        foreach ($b24Forms as $form) {
            foreach ($form['fields'] as $field) {
                if (isset($fieldNames[$field['type']])) {
                    $fields[] = $fieldNames[$field['type']];
                } else {
                    $fields[] = mb_strtolower(trim($field['label'], " \t*+:"));
                }
            }
        }

        return [
            'checks' => array_values($checks),
            'b24'    => $b24Forms,
            'fields' => array_values(array_unique(array_filter($fields))),
        ];
    }

    // ------------------------------------------------------------ формы Битрикс24

    /**
     * Формы Битрикс24, встроенные скриптом (data-b24-form): поля и согласия читаются из загрузчика формы.
     * Каждая форма: url загрузчика, paths — страницы с формой, fields — [label, type, required],
     * agreements — [label, required, checked, by_submit, title, text], loaded — загрузчик открылся.
     */
    private static function b24Forms(array $pagesHtml): array
    {
        $loaders = [];
        foreach ($pagesHtml as $path => $html) {
            if ('' === $html || !preg_match('/bitrix24|b24form|crm(?:\\\\?\/)form(?:\\\\?\/)loader_/i', $html)) {
                continue;
            }
            // Облако: https://cdn-ru.bitrix24.ru/b123/crm/form/loader_5.js; коробка: https://crm.site.ru/upload/crm/form/loader_25_abc123.js
            if (preg_match_all('~https?:(?:\\\\?/){2}[a-z0-9.-]+(?:(?:\\\\?/)[\w.-]+)*?(?:\\\\?/)crm(?:\\\\?/)form(?:\\\\?/)loader_\d+(?:_[a-z0-9]+)?\.js~i', $html, $matches)) {
                foreach ($matches[0] as $loaderUrl) {
                    $loaders[str_replace('\\/', '/', $loaderUrl)][] = $path;
                }
            }
        }

        $forms = [];
        foreach (array_slice($loaders, 0, SiteCheck::MAX_B24_FORMS, true) as $loaderUrl => $paths) {
            $response = SiteCheckHttp::page($loaderUrl, SiteCheck::BODY_PAGE);
            $source = '';
            if (null !== $response && 200 === $response['status']) {
                $source = $response['body'];
            }

            $fields = [];
            foreach ((array) self::jsonArrayAfterKey($source, 'fields') as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $type = '';
                if (isset($field['type'])) {
                    $type = (string) $field['type'];
                }
                if (in_array($type, ['page', 'layout', 'section', 'br', 'hr'], true)) {
                    continue;
                }
                $label = '';
                if (isset($field['label'])) {
                    $label = trim((string) $field['label']);
                }
                $fields[] = ['label' => $label, 'type' => $type, 'required' => !empty($field['required'])];
            }

            $agreements = [];
            foreach ((array) self::jsonArrayAfterKey($source, 'agreements') as $agreement) {
                if (!is_array($agreement)) {
                    continue;
                }
                $content = [];
                if (isset($agreement['content']) && is_array($agreement['content'])) {
                    $content = $agreement['content'];
                }
                $contentHtml = '';
                if (isset($content['html'])) {
                    $contentHtml = (string) $content['html'];
                } elseif (isset($content['text'])) {
                    $contentHtml = (string) $content['text'];
                }
                $label = '';
                if (isset($agreement['label'])) {
                    $label = trim((string) $agreement['label']);
                }
                $title = '';
                if (isset($content['title'])) {
                    $title = trim((string) $content['title']);
                }
                $agreements[] = [
                    'label'     => $label,
                    'required'  => !empty($agreement['required']),
                    'checked'   => !empty($agreement['checked']),
                    'by_submit' => !empty($agreement['acceptBySubmit']),
                    'title'     => $title,
                    'text'      => SiteCheckText::fragmentText($contentHtml),
                ];
            }

            $forms[] = [
                'url'        => $loaderUrl,
                'paths'      => array_values(array_unique($paths)),
                'fields'     => $fields,
                'agreements' => $agreements,
                'loaded'     => '' !== $source,
            ];
        }
        return $forms;
    }

    /** JSON-массив, который идёт в коде сразу после "ключ":[ — со счётом скобок и учётом строк; null — не найден. */
    private static function jsonArrayAfterKey(string $source, string $key): ?array
    {
        $position = strpos($source, '"' . $key . '":[');
        if (false === $position) {
            return null;
        }
        $start = $position + strlen($key) + 3;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($source);
        for ($j = $start; $j < $length; $j++) {
            $char = $source[$j];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ('\\' === $char) {
                    $escaped = true;
                } elseif ('"' === $char) {
                    $inString = false;
                }
            } elseif ('"' === $char) {
                $inString = true;
            } elseif ('[' === $char) {
                $depth++;
            } elseif (']' === $char) {
                $depth--;
                if (0 === $depth) {
                    $array = json_decode(substr($source, $start, $j - $start + 1), true);
                    if (is_array($array)) {
                        return $array;
                    }
                    return null;
                }
            }
        }
        return null;
    }

    /** «Согласие в формах» для главной, если форма на ней — встроенная форма Битрикс24; null — такой формы нет. */
    public static function consentFromB24(array $b24Forms): ?array
    {
        $homeForms = [];
        foreach ($b24Forms as $form) {
            if (in_array('/', $form['paths'], true) && $form['loaded']) {
                $homeForms[] = $form;
            }
        }
        if (!$homeForms) {
            return null;
        }
        $items = [];
        $status = 'ok';
        foreach ($homeForms as $form) {
            if (!$form['agreements']) {
                $items[] = SiteCheck::makeItem(false, 'Форма заявки Битрикс24: нет галочки согласия на обработку персональных данных');
                $status = 'fail';
                continue;
            }
            foreach ($form['agreements'] as $agreement) {
                if ($agreement['checked']) {
                    $items[] = SiteCheck::makeItem(false, 'Форма заявки Битрикс24: согласие «' . SiteCheckText::cut($agreement['label'], 110) . '» отмечено заранее');
                    $status = 'fail';
                } elseif ($agreement['by_submit']) {
                    $items[] = SiteCheck::makeItem(false, 'Форма заявки Битрикс24: согласие «' . SiteCheckText::cut($agreement['label'], 110) . '» считается данным при нажатии кнопки');
                    $status = 'fail';
                } else {
                    $items[] = SiteCheck::makeItem(true, 'Форма заявки Битрикс24: галочка согласия не отмечена заранее, текст согласия открывается в форме');
                }
            }
        }
        $items[] = SiteCheck::makeItem(null, 'Содержание текста согласия разобрано в пункте «Согласие в форме заявки»');
        $summary = 'Форма собирает данные без действительного согласия';
        if ('ok' === $status) {
            $summary = 'В форме заявки есть галочка согласия';
        }
        return SiteCheck::makeCheck('consent', 'Согласие в формах', $status, $summary, $items,
            'Добавьте в каждую форму чекбокс согласия: не отмеченный по умолчанию и со ссылкой на отдельный документ «Согласие на обработку персональных данных».');
    }

    /** Согласие в форме Битрикс24: чекбокс, состав данных, получатели, ссылка на политику, срок. */
    private static function checkB24Consent(array $b24Forms, array $policyTexts, string $baseUrl): ?array
    {
        if (!$b24Forms) {
            return null;
        }
        $items = [];
        $bad = 0;
        $policiesNormalized = SiteCheckText::normalize(implode(' ', $policyTexts));
        foreach ($b24Forms as $form) {
            $where = implode(', ', $form['paths']);
            if (!$form['loaded']) {
                $items[] = SiteCheck::makeItem(null, 'Форма Битрикс24 на ' . $where . ': загрузчик формы не открылся — проверьте согласие вручную');
                continue;
            }
            $labels = [];
            foreach ($form['fields'] as $field) {
                if ('' !== $field['label']) {
                    $labels[] = $field['label'];
                }
            }
            $fieldsText = 'не определены';
            if ($labels) {
                $fieldsText = implode(', ', array_slice($labels, 0, 10));
            }
            $items[] = SiteCheck::makeItem(null, 'Форма Битрикс24 на ' . $where . '. Поля: ' . $fieldsText);
            $formFields = mb_strtolower(implode(' ', $labels));

            // Согласия на обработку персональных данных (а не, например, на рассылку без текста)
            $personalAgreements = [];
            foreach ($form['agreements'] as $agreement) {
                if ('' !== $agreement['text'] || preg_match('/персональн|соглаш|согласи/u', mb_strtolower($agreement['label']))) {
                    $personalAgreements[] = $agreement;
                }
            }
            if (!$personalAgreements) {
                $items[] = SiteCheck::makeItem(false, 'В форме нет согласия на обработку персональных данных');
                $bad++;
                continue;
            }

            foreach ($personalAgreements as $agreement) {
                if ($agreement['checked']) {
                    $items[] = SiteCheck::makeItem(false, 'Галочка согласия «' . SiteCheckText::cut($agreement['label'], 110) . '» отмечена заранее');
                    $bad++;
                } elseif ($agreement['by_submit']) {
                    $items[] = SiteCheck::makeItem(false, 'Согласие считается данным при нажатии кнопки — нужна отдельная галочка');
                    $bad++;
                } else {
                    $text = 'Галочка согласия не отмечена заранее';
                    if ($agreement['required']) {
                        $text .= ' и обязательна для отправки';
                    }
                    $items[] = SiteCheck::makeItem(true, $text);
                }
                $low = mb_strtolower($agreement['text']);
                if ('' === $low) {
                    continue;
                }

                // Данные, которых форма не собирает
                $excess = [];
                foreach (self::EXCESS_DATA as $label => $patterns) {
                    if (preg_match($patterns[0], $low) && !preg_match($patterns[1], $formFields)) {
                        $excess[] = $label;
                    }
                }
                if ($excess) {
                    $items[] = SiteCheck::makeItem(false, 'Согласие перечисляет данные, которых форма не собирает: ' . implode(', ', $excess) . ' — согласие должно быть конкретным (ч. 1 ст. 9), а данные — не избыточными (ч. 5 ст. 5)');
                    $bad++;
                }

                // Получатели, которых нет в политике
                $organizations = [];
                foreach (self::organizationsIn($agreement['text']) as $key => $name) {
                    if (!self::isInfrastructureOrganization($key) && ('' === $key || false === mb_strpos($policiesNormalized, $key))) {
                        $organizations[] = $name;
                    }
                }
                if ($organizations) {
                    $items[] = SiteCheck::makeItem(false, 'Согласие разрешает передачу данных ' . implode(', ', $organizations) . ', а в политике сайта эти получатели не названы');
                    $bad++;
                }

                // Ссылки на политику внутри текста согласия
                if (preg_match_all('~https?://[^\s"\'<>)]+~u', $agreement['text'], $urlMatches)) {
                    foreach (array_unique($urlMatches[0]) as $link) {
                        $link = rtrim($link, '.,;');
                        if (SiteCheckHttp::hostWithoutWww($link) !== SiteCheckHttp::hostWithoutWww($baseUrl)) {
                            continue;
                        }
                        $response = SiteCheckHttp::page($link, SiteCheck::BODY_DEFAULT);
                        if (null === $response || $response['status'] >= 400) {
                            $text = 'Ссылка на политику в тексте согласия не открывается';
                            if (null !== $response) {
                                $text .= ' (код ' . $response['status'] . ')';
                            }
                            $items[] = SiteCheck::makeItem(false, $text . ': ' . SiteCheckHttp::urlPath($link));
                            $bad++;
                        }
                    }
                }

                if (preg_match('/бессрочн/u', $low)) {
                    $items[] = SiteCheck::makeItem(false, 'Согласие действует бессрочно — укажите конкретный срок (п. 8 ч. 4 ст. 9)');
                    $bad++;
                }
            }
        }
        if ($bad) {
            return SiteCheck::makeCheck('form_consent', 'Согласие в форме заявки', 'fail', 'Текст согласия в форме заявки не соответствует закону', $items,
                'Перепишите текст согласия в настройках формы Битрикс24 (CRM → Формы → Соглашения): только те данные, которые собирает форма, конкретные цели, все получатели с наименованиями и адресами — те же, что в политике, рабочая ссылка на политику на вашем сайте и конкретный срок действия.');
        }
        return SiteCheck::makeCheck('form_consent', 'Согласие в форме заявки', 'ok', 'Согласие в форме заявки оформлено правильно', $items, '');
    }

    // ------------------------------------------------------------ документы сайта

    /**
     * Документы, на которые ссылается сайт: политики, согласия на обработку, согласия на рекламу.
     * Вид определяется по адресу, а если он ничего не говорит — по тексту ссылки. Только свой домен.
     */
    private static function siteDocuments(array $pagesHtml, string $baseUrl): array
    {
        $ownHost = SiteCheckHttp::hostWithoutWww($baseUrl);
        $found = ['policies' => [], 'consents' => [], 'ads' => []];
        $rules = [
            'ads'      => '/реклам|рассылк|rassylk|rassilk|reklam|advert|marketing|newsletter|subscri/u',
            'policies' => '/privacy|policy|politik|политик|konfiden|конфиденц/u',
            'consents' => '/soglas|согласи|consent|agree/u',
        ];
        foreach ($pagesHtml as $html) {
            if ('' === $html) {
                continue;
            }
            $dom = SiteCheckText::loadDom($html);
            foreach ($dom->getElementsByTagName('a') as $link) {
                $href = trim($link->getAttribute('href'));
                if ('' === $href || 0 === strpos($href, '#') || preg_match('/^(mailto|tel|javascript):/i', $href)) {
                    continue;
                }
                $url = (string) strtok(SiteCheckHttp::absoluteUrl($href, rtrim($baseUrl, '/') . '/'), '#');
                if (SiteCheckHttp::hostWithoutWww($url) !== $ownHost) {
                    continue;
                }
                $path = mb_strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
                if ('' === trim($path, '/') || preg_match('/cookie|куки/u', $path)) {
                    continue;
                }
                $text = mb_strtolower(trim($link->textContent));
                $type = '';
                foreach ([$path, $text] as $signature) {
                    foreach ($rules as $ruleType => $pattern) {
                        if (preg_match($pattern, $signature)) {
                            $type = $ruleType;
                            break 2;
                        }
                    }
                }
                if ('' === $type || preg_match('/cookie|куки/u', $text)) {
                    continue;
                }
                $found[$type][rtrim($url, '/\\')] = true;
            }
        }
        foreach ($found as $type => $urls) {
            $limit = 4;
            if ('consents' === $type) {
                $limit = 6;
            }
            $found[$type] = array_slice(array_keys($urls), 0, $limit);
        }
        return $found;
    }

    /** Тексты документов: [url => текст]. Формы, шапка, меню и подвал — не текст документа, их убираем. */
    private static function documentTexts(array $urls): array
    {
        $texts = [];
        foreach ($urls as $url) {
            $response = SiteCheckHttp::page($url);
            if (null !== $response && 200 === $response['status']) {
                $html = (string) preg_replace('#<(form|header|footer|nav)\b[^>]*>.*?</\1>#is', ' ', $response['body']);
                $texts[$url] = SiteCheckText::plain($html);
            }
        }
        return $texts;
    }

    /** Организации, названные в тексте: [ключ для сравнения => «ООО «Название»»]. */
    private static function organizationsIn(string $text): array
    {
        $organizations = [];
        $shortForms = [
            'Общество с ограниченной ответственностью' => 'ООО',
            'Акционерное общество'                     => 'АО',
            'Публичное акционерное общество'           => 'ПАО',
        ];
        if (preg_match_all('/\b(ООО|АО|ПАО|ЗАО|НАО|Общество с ограниченной ответственностью|Акционерное общество|Публичное акционерное общество)\s*[«"“„]+\s*([^»"”“]{2,40}?)\s*[»"”“]/u', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $form = $match[1];
                if (isset($shortForms[$form])) {
                    $form = $shortForms[$form];
                }
                $name = trim($match[2]);
                $organizations[SiteCheckText::normalize($name)] = $form . ' «' . $name . '»';
            }
        }
        return $organizations;
    }

    /** Подрядчики, которые обычно упоминаются как инфраструктура, — их отсутствие в политике не считается. */
    private static function isInfrastructureOrganization(string $key): bool
    {
        return (bool) preg_match('/тильда|tilda|битрикс|bitrix|1с|яндексоблако|selectel|селектел|рег\.?ру|regru|timeweb|таймвеб|beget|бегет/u', $key);
    }

    // ------------------------------------------------------------ пункты по документам

    /** Реклама и передача партнёрам «для информирования об услугах» внутри обязательного согласия на обработку. */
    private static function checkConsentAds(array $consentTexts, array $b24Forms): ?array
    {
        $documents = $consentTexts;
        foreach ($b24Forms as $form) {
            foreach ($form['agreements'] as $agreement) {
                if ($agreement['required'] && '' !== $agreement['text']) {
                    $documents['Форма Битрикс24 (' . implode(', ', $form['paths']) . ')'] = $agreement['text'];
                }
            }
        }
        $items = [];
        foreach ($documents as $where => $text) {
            $low = mb_strtolower($text);
            // Само согласие на рекламу — не нарушение
            if (!preg_match('/согласи/u', $low) || preg_match('/^(?:(?!обработк).)*на (получение )?реклам/us', mb_substr($low, 0, 300))) {
                continue;
            }
            $what = [];
            if (preg_match('/реклам[а-я]* (и информационн[а-я]* )?(рассылк|сообщени|информаци)|маркетингов[а-я]* активност/u', $low)) {
                $what[] = 'рекламные рассылки';
            }
            if (preg_match('/(партн[её]р|банк)[^.;]{0,160}информировани[а-я]* об услугах|информировани[а-я]* об услугах[^.;]{0,80}(партн[её]р|банк)/u', $low)) {
                $what[] = 'передачу данных партнёру для информирования о его услугах';
            }
            if ($what) {
                $name = $where;
                if (0 === strpos($where, 'http')) {
                    $name = SiteCheckHttp::urlPath($where);
                }
                $items[] = SiteCheck::makeItem(false, $name . ': согласие на обработку включает ' . implode(' и ', $what));
            }
        }
        if (!$items) {
            return null;
        }
        $items[] = SiteCheck::makeItem(null, 'Если без этого согласия заявку отправить нельзя, посетитель вынужден соглашаться на рекламу — такое согласие не является свободным');
        return SiteCheck::makeCheck('consent_ads', 'Реклама в обязательном согласии', 'fail', 'Обязательное согласие на обработку включает рекламу', $items,
            'Уберите рекламные рассылки и передачу данных партнёрам «для информирования об услугах» из согласия, без которого нельзя отправить форму. Для рекламы — отдельная необязательная галочка и отдельный текст согласия (ч. 1 ст. 9 152-ФЗ, ч. 1 ст. 18 закона «О рекламе»).');
    }

    /** Получатели из согласий, которых нет ни в одной политике; несколько политик с разными контактами. */
    private static function checkRecipients(array $consentTexts, array $policyTexts): ?array
    {
        if (!$policyTexts) {
            return null;
        }
        $policiesNormalized = SiteCheckText::normalize(implode(' ', $policyTexts));
        $items = [];
        foreach ($consentTexts as $url => $text) {
            $missing = [];
            foreach (self::organizationsIn($text) as $key => $name) {
                if (!self::isInfrastructureOrganization($key) && ('' === $key || false === mb_strpos($policiesNormalized, $key))) {
                    $missing[] = $name;
                }
            }
            if ($missing) {
                $items[] = SiteCheck::makeItem(false, SiteCheckHttp::urlPath($url) . ': согласие называет получателей, которых нет в политике: ' . implode(', ', $missing));
            }
        }
        if (count($policyTexts) > 1) {
            $emails = [];
            foreach ($policyTexts as $url => $text) {
                // Адреса конструкторов сайтов в подвале — не контакт оператора
                $cleanText = (string) preg_replace('/[\w.+-]+@1c-bitrix\.ru|[\w.+-]+@tilda\.\w+/i', '', $text);
                if (preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+/u', $cleanText, $match)) {
                    $emails[SiteCheckHttp::urlPath($url)] = strtolower($match[0]);
                }
            }
            if (count(array_unique($emails)) > 1) {
                $list = [];
                foreach ($emails as $path => $email) {
                    $list[] = $path . ' — ' . $email;
                }
                $items[] = SiteCheck::makeItem(false, 'На сайте несколько политик с разными контактами оператора: ' . implode('; ', $list) . '. Посетитель не поймёт, какая действует');
            }
        }
        if (!$items) {
            return null;
        }
        return SiteCheck::makeCheck('recipients', 'Получатели данных и единая политика', 'warn', 'Согласия и политика расходятся в том, кому передаются данные', $items,
            'Перечислите в политике всех, кому передаются данные по согласиям (наименование, адрес, цель), и оставьте на сайте одну действующую политику — или явно укажите, к какому разделу сайта относится каждая.');
    }

    /** Сторонние скрипты с неизвестных серверов на страницах, где есть формы. */
    private static function checkThirdScripts(array $pagesHtml, string $baseUrl, array $b24Forms): ?array
    {
        $ownHost = SiteCheckHttp::hostWithoutWww($baseUrl);
        $b24Paths = [];
        foreach ($b24Forms as $form) {
            foreach ($form['paths'] as $path) {
                $b24Paths[$path] = true;
            }
        }
        $found = [];
        foreach ($pagesHtml as $path => $html) {
            if ('' === $html || (false === stripos($html, '<form') && empty($b24Paths[$path]))) {
                continue;
            }
            if (!preg_match_all('~<script\b[^>]*\bsrc=["\']?((?:https?:)?//[^"\'\s>]+)~i', $html, $matches)) {
                continue;
            }
            foreach ($matches[1] as $source) {
                if (0 === strpos($source, '//')) {
                    $source = 'https:' . $source;
                }
                $host = SiteCheckHttp::hostWithoutWww($source);
                $isOwn = $host === $ownHost || preg_match('/(^|\.)' . preg_quote($ownHost, '/') . '$/', $host);
                if ('' === $host || $isOwn || preg_match(self::KNOWN_SCRIPT_HOSTS, $host)) {
                    continue;
                }
                $found[$host][$path] = true;
            }
        }
        if (!$found) {
            return null;
        }
        $items = [];
        foreach (array_slice($found, 0, 5, true) as $host => $paths) {
            $items[] = SiteCheck::makeItem(false, $host . ' — подключён на страницах с формами: ' . implode(', ', array_slice(array_keys($paths), 0, 4)));
        }
        $items[] = SiteCheck::makeItem(null, 'Скрипт с чужого сервера выполняется с теми же правами, что и код сайта: он видит всё, что посетитель вводит в форму, и может отправить это куда угодно. Если сервер скрипта взломают или владелец сменит код, данные утекут');
        return SiteCheck::makeCheck('third_scripts', 'Сторонние скрипты рядом с формами', 'warn', 'На страницах с формами подключены скрипты с неизвестных серверов', $items,
            'Выясните, кто и зачем подключил эти скрипты. Если они нужны — скачайте файл и разместите на своём сервере или в CDN конструктора, а владельца сервиса укажите в политике как обработчика. Если не нужны — удалите.');
    }

    /** Недопустимые формулировки в политике. */
    private static function checkPolicyWording(string $policyText): ?array
    {
        $low = mb_strtolower($policyText);
        if ('' === $low) {
            return null;
        }
        $items = [];
        if (preg_match('/безоговорочн[а-я]* согласи|использовани[ея] сайта[^.]{0,60}означает[^.]{0,30}согласи|(?:используя|продолжая (?:использовать|пользоваться))[^.]{0,30}сайт[^.]{0,60}(?:соглас|принимаете)/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Политика считает согласием само пользование сайтом или заключение договора («безоговорочное согласие»). Согласие должно быть отдельным, конкретным и сознательным (ч. 1 ст. 9) — такая фраза его не заменяет');
        }
        if (preg_match('/не\s+нес[её]т\s+ответственност[а-я]*\s+за\s+действия\s+третьих\s+лиц/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Оператор снимает с себя ответственность за действия подрядчиков. По ч. 5 ст. 6 152-ФЗ за обработчика перед субъектом отвечает оператор');
        }
        if (preg_match('/в течение\s+10\s*(?:\(десяти\)\s*)?дней/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Срок указан как «10 дней» — по ст. 20 152-ФЗ это 10 рабочих дней');
        }
        if (preg_match_all('/[^.;:]{0,160}72\s*час[а-я]*/u', $low, $matches)) {
            foreach ($matches[0] as $clause) {
                if (!preg_match('/роскомнадзор|уполномоченн|ркн/u', $clause)) {
                    $items[] = SiteCheck::makeItem(false, 'Срок 72 часа в политике относится не к Роскомнадзору. По ч. 3.1 ст. 21: в течение 24 часов — уведомление в Роскомнадзор об инциденте, в течение 72 часов — в Роскомнадзор же о результатах расследования');
                    break;
                }
            }
        }
        if (!$items) {
            return null;
        }
        return SiteCheck::makeCheck('policy_wording', 'Формулировки политики', 'warn', 'В политике есть формулировки, противоречащие закону', $items,
            'Исправьте эти фразы в политике. Проверяющий читает политику целиком: одна такая формулировка показывает, что документ составлен по шаблону и не отражает реальную обработку.');
    }

    /** Сбор заявок через Telegram-бот. */
    private static function checkTelegramBot(array $pagesHtml, array $texts): ?array
    {
        $bots = [];
        $all = implode(' ', $texts);
        foreach ($pagesHtml as $html) {
            $all .= ' ' . $html;
        }
        if (preg_match_all('~(?:t\.me|telegram\.me)/([a-z0-9_]{3,40}bot)\b|чат-бот[а-я]*\s+@?([a-z0-9_]{3,40}bot)\b|@([a-z0-9_]{3,40}_bot)\b~iu', $all, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $name = '';
                if (!empty($match[1])) {
                    $name = $match[1];
                } elseif (!empty($match[2])) {
                    $name = $match[2];
                } elseif (!empty($match[3])) {
                    $name = $match[3];
                }
                if ('' !== $name) {
                    $bots[strtolower($name)] = true;
                }
            }
        }
        if (!$bots) {
            return null;
        }
        $items = [
            SiteCheck::makeItem(null, 'Найден Telegram-бот: @' . implode(', @', array_slice(array_keys($bots), 0, 3))),
            SiteCheck::makeItem(null, 'Всё, что пользователь пишет боту, сначала попадает на серверы Telegram за рубежом. Если бот собирает имя, телефон или анкету — это первичный сбор данных россиян не в российской базе и трансграничная передача'),
        ];
        return SiteCheck::makeCheck('tg_bot', 'Заявки через Telegram-бот', 'manual', 'Проверьте, какие данные собирает Telegram-бот', $items,
            'Если бот собирает персональные данные, перенесите анкету в форму на сайте или в мини-приложение, которое сохраняет данные сразу в российскую базу. В политике и согласии укажите Telegram и трансграничную передачу, подайте уведомление в Роскомнадзор (ст. 12 152-ФЗ).');
    }
}
