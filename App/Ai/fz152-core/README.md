# Ядро проверок 152-ФЗ.РУС

Модуль, который проверяет сайт на соответствие 152-ФЗ и на безопасность, генерирует для сайта Политику и Согласие и подключает ИИ (GigaChat или Claude).
Код взят из WordPress-темы 152-ФЗ.РУС без переписывания. Он работает в двух местах:

- **в теме WordPress** (MVP): тема подключает `core/load.php`;
- **в отдельном проекте на чистом PHP**: проект подключает `core/standalone.php`, а тот подставляет те немногие функции WordPress, которые нужны ядру.

Код ядра в обоих местах один и тот же. Исправление в `core/` сразу работает и там и там.

## Что нужно

- PHP 7.4 или новее (проверено на 8.2).
- Расширения: `curl`, `dom`, `mbstring`, `json`, `openssl`. Желательно `intl` (кириллические домены).
- Исходящие запросы по HTTP/HTTPS к проверяемым сайтам. Для ИИ также к `ngw.devices.sberbank.ru:9443` и `api.giga.chat` (GigaChat) или к `api.anthropic.com` (Claude).
- Папка с правом записи для настроек, токена GigaChat и блокировок (`storage_dir`).

## Быстрый старт

```php
require __DIR__ . '/fz152-core/standalone.php';

fz152_init( array(
	'storage_dir' => __DIR__ . '/var/fz152',
	'options'     => array(
		'fz_ai_provider' => 'gigachat',
		'fz_giga_key'    => getenv( 'GIGACHAT_AUTH_KEY' ), // ключ авторизации из личного кабинета Сбера
	),
	'logger'      => function ( $msg ) { error_log( '[fz152] ' . $msg ); },
) );

$r = fz152_check( 'example.ru', 'pd152', array(
	'name'    => 'ООО «Ромашка»',
	'inn'     => '7700000000',
	'ogrn'    => '1027700000000',
	'address' => 'г. Москва, ул. Примерная, д. 1',
	'email'   => 'info@example.ru',
	'phone'   => '+7 495 000-00-00',
) );

echo $r['result']['score'];        // 0–100
echo $r['docs']['privacy'];        // Политика (HTML)
echo $r['ai']['summary'] ?? '';    // заключение ИИ простым языком
```

Полный пример с сохранением в базу лежит в `example.php`.

**Проверка идёт долго:** обычно около полутора минут без ИИ и 4–5 минут с ИИ (тема берёт 90 и 240 секунд как оценку до первых замеров). Поэтому запускайте её в фоновой задаче (очередь, cron, воркер), а не в HTTP-запросе пользователя. В теме WordPress так и сделано: своя очередь (`inc/queue.php`), не больше N проверок одновременно.

## Функции

| Функция | Что делает |
|---|---|
| `fz152_check( $host, $kind, $operator = [], $use_ai = true )` | Полная проверка под ключ. `$kind`: `pd152` или `security`. Ничего не сохраняет, возвращает массив (ниже). |
| `fz152_collect( ... )` | То же без «ИИ-анализа». Возвращает сырые части: `result`, `docs`, `src`, `facts`, `aiv`. Тема собирает отчёт из них сама. |
| `fz_ai_review( $kind, $result, $src )` | «ИИ-анализ» готового отчёта. Можно повторить позже по сохранённым `result` и `ai_src`. |
| `fz_ai_statuses_to_result( $result, $ai )` | Перенести статусы пунктов из заключения ИИ в отчёт и пересчитать оценку. |
| `sg_run_pd152( $url )` | Бесплатная экспресс-проверка 152-ФЗ по главной странице: 5 пунктов, около 15 секунд. |
| `sg_run_audit( $url )` | Бесплатная экспресс-проверка безопасности: 5 пунктов. |
| `fz_generate_docs( $host, $operator, $detected )` | Только Политика и Согласие. `$detected` берётся из `result.detected`. |
| `fz_report_fines( $kind, $result )`, `fz_check_guide( $kind, $id, $check )` | Возможные штрафы по отчёту и разъяснения к пункту. |
| `fz_llm_ask( $system, $prompt )`, `fz_llm_json( ... )` | Прямой запрос к выбранной модели (текст или JSON по схеме). |

