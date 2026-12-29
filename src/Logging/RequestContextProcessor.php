<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Добавляет request/exception атрибуты в extra.
 *
 * Не зависит от порядка Monolog-процессоров: исключение берётся и из
 * context['exception'] (Throwable или уже отредактированный массив), и из extra,
 * чтобы RedactionProcessor и дополнительные процессоры могли выполняться в любом порядке.
 */
final class RequestContextProcessor implements ProcessorInterface
{
    public function __construct(
        private RequestLogContext $requestLogContext,
    ) {}

    public function setContext(RequestLogContext $requestLogContext): void
    {
        $this->requestLogContext = $requestLogContext;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = $record->extra;
        if ($this->requestLogContext->requestId !== null) {
            $extra['request_id'] = $this->requestLogContext->requestId;
        }
        if ($this->requestLogContext->method !== null) {
            $extra['http.request.method'] = $this->requestLogContext->method;
        }
        if ($this->requestLogContext->urlPath !== null && $this->requestLogContext->urlPath !== '') {
            $extra['url.path'] = $this->requestLogContext->urlPath;
        }
        if ($this->requestLogContext->route !== null && $this->requestLogContext->route !== '') {
            $extra['http.route'] = $this->requestLogContext->route;
        }
        if ($this->requestLogContext->statusCode !== null) {
            $extra['http.response.status_code'] = $this->requestLogContext->statusCode;
        }
        if ($this->requestLogContext->serviceName !== null) {
            $extra['service.name'] = $this->requestLogContext->serviceName;
        }
        if ($this->requestLogContext->headers !== []) {
            $extra['http.request.headers'] = $this->requestLogContext->headers;
        }
        if (LogLevelPolicy::shouldIncludeHttpPayload($this->requestLogContext->statusCode)) {
            if ($this->requestLogContext->query !== null) {
                $extra[RequestPayload::QUERY_KEY] = $this->requestLogContext->query;
            }
            if ($this->requestLogContext->body !== null) {
                $extra[RequestPayload::BODY_KEY] = $this->requestLogContext->body;
            }
        }

        $context = $record->context;
        $exception = $context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            $this->addExceptionAttribute($extra, 'exception.type', $exception::class);
            $this->addExceptionAttribute($extra, 'exception.message', $exception->getMessage());
            $this->addExceptionAttribute($extra, 'exception.stacktrace', $exception->getTraceAsString());
        } elseif (is_array($exception)) {
            // RedactionProcessor мог выполниться раньше и превратить Throwable в массив.
            foreach (['exception.type', 'exception.message', 'exception.stacktrace'] as $key) {
                if (array_key_exists($key, $exception)) {
                    $this->addExceptionAttribute($extra, $key, $exception[$key]);
                }
            }
        }

        return $record->with(extra: $extra);
    }

    /**
     * Не перезаписывает exception.*, если они уже были добавлены другим процессором/логгером.
     *
     * @param array<string, mixed> $extra
     */
    private function addExceptionAttribute(array &$extra, string $key, mixed $value): void
    {
        if (!array_key_exists($key, $extra)) {
            $extra[$key] = $value;
        }
    }
}
