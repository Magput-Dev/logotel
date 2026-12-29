<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use OpenTelemetry\API\Trace\Span;
use Throwable;

/**
 * Идентификаторы корреляции из request context и активного OTel span.
 * Без активного span trace_id/span_id не генерируются.
 */
final class CorrelationIds
{
    public static function requestId(?RequestLogContext $context = null): ?string
    {
        return $context?->requestId;
    }

    public static function traceId(): ?string
    {
        try {
            $spanContext = Span::getCurrent()->getContext();
            if (!$spanContext->isValid()) {
                return null;
            }

            return $spanContext->getTraceId();
        } catch (Throwable) {
            return null;
        }
    }

    public static function spanId(): ?string
    {
        try {
            $spanContext = Span::getCurrent()->getContext();
            if (!$spanContext->isValid()) {
                return null;
            }

            return $spanContext->getSpanId();
        } catch (Throwable) {
            return null;
        }
    }
}
