<?php

declare(strict_types=1);

namespace Magput\Logotel\Http;

use Fig\Http\Message\StatusCodeInterface;
use Magput\Logotel\Logging\HeaderPolicy;
use Magput\Logotel\Logging\HttpErrorLog;
use Magput\Logotel\Logging\LogLevelPolicy;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Logging\RequestPayload;
use Magput\Logotel\Logging\SafeDiagnostics;
use Magput\Logotel\Logging\SafeLogger;
use Magput\Logotel\Logging\SecretRedactor;
use Magput\Logotel\Telemetry\OpenTelemetryEnv;
use Override;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * PSR-15 middleware: SERVER span, W3C traceparent, X-Request-Id/X-Trace-Id, request context.
 *
 * Lifecycle listeners:
 * - onRequestStart вызывается после попытки создать и активировать span и проставить
 *   X-Trace-Id/X-Request-Id/traceparent. При успехе уже на старте доступны
 *   CorrelationIds::traceId()/spanId() и заголовки корреляции.
 * - Если создание span упало, запрос продолжается без телеметрии: onRequestStart и
 *   onRequestEnd всё равно вызываются симметрично, но trace-заголовков и активного span нет.
 *   X-Request-Id в запрос ставится в любом случае.
 * - onRequestEnd вызывается до detach()/end() — доступны $response/$error; span активен, только если создался.
 * - Ошибка телеметрии/логгера/listener'а не ломает ответ и не превращает 200 в 500.
 */
final class TracingMiddleware implements MiddlewareInterface
{
    public const HEADER_TRACE_ID = 'X-Trace-Id';
    public const HEADER_REQUEST_ID = 'X-Request-Id';

    /** @var list<RequestLifecycleListenerInterface|callable> */
    private array $lifecycleListeners;

    private LoggerInterface $logger;

    private RequestLogContext $requestLogContext;

    /**
     * @param list<RequestLifecycleListenerInterface|callable> $lifecycleListeners
     */
    public function __construct(
        RequestLogContext $requestLogContext,
        LoggerInterface $logger,
        array $lifecycleListeners = [],
    ) {
        $this->requestLogContext = $requestLogContext;
        $this->logger = $logger instanceof SafeLogger ? $logger : new SafeLogger($logger);
        $this->lifecycleListeners = $lifecycleListeners;
    }

