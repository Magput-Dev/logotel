<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Logging;

use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
#[CoversClass(LoggerFactory::class)]
final class LoggerFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        LoggerFactory::reset();
        OpenTelemetrySdk::resetForTests();
    }

    protected function tearDown(): void
    {
        LoggerFactory::reset();
        OpenTelemetrySdk::resetForTests();
    }

    public function testCreateReturnsCachedLoggerForSameChannel(): void
    {
        $first = LoggerFactory::create('api', new RequestLogContext());
        $second = LoggerFactory::create('api', new RequestLogContext());

        self::assertSame($first, $second);
    }

    public function testSecondCreateSwitchesRequestContext(): void
    {
        $records = new \ArrayObject();
        $capture = new class($records) implements ProcessorInterface {
            public function __construct(private readonly \ArrayObject $records) {}

            public function __invoke(LogRecord $record): LogRecord
            {
                $this->records[] = $record;

                return $record;
            }
        };

        $context1 = new RequestLogContext();
        $context1->requestId = 'rid-one';
        $logger = LoggerFactory::create('ctx-channel', $context1, [$capture], null, true);
        self::assertInstanceOf(LoggerInterface::class, $logger);
        $logger->info('first');

        $context2 = new RequestLogContext();
        $context2->requestId = 'rid-two';
        $sameLogger = LoggerFactory::create('ctx-channel', $context2, [], null, true);
        self::assertSame($logger, $sameLogger);
        $logger->info('second');

        self::assertCount(2, $records);
        self::assertSame('rid-one', $records[0]->extra['request_id'] ?? null);
        self::assertSame('rid-two', $records[1]->extra['request_id'] ?? null);
    }

    public function testLogDoesNotThrowWhenHandlerFails(): void
    {
        $logger = LoggerFactory::create('safe-channel', new RequestLogContext(), [], null, false);
        $logger->error('probe', ['password' => 'secret-value']);

        $this->addToAssertionCount(1);
    }
}
