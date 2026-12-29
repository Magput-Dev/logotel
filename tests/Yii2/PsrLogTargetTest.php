<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Yii2;

use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use Magput\Logotel\Yii2\LogotelContext;
use Magput\Logotel\Yii2\PsrLogTarget;
use Magput\Logotel\Yii2\TracingBootstrap;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\log\Logger as YiiLogger;
use yii\web\Application;

/**
 * @internal
 */
#[CoversClass(PsrLogTarget::class)]
#[CoversClass(TracingBootstrap::class)]
final class PsrLogTargetTest extends TestCase
{
    private ?Application $app = null;

    protected function setUp(): void
    {
        $yii = dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        if (!is_file($yii)) {
            self::markTestSkipped('yiisoft/yii2 is not installed');
        }
        require_once $yii;

        LoggerFactory::reset();
        OpenTelemetrySdk::resetForTests();
        PsrLogTarget::resetForTests();
        TracingBootstrap::resetForTests();
        LogotelContext::resetForTests();

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/health';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['HTTP_X_REQUEST_ID'] = 'yii-rid-1';

        $this->app = new Application([
            'id' => 'logotel-yii-test',
            'basePath' => sys_get_temp_dir(),
            'bootstrap' => [TracingBootstrap::class],
            'components' => [
                'request' => [
                    'cookieValidationKey' => 'test-key',
                    'scriptUrl' => '/index.php',
                ],
                'log' => [
                    'targets' => [
                        [
                            'class' => PsrLogTarget::class,
                            'levels' => ['error', 'warning', 'info'],
                            'logVars' => [],
                            'exportInterval' => 1,
                        ],
                    ],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            // Application::end() вызывает exit(); для тестов достаточно AFTER_REQUEST.
            $this->app->trigger(Application::EVENT_AFTER_REQUEST);
            Yii::$app = null;
            $this->app = null;
        }
        LoggerFactory::reset();
        OpenTelemetrySdk::resetForTests();
        PsrLogTarget::resetForTests();
        TracingBootstrap::resetForTests();
        LogotelContext::resetForTests();
    }

    public function testPsrLogTargetUsesEmptyLogVarsAndRequestId(): void
    {
        self::assertNotNull($this->app);
        $this->app->trigger(Application::EVENT_BEFORE_REQUEST);

        self::assertSame('yii-rid-1', LogotelContext::requestId());

        $target = $this->app->log->targets[0] ?? null;
        self::assertInstanceOf(PsrLogTarget::class, $target);
        self::assertSame([], $target->logVars);

        Yii::info('yii-otel-probe', 'app');
        $this->app->log->targets[0]->collect(Yii::getLogger()->messages, true);

        $this->addToAssertionCount(1);
        $this->app->trigger(Application::EVENT_AFTER_REQUEST);
    }

    public function testRepeatedBootstrapDoesNotAttachAnotherRequestListener(): void
    {
        self::assertNotNull($this->app);
        $before = $this->listenerCount(Application::EVENT_BEFORE_REQUEST);
        (new TracingBootstrap())->bootstrap($this->app);
        self::assertSame($before, $this->listenerCount(Application::EVENT_BEFORE_REQUEST));
    }

    private function listenerCount(string $event): int
    {
        $component = new \ReflectionClass(\yii\base\Component::class);
        $property = $component->getProperty('_events');
        $events = $property->getValue($this->app);

        return is_array($events[$event] ?? null) ? count($events[$event]) : 0;
    }

    public function testBootstrapLogsErrorStatusWithRequestContext(): void
    {
        self::assertNotNull($this->app);
        LoggerFactory::reset();
        $records = new \ArrayObject();
        $capture = new class($records) implements ProcessorInterface {
            public function __construct(private readonly \ArrayObject $records) {}

            public function __invoke(LogRecord $record): LogRecord
            {
                $this->records[] = $record;

                return $record;
            }
        };
        LoggerFactory::create('yii', LogotelContext::get(), [$capture], null, false);

        $this->app->trigger(Application::EVENT_BEFORE_REQUEST);
        $this->app->requestedRoute = 'site/missing';
        $this->app->response->statusCode = 404;
        $this->app->trigger(Application::EVENT_AFTER_REQUEST);

        $logged = null;
        foreach ($records as $record) {
            if ($record->message === 'HTTP request GET site/missing -> 404') {
                $logged = $record;
            }
        }

        self::assertNotNull($logged);
        self::assertSame('warning', $logged->level->toPsrLogLevel());
        self::assertSame(404, $logged->extra['http.response.status_code'] ?? null);
        self::assertSame('site/missing', $logged->extra['http.route'] ?? null);
        self::assertSame('/health', $logged->extra['url.path'] ?? null);
        self::assertSame('yii-rid-1', $logged->extra['request_id'] ?? null);
    }
}
