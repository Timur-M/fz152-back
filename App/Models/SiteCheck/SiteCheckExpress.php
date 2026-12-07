<?php

namespace App\Models\SiteCheck;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Exception;

/**
 * Экспресс-проверка 152-ФЗ по главной странице (5 пунктов).
 * HTML смотрится так, как его получает браузер до выполнения скриптов:
 * ссылка на политику, формы и чекбоксы согласия, cookie-баннер, счётчики и иностранные сервисы, HTTPS.
 * Пункты согласия, иностранных сервисов и HTTPS полная проверка повторяет на внутренних страницах.
 */
class SiteCheckExpress
{
    /** Иностранные сервисы: строка в HTML => [название, fail — передаёт персональные данные, warn — передаёт IP-адреса]. */
    public const FOREIGN_SERVICES = [
        'google-analytics.com'  => ['Google Analytics', 'fail'],
        'googletagmanager.com'  => ['Google Tag Manager / gtag.js', 'fail'],
        'connect.facebook.net'  => ['Meta Pixel (Facebook)', 'fail'],
        'analytics.tiktok.com'  => ['TikTok Pixel', 'fail'],
        'static.hotjar.com'     => ['Hotjar', 'fail'],
        'clarity.ms'            => ['Microsoft Clarity', 'fail'],
        'js.hs-scripts.com'     => ['HubSpot', 'fail'],
        'widget.intercom.io'    => ['Intercom', 'fail'],
        'embed.tawk.to'         => ['Tawk.to', 'fail'],
        'fonts.googleapis.com'  => ['Google Fonts', 'warn'],
        'fonts.gstatic.com'     => ['Google Fonts', 'warn'],
        'google.com/recaptcha'  => ['Google reCAPTCHA', 'warn'],
        'gstatic.com/recaptcha' => ['Google reCAPTCHA', 'warn'],
        'recaptcha.net'         => ['Google reCAPTCHA', 'warn'],
        'youtube.com/embed'     => ['Видео YouTube', 'warn'],
        'youtube-nocookie.com'  => ['Видео YouTube', 'warn'],
        'maps.googleapis.com'   => ['Google Maps', 'warn'],
        'google.com/maps/embed' => ['Google Maps', 'warn'],
        'ajax.googleapis.com'   => ['Библиотеки с серверов Google', 'warn'],
    ];

    /** Счётчики и пиксели, которые должны загружаться только после согласия на cookie: строка в HTML => название. */
    public const TRACKERS = [
        'mc.yandex.ru/metrika'    => 'Яндекс Метрика',
        'mc.yandex.ru/watch'      => 'Яндекс Метрика',
        'top-fwz1.mail.ru'        => 'Top.Mail.Ru',
        'vk.com/js/api/openapi'   => 'Пиксель VK',
        'vk.ru/js/api/openapi'    => 'Пиксель VK',
        'googletagmanager.com'    => 'Google Tag Manager / gtag.js',
        'google-analytics.com'    => 'Google Analytics',
        'connect.facebook.net'    => 'Meta Pixel',
        'analytics.tiktok.com'    => 'TikTok Pixel',
        'static.hotjar.com'       => 'Hotjar',
        'clarity.ms'              => 'Microsoft Clarity',
        'cloud.roistat.com'       => 'Roistat',
        'mod.calltouch.ru'        => 'Calltouch',
        'calltouch.ru/mod'        => 'Calltouch',
        'app.comagic.ru'          => 'CoMagic / UIS',
        'app.uiscom.ru'           => 'CoMagic / UIS',
        'cdn.callibri.ru'         => 'Callibri',
        'vk.com/rtrg'             => 'Пиксель VK',
        'top-fwz1.mail.ru/js'     => 'Top.Mail.Ru',
        'crm/site_button/loader'  => 'Виджет Битрикс24',
    ];

    /** Хосты известных сервисов — их скрипты не считаются «неизвестными». */
    private const KNOWN_HOSTS = '/(^|\.)(yandex\.(ru|net|com)|yastatic\.net|mail\.ru|vk\.com|vk\.ru|userapi\.com|roistat\.com|calltouch\.ru|comagic\.ru|uiscom\.ru|callibri\.ru|google\.com|googletagmanager\.com|google-analytics\.com|gstatic\.com|googleapis\.com|w3\.org|schema\.org|jquery\.com|cloudflare\.com|jsdelivr\.net|unpkg\.com)$/i';

    /** Порядок состояний счётчика: при нескольких местах загрузки берётся худшее. */
    private const STATE_RANK = ['gated' => 1, 'unknown' => 2, 'immediate' => 3];

