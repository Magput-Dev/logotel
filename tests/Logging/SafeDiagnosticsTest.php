<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Logging;

use Magput\Logotel\Logging\SafeDiagnostics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SafeDiagnostics::class)]
final class SafeDiagnosticsTest extends TestCase
{
    public function testWriteDoesNotUseStderrConstantAndDoesNotThrow(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Logging/SafeDiagnostics.php');
        self::assertStringContainsString('php://stderr', $source);
        self::assertStringContainsString('error_log', $source);
        self::assertDoesNotMatchRegularExpression('/\\bSTDERR\\b/', $source);

        SafeDiagnostics::reset();
        SafeDiagnostics::write('diagnostic without stderr constant');
        SafeDiagnostics::write('diagnostic without stderr constant');
        $this->addToAssertionCount(1);
    }
}
