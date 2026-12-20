<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Tests\Integration;

use Exponential\MultiKernel\Laravel\Run\LaravelRunProvider;
use Exponential\MultiKernel\Run\RunContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Real artisan through the generated shim, on the fixture application. */
final class LaravelRunTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Illuminate\Foundation\Application::class)) {
            self::markTestSkipped('Laravel runs proxied on this line (Synergy 5.4); it is not installed here.');
        }
    }

    public function testArtisanThroughTheShimKeepsTheExitCode(): void
    {
        $project = \dirname(__DIR__, 2);
        $provider = new LaravelRunProvider();
        self::assertSame(['schedule:run'], $provider->cronArguments());
        $context = static fn (array $args): RunContext => new RunContext('shop', 'laravel', [
            'mode' => 'in-process',
            'root' => $project . '/tests/Fixtures/app',
            'options' => ['env' => ['APP_KEY' => 'base64:' . base64_encode(str_repeat('k', 32)), 'APP_ENV' => 'production', 'LOG_CHANNEL' => 'single']],
        ], sys_get_temp_dir() . '/mkb-lvrun-' . getmypid(), $args);

        $spec = $provider->spec($context(['route:list', '--json']));
        // The shim requires the project's autoloader; here the project is this package.
        file_put_contents($spec->script[0], str_replace(var_export(sys_get_temp_dir() . '/mkb-lvrun-' . getmypid() . '/vendor/autoload.php', true), var_export($project . '/vendor/autoload.php', true), (string) file_get_contents($spec->script[0])));
        $process = new Process(array_merge([PHP_BINARY], $spec->script), $spec->cwd, $spec->env);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString('hello', $process->getOutput());
        self::assertStringNotContainsString('base64:', (string) file_get_contents($spec->script[0]), 'APP_KEY is never written');

        $process = new Process(array_merge([PHP_BINARY, $spec->script[0]], ['no-such-command']), $spec->cwd, $spec->env);
        $process->run();
        self::assertNotSame(0, $process->getExitCode(), 'the foreign exit code comes back');
    }
}