Экспресс-проверки при ошибке бросают `SG_Audit_Exception`, например «Проверка внутренних адресов запрещена» или «Не удалось подключиться». Полные проверки ловят ошибки сами и пишут их в пункты отчёта.

### Реквизиты оператора (`$operator`)

`name`, `inn`, `ogrn`, `address`, `email`, `phone`, `hosting` (где хостится сайт: для Политики), `retention` (срок хранения). Все поля необязательные. Чего нет, в документах остаётся пометкой `[…]`, а проверка ищет реквизиты на сайте сама.

### Что возвращает `fz152_check`

```json
{
  "kind": "pd152",
  "host": "example.ru",
  "result": {
    "host": "example.ru",
    "score": 41,
    "checks": [
      {
        "id": "consent",
        "title": "Согласие в формах",
        "status": "fail",
        "summary": "…",
        "items": [ { "ok": false, "text": "…" } ],
        "advice": "…"
      }
    ],
    "pagesChecked": 12,
    "formsChecked": 3,
    "detected": { "fields": ["имя", "телефон"], "trackers": ["metrika"], "foreign": ["google_analytics"], "pages": [], "operator": {} },
    "checkedAt": "01.12.2026 19:33"
  },
  "docs": { "privacy": "<h1>…</h1>", "consent": "…", "howto": "…" },
  "ai": { "verdict": "minor", "summary": "…", "checks": [], "findings": [], "plan": [] },
  "ai_mode": "review",
  "ai_error": "",
  "ai_src": { "policy_url": "…", "policy": "…", "consent_url": "…", "consent": "…", "home": "…", "forms": "…" }
}
```

- `status` пункта может быть `ok`, `warn`, `fail` или `manual` («проверить вручную», в оценку не входит).
- `ai_mode`:
  - `verdict` — режим «ИИ делает выводы», пункты отчёта написал ИИ с цитатами со страниц;
  - `review` — заключение ИИ к отчёту автоматики;
  - пустая строка — ИИ выключен или не ответил, причина в `ai_error`.
- `ai_src` — тексты сайта. Сохраните их, если хотите повторить ИИ-анализ без новой проверки.

Весь ответ сериализуется в JSON (`json_encode` с `JSON_UNESCAPED_UNICODE`). Хранить его удобно одним полем JSON.

## Настройки (`options` в `fz152_init`)

| Ключ | По умолчанию | Что это |
|---|---|---|
| `fz_ai_provider` | `gigachat` | `gigachat` (серверы в РФ) или `claude` (серверы в США) |
| `fz_giga_key` | — | Ключ авторизации GigaChat (строка для `Authorization: Basic …`) |
| `fz_giga_scope` | `GIGACHAT_API_CORP` | `GIGACHAT_API_CORP`, `GIGACHAT_API_B2B` или `GIGACHAT_API_PERS` |
| `fz_giga_model` | `GigaChat-2-Max` | `GigaChat-2-Max`, `GigaChat-2-Pro` или `GigaChat-2` |
| `fz_claude_key` | — | Ключ Claude API |
| `fz_ai_model` | `claude-opus-5-5` | `claude-opus-5-5` или `claude-sonnet-5-5` |
| `fz_ai_effort` | `medium` | Глубина рассуждений Claude: `low`, `medium` или `high` |
| `fz_ai_review` | `1` | `0` выключает «ИИ-анализ» |
| `fz_ai_engine` | `auto` | `ai` включает режим «ИИ делает выводы» для 152-ФЗ |
| `fz_ai_apply` | — | `1`: статусы пунктов берутся из заключения ИИ («Доверять статусам ИИ») |
| `fz_ai_verdict_prompt`, `fz_giga_prompt_pd152`, `fz_giga_prompt_security` | — | Свои инструкции для модели вместо стандартных |

Без ключа ИИ проверка работает полностью, просто без заключения.

Значения из `options` важнее сохранённых. Ядро само пишет в хранилище только служебные данные:

