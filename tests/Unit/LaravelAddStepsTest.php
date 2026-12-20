<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Tests\Unit;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Laravel\Add\LaravelAddSteps;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LaravelAddStepsTest extends TestCase
{
    private string $project;
    /** @var list<list<string>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-lv-add-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->project . '/composer.json', '{"require": {}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    private function steps(string $mode): array
    {
        $calls = &$this->calls;
        $composer = new class ($calls) implements ComposerRunnerInterface {
            private array $calls;
            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function run(string $projectDir, array $arguments): void
            {
                $this->calls[] = $arguments;
                if ('create-project' === $arguments[0]) {
                    // What laravel/laravel ships, without its scripts: no .env, no APP_KEY.
                    $app = $arguments[2];
                    @mkdir($app . '/bootstrap', 0777, true);
                    file_put_contents($app . '/bootstrap/app.php', "<?php\n\nuse Illuminate\\Foundation\\Configuration\\Middleware;\n\nreturn Application::configure(basePath: dirname(__DIR__))\n    ->withMiddleware(function (Middleware \$middleware): void {\n        //\n    })\n    ->create();\n");
                    file_put_contents($app . '/.env.example', "APP_NAME=Laravel\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\nSESSION_DRIVER=database\n");
                }
            }
        };
        $decision = (new CompatibilityChecker(['laravel-shared-deps' => true]))->decide('6.x', 'laravel', '13', $mode);
        $context = new AddContext('shop', 'laravel', '13', '6.x', $decision, $this->project, 'www.example.com', 'mysql', ['kernel' => 'laravel', 'mode' => $decision->mode, 'public_base_url' => '/shop'], ['pool-user' => 'example']);
        $steps = (new LaravelAddSteps($composer))->steps($context);

        return [$steps, $context];
    }

    public function testInProcess(): void
    {
        [$steps, $context] = $this->steps('auto');
        self::assertSame(['composer', 'app', 'app-key'], array_map(static fn ($s) => $s->name, $steps));
        self::assertSame('%env(file:EXP_MKB_SHOP_APP_KEY_FILE)%', $context->instance['options']['env']['APP_KEY']);
        self::assertTrue((new StepRunner())->run($steps)->ok);
        self::assertSame([['require', 'laravel/framework:^13.0', '--no-scripts']], $this->calls);
        self::assertFileExists($this->project . '/laravel/shop/bootstrap/app.php');
        self::assertStringStartsWith('base64:', (string) file_get_contents($this->project . '/var/multi-kernel/secrets/shop-app-key'));
    }

    public function testProxyHasItsOwnProjectAndTheCompanion(): void
    {
        [$steps, $context] = $this->steps('proxy');
        self::assertSame(['project', 'proxy', 'app-key'], array_map(static fn ($s) => $s->name, $steps));
        self::assertSame($this->project . '/laravel/shop/public/index.php', $context->instance['transport']['script_filename']);
        self::assertTrue((new StepRunner())->run($steps)->ok);
        self::assertSame('create-project', $this->calls[0][0], 'its own vendor/, never the platform\'s');
        $middleware = $this->project . '/laravel/shop/app/Http/Middleware/VerifyExponentialIdentity.php';
        self::assertStringContainsString('namespace App\\Http\\Middleware;', (string) file_get_contents($middleware));
        if (\PHP_VERSION_ID >= 80200) {
            // The middleware runs on Laravel's PHP (8.2+), which may be newer than the platform's.
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($middleware), $out, $code);
            self::assertSame(0, $code);
        }
        self::assertStringContainsString('[exp-mk-www-example-com-shop]', (string) file_get_contents($this->project . '/var/multi-kernel/system/shop/php-fpm-pool.conf'));
        $bootstrap = (string) file_get_contents($this->project . '/laravel/shop/bootstrap/app.php');
        self::assertStringContainsString('$middleware->prepend(\\App\\Http\\Middleware\\VerifyExponentialIdentity::class); // exponential-multi-kernel', $bootstrap);
        $env = (string) file_get_contents($this->project . '/laravel/shop/.env');
        self::assertMatchesRegularExpression('/^APP_KEY=base64:.{44}$/m', $env);
        self::assertStringContainsString("SESSION_DRIVER=file\n", $env);
        self::assertStringContainsString('APP_ENV=production', $env);
        self::assertStringContainsString('APP_NAME=Laravel', $env, 'the rest of .env.example is kept');
        self::assertSame(trim((string) file_get_contents($this->project . '/var/multi-kernel/secrets/shop-app-key')), substr((string) preg_replace('/^.*^APP_KEY=([^\n]*).*$/ms', '$1', $env), 0));
        self::assertFalse(\Exponential\MultiKernel\Laravel\Add\ProxyApp::registerMiddleware($this->project . '/laravel/shop/bootstrap/app.php'), 'registered once');
    }
}
