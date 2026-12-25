<?php

declare(strict_types=1);

namespace Magput\Logotel\Yii2;

use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\SafeDiagnostics;
use Psr\Log\LoggerInterface;
use Throwable;
use yii\log\Logger as YiiLogger;
use yii\log\Target;

/**
 * Пересылает Yii-логи в PSR-3/Monolog. По умолчанию logVars пустой, чтобы $_GET/$_SERVER не попадали в OTLP.
 */
class PsrLogTarget extends Target
{
    public $logVars = [];

    public $exportInterval = 1;

    public bool $otelTarget = true;

    public string $channel = 'yii';

    private static bool $otelTargetClaimed = false;

    private ?LoggerInterface $logger = null;

    public function init(): void
    {
        parent::init();
        $this->logVars = [];
        if ($this->otelTarget && self::$otelTargetClaimed) {
            $this->enabled = false;
            return;
        }
        if ($this->otelTarget) {
            self::$otelTargetClaimed = true;
        }
        $this->logger = LoggerFactory::create($this->channel, LogotelContext::get());
    }

    public function export(): void
    {
        $this->logger = LoggerFactory::create($this->channel, LogotelContext::get());
        if ($this->logger === null) {
            return;
        }

        foreach ($this->messages as $message) {
            try {
                [$text, $level, $category, $timestamp] = $message;
                $psrLevel = $this->mapLevel((int)$level);
                $context = [
                    'category' => (string)$category,
                    'yii.level' => (int)$level,
                    'timestamp' => $timestamp,
                ];
                if ($text instanceof Throwable) {
                    $context['exception'] = $text;
                    $text = $text->getMessage();
                } elseif (!is_string($text)) {
                    $encoded = json_encode($text, JSON_UNESCAPED_UNICODE);
                    $text = is_string($encoded) ? $encoded : get_debug_type($text);
                }
                $this->logger->log($psrLevel, $text, $context);
            } catch (Throwable $e) {
                SafeDiagnostics::write('Yii2 PsrLogTarget export failed', $e);
            }
        }
    }

    private function mapLevel(int $level): string
    {
        return match ($level) {
            YiiLogger::LEVEL_ERROR => 'error',
            YiiLogger::LEVEL_WARNING => 'warning',
            YiiLogger::LEVEL_INFO => 'info',
            YiiLogger::LEVEL_TRACE, YiiLogger::LEVEL_PROFILE, YiiLogger::LEVEL_PROFILE_BEGIN, YiiLogger::LEVEL_PROFILE_END => 'debug',
            default => 'info',
        };
    }

    /**
     * @internal
     */
    public static function resetForTests(): void
    {
        self::$otelTargetClaimed = false;
    }
}
