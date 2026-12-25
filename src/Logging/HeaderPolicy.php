<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

/**
 * Передаёт в логи заголовки только из whitelist. Authorization/Cookie маскируются всегда.
 */
final class HeaderPolicy
{
    public const WHITELIST = [
        'content-type',
        'user-agent',
        'accept',
        'x-request-id',
        'x-trace-id',
        'traceparent',
    ];

    /**
     * @param array<string, mixed> $headers
     * @return array<string, string>
     */
    public static function filter(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $normalized = strtolower((string)$name);
            if (SecretRedactor::isSensitiveKey($normalized) || $normalized === 'authorization' || $normalized === 'cookie') {
                $out[$normalized] = SecretRedactor::REDACTED;
                continue;
            }
            if (!in_array($normalized, self::WHITELIST, true)) {
                continue;
            }
            if (is_array($value)) {
                $value = implode(', ', array_map(static fn (mixed $item): string => (string)$item, $value));
            }
            $out[$normalized] = SecretRedactor::redact((string)$value);
        }

        return $out;
    }
}
