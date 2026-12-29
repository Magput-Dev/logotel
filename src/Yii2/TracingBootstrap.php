<?php

declare(strict_types=1);

namespace Magput\Logotel\Yii2;

use Magput\Logotel\Logging\CorrelationIds;
use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\SafeDiagnostics;
use Magput\Logotel\Telemetry\OpenTelemetryEnv;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use Ramsey\Uuid\Uuid;
use Throwable;
use Yii;
use yii\base\Application;
use yii\base\BootstrapInterface;
use yii\web\Application as WebApplication;
use yii\web\Response;

/**
 * Yii2 bootstrap: регистрирует OTel SDK, HTTP SERVER span и request context.
 * Mongo/debug storage не использует.
 */
final class TracingBootstrap implements BootstrapInterface
{
    public const HEADER_TRACE_ID = 'X-Trace-Id';
    public const HEADER_REQUEST_ID = 'X-Request-Id';

    private static bool $booted = false;

    private ?ScopeInterface $scope = null;
    private mixed $span = null;

    /** @var array{exists: bool, value: mixed} */
    private array $previousServerTraceId = ['exists' => false, 'value' => null];

    public function bootstrap($app): void
    {
        $serviceName = OpenTelemetryEnv::read('OTEL_SERVICE_NAME') ?: (string)$app->id;
        OpenTelemetrySdk::register($serviceName !== '' ? $serviceName : null);

        if (self::$booted) {
            return;
        }
        self::$booted = true;

        $app->on(Application::EVENT_BEFORE_REQUEST, function () use ($app): void {
            $this->startRequest($app);
        });
        $app->on(Application::EVENT_AFTER_REQUEST, function () use ($app): void {
            $this->finishRequest($app);
        });

        if ($app instanceof WebApplication) {
            $app->response->on(Response::EVENT_BEFORE_SEND, function () use ($app): void {
                $this->writeResponseHeaders($app);
            });
        }
    }

    private function startRequest(Application $app): void
    {
        try {
            $context = LogotelContext::get();
            $context->reset();
            $context->serviceName = OpenTelemetryEnv::read('OTEL_SERVICE_NAME') ?: (string)$app->id;

            if ($app instanceof WebApplication) {
                $fields = PsrRequestFactory::fromYiiRequest($app->request);
                $context->requestId = $fields['requestId'] ?? Uuid::uuid4()->toString();
                $context->method = $fields['method'];
                $context->route = $fields['route'] !== '' ? $fields['route'] : null;
                $context->query = $fields['query'];
                $context->body = $fields['body'];
                $context->headers = $fields['headers'];
                $parent = $this->extractParentContext($app);
                // Путь запроса без script name и query: доступен сразу, в отличие от http.route.
                $urlPath = '/' . ltrim((string)$app->request->getPathInfo(), '/');
                $context->urlPath = $urlPath;
            } else {
                $context->requestId = Uuid::uuid4()->toString();
                $context->method = 'COMMAND';
                $params = $app->request->getParams();
                $context->route = 'php yii ' . implode(' ', is_array($params) ? $params : []);
                $parent = Context::getCurrent();
                $urlPath = null;
            }

            $tracerName = OpenTelemetryEnv::read('OTEL_SERVICE_NAME') ?: (string)$app->id ?: 'app';
            $spanName = $context->route !== null && $context->route !== ''
                ? ($context->method ?? 'GET') . ' ' . $context->route
                : ($context->method ?? 'GET');
            $builder = Globals::tracerProvider()
                ->getTracer($tracerName)
                ->spanBuilder($spanName)
                ->setParent($parent)
                ->setSpanKind($app instanceof WebApplication ? SpanKind::KIND_SERVER : SpanKind::KIND_INTERNAL)
                ->setAttribute('http.request.method', $context->method ?? '');

            if ($urlPath !== null) {
                $builder->setAttribute('url.path', $urlPath);
            }
            if ($context->route !== null && $context->route !== '') {
                $builder->setAttribute('http.route', $context->route);
            }

            $span = $builder->startSpan();

            $this->span = $span;
            $this->scope = $span->activate();

            $traceId = $span->getContext()->getTraceId();
            $this->previousServerTraceId = [
                'exists' => array_key_exists('X-Trace-Id', $_SERVER),
                'value' => $_SERVER['X-Trace-Id'] ?? null,
            ];
            $_SERVER['X-Trace-Id'] = $traceId;
            Yii::$app->params['X-Trace-Id'] = $traceId;
            Yii::$app->params['X-Request-Id'] = $context->requestId;
        } catch (Throwable $e) {
            SafeDiagnostics::write('Yii2 tracing start failed', $e);
        }
    }

