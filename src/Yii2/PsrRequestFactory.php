<?php

declare(strict_types=1);

namespace Magput\Logotel\Yii2;

use Magput\Logotel\Logging\HeaderPolicy;
use Magput\Logotel\Logging\RequestPayload;
use Magput\Logotel\Logging\SecretRedactor;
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
        $rawBody = $request->getRawBody();
        $bodyParams = $request->getBodyParams();
        if (is_array($bodyParams) && $bodyParams !== []) {
            $encoded = json_encode(SecretRedactor::redactValue($bodyParams), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $body = is_string($encoded) ? $encoded : '';
        } else {
            $body = SecretRedactor::redact($rawBody);
        }

        $max = RequestPayload::maxBodyBytes();
        if ($max > 0 && strlen($body) > $max) {
            $body = self::truncateUtf8($body, $max) . RequestPayload::TRUNCATED_SUFFIX;
        }

        $headers = [];
        foreach ($request->getHeaders()->toArray() as $name => $values) {
            $headers[(string)$name] = $values;
        }

        $incomingRequestId = trim((string)$request->headers->get('X-Request-Id', ''));

        return [
            'method' => $request->getMethod(),
            'route' => $request->getUrl(),
            'query' => SecretRedactor::redact($query),
            'body' => $body,
            'headers' => HeaderPolicy::filter($headers),
            'requestId' => $incomingRequestId !== '' ? $incomingRequestId : null,
        ];
    }

    private static function truncateUtf8(string $value, int $max): string
    {
        if ($max <= 0 || strlen($value) <= $max) {
            return $value;
        }

        $cut = substr($value, 0, $max);
        if (function_exists('mb_strlen')) {
            while ($cut !== '' && !mb_check_encoding($cut, 'UTF-8')) {
                $cut = substr($cut, 0, -1);
            }
        }

        return $cut;
    }
}
