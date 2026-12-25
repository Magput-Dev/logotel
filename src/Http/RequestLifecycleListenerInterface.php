<?php

declare(strict_types=1);

namespace Magput\Logotel\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Опциональный слушатель жизненного цикла HTTP-запроса.
 * Ошибка listener'а не должна ломать ответ и не маскирует исключение handler'а.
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
