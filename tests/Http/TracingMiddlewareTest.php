<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Http;

use Magput\Logotel\Http\TracingMiddleware;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Logging\RequestPayload;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * @internal
 */
#[CoversClass(TracingMiddleware::class)]
final class TracingMiddlewareTest extends TestCase
{
    private InMemoryExporter $exporter;

    protected function setUp(): void
    {
        Globals::reset();
        $this->exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor($this->exporter));
        Sdk::builder()
            ->setTracerProvider($tracerProvider)
            ->setPropagator(TraceContextPropagator::getInstance())
            ->buildAndRegisterGlobal();
    }

    protected function tearDown(): void
    {
        Globals::reset();
    }

    public function testAddsTraceAndRequestHeaders(): void
    {
        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger());
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse());

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health-check');
        $response = $middleware->process($request, $handler);

        $traceId = $response->getHeaderLine('X-Trace-Id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }

    public function testContinuesIncomingW3cTrace(): void
    {
        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger());
        $seenTraceId = null;
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(
            static function ($request) use (&$seenTraceId) {
                $seenTraceId = $request->getHeaderLine('X-Trace-Id');
                return (new ResponseFactory())->createResponse();
            }
        );

        $incomingTraceId = str_repeat('a', 32);
        $incomingSpanId = str_repeat('b', 16);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://test/rtoperator/program-info')
            ->withHeader('traceparent', sprintf('00-%s-%s-01', $incomingTraceId, $incomingSpanId));

        $response = $middleware->process($request, $handler);

        self::assertSame($incomingTraceId, $response->getHeaderLine('X-Trace-Id'));
        self::assertSame($incomingTraceId, $seenTraceId);
    }

    public function testContinuesIncomingXTraceId(): void
    {
        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger());
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse());

        $incomingTraceId = str_repeat('c', 32);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://test/')
            ->withHeader('X-Trace-Id', $incomingTraceId);

        $response = $middleware->process($request, $handler);

        self::assertSame($incomingTraceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testDebugLogsQueryAndBodyOnSuccess(): void
    {
        $previousLevel = $_ENV['APP_LOG_LEVEL'] ?? false;
        $previousDebug = $_ENV['APP_DEBUG'] ?? false;
        $_ENV['APP_LOG_LEVEL'] = 'DEBUG';
        $_SERVER['APP_LOG_LEVEL'] = 'DEBUG';
        putenv('APP_LOG_LEVEL=DEBUG');
        $_ENV['APP_DEBUG'] = '0';
        $_SERVER['APP_DEBUG'] = '0';
        putenv('APP_DEBUG=0');

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::once())->method('debug')->with(
                'HTTP request',
                self::callback(static function (array $context): bool {
                    return ($context['http.response.status_code'] ?? null) === 200
                        && ($context[RequestPayload::QUERY_KEY] ?? null) === 'foo=1'
                        && array_key_exists(RequestPayload::BODY_KEY, $context);
                }),
            );

            $middleware = new TracingMiddleware(new RequestLogContext(), $logger);
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn((new ResponseFactory())->createResponse());

            $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health-check?foo=1');
            $middleware->process($request, $handler);
        } finally {
            unset($_ENV['APP_LOG_LEVEL'], $_SERVER['APP_LOG_LEVEL'], $_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);
            putenv('APP_LOG_LEVEL');
            putenv('APP_DEBUG');
            if (is_string($previousLevel)) {
                $_ENV['APP_LOG_LEVEL'] = $previousLevel;
                $_SERVER['APP_LOG_LEVEL'] = $previousLevel;
                putenv('APP_LOG_LEVEL=' . $previousLevel);
            }
            if (is_string($previousDebug)) {
                $_ENV['APP_DEBUG'] = $previousDebug;
                $_SERVER['APP_DEBUG'] = $previousDebug;
                putenv('APP_DEBUG=' . $previousDebug);
            }
        }
    }

    public function testLoggerFailureDoesNotTurnResponseInto500(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willThrowException(new RuntimeException('logger down'));

        $middleware = new TracingMiddleware(new RequestLogContext(), $logger);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(404));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/missing');
        $response = $middleware->process($request, $handler);

        self::assertSame(404, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }

    public function test4xxAnd5xxAreLoggedAccordingToPolicy(): void
    {
        $previousLevel = $_ENV['APP_LOG_LEVEL'] ?? false;
        $previousDebug = $_ENV['APP_DEBUG'] ?? false;
        $_ENV['APP_LOG_LEVEL'] = 'INFO';
        $_SERVER['APP_LOG_LEVEL'] = 'INFO';
        putenv('APP_LOG_LEVEL=INFO');
        $_ENV['APP_DEBUG'] = '0';
        $_SERVER['APP_DEBUG'] = '0';
        putenv('APP_DEBUG=0');

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::once())->method('warning')->with(
                'HTTP request',
                self::callback(static function (array $context): bool {
                    return ($context['http.response.status_code'] ?? null) === 404
                        && ($context[RequestPayload::QUERY_KEY] ?? null) === 'q=1';
                }),
            );
            $logger->expects(self::once())->method('error')->with(
                'HTTP request',
                self::callback(static function (array $context): bool {
                    return ($context['http.response.status_code'] ?? null) === 500;
                }),
            );

            $middleware = new TracingMiddleware(new RequestLogContext(), $logger);
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturnOnConsecutiveCalls(
                (new ResponseFactory())->createResponse(404),
                (new ResponseFactory())->createResponse(500),
            );

            $middleware->process(
                (new ServerRequestFactory())->createServerRequest('GET', 'http://test/missing?q=1'),
                $handler
            );
            $middleware->process(
                (new ServerRequestFactory())->createServerRequest('GET', 'http://test/fail'),
                $handler
            );
        } finally {
            unset($_ENV['APP_LOG_LEVEL'], $_SERVER['APP_LOG_LEVEL'], $_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);
            putenv('APP_LOG_LEVEL');
            putenv('APP_DEBUG');
            if (is_string($previousLevel)) {
                $_ENV['APP_LOG_LEVEL'] = $previousLevel;
                $_SERVER['APP_LOG_LEVEL'] = $previousLevel;
                putenv('APP_LOG_LEVEL=' . $previousLevel);
            }
            if (is_string($previousDebug)) {
                $_ENV['APP_DEBUG'] = $previousDebug;
                $_SERVER['APP_DEBUG'] = $previousDebug;
                putenv('APP_DEBUG=' . $previousDebug);
            }
        }
    }

    public function testRouteTemplateIsUsedInsteadOfRawPath(): void
    {
        $previousLevel = $_ENV['APP_LOG_LEVEL'] ?? false;
        $_ENV['APP_LOG_LEVEL'] = 'DEBUG';
        $_SERVER['APP_LOG_LEVEL'] = 'DEBUG';
        putenv('APP_LOG_LEVEL=DEBUG');

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::once())->method('debug')->with(
                'HTTP request',
                self::callback(static function (array $context): bool {
                    return ($context['http.route'] ?? null) === '/api/v1/orders/{id}';
                }),
            );

            $route = new class {
                public function getPattern(): string
                {
                    return '/api/v1/orders/{id}';
                }
            };
            $middleware = new TracingMiddleware(new RequestLogContext(), $logger);
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(200));

            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', 'http://test/api/v1/orders/123456')
                ->withAttribute('__route__', $route);
            $middleware->process($request, $handler);

            $span = $this->serverSpans()[0] ?? null;
            self::assertNotNull($span);
            self::assertSame('GET /api/v1/orders/{id}', $span->getName());
            self::assertSame('/api/v1/orders/{id}', $span->getAttributes()->get('http.route'));
            self::assertSame('/api/v1/orders/123456', $span->getAttributes()->get('url.path'));
        } finally {
            unset($_ENV['APP_LOG_LEVEL'], $_SERVER['APP_LOG_LEVEL']);
            putenv('APP_LOG_LEVEL');
            if (is_string($previousLevel)) {
                $_ENV['APP_LOG_LEVEL'] = $previousLevel;
                $_SERVER['APP_LOG_LEVEL'] = $previousLevel;
                putenv('APP_LOG_LEVEL=' . $previousLevel);
            }
        }
    }

    public function testRawPathIsNotUsedAsHttpRouteWithoutTemplate(): void
    {
        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger());
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(200));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/api/v1/orders/123456');
        $middleware->process($request, $handler);

        $span = $this->serverSpans()[0] ?? null;
        self::assertNotNull($span);
        self::assertSame('GET', $span->getName());
        self::assertNull($span->getAttributes()->get('http.route'));
        self::assertSame('/api/v1/orders/123456', $span->getAttributes()->get('url.path'));
    }

    public function testServerSuperglobalIsRestoredAfterRequest(): void
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(200));
        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger());
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health');

        $_SERVER['X-Trace-Id'] = 'previous-trace-id';
        $middleware->process($request, $handler);
        self::assertSame('previous-trace-id', $_SERVER['X-Trace-Id']);

        unset($_SERVER['X-Trace-Id'], $_SERVER['X-Trace-ID'], $_SERVER['HTTP_TRACEPARENT']);
        $middleware->process($request, $handler);
        self::assertArrayNotHasKey('X-Trace-Id', $_SERVER);
        self::assertArrayNotHasKey('HTTP_TRACEPARENT', $_SERVER);
    }

    /**
     * @return list<SpanDataInterface>
     */
    private function serverSpans(): array
    {
        return array_values(array_filter(
            $this->exporter->getSpans(),
            static fn (SpanDataInterface $span): bool => $span->getKind() === SpanKind::KIND_SERVER,
        ));
    }

    public function testInfoDoesNotLogQueryAndBodyOnSuccess(): void
    {
        $previousLevel = $_ENV['APP_LOG_LEVEL'] ?? false;
        $previousDebug = $_ENV['APP_DEBUG'] ?? false;
        $_ENV['APP_LOG_LEVEL'] = 'INFO';
        $_SERVER['APP_LOG_LEVEL'] = 'INFO';
        putenv('APP_LOG_LEVEL=INFO');
        $_ENV['APP_DEBUG'] = '0';
        $_SERVER['APP_DEBUG'] = '0';
        putenv('APP_DEBUG=0');

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::never())->method('debug');
            $logger->expects(self::never())->method('log');

            $context = new RequestLogContext();
            $middleware = new TracingMiddleware($context, $logger);
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn((new ResponseFactory())->createResponse());

            $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health-check?foo=1');
            $middleware->process($request, $handler);

            self::assertNull($context->query);
            self::assertNull($context->statusCode);
            self::assertNull($context->requestId);
        } finally {
            unset($_ENV['APP_LOG_LEVEL'], $_SERVER['APP_LOG_LEVEL'], $_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);
            putenv('APP_LOG_LEVEL');
            putenv('APP_DEBUG');
            if (is_string($previousLevel)) {
                $_ENV['APP_LOG_LEVEL'] = $previousLevel;
                $_SERVER['APP_LOG_LEVEL'] = $previousLevel;
                putenv('APP_LOG_LEVEL=' . $previousLevel);
            }
            if (is_string($previousDebug)) {
                $_ENV['APP_DEBUG'] = $previousDebug;
                $_SERVER['APP_DEBUG'] = $previousDebug;
                putenv('APP_DEBUG=' . $previousDebug);
            }
        }
    }
}