    /**
     * @param RequestLifecycleListenerInterface|callable $listener
     */
    public function addLifecycleListener(RequestLifecycleListenerInterface|callable $listener): void
    {
        $this->lifecycleListeners[] = $listener;
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestId = $this->resolveRequestId($request);
        $this->requestLogContext->reset();
        $this->requestLogContext->requestId = $requestId;
        $this->requestLogContext->method = $request->getMethod();
        $this->requestLogContext->urlPath = $request->getUri()->getPath();
        $route = HttpErrorLog::route($request);
        $this->requestLogContext->route = $route !== '' ? $route : null;
        $this->requestLogContext->serviceName = OpenTelemetryEnv::read('OTEL_SERVICE_NAME') ?: null;
        $payload = RequestPayload::fields($request);
        $this->requestLogContext->query = $payload[RequestPayload::QUERY_KEY];
        $this->requestLogContext->body = $payload[RequestPayload::BODY_KEY];
        $this->requestLogContext->headers = HeaderPolicy::filter($request->getHeaders());

        $previousServerVars = $this->captureServerVars();
        $span = null;
        $scope = null;
        $traceId = '';

        try {
            $parent = $this->extractParentContext($request);
            $span = Globals::tracerProvider()
                ->getTracer($this->tracerName())
                ->spanBuilder($this->spanName($request, $route))
                ->setParent($parent)
                ->setSpanKind(SpanKind::KIND_SERVER)
                ->setAttribute('http.request.method', $request->getMethod())
                ->setAttribute('url.path', $request->getUri()->getPath())
                ->setAttribute('url.scheme', $request->getUri()->getScheme())
                ->setAttribute('user_agent.original', $request->getHeaderLine('User-Agent'))
                ->startSpan();

            if ($route !== '') {
                $span->setAttribute('http.route', $route);
            }

            $scope = $span->activate();
            $traceId = $span->getContext()->getTraceId();
            $traceparent = $this->formatTraceparent($span);

            $_SERVER['X-Trace-Id'] = $traceId;
            $_SERVER['X-Trace-ID'] = $traceId;
            $_SERVER['HTTP_TRACEPARENT'] = $traceparent;

            $request = $request
                ->withHeader(self::HEADER_TRACE_ID, $traceId)
                ->withHeader(self::HEADER_REQUEST_ID, $requestId)
                ->withHeader('traceparent', $traceparent);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Tracing middleware span start failed', $e);
            $span = null;
            $scope = null;
            $traceId = '';
        }

        if (!$request->hasHeader(self::HEADER_REQUEST_ID)) {
            $request = $request->withHeader(self::HEADER_REQUEST_ID, $requestId);
        }

        // При успешном span слушатель видит активный span и заголовки корреляции.
        // При ошибке создания span старт и конец всё равно симметричны, но без trace.
        $this->notifyStart($request);

        $response = null;
        $error = null;

        try {
            $response = $handler->handle($request);
            $status = $response->getStatusCode();

            $resolvedRoute = HttpErrorLog::route($request);
            if ($resolvedRoute !== '') {
                $route = $resolvedRoute;
                $this->requestLogContext->route = $route;
            }

            $this->requestLogContext->statusCode = $status;
            $this->logRequest($request, $status, $route);

            if ($span !== null) {
                $span->setAttribute('http.response.status_code', $status);
                if ($route !== '') {
                    $span->setAttribute('http.route', $route);
                    if (method_exists($span, 'updateName')) {
                        $span->updateName($request->getMethod() . ' ' . $route);
                    }
                }
                if ($status >= StatusCodeInterface::STATUS_INTERNAL_SERVER_ERROR) {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                }
            }

            $response = $response->withHeader(self::HEADER_REQUEST_ID, $requestId);
            if ($traceId !== '') {
                $response = $response->withHeader(self::HEADER_TRACE_ID, $traceId);
            }

            return $response;
        } catch (Throwable $e) {
            $error = $e;
            if ($span !== null) {
                $span->recordException($e);
                $span->setStatus(StatusCode::STATUS_ERROR, SecretRedactor::redact($e->getMessage()));
            }
            $this->logUnhandledException($request, $e);
            throw $e;
        } finally {
            $this->notifyEnd($request, $response, $error);
            $scope?->detach();
            $span?->end();
            $this->requestLogContext->reset();
            $this->restoreServerVars($previousServerVars);
        }
    }

    private function logRequest(ServerRequestInterface $request, int $status, string $route): void
    {
        $context = [
            'http.response.status_code' => $status,
            'http.request.method' => $request->getMethod(),
            'url.path' => $request->getUri()->getPath(),
            RequestPayload::QUERY_KEY => $this->requestLogContext->query ?? '',
            RequestPayload::BODY_KEY => $this->requestLogContext->body ?? '',
        ];
        if ($route !== '') {
            $context['http.route'] = $route;
        }

        if ($status >= StatusCodeInterface::STATUS_BAD_REQUEST) {
            $level = LogLevelPolicy::forHttpStatus($status);
            $this->safeLog($level, 'HTTP request', $context);

            return;
        }

        if (!LogLevelPolicy::isDebug()) {
            return;
        }

        $this->safeLog('debug', 'HTTP request', $context);
    }

