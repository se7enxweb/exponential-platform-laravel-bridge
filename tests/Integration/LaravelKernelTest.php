<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Tests\Integration;

use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Laravel\Kernel\LaravelKernel;
use Exponential\MultiKernel\Laravel\Kernel\LaravelKernelFactory;
use Exponential\MultiKernel\Runtime\GlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Laravel 13 in-process, against the real framework (a dev dependency of this package). */
final class LaravelKernelTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Illuminate\Foundation\Application::class)) {
            self::markTestSkipped('Laravel runs proxied on this line (Synergy 5.4); it is not installed here.');
        }
    }

    private static function kernel(): LaravelKernel
    {
        $kernel = (new LaravelKernelFactory())->create('shop', [
            'root' => __DIR__ . '/../Fixtures/app',
            'public_base_url' => 'https://www.example.com/shop',
            'options' => ['strip_prefix' => true, 'env' => ['APP_KEY' => 'base64:' . base64_encode(str_repeat('k', 32)), 'APP_ENV' => 'production', 'LOG_CHANNEL' => 'single', 'SESSION_DRIVER' => 'array']],
        ]);
        self::assertInstanceOf(LaravelKernel::class, $kernel);

        return $kernel;
    }

    private static function request(string $path): Request
    {
        return Request::create('https://www.example.com' . $path, 'GET', [], ['PHPSESSID' => 'platform', 'eZSESSID9' => 'legacy', 'laravel_shop_session' => 'x']);
    }

    /**
     * @runInSeparateProcess
     */
    public function testRequestsInProcess(): void
    {
        $_SERVER['APP_ENV'] = 'prod';
        $before = GlobalState::capture();
        $kernel = self::kernel();
        self::assertSame(KernelMode::InProcess, $kernel->getMode());
        $r = $kernel->handle(self::request('/shop/hello'));
        self::assertSame(200, $r->getStatusCode());
        self::assertStringStartsWith('Hello from Laravel 13', (string) $r->getContent());
        self::assertSame([], $before->diff(GlobalState::capture()), 'platform state unchanged');
        self::assertSame('prod', $_SERVER['APP_ENV'], 'Laravel\'s environment stays inside');
        $data = json_decode((string) $kernel->handle(self::request('/shop/cookies'))->getContent(), true);
        self::assertSame(['laravel_shop_session'], $data['cookies'], 'platform cookies never reach Laravel');
        self::assertSame('production', $data['app_env']);
        self::assertSame('cookies', $data['path'], 'the mount prefix is stripped');
        self::assertSame(500, $kernel->handle(self::request('/shop/fail'))->getStatusCode());
        self::assertSame([], $before->diff(GlobalState::capture()));
        self::assertTrue($kernel->matches(self::request('/shop/anything')));
        self::assertFalse($kernel->matches(self::request('/blog')));
        $kernel->reset();
        self::assertSame(200, $kernel->handle(self::request('/shop/hello'))->getStatusCode(), 'a reset application boots again');
    }
}
