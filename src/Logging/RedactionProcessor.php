<?php

declare(strict_types=1);

namespace Magput\Logotel\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

final class RedactionProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            $context = SecretRedactor::redactValue($record->context);
            $extra = SecretRedactor::redactValue($record->extra);

            return $record->with(
                message: SecretRedactor::redact($record->message),
                context: is_array($context) ? $context : $record->context,
                extra: is_array($extra) ? $extra : $record->extra,
            );
        } catch (Throwable) {
            return $record->with(
                message: SecretRedactor::REDACTED,
                context: [],
                extra: ['redaction_failed' => true],
            );
        }
    }
}
