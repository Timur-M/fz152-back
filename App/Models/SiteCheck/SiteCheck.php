<?php

namespace App\Models\SiteCheck;

use Throwable;

/**
 * Модель проверки сайтов по 152-ФЗ и по безопасности.
 *
 * Четыре главных метода, каждый возвращает JSON-строку:
 *  1. expressCheck  — экспресс-проверка 152-ФЗ по главной странице (5 пунктов);
 *  2. fullCheck     — полная проверка 152-ФЗ по всему сайту;
 *  3. securityCheck — проверка безопасности сайта;
 *  4. aiCheck       — проверка исходных текстов из метода 2 в GigaChat и сравнение с результатом метода 2.
 *
 * Модель ничего не сохраняет: ни базы данных, ни файлов. Все настройки — константы этого класса.
 * Остальные классы папки — части модели, снаружи их вызывать не нужно.
 */
class SiteCheck
{
    // ------------------------------------------------------------ запросы к проверяемым сайтам

    /** Как проверка представляется сайтам. */
    public const USER_AGENT = 'Mozilla/5.0 (compatible; 152fz-bot/1.0; +https://xn--152--84d1f.xn--p1acf/)';

    /** Ожидание ответа сайта, секунды. */
    public const HTTP_TIMEOUT = 8;

    /** Ожидание соединения с сайтом, секунды. */
    public const HTTP_CONNECT_TIMEOUT = 6;

    /** Сколько перенаправлений проходить. */
    public const MAX_REDIRECTS = 5;

    /** Сколько байт ответа читать по умолчанию. */
    public const BODY_DEFAULT = 65536;

    /** Сколько байт читать у служебных файлов (.env, .git и т. п.) и security.txt. */
    public const BODY_PROBE = 4096;

    /** Сколько байт читать у админок, листингов каталогов и robots.txt. */
    public const BODY_PANEL = 20000;

    /** Сколько байт читать при проверке CORS. */
    public const BODY_CORS = 2048;

    /** Сколько байт читать у обычной страницы сайта. */
    public const BODY_PAGE = 1048576;

    /** Сколько байт читать у главной страницы. */
    public const BODY_HOME = 2097152;

    /** Сколько байт докачивать у документа в PDF. */
    public const BODY_PDF = 8388608;

    /** Сколько страниц PDF читать. */
    public const PDF_MAX_PAGES = 60;

    // ------------------------------------------------------------ объём проверки

    /** Сколько форм на странице разбирать в пункте «Согласие в формах». */
    public const EXPRESS_MAX_FORMS = 5;

    /** Сколько ссылок на внутренние страницы брать с главной (контакты, заказ и т. п.). */
    public const MAX_LINKED_PAGES = 8;

    /** Сколько страниц брать из карты сайта. */
    public const MAX_SITEMAP_PAGES = 20;

    /** Сколько внутренних страниц проверять всего. */
    public const MAX_INNER_PAGES = 20;

    /** Сколько загрузчиков форм Битрикс24 разбирать. */
    public const MAX_B24_FORMS = 4;

    // ------------------------------------------------------------ даты и ответ

    /** Часовой пояс дат в отчётах. */
    public const TIMEZONE = 'Europe/Moscow';

    /** Формат даты проверки в отчёте. */
    public const DATE_FORMAT = 'd.m.Y H:i';

    /** Флаги json_encode для ответа модели. */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Текст ошибки, если проверка упала по непредвиденной причине. */
    public const ERROR_GENERAL = 'Не удалось выполнить проверку. Попробуйте позже.';

    // ------------------------------------------------------------ GigaChat

    /** Ключ авторизации GigaChat из личного кабинета Сбера (строка для заголовка Authorization: Basic …). */
    public const GIGACHAT_AUTH_KEY = "MDFhMWU5ZDEtOWZiYS03OWMzLThhNzEtY2Y2YTZkNjBkOTFjOmI3NDcyMjYyLWM3OGUtNGJkZC1iOGU5LWIwYzkzNDIxNmYzOQ==";

    /** Тип доступа: GIGACHAT_API_CORP, GIGACHAT_API_B2B или GIGACHAT_API_PERS. */
    public const GIGACHAT_SCOPE = 'GIGACHAT_API_PERS';

