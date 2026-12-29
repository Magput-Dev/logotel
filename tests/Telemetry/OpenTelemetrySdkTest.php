<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Telemetry;

use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OpenTelemetrySdk::class)]
final class OpenTelemetrySdkTest extends TestCase
{
    public function testRegisterWithEmptyEndpointUsesDefaultAndInitializes(): void
    {
        $previousEndpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        $previousEnv = $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? null;
        $previousServer = $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? null;
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        unset($_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'], $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT']);
        putenv('OTEL_SDK_DISABLED=false');
        $_ENV['OTEL_SDK_DISABLED'] = 'false';
        $_SERVER['OTEL_SDK_DISABLED'] = 'false';

        try {
            OpenTelemetrySdk::resetForTests();
            OpenTelemetrySdk::register('logotel-test');

            self::assertSame('http://localhost:4318', getenv('OTEL_EXPORTER_OTLP_ENDPOINT'));
            self::assertTrue(OpenTelemetrySdk::isRegistered());
        } finally {
            OpenTelemetrySdk::resetForTests();
            putenv('OTEL_SDK_DISABLED');
            unset($_ENV['OTEL_SDK_DISABLED'], $_SERVER['OTEL_SDK_DISABLED']);
            if (is_string($previousEndpoint) && $previousEndpoint !== '') {
                putenv('OTEL_EXPORTER_OTLP_ENDPOINT=' . $previousEndpoint);
            } else {
                putenv('OTEL_EXPORTER_OTLP_ENDPOINT');
            }
            if (is_string($previousEnv)) {
                $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = $previousEnv;
            } else {
                unset($_ENV['OTEL_EXPORTER_OTLP_ENDPOINT']);
            }
            if (is_string($previousServer)) {
                $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] = $previousServer;
            } else {
                unset($_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT']);
            }
        }
    }

    #[RunInSeparateProcess]
    public function testRegisterIsIdempotentAndHonorsSdkDisabled(): void
    {
        putenv('OTEL_SDK_DISABLED=true');
        $_ENV['OTEL_SDK_DISABLED'] = 'true';
        $_SERVER['OTEL_SDK_DISABLED'] = 'true';

        OpenTelemetrySdk::resetForTests();
        OpenTelemetrySdk::register('logotel-test');
        OpenTelemetrySdk::register('logotel-test');

        self::assertTrue(OpenTelemetrySdk::isRegistered());
        self::assertFalse(OpenTelemetrySdk::isInitialized());
    }
}
