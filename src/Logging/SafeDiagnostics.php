<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Throwable;

/**
 * Пишет диагностику в stderr после redaction. Ошибка самой диагностики не пробрасывается.
 */
final class SafeDiagnostics
{
    public static function write(string $message, ?Throwable $error = null): void
    {
        try {
            $text = $message;
            if ($error !== null) {
                $text .= ': ' . $error->getMessage();
            }

            fwrite(STDERR, SecretRedactor::redact($text) . PHP_EOL);
        } catch (Throwable) {
            fwrite(STDERR, 'logotel diagnostic failed' . PHP_EOL);
        }
    }
}