    /** Модель: GigaChat-2-Max, GigaChat-2-Pro или GigaChat-2. */
    public const GIGACHAT_MODEL = 'GigaChat-2-Max';

    /** Адрес получения токена доступа. */
    public const GIGACHAT_OAUTH_URL = 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth';

    /** Адрес API. */
    public const GIGACHAT_API_URL = 'https://api.giga.chat/v1/chat/completions';

    /** User-Agent запросов к GigaChat. */
    public const GIGACHAT_USER_AGENT = '152fz-model/1.0';

    /** Ожидание токена, секунды. */
    public const GIGACHAT_OAUTH_TIMEOUT = 30;

    /** Ожидание ответа модели, секунды. */
    public const GIGACHAT_TIMEOUT = 280;

    /** Лимит ответа модели, токены. */
    public const GIGACHAT_MAX_TOKENS = 8000;

    /** Температура: чем ниже, тем строже ответ следует материалам. */
    public const GIGACHAT_TEMPERATURE = 0.2;

    /** Сколько раз пробовать запрос при временной ошибке. */
    public const GIGACHAT_ATTEMPTS = 3;

    /** Пауза перед повтором, секунды (умножается на номер попытки). */
    public const GIGACHAT_RETRY_PAUSE = 20;

    /** Сколько секунд хранить токен в памяти процесса (токен живёт 30 минут). */
    public const GIGACHAT_TOKEN_MAX_AGE = 1740;

    /** Корневой сертификат Минцифры «Russian Trusted Root CA»: им подписаны серверы GigaChat. */
    public const GIGACHAT_ROOT_CA = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIFwjCCA6qgAwIBAgICEAAwDQYJKoZIhvcNAQELBQAwcDELMAkGA1UEBhMCUlUx
PzA9BgNVBAoMNlRoZSBNaW5pc3RyeSBvZiBEaWdpdGFsIERldmVsb3BtZW50IGFu
ZCBDb21tdW5pY2F0aW9uczEgMB4GA1UEAwwXUnVzc2lhbiBUcnVzdGVkIFJvb3Qg
Q0EwHhcNMjIwMzAxMjEwNDE1WhcNMzIwMjI3MjEwNDE1WjBwMQswCQYDVQQGEwJS
VTE/MD0GA1UECgw2VGhlIE1pbmlzdHJ5IG9mIERpZ2l0YWwgRGV2ZWxvcG1lbnQg
YW5kIENvbW11bmljYXRpb25zMSAwHgYDVQQDDBdSdXNzaWFuIFRydXN0ZWQgUm9v
dCBDQTCCAiIwDQYJKoZIhvcNAQEBBQADggIPADCCAgoCggIBAMfFOZ8pUAL3+r2n
qqE0Zp52selXsKGFYoG0GM5bwz1bSFtCt+AZQMhkWQheI3poZAToYJu69pHLKS6Q
XBiwBC1cvzYmUYKMYZC7jE5YhEU2bSL0mX7NaMxMDmH2/NwuOVRj8OImVa5s1F4U
zn4Kv3PFlDBjjSjXKVY9kmjUBsXQrIHeaqmUIsPIlNWUnimXS0I0abExqkbdrXbX
YwCOXhOO2pDUx3ckmJlCMUGacUTnylyQW2VsJIyIGA8V0xzdaeUXg0VZ6ZmNUr5Y
Ber/EAOLPb8NYpsAhJe2mXjMB/J9HNsoFMBFJ0lLOT/+dQvjbdRZoOT8eqJpWnVD
U+QL/qEZnz57N88OWM3rabJkRNdU/Z7x5SFIM9FrqtN8xewsiBWBI0K6XFuOBOTD
4V08o4TzJ8+Ccq5XlCUW2L48pZNCYuBDfBh7FxkB7qDgGDiaftEkZZfApRg2E+M9
G8wkNKTPLDc4wH0FDTijhgxR3Y4PiS1HL2Zhw7bD3CbslmEGgfnnZojNkJtcLeBH
BLa52/dSwNU4WWLubaYSiAmA9IUMX1/RpfpxOxd4Ykmhz97oFbUaDJFipIggx5sX
ePAlkTdWnv+RWBxlJwMQ25oEHmRguNYf4Zr/Rxr9cS93Y+mdXIZaBEE0KS2iLRqa
OiWBki9IMQU4phqPOBAaG7A+eP8PAgMBAAGjZjBkMB0GA1UdDgQWBBTh0YHlzlpf
BKrS6badZrHF+qwshzAfBgNVHSMEGDAWgBTh0YHlzlpfBKrS6badZrHF+qwshzAS
BgNVHRMBAf8ECDAGAQH/AgEEMA4GA1UdDwEB/wQEAwIBhjANBgkqhkiG9w0BAQsF
AAOCAgEAALIY1wkilt/urfEVM5vKzr6utOeDWCUczmWX/RX4ljpRdgF+5fAIS4vH
tmXkqpSCOVeWUrJV9QvZn6L227ZwuE15cWi8DCDal3Ue90WgAJJZMfTshN4OI8cq
W9E4EG9wglbEtMnObHlms8F3CHmrw3k6KmUkWGoa+/ENmcVl68u/cMRl1JbW2bM+
/3A+SAg2c6iPDlehczKx2oa95QW0SkPPWGuNA/CE8CpyANIhu9XFrj3RQ3EqeRcS
AQQod1RNuHpfETLU/A2gMmvn/w/sx7TB3W5BPs6rprOA37tutPq9u6FTZOcG1Oqj
C/B7yTqgI7rbyvox7DEXoX7rIiEqyNNUguTk/u3SZ4VXE2kmxdmSh3TQvybfbnXV
4JbCZVaqiZraqc7oZMnRoWrXRG3ztbnbes/9qhRGI7PqXqeKJBztxRTEVj8ONs1d
WN5szTwaPIvhkhO3CO5ErU2rVdUr89wKpNXbBODFKRtgxUT70YpmJ46VVaqdAhOZ
D9EUUn4YaeLaS8AjSF/h7UkjOibNc4qVDiPP+rkehFWM66PVnP1Msh93tc+taIfC
EYVMxjh8zNbFuoc7fzvvrFILLe7ifvEIUqSVIC/AzplM/Jxw7buXFeGP1qVCBEHq
391d/9RAfaZ12zkwFsl+IKwE/OZxW8AHa9i1p4GO0YSNuczzEm4=
-----END CERTIFICATE-----
PEM;

