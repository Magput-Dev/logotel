<?php

declare(strict_types=1);

namespace Magput\Logotel\Yii2;

use Magput\Logotel\Logging\HeaderPolicy;
use Magput\Logotel\Logging\RequestPayload;
use Magput\Logotel\Logging\SecretRedactor;
use Throwable;
use Yii;
use yii\web\Request as YiiRequest;

/**
 * Извлекает поля HTTP-запроса Yii2 для request context без обязательной конвертации в PSR-7 factory.
 */
final class PsrRequestFactory
{
    /**
     * @return array{
     *     method: string,
     *     route: string,
     *     query: string,
     *     body: string,
     *     headers: array<string, string>,
     *     requestId: string|null
     * }
     */
    public static function fromYiiRequest(YiiRequest $request): array
    {
        $queryParams = $request->getQueryParams();
        $query = $queryParams !== [] ? http_build_query($queryParams) : '';
        $contentType = strtolower((string)$request->getHeaders()->get('Content-Type', ''));
        $max = RequestPayload::maxBodyBytes();

        $files = self::uploadedFiles();
        if (RequestPayload::isBinaryContentType($contentType)) {
            // Не вызываем getBodyParams()/getRawBody(): для файла это читает всё тело.
            if ($files === []) {
                $body = RequestPayload::OMITTED_BINARY;
            } else {
                $encoded = json_encode(
                    ['_files' => $files],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                $body = is_string($encoded) ? $encoded : RequestPayload::OMITTED_BINARY;
            }
        } else {
            $bodyParams = $request->getBodyParams();
            if (is_array($bodyParams) && ($bodyParams !== [] || $files !== [])) {
                $normalized = SecretRedactor::redactValue($bodyParams);
                if (!is_array($normalized)) {
                    $normalized = [];
                }
                if ($files !== []) {
                    $normalized['_files'] = $files;
                }
                $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $body = is_string($encoded) ? $encoded : '';
            } else {
                $raw = self::readRawBodyLimited($request, $max);
                $body = SecretRedactor::redact($raw);
            }
        }

        $body = RequestPayload::truncate($body, $max);

        $headers = [];
        foreach ($request->getHeaders()->toArray() as $name => $values) {
            $headers[(string)$name] = $values;
        }

        $incomingRequestId = trim((string)$request->headers->get('X-Request-Id', ''));
        $route = '';
        if (class_exists(Yii::class, false) && isset(Yii::$app) && is_string(Yii::$app->requestedRoute ?? null)) {
            $route = (string)Yii::$app->requestedRoute;
        }

        return [
            'method' => $request->getMethod(),
            'route' => $route,
            'query' => SecretRedactor::redact($query),
            'body' => $body,
            'headers' => HeaderPolicy::filter($headers),
            'requestId' => $incomingRequestId !== '' ? $incomingRequestId : null,
        ];
    }

    /**
     * Читает не больше $max + 1 байт. getRawBody() не вызывается: он читает php://input целиком.
     * Уже закэшированное Yii тело обрезается, но новое чтение без лимита не запускается.
     */
    private static function readRawBodyLimited(YiiRequest $request, int $max): string
    {
        $stream = @fopen('php://input', 'rb');
        if (is_resource($stream)) {
            try {
                $raw = stream_get_contents($stream, $max + 1);
                if (is_string($raw) && $raw !== '') {
                    return $raw;
                }
            } finally {
                fclose($stream);
            }
        }

        $cached = self::cachedRawBody($request);
        if ($cached === null || $cached === '') {
            return '';
        }

        return strlen($cached) > $max + 1 ? substr($cached, 0, $max + 1) : $cached;
    }

    private static function cachedRawBody(YiiRequest $request): ?string
    {
        try {
            $property = new \ReflectionProperty($request, '_rawBody');
            $value = $property->getValue($request);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Метаданные загруженных файлов без содержимого/tmp-путей.
     *
     * @return array<string, mixed>
     */
    private static function uploadedFiles(): array
    {
        $files = $GLOBALS['_FILES'] ?? [];
        if (!is_array($files) || $files === []) {
            return [];
        }

        return self::normalizeFiles($files);
    }

    /**
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private static function normalizeFiles(array $files): array
    {
        $out = [];
        foreach ($files as $key => $file) {
            if (is_array($file) && array_key_exists('name', $file)) {
                $out[$key] = [
                    'name' => $file['name'] ?? null,
                    'type' => $file['type'] ?? null,
                    'size' => $file['size'] ?? null,
                ];
                continue;
            }
            if (is_array($file)) {
                $out[$key] = self::normalizeFiles($file);
            }
        }

        return $out;
    }
}