- `fz_ai_usage` — расход токенов и денег по месяцам;
- `fz_aiv_last` и `fz_aiv_last_fail` — последний ответ «ИИ делает выводы»;
- `fz_law_tokens` — размер закона в токенах;
- временный `fz_giga_token` — токен GigaChat на 30 минут.

## Своё хранилище вместо файлов

```php
fz152_init( array(
	'store' => new class( $pdo ) {
		private $db;
		public function __construct( $db ) { $this->db = $db; }
		public function get( $key ) {
			$s = $this->db->prepare( 'SELECT v, exp FROM fz152_store WHERE k = ?' );
			$s->execute( array( $key ) );
			$r = $s->fetch();
			return ( $r && ( ! $r['exp'] || $r['exp'] > time() ) ) ? json_decode( $r['v'], true ) : null;
		}
		public function set( $key, $value, $ttl ) {
			$this->db->prepare( 'REPLACE INTO fz152_store (k, v, exp) VALUES (?, ?, ?)' )
				->execute( array( $key, json_encode( $value, JSON_UNESCAPED_UNICODE ), $ttl ? time() + $ttl : 0 ) );
			return true;
		}
		public function delete( $key ) {
			$this->db->prepare( 'DELETE FROM fz152_store WHERE k = ?' )->execute( array( $key ) );
			return true;
		}
	},
	'storage_dir' => __DIR__ . '/var/fz152', // всё равно нужна: блокировка «один запрос к ИИ за раз» и набор сертификатов
) );
```

## Как это устроено

- `standalone.php` — замены функций WordPress (`get_option`, `wp_remote_post`, `WP_Error`, `esc_html`, `wp_date` и около 40 других). Каждая объявляется, только если такой функции ещё нет. Хуки (`add_action`, `add_filter`) тоже работают, поэтому обработчики REST и админки WordPress из файлов ядра регистрируются, но вне WP просто не вызываются.
- `load.php` подключает файлы ядра по порядку.
- Страницы сайтов ядро скачивает само через curl (`sg_fetch` в `audit.php`). Перед запросом оно проверяет, что адрес публичный, чтобы через проверку нельзя было достучаться до внутренней сети. Следует только 5 редиректам и читает ограниченный объём ответа.
- `ai/law-152-full.md` и `ai/law-152.md` — полный текст 152-ФЗ и статей КоАП и справочник для модели. Их обновляет `tools/build_law.py` в проекте темы.
- `certs/russian-trusted-root-ca.pem` — корневой сертификат Минцифры. Им подписаны серверы GigaChat.

### Для тестов без сети

Фильтр `sg_pre_fetch` позволяет отдавать готовые страницы вместо запросов:

```php
add_filter( 'sg_pre_fetch', function ( $pre, $url, $max ) {
	// [итоговый адрес, HTTP-код, заголовки (имя в нижнем регистре => [значения]), цепочка редиректов, тело]
	return array( $url, 200, array( 'content-type' => array( 'text/html' ) ), array( array( 'url' => $url, 'status' => 200 ) ), '<html>…</html>' );
}, 10, 3 );
```

Полная проверка безопасности, кроме того, сама обращается к DNS и устанавливает TLS-соединение (`dns_get_record`, `stream_socket_client`). Без сети эти пункты будут с ошибкой.

## Имена

Функции ядра — глобальные, с префиксами `fz_`, `sg_` и `fz152_`. Для замен WordPress используются стандартные имена WP (`get_option` и другие). Если в проекте уже есть свои функции с такими именами (например, проект тоже подключает WordPress), прослойка их не трогает. В этом случае ядро будет вызывать функции проекта.

Удобно обернуть вызовы в свой класс-сервис. Тогда в остальном коде не будет глобальных функций (см. `example.php`).

## Обновления

Главная копия ядра лежит в теме WordPress (`fz152-pro/core/`). Новая версия ядра выходит архивом `fz152-core-<версия>.zip`, версия записана в `FZ152_CORE_VERSION` (`load.php`).

- Если разработчик правит ядро у себя, пришлите изменения обратно, иначе следующая версия их затрёт.
- Когда отдельный проект станет основным, удобнее вынести `core/` в отдельный git-репозиторий и подключать его в обоих местах.