    /** Где искать системный набор корневых сертификатов (к нему добавляется сертификат Минцифры). */
    public const SYSTEM_CA_FILES = [
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/etc/ssl/cert.pem',
    ];

    // ------------------------------------------------------------ ИИ-проверка

    /** true — статусы пунктов берутся из ответа GigaChat, прежний статус остаётся в поле status_auto. */
    public const AI_APPLY_STATUSES = true;

    /** Сколько символов каждого текста сайта отправлять в модель. */
    public const AI_TEXT_LIMITS = [
        'policy'  => 60000,
        'consent' => 20000,
        'home'    => 12000,
        'forms'   => 20000,
    ];

    /** Сколько форм отправлять в модель и сколько символов разметки каждой. */
    public const AI_MAX_FORMS = 8;
    public const AI_FORM_CHARS = 3000;

    // ------------------------------------------------------------ 4 главных метода

    /**
     * 1. Экспресс-проверка 152-ФЗ по главной странице: политика, согласие в формах,
     * cookie-баннер и счётчики, иностранные сервисы, HTTPS.
     *
     * @param string $url Адрес или домен сайта: example.ru, https://пример.рф/.
     * @return string JSON: host, finalUrl, score, checkedAt, durationMs, checks — или {"error": "…"}.
     */
    public static function expressCheck(string $url): string
    {
        SiteCheckHttp::resetCache();
        try {
            $report = SiteCheckExpress::run($url, null);
        } catch (SiteCheckException $exception) {
            return self::toJson(['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log('SiteCheck express: ' . $exception->getMessage());
            return self::toJson(['error' => self::ERROR_GENERAL]);
        }
        return self::toJson($report);
    }

    /**
     * 2. Полная проверка 152-ФЗ: главная, внутренние страницы с формами, карта сайта,
     * тексты политики и согласия, формы Битрикс24, сторонние скрипты, админка, реестр РКН.
     *
     * @param string $url      Адрес или домен сайта.
     * @param array  $operator Реквизиты оператора, если известны (все необязательны): name, inn, ogrn — для проверки
     *                         и документов; address, email, hosting (хостинг и город сервера), retention
     *                         (срок хранения, например «3 лет») — только для документов.
     * @return string JSON: kind, host, result, docs (политика, согласие, порядок внедрения), ai, ai_mode, ai_error,
     *                ai_src — или {"error": "…"}.
     */
    public static function fullCheck(string $url, array $operator = []): string
    {
        SiteCheckHttp::resetCache();
        try {
            $report = SiteCheckFull::run($url, $operator);
        } catch (SiteCheckException $exception) {
            return self::toJson(['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log('SiteCheck full: ' . $exception->getMessage());
            return self::toJson(['error' => self::ERROR_GENERAL]);
        }
        // Исходные тексты сайта — отдельным полем: по ним метод 4 проверяет выводы в GigaChat
        $sources = $report['_ai_src'];
        unset($report['_ai_src']);
        // Политика и согласие под сайт: по реквизитам и тому, что нашла проверка
        $docs = SiteCheckDocs::generate($report['host'], $operator, $report['detected']);
        return self::toJson(self::package('pd152', $report, $docs, $sources));
    }

    /**
     * 3. Проверка безопасности: HTTPS, сертификат, заголовки, раскрытие версий, cookie,
     * служебные файлы, админки, security.txt, CORS, код страницы, почтовые записи домена.
     *
     * @param string $url Адрес или домен сайта.
     * @return string JSON: kind, host, result, docs, ai, ai_mode, ai_error, ai_src — или {"error": "…"}.
     */
    public static function securityCheck(string $url): string
    {
        SiteCheckHttp::resetCache();
        try {
            $report = SiteCheckSecurity::run($url);
        } catch (SiteCheckException $exception) {
            return self::toJson(['error' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log('SiteCheck security: ' . $exception->getMessage());
            return self::toJson(['error' => self::ERROR_GENERAL]);
        }
        return self::toJson(self::package('security', $report, null, []));
    }

    /**
     * 4. Проверка исходных текстов метода 2 в GigaChat и сравнение с его результатом.
     * Модель получает отчёт автоматики, политику, согласие, текст главной и разметку форм,
     * ставит каждому пункту свой статус с комментарием, находит пропущенные нарушения и составляет план.
     *
     * @param string $url           Адрес или домен сайта.
     * @param string $fullCheckJson Ответ метода fullCheck. Пусто — полная проверка запускается заново.
     * @return string JSON в формате метода 2, где заполнены ai, ai_mode, ai_error,
     *                а при AI_APPLY_STATUSES статусы пунктов взяты у GigaChat (прежние — в status_auto).
     */
    public static function aiCheck(string $url, string $fullCheckJson = ''): string
    {
        if ('' === trim($fullCheckJson)) {
            $fullCheckJson = self::fullCheck($url);
        }
        $check = json_decode($fullCheckJson, true);
        if (!is_array($check)) {
            return self::toJson(['error' => 'Результат полной проверки не читается как JSON']);
        }
        if (isset($check['error'])) {
            return $fullCheckJson;
        }
        if (!isset($check['kind']) || 'pd152' !== $check['kind'] || !isset($check['result']['checks'])) {
            return self::toJson(['error' => 'Нужен результат полной проверки 152-ФЗ (метод fullCheck)']);
        }
        try {
            $host = SiteCheckHttp::hostToUtf8(SiteCheckHttp::normalizeHost($url));
        } catch (SiteCheckException $exception) {
            return self::toJson(['error' => $exception->getMessage()]);
        }
        if ($host !== $check['result']['host']) {
            return self::toJson(['error' => 'Результат полной проверки относится к другому сайту: ' . $check['result']['host']]);
        }

        // Если статусы уже заменялись ответом GigaChat, возвращаем статусы автоматики: сравниваем с ними
        foreach ($check['result']['checks'] as $index => $item) {
            if (isset($item['status_auto'])) {
                $check['result']['checks'][$index]['status'] = $item['status_auto'];
                unset($check['result']['checks'][$index]['status_auto']);
            }
        }
        $check['result'] = self::scoreReport($check['result']);

        $sources = [];
        if (isset($check['ai_src']) && is_array($check['ai_src'])) {
            $sources = $check['ai_src'];
        }
        $check['ai'] = null;
        $check['ai_mode'] = '';
        $check['ai_error'] = '';
        try {
            $review = SiteCheckGigaChat::review($check['result'], $sources);
        } catch (SiteCheckException $exception) {
            $check['ai_error'] = $exception->getMessage();
            return self::toJson($check);
        } catch (Throwable $exception) {
            error_log('SiteCheck ai: ' . $exception->getMessage());
            $check['ai_error'] = self::ERROR_GENERAL;
            return self::toJson($check);
        }
        $check['ai'] = $review;
        $check['ai_mode'] = 'review';

        // Сравнение: статус GigaChat заменяет статус автоматики, прежний остаётся в status_auto
        if (self::AI_APPLY_STATUSES) {
            $aiStatuses = [];
            foreach ($review['checks'] as $aiCheck) {
                $aiStatuses[$aiCheck['id']] = $aiCheck['status'];
            }
            foreach ($check['result']['checks'] as $index => $item) {
                if (isset($aiStatuses[$item['id']]) && $aiStatuses[$item['id']] !== $item['status']) {
                    $check['result']['checks'][$index]['status_auto'] = $item['status'];
                    $check['result']['checks'][$index]['status'] = $aiStatuses[$item['id']];
                }
            }
            $check['result'] = self::scoreReport($check['result']);
        }
        return self::toJson($check);
    }

    // ------------------------------------------------------------ общие части отчёта

    /** Пункт отчёта. Статус: ok, warn, fail или manual («проверить вручную»). */
    public static function makeCheck(string $id, string $title, string $status, string $summary, array $items, string $advice): array
    {
        return [
            'id'      => $id,
            'title'   => $title,
            'status'  => $status,
            'summary' => $summary,
            'items'   => $items,
            'advice'  => $advice,
        ];
    }

    /** Строка внутри пункта: ok — true (хорошо), false (плохо) или null (к сведению). */
    public static function makeItem(?bool $ok, string $text): array
    {
        return [
            'ok'   => $ok,
            'text' => $text,
        ];
    }

    /**
     * Оценка 0–100: ok — 2 балла, warn — 1, fail — 0; пункты manual в оценку не входят.
     * Согласие в формах на главной (consent) и на внутренних страницах (inner) считается одним пунктом по худшему.
     */
    public static function scoreReport(array $report): array
    {
        $points = ['ok' => 2, 'warn' => 1, 'fail' => 0];
        $groups = ['consent' => 'forms', 'inner' => 'forms'];
        $sum = 0;
        $count = 0;
        $worstInGroup = [];
        foreach ($report['checks'] as $check) {
            if (!isset($points[$check['status']])) {
                continue;
            }
            $value = $points[$check['status']];
            if (isset($groups[$check['id']])) {
                $group = $groups[$check['id']];
                if (!isset($worstInGroup[$group]) || $value < $worstInGroup[$group]) {
                    $worstInGroup[$group] = $value;
                }
                continue;
            }
            $sum += $value;
            $count++;
        }
        foreach ($worstInGroup as $value) {
            $sum += $value;
            $count++;
        }
        $report['score'] = (int) round(100 * $sum / (2 * max(1, $count)));
        return $report;
    }

    /** Дата в часовом поясе отчёта. */
    public static function formatDate(string $format, ?int $timestamp = null): string
    {
        if (null === $timestamp) {
            $timestamp = time();
        }
        $date = new \DateTime('@' . $timestamp);
        $date->setTimezone(new \DateTimeZone(self::TIMEZONE));
        return $date->format($format);
    }

    /** Ответ методов 2–4: тот же формат, что у прежнего fz152_check. */
    private static function package(string $kind, array $report, ?array $docs, array $sources): array
    {
        return [
            'kind'     => $kind,
            'host'     => $report['host'],
            'result'   => $report,
            'docs'     => $docs,
            'ai'       => null,
            'ai_mode'  => '',
            'ai_error' => '',
            'ai_src'   => $sources,
        ];
    }

    private static function toJson(array $data): string
    {
        $json = json_encode($data, self::JSON_FLAGS);
        if (false === $json) {
            return '{"error":"' . self::ERROR_GENERAL . '"}';
        }
        return $json;
    }
}
