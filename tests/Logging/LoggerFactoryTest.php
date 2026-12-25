<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Logging;

use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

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

    public function testLogDoesNotThrowWhenHandlerFails(): void
    {
        $logger = LoggerFactory::create('safe-channel', new RequestLogContext(), [], null, false);
        $logger->error('probe', ['password' => 'secret-value']);

        $this->addToAssertionCount(1);
    }
}
