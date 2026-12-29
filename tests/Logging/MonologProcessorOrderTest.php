<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Logging;

use Magput\Logotel\Logging\RedactionProcessor;
use Magput\Logotel\Logging\RequestContextProcessor;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Logging\TraceContextProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Проверяет §1.3: exception.* и redaction не зависят от порядка pushProcessor (LIFO).
 *
 * @internal
 */
#[CoversClass(RequestContextProcessor::class)]
#[CoversClass(RedactionProcessor::class)]
final class MonologProcessorOrderTest extends TestCase
{
    public function testExceptionAttributesAppearEvenWithNaiveProcessorOrder(): void
    {
        $context = new RequestLogContext();
        $context->requestId = 'rid-order';
        $handler = new TestHandler();
        $logger = new Logger('order-test');
        $logger->pushHandler($handler);

        // "Наивный" порядок из сервисов: выполнение будет обратным (Redaction первым).
        $logger->pushProcessor(new TraceContextProcessor());
        $logger->pushProcessor(new RequestContextProcessor($context));
        $logger->pushProcessor(new RedactionProcessor());

        $logger->error('failed', [
            'password' => 'secret-pass',
            'exception' => new RuntimeException('boom token=leak-me-value'),
        ]);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        $record = $records[0];

        self::assertSame('rid-order', $record->extra['request_id'] ?? null);
        self::assertSame(RuntimeException::class, $record->extra['exception.type'] ?? null);
        self::assertArrayHasKey('exception.message', $record->extra);
        self::assertArrayHasKey('exception.stacktrace', $record->extra);
        self::assertStringNotContainsString('leak-me-value', (string)$record->extra['exception.message']);
        self::assertStringContainsString('[REDACTED]', (string)$record->extra['exception.message']);
        self::assertStringNotContainsString('secret-pass', (string)json_encode($record->context));
    }

    public function testRedactionProcessorStillRunsLastWithLoggerFactoryOrder(): void
    {
        $context = new RequestLogContext();
        $context->requestId = 'rid-factory';
        $handler = new TestHandler();
        $logger = new Logger('factory-order');
        $logger->pushHandler($handler);

        // Порядок LoggerFactory: push Redaction первым → выполнится последним.
        $logger->pushProcessor(new RedactionProcessor());
        $logger->pushProcessor(new TraceContextProcessor());
        $logger->pushProcessor(new RequestContextProcessor($context));

        $logger->error('failed', [
            'password' => 'secret-pass',
            'exception' => new RuntimeException('boom token=leak-me-value'),
        ]);

        $record = $handler->getRecords()[0];
        self::assertSame(RuntimeException::class, $record->extra['exception.type'] ?? null);
        self::assertStringNotContainsString('leak-me-value', (string)($record->extra['exception.message'] ?? ''));
        self::assertStringNotContainsString('secret-pass', (string)json_encode($record->context));
    }
}
