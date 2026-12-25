<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Http;

use Magput\Logotel\Http\RequestLifecycleListenerInterface;
use Magput\Logotel\Http\TracingMiddleware;
use Magput\Logotel\Logging\RequestLogContext;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Throwable;

/**
 * @internal
 */
#[CoversClass(TracingMiddleware::class)]
final class TracingMiddlewareLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        Globals::reset();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter()));
        Sdk::builder()
            ->setTracerProvider($tracerProvider)
            ->setPropagator(TraceContextPropagator::getInstance())
            ->buildAndRegisterGlobal();
    }

    protected function tearDown(): void
    {
        Globals::reset();
    }

    public function testListenerErrorDoesNotBreakResponse(): void
    {
        $listener = new class implements RequestLifecycleListenerInterface {
            public function onRequestStart(ServerRequestInterface $request): void
            {
                throw new RuntimeException('listener-start');
            }

            public function onRequestEnd(
                ServerRequestInterface $request,
                ?ResponseInterface $response,
                ?Throwable $error,
            ): void {
                throw new RuntimeException('listener-end');
            }
        };

        $middleware = new TracingMiddleware(new RequestLogContext(), new NullLogger(), [$listener]);
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(204));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/health-check');
        $response = $middleware->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }

    public function testContextIsClearedWhenHandlerThrows(): void
    {
        $context = new RequestLogContext();
        $middleware = new TracingMiddleware($context, new NullLogger());
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('boom'));

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://test/fail?token=abc');

        try {
            $middleware->process($request, $handler);
            self::fail('Handler exception must be rethrown');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertNull($context->requestId);
        self::assertNull($context->query);
    }
}
