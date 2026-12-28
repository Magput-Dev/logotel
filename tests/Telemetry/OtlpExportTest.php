<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Telemetry;

use Magput\Logotel\Http\TracingMiddleware;
use Magput\Logotel\Logging\LoggerFactory;
use Magput\Logotel\Logging\RequestLogContext;
use Magput\Logotel\Telemetry\OpenTelemetryEnv;
use Magput\Logotel\Telemetry\OpenTelemetrySdk;
use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\SdkAutoloader;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Group('integration')]
#[CoversNothing]
final class OtlpExportTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testApplicationLogReachesMockCollector(): void
    {
        if (!class_exists(SdkAutoloader::class)) {
            self::markTestSkipped('OpenTelemetry SDK is not installed');
        }

        $captureDir = sys_get_temp_dir() . '/otlp-capture-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($captureDir, 0777, true));

        $port = self::freePort();
        $router = __DIR__ . '/mock-otlp-receiver.php';
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['file', $captureDir . '/server.log', 'w'],
            2 => ['file', $captureDir . '/server.log', 'w'],
        ];
        $env = getenv() ?: [];
        $env['OTLP_CAPTURE_DIR'] = $captureDir;
        $process = proc_open(
            ['php', '-S', '127.0.0.1:' . $port, $router],
            $descriptor,
            $pipes,
            __DIR__,
            $env,
        );
        if (!is_resource($process)) {
            self::markTestSkipped('Unable to start mock OTLP receiver');
        }
        fclose($pipes[0]);

        try {
            self::waitForServer($port);

            putenv('OTEL_SDK_DISABLED=false');
            putenv('OTEL_PHP_AUTOLOAD_ENABLED=true');
            putenv('OTEL_SERVICE_NAME=logotel');
            putenv('OTEL_SERVICE_VERSION=1.0.0');
            putenv('OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=local');
            putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:' . $port);
            putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf');
            putenv('OTEL_EXPORTER_OTLP_TIMEOUT=500');
            putenv('OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=500');
            putenv('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT=500');
            putenv('OTEL_TRACES_EXPORTER=otlp');
            putenv('OTEL_LOGS_EXPORTER=otlp');
            putenv('OTEL_METRICS_EXPORTER=none');
            putenv('OTEL_BSP_SCHEDULE_DELAY=50');
            putenv('OTEL_BLRP_SCHEDULE_DELAY=50');
            putenv('OTEL_PHP_LOG_DESTINATION=none');
            putenv('OTEL_PHP_MONOLOG_ATTRIB_MODE=otel');
            $_ENV['OTEL_SDK_DISABLED'] = 'false';
            $_ENV['OTEL_PHP_AUTOLOAD_ENABLED'] = 'true';
            $_ENV['OTEL_SERVICE_NAME'] = 'logotel';
            $_ENV['OTEL_SERVICE_VERSION'] = '1.0.0';
            $_ENV['OTEL_RESOURCE_ATTRIBUTES'] = 'deployment.environment.name=local';
            $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://127.0.0.1:' . $port;
            $_ENV['OTEL_EXPORTER_OTLP_PROTOCOL'] = 'http/protobuf';
            $_ENV['OTEL_EXPORTER_OTLP_TIMEOUT'] = '500';
            $_ENV['OTEL_EXPORTER_OTLP_TRACES_TIMEOUT'] = '500';
            $_ENV['OTEL_EXPORTER_OTLP_LOGS_TIMEOUT'] = '500';
            $_ENV['OTEL_TRACES_EXPORTER'] = 'otlp';
            $_ENV['OTEL_LOGS_EXPORTER'] = 'otlp';

            OpenTelemetrySdk::resetForTests();
            LoggerFactory::reset();
            OpenTelemetrySdk::register('logotel');
            self::assertTrue(OpenTelemetrySdk::isInitialized());

            $context = new RequestLogContext();
            $logger = LoggerFactory::create('API', $context, [], null, false);
            $middleware = new TracingMiddleware($context, $logger);
            $handler = $this->createStub(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn((new ResponseFactory())->createResponse(500));
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', 'http://127.0.0.1/health')
                ->withHeader('X-Request-Id', 'otlp-rid-1');
            $middleware->process($request, $handler);
            $logger->warning('otel-integration-probe', [
                'probe' => true,
                'password' => 'secret-value-123',
                'exception' => new \RuntimeException('failed token=leak-me-secret'),
            ]);

            $loggerProvider = Globals::loggerProvider();
            if (method_exists($loggerProvider, 'forceFlush')) {
                $loggerProvider->forceFlush();
            }
            if (method_exists($loggerProvider, 'shutdown')) {
                $loggerProvider->shutdown();
            }

            $logsFile = $captureDir . '/otlp-v1_logs.bin';
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline && !is_file($logsFile)) {
                usleep(50000);
            }

            self::assertFileExists($logsFile, 'Mock collector did not receive /v1/logs');
            $payload = (string)file_get_contents($logsFile);
            self::assertNotSame('', $payload);
            self::assertStringContainsString('otel-integration-probe', $payload);
            self::assertStringContainsString('otlp-rid-1', $payload);
            self::assertStringContainsString('request_id', $payload);
            self::assertStringContainsString('http.response.status_code', $payload);
            self::assertStringContainsString('exception.type', $payload);
            self::assertStringNotContainsString('secret-value-123', $payload);
            self::assertStringNotContainsString('leak-me-secret', $payload);
            // Логи экспортируются как LogRecords в /v1/logs (файл otlp-v1_logs.bin).
            $meta = json_decode(
                (string)file_get_contents($captureDir . '/otlp-v1_logs.meta'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            self::assertSame('POST', $meta['method']);
            self::assertSame('application/x-protobuf', $meta['content_type']);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    #[RunInSeparateProcess]
    public function testUnavailableCollectorDoesNotBreakLogging(): void
    {
        putenv('OTEL_SDK_DISABLED=false');
        putenv('OTEL_PHP_AUTOLOAD_ENABLED=true');
        putenv('OTEL_SERVICE_NAME=logotel');
        putenv('OTEL_SERVICE_VERSION=1.0.0');
        $port = self::freePort();
        $blackhole = self::startBlackhole($port);
        self::waitForServer($port);

        putenv('OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=local');
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:' . $port);
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf');
        putenv('OTEL_EXPORTER_OTLP_TIMEOUT=500');
        putenv('OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=500');
        putenv('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT=500');
        putenv('OTEL_TRACES_EXPORTER=otlp');
        putenv('OTEL_LOGS_EXPORTER=otlp');
        putenv('OTEL_METRICS_EXPORTER=none');
        putenv('OTEL_PHP_LOG_DESTINATION=none');
        putenv('OTEL_BLRP_SCHEDULE_DELAY=1');
        $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://127.0.0.1:' . $port;
        $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://127.0.0.1:' . $port;
        $_ENV['OTEL_EXPORTER_OTLP_TIMEOUT'] = '500';
        $_ENV['OTEL_EXPORTER_OTLP_TRACES_TIMEOUT'] = '500';
        $_ENV['OTEL_EXPORTER_OTLP_LOGS_TIMEOUT'] = '500';

        OpenTelemetrySdk::resetForTests();
        LoggerFactory::reset();
        OpenTelemetrySdk::register('logotel');

        $logger = LoggerFactory::create('API', new RequestLogContext(), [], null, false);
        $started = microtime(true);
        $logger->error('collector-down-probe');

        $loggerProvider = Globals::loggerProvider();
        if (method_exists($loggerProvider, 'forceFlush')) {
            $loggerProvider->forceFlush();
        }
        $elapsed = microtime(true) - $started;

        self::assertLessThan(
            4.0,
            $elapsed,
            'Unavailable collector must honor the 500 ms OTLP timeout instead of the 10 s default'
        );

        if (is_resource($blackhole)) {
            proc_terminate($blackhole);
            proc_close($blackhole);
        }
    }

    #[RunInSeparateProcess]
    public function testYiiLogReachesMockCollectorAsLogRecord(): void
    {
        $yii = dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        if (!is_file($yii) || !class_exists(SdkAutoloader::class)) {
            self::markTestSkipped('yiisoft/yii2 or OpenTelemetry SDK is not installed');
        }
        require_once $yii;

        $captureDir = sys_get_temp_dir() . '/otlp-yii-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($captureDir, 0777, true));
        $port = self::freePort();
        $process = self::startReceiver($captureDir, $port);
        if (!is_resource($process)) {
            self::markTestSkipped('Unable to start mock OTLP receiver');
        }

        $app = null;
        try {
            self::waitForServer($port);
            self::configureOtel($port);

            OpenTelemetrySdk::resetForTests();
            LoggerFactory::reset();
            \Magput\Logotel\Yii2\PsrLogTarget::resetForTests();
            \Magput\Logotel\Yii2\TracingBootstrap::resetForTests();
            \Magput\Logotel\Yii2\LogotelContext::resetForTests();

            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/health';
            $_SERVER['SCRIPT_NAME'] = '/index.php';
            $_SERVER['SCRIPT_FILENAME'] = __FILE__;
            $_SERVER['HTTP_X_REQUEST_ID'] = 'yii-otlp-rid';

            $app = new \yii\web\Application([
                'id' => 'logotel-yii-otlp',
                'basePath' => sys_get_temp_dir(),
                'bootstrap' => [\Magput\Logotel\Yii2\TracingBootstrap::class],
                'components' => [
                    'request' => [
                        'cookieValidationKey' => 'test-key',
                        'scriptUrl' => '/index.php',
                    ],
                    'log' => [
                        'targets' => [[
                            'class' => \Magput\Logotel\Yii2\PsrLogTarget::class,
                            'levels' => ['error', 'warning', 'info'],
                            'logVars' => [],
                            'exportInterval' => 1,
                            'stderr' => false,
                        ]],
                    ],
                ],
            ]);
            $app->errorHandler->unregister();
            $app->trigger(\yii\base\Application::EVENT_BEFORE_REQUEST);
            \Yii::warning('yii-otlp-probe password=secret-value-123', 'app');
            $target = $app->log->targets[0] ?? null;
            self::assertInstanceOf(\Magput\Logotel\Yii2\PsrLogTarget::class, $target);
            $target->collect(\Yii::getLogger()->messages, true);

            $loggerProvider = Globals::loggerProvider();
            if (method_exists($loggerProvider, 'forceFlush')) {
                $loggerProvider->forceFlush();
            }
            if (method_exists($loggerProvider, 'shutdown')) {
                $loggerProvider->shutdown();
            }

            $logsFile = $captureDir . '/otlp-v1_logs.bin';
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline && !is_file($logsFile)) {
                usleep(50000);
            }

            self::assertFileExists($logsFile, 'Yii log was not exported to /v1/logs');
            $payload = (string)file_get_contents($logsFile);
            self::assertStringContainsString('yii-otlp-probe', $payload);
            self::assertStringContainsString('yii-otlp-rid', $payload);
            self::assertStringNotContainsString('secret-value-123', $payload);
            $meta = json_decode(
                (string)file_get_contents($captureDir . '/otlp-v1_logs.meta'),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            self::assertSame('application/x-protobuf', $meta['content_type']);
        } finally {
            if ($app !== null) {
                $app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
                \Yii::$app = null;
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    private static function startReceiver(string $captureDir, int $port): mixed
    {
        $router = __DIR__ . '/mock-otlp-receiver.php';
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['file', $captureDir . '/server.log', 'w'],
            2 => ['file', $captureDir . '/server.log', 'w'],
        ];
        $env = getenv() ?: [];
        $env['OTLP_CAPTURE_DIR'] = $captureDir;
        $process = proc_open(
            ['php', '-S', '127.0.0.1:' . $port, $router],
            $descriptor,
            $pipes,
            __DIR__,
            $env,
        );
        if (is_resource($process)) {
            fclose($pipes[0]);
        }

        return $process;
    }

    private static function configureOtel(int $port): void
    {
        putenv('OTEL_SDK_DISABLED=false');
        putenv('OTEL_PHP_AUTOLOAD_ENABLED=true');
        putenv('OTEL_SERVICE_NAME=logotel');
        putenv('OTEL_SERVICE_VERSION=1.0.0');
        putenv('OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=local');
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:' . $port);
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf');
        putenv('OTEL_EXPORTER_OTLP_TIMEOUT=500');
        putenv('OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=500');
        putenv('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT=500');
        putenv('OTEL_TRACES_EXPORTER=otlp');
        putenv('OTEL_LOGS_EXPORTER=otlp');
        putenv('OTEL_METRICS_EXPORTER=none');
        putenv('OTEL_BSP_SCHEDULE_DELAY=50');
        putenv('OTEL_BLRP_SCHEDULE_DELAY=50');
        putenv('OTEL_PHP_LOG_DESTINATION=none');
        putenv('OTEL_PHP_MONOLOG_ATTRIB_MODE=otel');
        $_ENV['OTEL_SDK_DISABLED'] = 'false';
        $_ENV['OTEL_PHP_AUTOLOAD_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'logotel';
        $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://127.0.0.1:' . $port;
        $_ENV['OTEL_EXPORTER_OTLP_PROTOCOL'] = 'http/protobuf';
        $_ENV['OTEL_EXPORTER_OTLP_TIMEOUT'] = '500';
        $_ENV['OTEL_TRACES_EXPORTER'] = 'otlp';
        $_ENV['OTEL_LOGS_EXPORTER'] = 'otlp';
        $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://127.0.0.1:' . $port;
    }

    /**
     * Принимает TCP и не отвечает, чтобы экспортёр ждал OTEL timeout, а не получал connection refused.
     */
    private static function startBlackhole(int $port): mixed
    {
        $script = sys_get_temp_dir() . '/otlp-blackhole-' . $port . '.php';
        file_put_contents($script, <<<'PHP'
<?php
$address = $argv[1] ?? '127.0.0.1:9';
$server = stream_socket_server('tcp://' . $address, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr . PHP_EOL);
    exit(1);
}
$deadline = time() + 20;
while (time() < $deadline) {
    $client = @stream_socket_accept($server, 1);
    if (is_resource($client)) {
        // Не отвечаем: экспортёр должен упереться в OTEL timeout, а не в connection refused.
        continue;
    }
}
fclose($server);
PHP);
        $process = proc_open(
            ['php', $script, '127.0.0.1:' . $port],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (is_resource($process)) {
            fclose($pipes[0]);
        }

        return $process;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $parts = explode(':', $name);

        return (int)end($parts);
    }

    private static function waitForServer(int $port): void
    {
        $deadline = microtime(true) + 3;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($fp)) {
                fclose($fp);
                return;
            }
            usleep(50000);
        }

        self::fail('Mock OTLP receiver did not start on port ' . $port);
    }
}
