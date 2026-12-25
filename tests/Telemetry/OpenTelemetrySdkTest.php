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
