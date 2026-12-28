<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Throwable;

/**
 * Пишет диагностику в php://stderr после redaction с fallback на error_log().
 * Ошибка самой диагностики не пробрасывается; одинаковые сообщения — не чаще раза на процесс.
 */
final class SafeDiagnostics
{
    /** @var array<string, true> */
    private static array $reported = [];

    public static function write(string $message, ?Throwable $error = null): void
    {
        try {
            $text = $message;
            if ($error !== null && $error->getMessage() !== '') {
                $text .= ': ' . $error->getMessage();
            }
            $text = SecretRedactor::redact($text);

            if (isset(self::$reported[$text])) {
                return;
            }
            self::$reported[$text] = true;

            $line = $text . PHP_EOL;
            if (@file_put_contents('php://stderr', $line, FILE_APPEND) === false) {
                @error_log(trim($line));
            }
        } catch (Throwable) {
            // диагностика не должна ломать запрос
        }
    }

    public static function reset(): void
    {
        self::$reported = [];
    }
}
