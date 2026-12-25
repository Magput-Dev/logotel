# magput/logotel

Единственный владелец OpenTelemetry в сервисах Magput: SDK/ENV, OTLP в Collector, traces и LogRecords, PSR-3/Monolog, request/trace context, redaction, PSR-15 middleware, Yii2-адаптеры и DB spans.

Пакет **не** содержит Yii2 Debugger UI и Mongo debug storage. Хранение request/debug-логов — ответственность `magput-dev/yii2-debug-module`. Приложения отправляют телеметрию только в OpenTelemetry Collector; прямая отправка в Loki/Tempo/Grafana запрещена.

## Возможности

- `OpenTelemetrySdk` / `OpenTelemetryEnv` — идемпотентная регистрация SDK, нормализация `OTEL_*` / `APP_*`
- `LoggerFactory` — PSR-3/Monolog: `stderr` + OTel Logs handler + processors
- `SecretRedactor` / `RedactionProcessor` — ключи, Bearer, query, ENV, вложенные структуры
- `TracingMiddleware` — HTTP SERVER span, W3C `traceparent`, `X-Request-Id`, `X-Trace-Id`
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

Defaults: timeout 500 мс, `OTEL_TRACES_EXPORTER=otlp`, `OTEL_LOGS_EXPORTER=otlp`, `OTEL_METRICS_EXPORTER=none`.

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

Порядок processors: `RequestContextProcessor` → `TraceContextProcessor` → дополнительные → `RedactionProcessor`.

HTTP query/body:

- 4xx/5xx — всегда `http.request.query` и `http.request.body`
- `APP_LOG_LEVEL=DEBUG` — те же поля на каждый запрос
- секреты маскируются, body обрезается (`HTTP_LOG_BODY_MAX`)
- заголовки — только whitelist; `Authorization`/`Cookie` маскируются

`TracingMiddleware` принимает опциональные `RequestLifecycleListenerInterface` для записи request log во внешнее хранилище. Listener не пишет в Mongo из `logotel` и не ломает ответ при своей ошибке.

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

Yii2 Debugger остаётся в `yii2-debug-module`. `PsrLogTarget` по умолчанию единственный OTel-target процесса.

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

## Совместимость

- PHP `^8.1`
- OpenTelemetry SDK `^1.15`, exporter-otlp `^1.4`, logger-monolog `^1.2`
- Yii2 `~2.0` (опционально, для адаптеров)

## Тесты

```bash
composer install
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```
