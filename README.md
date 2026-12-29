# magput/logotel

Единственный владелец OpenTelemetry в сервисах Magput: SDK/ENV, OTLP в Collector, traces и LogRecords, PSR-3/Monolog, request/trace context, redaction, PSR-15 middleware, Yii2-адаптеры и DB spans.

Пакет **не** содержит Yii2 Debugger UI и Mongo debug storage. Хранение request/debug-логов — ответственность `magput-dev/yii2-debug-module`. Приложения отправляют телеметрию только в OpenTelemetry Collector; прямая отправка в Loki/Tempo/Grafana запрещена.

## Возможности

- `OpenTelemetrySdk` / `OpenTelemetryEnv` — идемпотентная регистрация SDK, нормализация `OTEL_*` / `APP_*`
- `LoggerFactory` — PSR-3/Monolog: `stderr` + OTel Logs handler + processors; один логгер на канал с переключаемым `RequestLogContext`
- `SafeLogger` / `SafeDiagnostics` — ошибки логгера/диагностики не ломают запрос; диагностика идёт в `php://stderr` (работает в php-fpm) с fallback на `error_log()`, после redaction, одинаковые сообщения — не чаще раза на процесс
- `SecretRedactor` / `RedactionProcessor` — ключи, Bearer, query, ENV (значения длиннее 4 символов, по границам слов), вложенные структуры
- `TracingMiddleware` — HTTP SERVER span, W3C `traceparent`, `X-Request-Id`, `X-Trace-Id`, request context, lifecycle-слушатели
- Yii2: `TracingBootstrap`, `PsrLogTarget`, `LogotelContext`, `PsrRequestFactory`
- DB CLIENT spans: `TracedPdo`, `EloquentQueryListener`

## Установка

```bash
composer require magput/logotel:^2.0
```

Локально (path-репозиторий):

```json
{
  "repositories": [
    { "type": "path", "url": "../logotel" }
  ],
  "require": {
    "magput/logotel": "^2.0"
  }
}
```

Версия 2.0.0 удаляет namespace `Magput\Debug\*` и debug-слой. Обратная совместимость для этих классов не поддерживается.

## ENV

Приложение не задаёт OTLP endpoint в коде. Используются стандартные переменные:

- `OTEL_SERVICE_NAME`, `OTEL_SERVICE_VERSION`, `OTEL_RESOURCE_ATTRIBUTES`
- `OTEL_EXPORTER_OTLP_ENDPOINT`, `OTEL_EXPORTER_OTLP_PROTOCOL`, `OTEL_EXPORTER_OTLP_HEADERS`
- `OTEL_EXPORTER_OTLP_TIMEOUT`, `OTEL_EXPORTER_OTLP_TRACES_TIMEOUT`, `OTEL_EXPORTER_OTLP_LOGS_TIMEOUT`
- `OTEL_SDK_DISABLED`, `OTEL_TRACES_EXPORTER`, `OTEL_LOGS_EXPORTER`
- `APP_ENV`, `APP_DEBUG`, `APP_LOG_LEVEL`, `HTTP_LOG_BODY_MAX` (default 4096)

Defaults: timeout 500 мс, `OTEL_TRACES_EXPORTER=otlp`, `OTEL_LOGS_EXPORTER=otlp`, `OTEL_METRICS_EXPORTER=none`, `OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318`. Если endpoint не задан явно, `OpenTelemetrySdk::register()` один раз на процесс пишет диагностику «OTLP endpoint is not configured, using default http://localhost:4318».

`OTEL_SDK_DISABLED=true` — SDK не регистрируется, OTel handler не вешается, логи идут только в `stderr`/Yii-канал.

## Slim / PSR-15

```php
use Magput\Logotel\Http\TracingMiddleware;
use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;

OpenTelemetrySdk::register('docs-api');

$context = new RequestLogContext();
$logger = LoggerFactory::create('API', $context);
$app->add(new TracingMiddleware($context, $logger));
```

### Процессоры Monolog

**Используйте `LoggerFactory::create()`**: он сам расставляет процессоры с учётом того, что `Logger::pushProcessor()` добавляет процессор в начало списка (LIFO) и процессоры выполняются в порядке, обратном вызову `pushProcessor()`.

Нужный порядок выполнения: `RequestContextProcessor` → `TraceContextProcessor` → дополнительные → `RedactionProcessor`.

При ручной сборке `Monolog\Logger` пушите процессоры в **обратном** порядке (первым — тот, что выполнится последним):