    /**
     * Экспресс-проверка.
     *
     * @param string     $url        Адрес или домен сайта.
     * @param array|null $prefetched Уже скачанная главная (url, body) — полная проверка передаёт свою копию страницы.
     * @return array host, finalUrl, score, checkedAt, durationMs, checks
     */
    public static function run(string $url, ?array $prefetched): array
    {
        $host = SiteCheckHttp::normalizeHost($url);
        $started = microtime(true);

        $finalUrl = null;
        $body = '';
        if (null !== $prefetched && '' !== $prefetched['url'] && '' !== trim($prefetched['body'])) {
            $finalUrl = $prefetched['url'];
            $body = $prefetched['body'];
        }
        if (null === $finalUrl) {
            foreach (['https', 'http'] as $scheme) {
                try {
                    $response = SiteCheckHttp::fetch($scheme . '://' . $host . '/', false, SiteCheck::BODY_HOME);
                    $finalUrl = $response['url'];
                    $body = $response['body'];
                    break;
                } catch (SiteCheckException $exception) {
                    throw $exception;
                } catch (Exception $exception) {
                    continue;
                }
            }
        }
        if (null === $finalUrl) {
            throw new SiteCheckException('Сайт не отвечает');
        }
        if ('' === trim($body)) {
            throw new SiteCheckException('Сайт вернул пустую страницу');
        }

        $dom = SiteCheckText::loadDom($body);
        $trackers = [];
        foreach (self::TRACKERS as $needle => $name) {
            if (false !== stripos($body, $needle)) {
                $trackers[] = $name;
            }
        }
        $checks = [
            self::checkPolicy($dom, $finalUrl, $trackers),
            self::checkConsent($dom),
            self::checkCookies($body, $dom),
            self::checkForeign($body),
            self::checkHttps($finalUrl, $dom),
        ];

        // ok — 2 балла, warn — 1, fail — 0; «проверить вручную» в оценку не входит
        $points = ['ok' => 2, 'warn' => 1, 'fail' => 0];
        $sum = 0;
        $count = 0;
        foreach ($checks as $check) {
            if (isset($points[$check['status']])) {
                $sum += $points[$check['status']];
                $count++;
            }
        }
        return [
            'host'       => SiteCheckHttp::hostToUtf8($host),
            'finalUrl'   => $finalUrl,
            'score'      => (int) round(100 * $sum / (2 * max(1, $count))),
            'checkedAt'  => SiteCheck::formatDate(SiteCheck::DATE_FORMAT),
            'durationMs' => (int) ((microtime(true) - $started) * 1000),
            'checks'     => $checks,
        ];
    }

    // ------------------------------------------------------------ политика

    /**
     * Ссылка на политику: [text, url] или null.
     * Сначала явные «политика / конфиденциальность», затем «обработка персональных данных».
     * Ссылки на cookie-политику и документ согласия политикой не считаются. Страница на своём домене
     * важнее копии в Google Docs и т. п. (такие ссылки часто стоят в cookie-баннере конструктора).
     */
    public static function findPolicyLink(DOMDocument $dom, string $baseUrl): ?array
    {
        $ownHost = preg_replace('/^www\./', '', (string) parse_url($baseUrl, PHP_URL_HOST));
        $best = null;
        $bestRank = 99;
        $patterns = ['/политик|конфиденциальн|privacy|policy/u', '/персональн|personal/u'];
        foreach ($patterns as $patternIndex => $pattern) {
            foreach ($dom->getElementsByTagName('a') as $link) {
                $href = trim($link->getAttribute('href'));
                if ('' === $href || 0 === strpos($href, '#') || preg_match('/^(mailto|tel|javascript):/i', $href)) {
                    continue;
                }
                $signature = mb_strtolower(trim($link->textContent) . ' ' . $href);
                if (!preg_match($pattern, $signature) || preg_match('/cookie|куки|согласи|consent|soglasi/u', $signature)) {
                    continue;
                }
                $url = SiteCheckHttp::absoluteUrl($href, rtrim($baseUrl, '/') . '/');
                $linkHost = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
                if ($linkHost === $ownHost) {
                    $hostRank = 0;
                } elseif (preg_match('/docs\.google|drive\.google|yadi\.sk|disk\.yandex|dropbox/', $linkHost)) {
                    $hostRank = 2;
                } else {
                    $hostRank = 1;
                }
                $rank = $patternIndex + 2 * $hostRank;
                if ($rank < $bestRank) {
                    $bestRank = $rank;
                    $best = ['text' => trim($link->textContent), 'url' => $url];
                }
            }
        }
        return $best;
    }

