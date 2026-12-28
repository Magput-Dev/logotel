<?php

declare(strict_types=1);

namespace Magput\Logotel\Telemetry;

use Magput\Logotel\Logging\SafeDiagnostics;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\NoopLoggerProvider;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\SdkAutoloader;
use Throwable;

/**
 * Подключает OpenTelemetry SDK после загрузки ENV.
 */
final class OpenTelemetrySdk
{
    private static bool $registered = false;
    private static bool $initialized = false;

    public static function register(?string $defaultServiceName = null): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        try {
            $configuredEndpoint = OpenTelemetryEnv::read('OTEL_EXPORTER_OTLP_ENDPOINT');
            OpenTelemetryEnv::apply($defaultServiceName);

            if (OpenTelemetryEnv::isSdkDisabled() || (class_exists(Sdk::class) && Sdk::isDisabled())) {
                return;
            }

            if ($configuredEndpoint === '') {
                // OpenTelemetryEnv::apply() подставляет default http://localhost:4318;
                // сообщаем один раз на процесс, чтобы дефолт не был молчаливым.
                SafeDiagnostics::write(
                    'OpenTelemetry OTLP endpoint is not configured, using default '
                    . OpenTelemetryEnv::read('OTEL_EXPORTER_OTLP_ENDPOINT')
                );
            }

            if (OpenTelemetryEnv::read('OTEL_EXPORTER_OTLP_ENDPOINT') === '') {
                SafeDiagnostics::write('OpenTelemetry SDK skipped: OTLP endpoint is empty');
                return;
            }

            if (!class_exists(SdkAutoloader::class) ||
                !method_exists(SdkAutoloader::class, 'autoload')
            ) {
                return;
            }

            SdkAutoloader::autoload();
            if (!self::loggerProviderIsActive()) {
                // autoload мог не настроить провайдер (disabled/нет SDK) — не вешаем handler на Noop.
                return;
            }
            self::$initialized = true;
        } catch (Throwable $e) {
            SafeDiagnostics::write('OpenTelemetry SDK initialization failed', $e);
        }
    }

    public static function isRegistered(): bool
    {
        return self::$registered;
    }

    public static function isInitialized(): bool
    {
        return self::$initialized;
    }

    private static function loggerProviderIsActive(): bool
    {
        if (!class_exists(Globals::class) || !class_exists(NoopLoggerProvider::class)) {
            return false;
        }

        try {
            return !Globals::loggerProvider() instanceof NoopLoggerProvider;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Сброс состояния для тестов. В production не используется.
     *
     * @internal
     */
    public static function resetForTests(): void
    {
        self::$registered = false;
        self::$initialized = false;
    }
}
