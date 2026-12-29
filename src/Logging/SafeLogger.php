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

    public function emergency(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->emergency($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function alert(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->alert($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function critical(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->critical($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function error(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->error($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function warning(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->warning($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function notice(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->notice($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function info(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->info($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }

    public function debug(string|Stringable $message, array $context = []): void
    {
        try {
            $this->inner->debug($message, $context);
        } catch (Throwable $e) {
            SafeDiagnostics::write('Logger handler failed', $e);
        }
    }
}
