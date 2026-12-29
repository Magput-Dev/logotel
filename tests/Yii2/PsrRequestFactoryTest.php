<?php

declare(strict_types=1);

namespace Magput\Logotel\Tests\Yii2;

use Magput\Logotel\Logging\RequestPayload;
use Magput\Logotel\Yii2\PsrRequestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\web\Application;
use yii\web\Request as YiiRequest;

/**
 * @internal
 */
#[CoversClass(PsrRequestFactory::class)]
final class PsrRequestFactoryTest extends TestCase
{
    private ?Application $app = null;

    protected function setUp(): void
    {
        $yii = dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        if (!is_file($yii)) {
            self::markTestSkipped('yiisoft/yii2 is not installed');
        }
        require_once $yii;

        $this->app = new Application([
            'id' => 'logotel-request-factory',
            'basePath' => sys_get_temp_dir(),
            'components' => [
                'request' => [
                    'cookieValidationKey' => 'test-key',
                    'scriptUrl' => '/index.php',
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Yii::$app = null;
        $this->app = null;
    }

    public function testCachedRawBodyIsTruncatedWithoutCallingUnboundedRead(): void
    {
        $request = $this->request();
        $request->headers->set('Content-Type', 'text/plain');
        $request->setRawBody(str_repeat('A', 20000));

        $fields = PsrRequestFactory::fromYiiRequest($request);

        self::assertLessThanOrEqual(RequestPayload::maxBodyBytes(), strlen($fields['body']));
        self::assertStringContainsString('...[truncated]', $fields['body']);
        self::assertStringNotContainsString(str_repeat('A', 5000), $fields['body']);
    }

    public function testBinaryContentTypeDoesNotReadRawBody(): void
    {
        $request = $this->request();
        $request->headers->set('Content-Type', 'application/octet-stream');
        $request->setRawBody(str_repeat('B', 50000));

        $fields = PsrRequestFactory::fromYiiRequest($request);

        self::assertSame(RequestPayload::OMITTED_BINARY, $fields['body']);
    }

    public function testRouteComesFromRequestedRouteNotRawPath(): void
    {
        self::assertNotNull($this->app);
        $this->app->requestedRoute = 'orders/view';
        $_SERVER['REQUEST_URI'] = '/api/v1/orders/123456';

        $fields = PsrRequestFactory::fromYiiRequest($this->request());

        self::assertSame('orders/view', $fields['route']);
        self::assertStringNotContainsString('123456', $fields['route']);
    }

    private function request(): YiiRequest
    {
        $request = $this->app?->request;
        self::assertInstanceOf(YiiRequest::class, $request);

        return $request;
    }
}