    private function finishRequest(Application $app): void
    {
        try {
            $context = LogotelContext::get();
            if ($app instanceof WebApplication) {
                $context->statusCode = $app->response->statusCode;
                $context->route = $app->requestedRoute ?: $context->route;
            }

            if (
                $app instanceof WebApplication
                && $context->statusCode !== null
                && $context->statusCode >= 400
            ) {
                // 4xx/5xx логируются всегда (не только по исключениям): warning/error по LogLevelPolicy.
                // Пишем сразу через PSR-логгер, пока RequestLogContext ещё заполнен:
                // отложенный flush Yii-логгера происходит уже после reset() контекста.
                $message = 'HTTP request ' . ($context->method ?? '') . ' '
                    . ($context->route ?? '') . ' -> ' . $context->statusCode;
                $logger = LoggerFactory::create('yii', $context);
                if ($context->statusCode >= 500) {
                    $logger->error($message);
                } else {
                    $logger->warning($message);
                }
            }

            if ($this->span !== null) {
                if ($context->statusCode !== null) {
                    $this->span->setAttribute('http.response.status_code', $context->statusCode);
                    if ($context->statusCode >= 500) {
                        $this->span->setStatus(StatusCode::STATUS_ERROR);
                    }
                }
                if ($context->route !== null && $context->route !== '') {
                    $this->span->setAttribute('http.route', $context->route);
                    if (method_exists($this->span, 'updateName')) {
                        $this->span->updateName(($context->method ?? 'GET') . ' ' . $context->route);
                    }
                }
            }
        } catch (Throwable $e) {
            SafeDiagnostics::write('Yii2 tracing finish failed', $e);
        } finally {
            try {
                $this->scope?->detach();
                $this->span?->end();
            } catch (Throwable) {
            }
            $this->scope = null;
            $this->span = null;
            // Контекст не должен переживать запрос: логи в shutdown/после AFTER_REQUEST
            // не должны уходить с чужим request_id.
            LogotelContext::reset();
            if ($this->previousServerTraceId['exists']) {
                $_SERVER['X-Trace-Id'] = $this->previousServerTraceId['value'];
            } else {
                unset($_SERVER['X-Trace-Id']);
            }
            $this->previousServerTraceId = ['exists' => false, 'value' => null];
        }
    }

    private function writeResponseHeaders(Application $app): void
    {
        if (!$app instanceof WebApplication) {
            return;
        }

        try {
            $traceId = CorrelationIds::traceId()
                ?? (is_string(Yii::$app->params['X-Trace-Id'] ?? null) ? Yii::$app->params['X-Trace-Id'] : null)
                ?? ($_SERVER['X-Trace-Id'] ?? null);
            $requestId = Yii::$app->params['X-Request-Id'] ?? LogotelContext::requestId();

            if (is_string($traceId) && $traceId !== '') {
                $app->response->headers->set(self::HEADER_TRACE_ID, $traceId);
                Yii::$app->params['X-Trace-Id'] = $traceId;
            }
            if (is_string($requestId) && $requestId !== '') {
                $app->response->headers->set(self::HEADER_REQUEST_ID, $requestId);
            }
        } catch (Throwable $e) {
            SafeDiagnostics::write('Yii2 tracing headers failed', $e);
        }
    }

    private function extractParentContext(WebApplication $app): Context
    {
        $carrier = [];
        foreach ($app->request->getHeaders()->toArray() as $name => $values) {
            $carrier[strtolower((string)$name)] = is_array($values) ? (string)($values[0] ?? '') : (string)$values;
        }

        $extracted = TraceContextPropagator::getInstance()->extract($carrier);
        $extractedSpan = Span::fromContext($extracted);
        if ($extractedSpan->getContext()->isValid()) {
            return $extracted;
        }

        $incomingTraceId = trim((string)$app->request->headers->get(self::HEADER_TRACE_ID, ''));
        if ($incomingTraceId !== '' && preg_match('/^[0-9a-f]{32}$/i', $incomingTraceId) === 1) {
            // Legacy X-Trace-Id без traceparent: синтетический remote parent,
            // флаги не форсируем — решение о сэмплировании остаётся за сэмплером.
            $remote = SpanContext::createFromRemoteParent(
                strtolower($incomingTraceId),
                bin2hex(random_bytes(8)),
                TraceFlags::DEFAULT,
            );

            return Span::wrap($remote)->storeInContext(Context::getCurrent());
        }

        return Context::getCurrent();
    }

    /**
     * @internal
     */
    public static function resetForTests(): void
    {
        self::$booted = false;
        LogotelContext::resetForTests();
    }
}
