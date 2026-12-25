<?php

declare(strict_types=1);

namespace Magput\Logotel\Telemetry;

use Magput\Logotel\Logging\SafeDiagnostics;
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
            OpenTelemetryEnv::apply($defaultServiceName);

            if (OpenTelemetryEnv::isSdkDisabled() || (class_exists(Sdk::class) && Sdk::isDisabled())) {
                return;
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
