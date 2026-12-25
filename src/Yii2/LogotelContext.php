<?php

declare(strict_types=1);

namespace Magput\Logotel\Yii2;

use Magput\Logotel\Logging\CorrelationIds;
use Magput\Logotel\Logging\RequestLogContext;

/**
 * Контекст текущего Yii2-запроса. Используется processors и корреляцией записей debug-модуля.
 */
final class LogotelContext
{
    private static ?RequestLogContext $context = null;

    public static function get(): RequestLogContext
    {
        return self::$context ??= new RequestLogContext();
    }

    public static function set(RequestLogContext $context): void
    {
        self::$context = $context;
    }

    public static function requestId(): ?string
    {
        return self::get()->requestId;
    }

    public static function traceId(): ?string
    {
        return CorrelationIds::traceId();
    }

    public static function spanId(): ?string
    {
        return CorrelationIds::spanId();
    }

    public static function reset(): void
    {
        self::get()->reset();
    }

    /**
     * @internal
     */
    public static function resetForTests(): void
    {
        self::$context = null;
    }
}