    private function logUnhandledException(ServerRequestInterface $request, Throwable $exception): void
    {
        try {
            $level = LogLevelPolicy::forUncaught(
                $exception,
                StatusCodeInterface::STATUS_INTERNAL_SERVER_ERROR,
            );
            $context = array_merge(
                [
                    'exception' => $exception,
                    'http.response.status_code' => StatusCodeInterface::STATUS_INTERNAL_SERVER_ERROR,
                    'http.request.method' => $request->getMethod(),
                    'url.path' => $request->getUri()->getPath(),
                ],
                RequestPayload::fields($request),
            );
            $route = HttpErrorLog::route($request);
            if ($route !== '') {
                $context['http.route'] = $route;
            }

            $this->safeLog($level, 'Unhandled HTTP request exception', $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Tracing middleware error logging failed', $e);
        }
    }

    private function safeLog(string $level, string $message, array $context): void
    {
        try {
            match ($level) {
                'emergency' => $this->logger->emergency($message, $context),
                'alert' => $this->logger->alert($message, $context),
                'critical' => $this->logger->critical($message, $context),
                'error' => $this->logger->error($message, $context),
                'warning' => $this->logger->warning($message, $context),
                'notice' => $this->logger->notice($message, $context),
                'info' => $this->logger->info($message, $context),
                default => $this->logger->debug($message, $context),
            };
        } catch (Throwable $e) {
            SafeDiagnostics::write('Tracing middleware logging failed', $e);
        }
    }

    private function tracerName(): string
    {
        return OpenTelemetryEnv::read('OTEL_SERVICE_NAME') ?: 'app';
    }

    private function extractParentContext(ServerRequestInterface $request): Context
    {
        $carrier = [];
        foreach ($request->getHeaders() as $name => $values) {
            $carrier[strtolower((string)$name)] = $values[0] ?? '';
        }

        $extracted = TraceContextPropagator::getInstance()->extract($carrier);
        $extractedSpan = Span::fromContext($extracted);
        if ($extractedSpan->getContext()->isValid()) {
            return $extracted;
        }

        $incomingTraceId = $this->header($request, self::HEADER_TRACE_ID);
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

    private function resolveRequestId(ServerRequestInterface $request): string
    {
        $incoming = $this->header($request, self::HEADER_REQUEST_ID);
        if ($incoming !== '') {
            return $incoming;
        }

        return Uuid::uuid4()->toString();
    }

    private function spanName(ServerRequestInterface $request, string $route): string
    {
        if ($route === '') {
            return $request->getMethod();
        }

        return $request->getMethod() . ' ' . $route;
    }

    private function formatTraceparent(SpanInterface $span): string
    {
        $context = $span->getContext();
        $flags = $context->isSampled() ? '01' : '00';

        return sprintf('00-%s-%s-%s', $context->getTraceId(), $context->getSpanId(), $flags);
    }

    private function header(ServerRequestInterface $request, string $name): string
    {
        return trim($request->getHeaderLine($name));
    }

    /**
     * @return array<string, array{exists: bool, value: mixed}>
     */
    private function captureServerVars(): array
    {
        $vars = [];
        foreach (['X-Trace-Id', 'X-Trace-ID', 'HTTP_TRACEPARENT'] as $key) {
            $vars[$key] = [
                'exists' => array_key_exists($key, $_SERVER),
                'value' => $_SERVER[$key] ?? null,
            ];
        }

        return $vars;
    }

    /**
     * @param array<string, array{exists: bool, value: mixed}> $vars
     */
    private function restoreServerVars(array $vars): void
    {
        foreach ($vars as $key => $state) {
            if ($state['exists']) {
                $_SERVER[$key] = $state['value'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }

    private function notifyStart(ServerRequestInterface $request): void
    {
        foreach ($this->lifecycleListeners as $listener) {
            try {
                if ($listener instanceof RequestLifecycleListenerInterface) {
                    $listener->onRequestStart($request);
                    continue;
                }
                $listener('start', $request, null, null);
            } catch (Throwable $e) {
                SafeDiagnostics::write('Request lifecycle listener start failed', $e);
            }
        }
    }

    private function notifyEnd(
        ServerRequestInterface $request,
        ?ResponseInterface $response,
        ?Throwable $error,
    ): void {
        foreach ($this->lifecycleListeners as $listener) {
            try {
                if ($listener instanceof RequestLifecycleListenerInterface) {
                    $listener->onRequestEnd($request, $response, $error);
                    continue;
                }
                $listener('end', $request, $response, $error);
            } catch (Throwable $e) {
                SafeDiagnostics::write('Request lifecycle listener end failed', $e);
            }
        }
    }
}