    private static function checkPolicy(DOMDocument $dom, string $baseUrl, array $trackers): array
    {
        $title = 'Политика обработки персональных данных';
        $advice = 'Опубликуйте политику обработки персональных данных и поставьте ссылку на неё в подвал и рядом с каждой формой.';
        $found = self::findPolicyLink($dom, $baseUrl);
        if (null === $found) {
            return SiteCheck::makeCheck('policy', $title, 'fail', 'Ссылка на политику не найдена на главной странице',
                [SiteCheck::makeItem(false, 'Нет ссылки с текстом «Политика конфиденциальности» или «Обработка персональных данных»')], $advice);
        }
        $items = [SiteCheck::makeItem(true, 'Ссылка найдена: «' . mb_substr($found['text'], 0, 80) . '»')];

        // Политику открываем, только если она на том же домене
        if (parse_url($found['url'], PHP_URL_HOST) !== parse_url($baseUrl, PHP_URL_HOST)) {
            $items[] = SiteCheck::makeItem(null, 'Политика размещена на другом домене — проверьте её вручную');
            return SiteCheck::makeCheck('policy', $title, 'warn', 'Политика опубликована на внешнем ресурсе', $items, $advice);
        }
        try {
            $response = SiteCheckHttp::fetch($found['url'], false, SiteCheck::BODY_PAGE);
            $response = SiteCheckPdf::convertResponse($response, $found['url'], SiteCheck::BODY_PAGE);
            $status = $response['status'];
            $body = $response['body'];
        } catch (Exception $exception) {
            $status = 0;
            $body = '';
        }
        if ($status >= 400 || 0 === $status) {
            $text = 'Страница политики не открывается';
            if ($status) {
                $text .= ' (код ' . $status . ')';
            }
            $items[] = SiteCheck::makeItem(false, $text);
            return SiteCheck::makeCheck('policy', $title, 'fail', 'Ссылка на политику ведёт на несуществующую страницу', $items, $advice);
        }

        $plain = SiteCheckText::plain($body);
        $low = mb_strtolower($plain);
        if ('consent' === SiteCheckText::documentKind($plain)) {
            $items[] = SiteCheck::makeItem(false, 'По ссылке открывается не политика, а текст согласия на обработку персональных данных — политики на сайте фактически нет');
            $template = SiteCheckText::foreignTemplate($plain);
            if ('' !== $template) {
                $items[] = SiteCheck::makeItem(false, 'Текст похож на чужой шаблон: «…' . mb_substr($template, 0, 140) . '…»');
            }
            return SiteCheck::makeCheck('policy', $title, 'fail', 'Политика не опубликована: по ссылке «' . mb_substr($found['text'], 0, 60) . '» лежит другой документ', $items,
                'Опубликуйте отдельную политику обработки персональных данных (ст. 18.1 152-ФЗ), а текст согласия оставьте отдельным документом для галочек в формах.');
        }

        $hasIssue = false;
        if (!preg_match('/cookie|куки/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'Политика не упоминает cookie');
            $hasIssue = true;
        }
        if (!preg_match('/срок/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'В политике не указаны сроки хранения данных');
            $hasIssue = true;
        }
        if (in_array('Яндекс Метрика', $trackers, true) && !preg_match('/метрик/u', $low)) {
            $items[] = SiteCheck::makeItem(false, 'На сайте стоит Яндекс Метрика, но политика её не упоминает');
            $hasIssue = true;
        }
        if ($hasIssue) {
            return SiteCheck::makeCheck('policy', $title, 'warn', 'Политика опубликована, но не соответствует сайту полностью', $items,
                'Опишите в политике все поля форм, cookie, счётчики и сроки хранения данных.');
        }
        $items[] = SiteCheck::makeItem(true, 'Политика открывается и упоминает cookie и сроки хранения');
        return SiteCheck::makeCheck('policy', $title, 'ok', 'Политика опубликована и доступна', $items,
            'Опишите в политике все поля форм, cookie, счётчики и сроки хранения данных.');
    }

    // ------------------------------------------------------------ согласие в формах

    /** Понятное имя формы: кнопка или заголовок и собираемые поля — чтобы владелец нашёл её на странице. */
    private static function formLabel(DOMXPath $xpath, DOMElement $form, int $number): string
    {
        $button = '';
        foreach ($xpath->query('.//button|.//input[@type="submit"]', $form) as $element) {
            if ('input' === $element->nodeName) {
                $button = $element->getAttribute('value');
            } else {
                $button = $element->textContent;
            }
            $button = trim(preg_replace('/\s+/u', ' ', $button));
            if ('' !== $button) {
                break;
            }
        }
        if ('' === $button) {
            foreach ($xpath->query('.//*[self::h2 or self::h3 or self::h4 or self::legend or contains(@class,"title")]', $form) as $heading) {
                $button = trim(preg_replace('/\s+/u', ' ', $heading->textContent));
                if ('' !== $button) {
                    break;
                }
            }
        }

        $fieldMap = [
            '/mail/'                       => 'email',
            '/tel|phone/'                  => 'телефон',
            '/fio|name|имя/u'              => 'имя',
            '/address|adres|city|street/'  => 'адрес',
            '/comment|message|text|вопрос/u' => 'сообщение',
            '/file|resume|cv/'             => 'файл',
        ];
        $fields = [];
        foreach ($xpath->query('.//input|.//textarea', $form) as $input) {
            $type = strtolower($input->getAttribute('type'));
            if (in_array($type, ['hidden', 'submit', 'button', 'checkbox', 'radio'], true)) {
                continue;
            }
            $textareaMark = '';
            if ('textarea' === $input->nodeName) {
                $textareaMark = 'message';
            }
            $signature = mb_strtolower($type . ' ' . $input->getAttribute('name') . ' ' . $input->getAttribute('placeholder') . ' ' . $textareaMark);
            foreach ($fieldMap as $pattern => $label) {
                if (preg_match($pattern, $signature)) {
                    $fields[$label] = true;
                    break;
                }
            }
        }

        if ('' !== $button) {
            $name = '«' . mb_substr($button, 0, 50) . '»';
        } else {
            $name = '№' . ($number + 1);
        }
        $label = 'Форма ' . $name;
        if ($fields) {
            $label .= ' (поля: ' . implode(', ', array_keys($fields)) . ')';
        }
        return $label;
    }

    /** «Согласие в формах»: в каждой форме с персональными данными — не отмеченный заранее чекбокс и отдельный документ согласия. */
    public static function checkConsent(DOMDocument $dom): array
    {
        $title = 'Согласие в формах';
        $advice = 'Добавьте в каждую форму чекбокс согласия: не отмеченный по умолчанию и со ссылкой на отдельный документ «Согласие на обработку персональных данных».';
        $xpath = new DOMXPath($dom);
        $forms = [];
        foreach ($dom->getElementsByTagName('form') as $form) {
            // Форма входа (email + пароль) данные не собирает, а сверяет с уже данными при регистрации — согласие не нужно
            $passwords = $xpath->query('.//input[@type="password"]', $form);
            $personalFields = $xpath->query('.//input[@type="password"][@autocomplete="new-password"] | .//input[@type="tel"] | .//input[(contains(@name,"name") and not(contains(@name,"user"))) or contains(@name,"phone") or contains(@name,"fio") or (contains(@autocomplete,"name") and not(contains(@autocomplete,"user"))) or contains(@autocomplete,"tel")]', $form);
            if ($passwords->length && !$personalFields->length) {
                continue;
            }
            $collectsData = false;
            foreach ($xpath->query('.//input|.//textarea', $form) as $input) {
                $signature = strtolower($input->getAttribute('type') . ' ' . $input->getAttribute('name') . ' ' . $input->getAttribute('autocomplete') . ' ' . $input->getAttribute('placeholder'));
                if (preg_match('/email|tel|phone|name|fio|имя|телефон|почт/u', $signature) && !preg_match('/search|^hidden|captcha/', $signature)) {
                    $collectsData = true;
                    break;
                }
            }
            if ($collectsData) {
                $forms[] = $form;
            }
        }
        if (!$forms) {
            return SiteCheck::makeCheck('consent', $title, 'ok', 'На главной странице нет форм, собирающих персональные данные',
                [SiteCheck::makeItem(null, 'Формы на других страницах (контакты, корзина) проверяются в полной проверке')],
                'Проверьте формы на остальных страницах сайта.');
        }

        $items = [];
        $worst = 'ok';
        foreach (array_slice($forms, 0, SiteCheck::EXPRESS_MAX_FORMS) as $number => $form) {
            $label = self::formLabel($xpath, $form, $number);
            $boxes = $xpath->query('.//input[@type="checkbox"]', $form);
            $links = [];
            foreach ($xpath->query('.//a', $form) as $link) {
                $links[] = mb_strtolower($link->textContent . ' ' . $link->getAttribute('href'));
            }
            $links = implode(' ', $links);

            if (0 === $boxes->length) {
                $text = $label . ': нет чекбокса согласия на обработку персональных данных';
                if (preg_match('/нажимая|отправляя|продолжая|нажатием/u', mb_strtolower($form->textContent))) {
                    $text .= ' — только фраза «Нажимая кнопку…», это не отдельное согласие';
                }
                $items[] = SiteCheck::makeItem(false, $text);
                $worst = 'fail';
                continue;
            }

            $prechecked = false;
            foreach ($boxes as $box) {
                $parentText = '';
                if ($box->parentNode) {
                    $parentText = $box->parentNode->textContent;
                }
                $around = mb_strtolower($box->getAttribute('name') . ' ' . $box->getAttribute('id') . ' ' . $parentText);
                if (preg_match('/remember|запомн/u', $around)) {
                    continue; // «Запомнить меня» — не согласие
                }
                if ($box->hasAttribute('checked')) {
                    $prechecked = true;
                }
            }

            if ($prechecked) {
                $items[] = SiteCheck::makeItem(false, $label . ': чекбокс согласия отмечен заранее — такое согласие недействительно');
                $worst = 'fail';
            } elseif (!preg_match('/согласи|consent|soglasi/u', $links)) {
                $items[] = SiteCheck::makeItem(false, $label . ': согласие не оформлено отдельным документом — ссылка ведёт на политику или её нет');
                if ('fail' !== $worst) {
                    $worst = 'warn';
                }
            } else {
                $items[] = SiteCheck::makeItem(true, $label . ': чекбокс не отмечен заранее и ведёт на отдельный документ согласия');
            }
        }
        $summaries = [
            'ok'   => 'Согласие оформлено правильно',
            'warn' => 'Согласие не оформлено отдельным документом',
            'fail' => 'Формы собирают данные без действительного согласия',
        ];
        return SiteCheck::makeCheck('consent', $title, $worst, $summaries[$worst], $items, $advice);
    }

    // ------------------------------------------------------------ cookie-баннер и счётчики

    private static function checkCookies(string $html, DOMDocument $dom): array
    {
        $title = 'Cookie-баннер и счётчики';
        $defaultAdvice = 'Подключите cookie-баннер и загружайте счётчики только после того, как посетитель нажмёт «Принять».';
        $states = self::trackerStates($dom, $html);
        $hasBanner = (bool) preg_match('/cookie-?consent|cookieconsent|cookie-?notice|cookie-?banner|cookie-law|complianz|cookiebot|cookieyes|cookie-?bar|gdpr-cookie|cookies?-?enabler|cookie_?alarm|cookie[-_]?(?:modal|popup|warning|info|accept|agree|policy-?block)|(?:используем|используются|использует|применяем)\s+(?:файлы\s+)?(?:cookie|куки)|файл[а-я]*\s+(?:cookie|куки)/iu', $html);
        $prechecked = self::precheckedAnalytics($dom);
        $implied = self::impliedConsent($html);

        $items = [];
        $immediate = [];
        $unknown = [];
        foreach ($states as $name => $state) {
            if ('immediate' === $state) {
                $immediate[] = $name;
                $items[] = SiteCheck::makeItem(false, $name . ': загружается сразу при открытии страницы, до выбора в cookie-баннере');
            } elseif ('gated' === $state) {
                $items[] = SiteCheck::makeItem(true, $name . ': загружается только после согласия');
            } else {
                $unknown[] = $name;
                $items[] = SiteCheck::makeItem(null, $name . ': код найден, но по коду страницы нельзя точно сказать, ждёт ли он согласия');
            }
        }
        if (!$hasBanner) {
            $bannerOk = null;
            if ($states) {
                $bannerOk = false;
            }
            $items[] = SiteCheck::makeItem($bannerOk, 'Cookie-баннера на сайте нет');
        } elseif ('' !== $implied) {
            $items[] = SiteCheck::makeItem(false, 'Баннер есть, но только информирует: согласием считается само пользование сайтом («' . $implied . '»), кнопки отказа нет — это не согласие');
        } else {
            $items[] = SiteCheck::makeItem(true, 'Cookie-баннер найден');
        }
        if ('' !== $prechecked) {
            $items[] = SiteCheck::makeItem(false, 'В настройках cookie галочка «' . $prechecked . '» отмечена заранее: согласие должно быть активным действием посетителя, а не снятием галочки');
        }
        if ($states) {
            $items[] = SiteCheck::makeItem(null, 'Проверено по коду главной страницы. Для контроля откройте сайт в режиме инкогнито: до нажатия «Принять» в DevTools → Network не должно быть запросов к счётчикам');
        }

        // Подсказки к совету: снять предустановленную галочку и заменить информационную фразу баннера
        $tip = '';
        if ('' !== $prechecked) {
            $tip .= ' Снимите предустановленную галочку «' . $prechecked . '» в настройках cookie.';
        }
        if ('' !== $implied) {
            $tip .= ' Замените в баннере фразу «' . $implied . '» на выбор посетителя: кнопки «Принять» и «Отклонить», счётчики — только после «Принять».';
        }

        if (!$states) {
            $status = 'ok';
            $summary = 'Счётчиков в исходном коде не найдено';
            $advice = $defaultAdvice;
        } elseif ($immediate && !$hasBanner) {
            $status = 'fail';
            $summary = 'Счётчики работают, а cookie-баннера нет';
            $advice = $defaultAdvice;
        } elseif ($immediate && '' !== $implied) {
            $status = 'fail';
            $summary = 'Баннер только информирует, а счётчики работают сразу';
            $advice = 'Замените информационный баннер на баннер с выбором: кнопки «Принять» и «Отклонить». ' . implode(', ', $immediate) . ' загружайте только после «Принять».';
            if ('' !== $prechecked) {
                $advice .= ' Снимите предустановленную галочку «' . $prechecked . '».';
            }
        } elseif ($immediate) {
            $status = 'fail';
            $summary = 'Счётчики загружаются до согласия посетителя';
            $advice = 'Cookie-баннер на сайте уже есть, но он не управляет загрузкой: ' . implode(', ', $immediate) . ' запускаются при открытии страницы. Уберите безусловный вызов функции, которая загружает эти счётчики, и вызывайте её только из обработчика кнопки «Принять» (и при повторном визите — если согласие уже сохранено).' . $tip;
        } elseif ($unknown) {
            $status = 'manual';
            $summary = 'Нужна ручная проверка: момент загрузки счётчиков не определён';
            $advice = 'Откройте сайт в режиме инкогнито и убедитесь, что до нажатия «Принять» нет запросов к ' . implode(', ', $unknown) . ' и не появляются их cookie.' . $tip;
        } elseif (!$hasBanner) {
            $status = 'warn';
            $summary = 'Счётчики ждут согласия, но баннер в коде страницы не найден';
            $advice = 'Проверьте, что посетитель видит cookie-баннер с кнопками «Принять» и «Отклонить».';
        } elseif ('' !== $implied) {
            $status = 'warn';
            $summary = 'Счётчики ждут согласия, но баннер не даёт отказаться';
            $advice = trim($tip);
        } elseif ('' !== $prechecked) {
            $status = 'warn';
            $summary = 'Счётчики ждут согласия, но галочка аналитики отмечена заранее';
            $advice = trim($tip);
        } else {
            $status = 'ok';
            $summary = 'Счётчики ждут согласия посетителя';
            $advice = '';
        }

        $check = SiteCheck::makeCheck('cookies', $title, $status, $summary, $items, $advice);
        $check['flags'] = [
            'banner'     => $hasBanner,
            'implied'    => '' !== $implied,
            'prechecked' => '' !== $prechecked,
            'now'        => $immediate,
            'trackers'   => array_keys($states),
        ];
        return $check;
    }

    /** Баннер «используя сайт, вы соглашаетесь…»: найденная фраза или ''. */
    private static function impliedConsent(string $html): string
    {
        $html = (string) preg_replace('#<style\b[^>]*>.*?</style>#is', ' ', $html);
        // Два прохода: с текстом скриптов (баннер, нарисованный из JS) и без них — знак «<» в коде скрипта
        // (например, «i<n») сбивает удаление тегов, и всё, что после него, пропадает
        $variants = [
            preg_replace('#</?script\b[^>]*>#i', ' ', str_replace(["' + '", '" + "', "'+'", '"+"'], ' ', $html)),
            preg_replace('#<script\b[^>]*>.*?</script>#is', ' ', $html),
        ];
        foreach ($variants as $text) {
            // Не strip_tags: лишняя кавычка в разметке съедает остаток страницы
            $text = preg_replace('#</?[a-z!][^>]*>#i', ' ', (string) preg_replace('#<!--.*?-->#s', ' ', (string) $text));
            $text = html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8');
            $text = (string) preg_replace('/\s+/u', ' ', $text);
            // «(?:[^.!]|\.(?=\S))» — точка без пробела после неё (адрес «https://site.ru/, вы…») фразу не заканчивает
            if (preg_match('/(?:используя|продолжая (?:использовать|пользоваться|работу с|просмотр|просматривать|находиться на|оставаться на)|оставаясь на)(?:[^.!]|\.(?=\S)){0,40}(?:сайт|страниц|ресурс)(?:[^.!]|\.(?=\S)){0,90}?(?:соглас|соглаш|принимаете|подтверждаете)[а-яё]*/iu', $text, $match)) {
                return trim(mb_substr($match[0], 0, 120));
            }
        }
        return '';
    }

    /** Отмеченная заранее галочка аналитических или маркетинговых cookie в баннере: её подпись или ''. */
    private static function precheckedAnalytics(DOMDocument $dom): string
    {
        foreach ($dom->getElementsByTagName('input') as $input) {
            if ('checkbox' !== strtolower($input->getAttribute('type')) || !$input->hasAttribute('checked') || $input->hasAttribute('disabled')) {
                continue;
            }
            $context = '';
            $inBanner = false;
            $node = $input->parentNode;
            for ($level = 0; $node instanceof DOMElement && $level < 8; $level++) {
                $nodeSignature = strtolower($node->getAttribute('class') . ' ' . $node->getAttribute('id'));
                if ($level < 3) {
                    $context .= ' ' . $node->textContent;
                }
                if (preg_match('/cookie|consent|gdpr|cmp/', $nodeSignature)) {
                    $inBanner = true;
                    break;
                }
                $node = $node->parentNode;
            }
            $signature = mb_strtolower($input->getAttribute('id') . ' ' . $input->getAttribute('name') . ' ' . $input->getAttribute('class') . ' ' . $context);
            if ($inBanner && preg_match('/analyt|аналит|statist|статист|marketing|маркетинг|реклам|advert|metric|метрик|tracking/u', $signature)) {
                if (preg_match('/аналитическ|маркетингов|рекламн|статистическ/u', $signature, $match)) {
                    $word = mb_strtoupper(mb_substr($match[0], 0, 1)) . mb_substr($match[0], 1);
                    if (!preg_match('/ие$|ая$|ые$/u', $match[0])) {
                        $word .= 'ие';
                    }
                    return $word;
                }
                return 'Аналитические';
            }
        }
        return '';
    }

    /** Когда загружается каждый найденный счётчик: [название => immediate | gated | unknown]. */
    public static function trackerStates(DOMDocument $dom, string $html): array
    {
        $states = [];
        $scripts = [];
        // Tilda: скрипты с data-tilda-cookie-type ждут согласия, только если в проекте включён cookie-баннер
        // (data-tilda-cookie="yes"); при data-tilda-cookie="no" они выполняются сразу
        $tildaGate = (bool) preg_match('/data-tilda-cookie=["\']yes/i', $html);
        foreach ($dom->getElementsByTagName('script') as $script) {
            $type = strtolower(trim($script->getAttribute('type')));
            $executes = '' === $type || in_array($type, ['text/javascript', 'application/javascript', 'module'], true);
            $tildaDelayed = $tildaGate && $script->hasAttribute('data-tilda-cookie-type')
                && 'necessary' !== strtolower($script->getAttribute('data-tilda-cookie-type'));
            if ($executes && $tildaDelayed) {
                $executes = false;
            }
            $scripts[] = [
                'executes' => $executes,
                'src'      => (string) $script->getAttribute('src'),
                'code'     => (string) $script->textContent,
            ];
        }

        foreach (self::TRACKERS as $needle => $name) {
            if (false === stripos($html, $needle)) {
                continue;
            }
            // Худший вариант из всех мест, где встречается счётчик
            $state = null;
            foreach ($scripts as $script) {
                if ('' !== $script['src'] && false !== stripos($script['src'], $needle)) {
                    if ($script['executes']) {
                        $current = 'immediate';
                    } else {
                        $current = 'gated';
                    }
                } elseif (false !== stripos($script['code'], $needle)) {
                    if ($script['executes']) {
                        $current = SiteCheckScript::needleState($script['code'], $needle);
                        if (null === $current) {
                            $current = 'unknown';
                        }
                    } else {
                        $current = 'gated';
                    }
                } else {
                    continue;
                }
                if (null === $state || self::STATE_RANK[$current] > self::STATE_RANK[$state]) {
                    $state = $current;
                }
            }
            if (null === $state) {
                $state = 'unknown'; // упоминается вне скриптов, например в разметке баннера
            }
            if (!isset($states[$name]) || self::STATE_RANK[$state] > self::STATE_RANK[$states[$name]]) {
                $states[$name] = $state;
            }
        }

        // Сторонние скрипты, которые подключает тот же код, что и счётчики (например, CFG.vtrackSrc → injectScript)
        if ($states) {
            foreach (self::unknownScripts($scripts) as $name => $state) {
                if (!isset($states[$name])) {
                    $states[$name] = $state;
                }
            }
        }
        return $states;
    }

    /**
     * Внешние скрипты из настроек внутри кода счётчиков: адрес .js в строке и место, где он подключается.
     * Возвращает [«хост (сторонний скрипт)» => immediate | gated | unknown].
     */
    private static function unknownScripts(array $scripts): array
    {
        $found = [];
        foreach ($scripts as $script) {
            if (!$script['executes'] || '' !== $script['src'] || '' === trim($script['code'])) {
                continue;
            }
            $code = $script['code'];
            $hasTracker = false;
            foreach (array_keys(self::TRACKERS) as $needle) {
                if (false !== stripos($code, $needle)) {
                    $hasTracker = true;
                    break;
                }
            }
            if (!$hasTracker) {
                continue;
            }
            if (!preg_match_all('~(?:([\w$]+)["\']?\s*:\s*)?["\'](https?:(?:\\\\/|/){2}([a-z0-9.-]+)[^"\'\s]*)["\']~i', $code, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $key = $match[1];
                $url = str_replace('\\/', '/', $match[2]);
                $host = strtolower($match[3]);
                // Известный сервис или загрузчик Битрикс24 (в том числе коробка на поддомене компании) — уже учтён как «Виджет Битрикс24»
                if (preg_match(self::KNOWN_HOSTS, $host) || preg_match('~/crm/(?:form|site_button)/loader_|bitrix24\.~i', $url)) {
                    continue;
                }
                $isScript = preg_match('/\.js(\?|$)/i', $url) || preg_match('/src|script|loader|tag/i', $key);
                if (!$isScript) {
                    continue;
                }
                $state = null;
                if ('' !== $key) {
                    $state = SiteCheckScript::needleState($code, '.' . $key);
                }
                if (null === $state) {
                    $state = SiteCheckScript::needleState($code, $match[2]);
                }
                if (null === $state) {
                    $state = 'unknown';
                }
                $found[$host . ' (сторонний скрипт)'] = $state;
            }
        }
        return $found;
    }

    // ------------------------------------------------------------ иностранные сервисы и HTTPS

    /**
     * Найденные на странице иностранные сервисы: [название => fail | warn].
     * Ссылки <a> и подсказки браузеру (preconnect, dns-prefetch) ничего не загружают — их не считаем.
     */
    public static function foreignFound(string $html): array
    {
        $html = (string) preg_replace('#<link\b[^>]*\brel=["\']?(preconnect|dns-prefetch)\b[^>]*>#i', ' ', $html);
        $html = (string) preg_replace('#<a\b[^>]*>#i', '<a>', $html);
        $found = [];
        foreach (self::FOREIGN_SERVICES as $needle => $service) {
            if (false !== stripos($html, $needle)) {
                $found[$service[0]] = $service[1];
            }
        }
        return $found;
    }

    public static function checkForeign(string $html): array
    {
        $title = 'Иностранные сервисы';
        $found = self::foreignFound($html);
        if (!$found) {
            return SiteCheck::makeCheck('foreign', $title, 'ok', 'Иностранных сервисов в исходном коде не найдено',
                [SiteCheck::makeItem(true, 'Google Analytics, Google Fonts, reCAPTCHA, YouTube и пиксели не обнаружены')],
                'Следите, чтобы новые виджеты не передавали данные за рубеж.');
        }
        $items = [];
        $worst = 'warn';
        foreach ($found as $name => $level) {
            if ('fail' === $level) {
                $items[] = SiteCheck::makeItem(false, $name . ' — передаёт персональные данные посетителей за рубеж');
                $worst = 'fail';
            } else {
                $items[] = SiteCheck::makeItem(false, $name . ' — передаёт IP-адреса посетителей за рубеж');
            }
        }
        return SiteCheck::makeCheck('foreign', $title, $worst,
            'Найдено иностранных сервисов: ' . count($found) . ' — это трансграничная передача данных', $items,
            'Замените сервисы российскими аналогами (Яндекс Метрика, Яндекс SmartCaptcha, локальные шрифты) или уберите их. Уведомление Роскомнадзора о трансграничной передаче (ст. 12) не заменяет локализацию: данные россиян сначала должны записываться в базы в России (ч. 5 ст. 18), поэтому уведомление нарушение не устраняет.');
    }

    public static function checkHttps(string $finalUrl, DOMDocument $dom): array
    {
        $items = [];
        $isHttps = 0 === strpos($finalUrl, 'https://');
        if ($isHttps) {
            $items[] = SiteCheck::makeItem(true, 'Сайт открывается по HTTPS');
        } else {
            $items[] = SiteCheck::makeItem(false, 'Сайт открывается без шифрования (HTTP)');
        }
        $insecureForms = 0;
        foreach ($dom->getElementsByTagName('form') as $form) {
            if (0 === stripos(trim($form->getAttribute('action')), 'http://')) {
                $insecureForms++;
            }
        }
        if ($insecureForms) {
            $items[] = SiteCheck::makeItem(false, 'Форм, отправляющих данные по HTTP: ' . $insecureForms);
        } elseif ($dom->getElementsByTagName('form')->length) {
            $items[] = SiteCheck::makeItem(true, 'Формы отправляют данные по защищённому соединению');
        }
        $advice = 'Включите HTTPS на всём сайте и укажите в формах адреса отправки с https://.';
        if ($isHttps && !$insecureForms) {
            return SiteCheck::makeCheck('https', 'Защита передачи данных', 'ok', 'Данные из форм передаются по HTTPS', $items, $advice);
        }
        return SiteCheck::makeCheck('https', 'Защита передачи данных', 'fail', 'Персональные данные передаются без шифрования', $items, $advice);
    }
}
