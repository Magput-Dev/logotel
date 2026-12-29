<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class RequestPayload
{
    public const QUERY_KEY = 'http.request.query';
    public const BODY_KEY = 'http.request.body';

    public const DEFAULT_BODY_MAX_BYTES = 4096;
    public const TRUNCATED_SUFFIX = '...[truncated]';
    public const OMITTED_BINARY = '[omitted: binary]';

    /**
     * @param ServerRequestInterface $request
     * @return array{http.request.query: string, http.request.body: string}
     */
    public static function fields(ServerRequestInterface $request): array
    {
        return [
            self::QUERY_KEY => self::query($request),
            self::BODY_KEY => self::body($request),
        ];
    }

    /**
     * @param ServerRequestInterface $request
     * @return string
     */
    public static function query(ServerRequestInterface $request): string
    {
        $query = $request->getUri()->getQuery();
        if ($query === '') {
            $params = $request->getQueryParams();
            if ($params !== []) {
                $query = http_build_query($params);
            }
        }

        return SecretRedactor::redact($query);
    }

    /**
     * @param ServerRequestInterface $request
     * @return string
     */
    public static function body(ServerRequestInterface $request): string
    {
        $max = self::maxBodyBytes();
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        $parsed = $request->getParsedBody();
        $files = $request->getUploadedFiles();

        if ($files !== [] || is_array($parsed) || is_object($parsed)) {
            $normalized = self::normalizeParsed($parsed);
            if ($files !== []) {
                $normalized = array_merge(
                    is_array($normalized) ? $normalized : ($normalized === null ? [] : ['body' => $normalized]),
                    ['_files' => self::normalizeParsed($files)],
                );
            }
            $json = json_encode(
                SecretRedactor::redactValue($normalized),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            return self::truncate(is_string($json) ? $json : '', $max);
        }

        if (self::isBinaryContentType($contentType)) {
            return self::OMITTED_BINARY;
        }

        if (is_string($parsed) && $parsed !== '') {
            return self::truncate(SecretRedactor::redact($parsed), $max);
        }

        $raw = self::readStream($request, $max);

        return self::truncate(SecretRedactor::redact($raw), $max);
    }

    /**
     * @return int
     */
    public static function maxBodyBytes(): int
    {
        $value = $_ENV['HTTP_LOG_BODY_MAX'] ?? $_SERVER['HTTP_LOG_BODY_MAX'] ?? getenv('HTTP_LOG_BODY_MAX');
        if ($value === false || $value === null || $value === '') {
            return self::DEFAULT_BODY_MAX_BYTES;
        }

        $bytes = (int)$value;

        return $bytes > 0 ? $bytes : self::DEFAULT_BODY_MAX_BYTES;
    }

    public static function isBinaryContentType(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($type === 'application/octet-stream') {
            return true;
        }

        foreach (['image/', 'audio/', 'video/', 'multipart/', 'font/'] as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        foreach (['application/pdf', 'application/zip', 'application/gzip', 'application/x-gzip', 'application/x-tar'] as $binary) {
            if ($type === $binary) {
                return true;
            }
        }

        return false;
    }

    /**
     * Обрезает строку до $max байт включительно с маркером, не разрывая UTF-8.
     * O(n): mb_strcut + scrub, без побайтового цикла.
     */
    public static function truncate(string $value, int $max): string
    {
        if ($max <= 0 || strlen($value) <= $max) {
            return self::ensureValidUtf8($value);
        }

        $suffix = self::TRUNCATED_SUFFIX;
        $budget = $max - strlen($suffix);
        if ($budget <= 0) {
            return self::cutUtf8($value, $max);
        }

        return self::cutUtf8($value, $budget) . $suffix;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function normalizeParsed(mixed $value): mixed
    {
        if ($value instanceof UploadedFileInterface) {
            return [
                'clientFilename' => $value->getClientFilename(),
                'size' => $value->getSize(),
                'mediaType' => $value->getClientMediaType(),
            ];
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::normalizeParsed($item);
            }

            return $out;
        }

        if (is_object($value)) {
            $encoded = json_encode($value);
            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return self::normalizeParsed($decoded);
                }
            }
        }

        return $value;
    }

    /**
     * Читает не больше $max + 1 байт, не сдвигая позицию seekable-потока.
     */
    private static function readStream(ServerRequestInterface $request, int $max): string
    {
        $stream = $request->getBody();
        if (!$stream->isSeekable()) {
            return '';
        }

        $position = $stream->tell();
        $stream->rewind();
        $raw = $stream->read($max + 1);
        $stream->seek($position);

        return $raw;
    }

    private static function cutUtf8(string $value, int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        if (strlen($value) <= $bytes) {
            return self::ensureValidUtf8($value);
        }

        if (function_exists('mb_strcut')) {
            $cut = mb_strcut($value, 0, $bytes, 'UTF-8');
            if ($cut === false) {
                $cut = substr($value, 0, $bytes);
            }
        } else {
            $cut = substr($value, 0, $bytes);
        }

        return self::ensureValidUtf8($cut);
    }

    private static function ensureValidUtf8(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (function_exists('mb_check_encoding') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (function_exists('mb_scrub')) {
            $scrubbed = mb_scrub($value, 'UTF-8');
            if (is_string($scrubbed)) {
                return $scrubbed;
            }
        }

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            if (is_string($converted)) {
                return $converted;
            }
        }

        $converted = preg_replace('/[\x80-\xFF]/', '', $value);

        return is_string($converted) ? $converted : '';
    }
}
