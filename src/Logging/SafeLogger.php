<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * Обёртка PSR-3: ошибки handler'а/Collector не пробрасываются в бизнес-код.
 */
final class SafeLogger extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $inner,
    ) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->log($level, $message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }
}
