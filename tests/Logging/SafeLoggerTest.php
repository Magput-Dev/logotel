<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Logging;

use DateTimeImmutable;
use Magput\Logotel\Logging\SafeLogger;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(SafeLogger::class)]
final class SafeLoggerTest extends TestCase
{
    public function testHandlerFailureDoesNotEscapeAnyLevelMethod(): void
    {
        $handler = new class extends AbstractProcessingHandler {
            protected function write(LogRecord $record): void
            {
                throw new RuntimeException('handler failed');
            }
        };
        $safe = new SafeLogger(new Logger('safe-test', [$handler]));

        $safe->debug('debug');
        $safe->info('info');
        $safe->notice('notice');
        $safe->warning('warning');
        $safe->error('error');
        $safe->critical('critical');
        $safe->alert('alert');
        $safe->emergency('emergency');
        $safe->log('info', 'generic');

        $this->addToAssertionCount(1);
    }
}
