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
            return $record->with(
                message: SecretRedactor::redact($record->message),
                context: $this->redactArray($record->context),
                extra: $this->redactArray($record->extra),
            );
        } catch (Throwable) {
            return $record->with(
                message: SecretRedactor::REDACTED,
                context: [],
                extra: ['redaction_failed' => true],
            );
        }
    }

    /**
     * @param array $data
     * @return array
     */
    private function redactArray(array $data): array
    {
        $redacted = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && SecretRedactor::isSensitiveKey($key)) {
                $redacted[$key] = SecretRedactor::REDACTED;
                continue;
            }

            $redacted[$key] = SecretRedactor::redactValue($value);
        }

        return $redacted;
    }
}
