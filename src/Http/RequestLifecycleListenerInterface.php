<?php

declare(strict_types=1);

namespace Magput\Logotel\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Опциональный слушатель жизненного цикла HTTP-запроса.
 *
 * Гарантии:
 * - onRequestStart вызывается после попытки создать и активировать SERVER span.
 *   Если span создан, в $request уже есть X-Trace-Id, X-Request-Id и traceparent,
 *   а CorrelationIds::traceId()/spanId() непусты. X-Request-Id ставится и при ошибке span.
 * - Если создание span упало, onRequestStart и onRequestEnd всё равно вызываются
 *   симметрично, но активного span и trace-заголовков нет: телеметрия не должна ронять запрос.
 * - onRequestEnd вызывается до detach()/end() — доступны $response/$error; span активен, только если создался.
 * - Ошибка listener'а не ломает ответ и не маскирует исключение handler'а.
 * - В onRequestStart не стоит запускать тяжёлые операции: запрос ещё не обработан.
 */
interface RequestLifecycleListenerInterface
{
    public function onRequestStart(ServerRequestInterface $request): void;

    public function onRequestEnd(
        ServerRequestInterface $request,
        ?ResponseInterface $response,
        ?Throwable $error,
    ): void;
}