```php
$logger->pushProcessor(new RedactionProcessor());        // выполнится последним
foreach (array_reverse($extraProcessors) as $p) {
    $logger->pushProcessor($p);
}
$logger->pushProcessor(new TraceContextProcessor());
$logger->pushProcessor(new RequestContextProcessor($context)); // выполнится первым
```

`RequestContextProcessor` не зависит от порядка: исключение извлекается из `context['exception']` (как `Throwable` или уже отредактированный `RedactionProcessor` массив `exception.type/message/stacktrace`), а существующие `extra['exception.*']` не перезаписываются. Поэтому `exception.*` попадают в `extra` даже при «наивном» порядке.

`LoggerFactory::create($channel, $context)` возвращает один логгер на канал; повторный вызов с другим `RequestLogContext` переключает контекст уже созданных процессоров (актуально для RoadRunner/Swoole/очередей и тестов). `extraProcessors`, `level` и `stderr` фиксируются при первом создании канала.

### Request context и логирование

- 4xx — запись `HTTP request` уровня `warning`, 5xx — `error` (всегда, независимо от `APP_LOG_LEVEL`);
- в `extra` каждого лога запроса `RequestContextProcessor` добавляет `request_id`, `http.request.method`, `url.path`, `http.route` (как только маршрут известен), `http.response.status_code` (как только известен статус), `service.name`;
- успешные 2xx/3xx — только при `APP_LOG_LEVEL=DEBUG`;
- необработанное исключение из handler'а логируется по `LogLevelPolicy::forUncaught()` и пробрасывается дальше;
- `APP_LOG_LEVEL=DEBUG` добавляет `http.request.query`/`http.request.body` в каждый запрос; иначе query/body попадают в extra только для 4xx/5xx;
- ошибка логгера, OTel handler'а, процессора, диагностики или lifecycle-слушателя не превращает успешный/обработанный ответ в 500: `TracingMiddleware` оборачивает переданный logger в `SafeLogger` и дополнительно страхует вызовы логирования.

### HTTP route и url.path

`http.route` заполняется **только шаблоном маршрута** (`__route__`/`routingResults` с `getPattern()`), сырой путь запроса с ID туда не подставляется — он всегда пишется отдельно как `url.path`. `url.path` в `extra` есть с начала запроса (в Slim — `$request->getUri()->getPath()`, в Yii2 — `getPathInfo()`); `http.route` появляется только тогда, когда маршрут определён. Если шаблона в атрибутах запроса нет, `http.route` отсутствует, а имя span'а — только метод (`GET`). Чтобы шаблон был доступен, маршрутизация Slim должна быть снаружи `TracingMiddleware`:

```php
$app->add(new TracingMiddleware($context, $logger));
$app->addRoutingMiddleware(); // последним add() → внешний слой, выполняет routing раньше TracingMiddleware
```

(порядок `$app->add()` в Slim: последний добавленный выполняется первым). Если routing остаётся внутри, `http.route` будет пустым — это ожидаемо и не ломает `url.path`.

### Lifecycle-слушатели

`TracingMiddleware` принимает `RequestLifecycleListenerInterface` (или callable) для записи request log во внешнее хранилище:

- `onRequestStart($request)` вызывается **после** создания и активации SERVER span и простановки `X-Trace-Id`, `X-Request-Id`, `traceparent` в `$request`: уже на старте доступны `CorrelationIds::traceId()/spanId()` и заголовки корреляции; тяжёлые операции тут не стоит запускать;
- `onRequestEnd($request, $response, $error)` вызывается до `detach()`/`end()` span;
- ошибка слушателя не ломает ответ и не маскирует исключение handler'а;
- при ошибке создания span middleware продолжает работу без телеметрии: обе нотификации (start/end) вызываются симметрично, но без активного span и trace-заголовков; `X-Request-Id` в запрос ставится всё равно.

`X-Trace-Id` без `traceparent` (legacy-совместимость) создаёт синтетический remote parent с флагами `TraceFlags::DEFAULT`: `trace_id` сохраняется для корреляции, но решение о сэмплировании остаётся за настроенным сэмплером (`parentbased_*`), а не форсируется в `SAMPLED`. На время запроса middleware выставляет `$_SERVER['X-Trace-Id']`, `$_SERVER['X-Trace-ID']`, `$_SERVER['HTTP_TRACEPARENT']` для legacy-кода и восстанавливает прежние значения в `finally`.

### HTTP query/body и заголовки

