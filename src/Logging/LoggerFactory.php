<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Magput\Logotel\Telemetry\OpenTelemetryEnv;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\Contrib\Logs\Monolog\Handler as OpenTelemetryHandler;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Единая фабрика PSR-3/Monolog логгеров: stderr + OTel Logs + processors.
 */
final class LoggerFactory
{
    /** @var array<string, LoggerInterface> */
    private static array $loggers = [];

    /** @var array<string, Logger> */
    private static array $monolog = [];

    /** @var array<string, Level> */
    private static array $levels = [];

    /** @var array<string, true> */
    private static array $otelHandlers = [];

    /**
     * @param list<ProcessorInterface> $extraProcessors processors, выполняемые до redaction
     */
    public static function create(
        string $channel,
        ?RequestLogContext $context = null,
        array $extraProcessors = [],
        ?Level $level = null,
        bool $stderr = true,
    ): LoggerInterface {
        if (isset(self::$loggers[$channel])) {
            self::attachOtelHandler($channel);

            return self::$loggers[$channel];
        }

        $level ??= LogLevelPolicy::fromEnv();
        $context ??= new RequestLogContext();
        $logger = new Logger($channel);

        if ($stderr) {
            $logger->pushHandler(new StreamHandler('php://stderr', $level));
        }

        foreach (self::processors($context, $extraProcessors) as $processor) {
            $logger->pushProcessor($processor);
        }

        self::$monolog[$channel] = $logger;
        self::$levels[$channel] = $level;
        self::attachOtelHandler($channel);

        $safe = new SafeLogger($logger);
        self::$loggers[$channel] = $safe;

        return $safe;
    }

    /**
     * @internal
     */
    public static function reset(): void
    {
        self::$loggers = [];
        self::$monolog = [];
        self::$levels = [];
        self::$otelHandlers = [];
    }

    /**
     * @param list<ProcessorInterface> $extraProcessors
     * @return list<ProcessorInterface>
     */
    private static function processors(RequestLogContext $context, array $extraProcessors): array
    {
        // Monolog вызывает processors в порядке, обратном pushProcessor.
        // Нужный порядок выполнения: Request → Trace → extra → Redaction.
        $ordered = [
            new RedactionProcessor(),
        ];
        foreach (array_reverse($extraProcessors) as $processor) {
            $ordered[] = $processor;
        }
        $ordered[] = new TraceContextProcessor();
        $ordered[] = new RequestContextProcessor($context);

        return $ordered;
    }

    private static function attachOtelHandler(string $channel): void
    {
        if (isset(self::$otelHandlers[$channel]) || !isset(self::$monolog[$channel])) {
            return;
        }

        $handler = self::createOtelHandler(self::$levels[$channel] ?? LogLevelPolicy::fromEnv());
        if ($handler === null) {
            return;
        }

        self::$monolog[$channel]->pushHandler($handler);
        self::$otelHandlers[$channel] = true;
    }

    private static function createOtelHandler(Level $level): ?HandlerInterface
    {
        if (OpenTelemetryEnv::isSdkDisabled() || !OpenTelemetrySdk::isInitialized()) {
            return null;
        }

        $exporter = strtolower(OpenTelemetryEnv::read('OTEL_LOGS_EXPORTER') ?: 'otlp');
        if ($exporter === 'none' || $exporter === '') {
            return null;
        }

        try {
            return new OpenTelemetryHandler(Globals::loggerProvider(), $level);
        } catch (Throwable $e) {
            SafeDiagnostics::write('OpenTelemetry Monolog handler failed', $e);

            return null;
        }
    }
}