- поток читается ограниченно (`HTTP_LOG_BODY_MAX + 1` байт, позиция seekable-потока сохраняется); non-seekable тело не читается;
- `multipart/*`, `application/octet-stream`, `application/pdf`, архивы, `image/*`, `audio/*`, `video/*`, `font/*` не читаются в тело: возвращается `[omitted: binary]`; для uploaded files пишутся только метаданные (`clientFilename`, `size`, `mediaType`);
- обрезка тела O(n) и по UTF-8 (`mb_strcut` + scrub), маркер `...[truncated]` входит в лимит, итог всегда валидный UTF-8;
- заголовки — whitelist (`content-type`, `user-agent`, `accept`, `x-request-id`, `x-trace-id`, `traceparent`); `Authorization`, `Cookie` и прочие `isSensitiveKey`-заголовки передаются как `=> [REDACTED]` (факт наличия без значения); остальные заголовки отбрасываются.

## Yii2

```php
'bootstrap' => [
    \Magput\Logotel\Yii2\TracingBootstrap::class,
    'log',
],
'components' => [
    'log' => [
        'targets' => [
            [
                'class' => \Magput\Logotel\Yii2\PsrLogTarget::class,
                'levels' => ['error', 'warning', 'info'],
                'logVars' => [],
            ],
        ],
    ],
],
```

Yii2 Debugger остаётся в `yii2-debug-module`.

- `PsrLogTarget` по умолчанию единственный OTel-target процесса: второй target с `otelTarget = true` автоматически отключается (`enabled = false`). Для дополнительного не-OTel target задайте `'otelTarget' => false`. На каждом `export()` target заново передаёт актуальный `LogotelContext::get()` в `LoggerFactory::create()`, поэтому после `LogotelContext::set()`/сброса фабрики логгер получает новый контекст.
- `LEVEL_TRACE`/`LEVEL_PROFILE*` пересылаются только при `APP_LOG_LEVEL=DEBUG`.
- `TracingBootstrap` в `finishRequest()` сбрасывает `LogotelContext` (логи в shutdown/после `EVENT_AFTER_REQUEST` не получают чужой `request_id`) и восстанавливает `$_SERVER['X-Trace-Id']`.
- `http.route` в Yii-логах/span'ах — `requestedRoute` (или отсутствует, пока маршрут не определён); сырой URL в `http.route` не подставляется. `url.path` (путь запроса) пишется в extra каждого лога запроса с самого его начала — в том числе до того, как Yii определил маршрут.
- 4xx/5xx в `TracingBootstrap::finishRequest()` логируются всегда: запись отправляется в PSR-логгер канала `yii` (`LoggerFactory::create('yii', $context)`), уровень `warning` для 4xx и `error` для 5xx, сообщение вида `HTTP request GET site/missing -> 404`. Request-атрибуты (`request_id`, `http.request.method`, `http.route`, `url.path`, `http.response.status_code`) добавляются в `extra` штатным `RequestContextProcessor`; отдельной Yii-категории (`logotel.tracing`) у этой записи нет — источник виден по каналу `yii`.
- `PsrRequestFactory` не вызывает `getRawBody()` и `getBodyParams()` для бинарных/multipart content-type. Обычное тело читается из `php://input` не больше лимита; уже закэшированное Yii тело обрезается, новое безлимитное чтение не запускается. Обрезка UTF-8-безопасная.

## SQL CLIENT spans

```php
use Magput\Logotel\Telemetry\Database\DbSpanConfig;
use Magput\Logotel\Telemetry\Database\EloquentQueryListener;
use Magput\Logotel\Telemetry\Database\TracedPdo;

$spanConfig = DbSpanConfig::fromArray($config + ['driver' => 'mysql']);
$pdo = new TracedPdo($dsn, $user, $pass);
$pdo->enableTracing($spanConfig);
EloquentQueryListener::register($capsule->getConnection(), $spanConfig);
```

`db.statement` обрезается по UTF-8 с включённым в лимит маркером. Для CTE (`WITH ... SELECT`) `db.operation` = `WITH`, имя span'а — `WITH <table>` (первая найденная таблица из `FROM/INTO/UPDATE/JOIN`); это стоит учитывать в дашбордах.

## Совместимость

- PHP `^8.1`, `ext-json`, `ext-mbstring`
- OpenTelemetry SDK `^1.15`, exporter-otlp `^1.4`, logger-monolog `^1.2`
- Yii2 `~2.0` (опционально, для адаптеров)

## Тесты

```bash
composer install
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```

`phpunit.xml.dist` в репозитории содержит testsuites `unit` и `integration` (mock OTLP receiver + `OtlpExportTest`).
