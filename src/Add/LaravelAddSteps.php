<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Laravel\Add;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\AddStepProviderInterface;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\ComposerSnapshot;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Laravel's part of `exponential:kernel:add laravel`.
 *
 * In-process: `composer require laravel/framework` in the platform project (without its scripts,
 * all or nothing), an application skeleton under laravel/<name>, and an APP_KEY in a key file.
 * Proxy: the application gets its own Composer project and vendor/ (MKB-R02:
 * `composer create-project laravel/laravel`), the companion middleware is copied in, and the
 * PHP-FPM pool and signing key file are generated. Nothing is installed into system paths.
 */
final class LaravelAddSteps implements AddStepProviderInterface
{
    /**
     * @readonly
     */
    private ComposerRunnerInterface $composer;
    /**
     * @readonly
     */
    private Filesystem $fs;

    public function __construct(ComposerRunnerInterface $composer, ?Filesystem $fs = null)
    {
        $fs ??= new Filesystem();
        $this->composer = $composer;
        $this->fs = $fs;
    }

    public function supports(string $kernel): bool
    {
        return 'laravel' === $kernel;
    }

    public function steps(AddContext $context): array
    {
        $name = $context->name;
        $project = rtrim($context->projectDir, '/');
        $app = $project . '/laravel/' . $name;
        $env = 'EXP_MKB_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
        $secrets = $project . '/var/multi-kernel/secrets';
        $appKeyFile = $secrets . '/' . $name . '-app-key';
        $constraint = preg_match('/^\d+$/', $context->version) ? '^' . $context->version . '.0' : $context->version;
        $composer = $this->composer;
        $fs = $this->fs;
        $steps = [];

        $context->instance['root'] = $app;
        $context->instance['options'] = [
            'strip_prefix' => true,
            'env' => [
                'APP_KEY' => '%env(file:' . $env . '_APP_KEY_FILE)%',
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => (string) ($context->instance['public_base_url'] ?? '/' . $name),
                'SESSION_COOKIE' => 'laravel_' . $name . '_session',
                'LOG_CHANNEL' => 'single',
            ],
        ];

        if (!$context->isProxy()) {
            if (!$context->option('no-composer')) {
                /** @var ComposerSnapshot|null $snapshot set by the apply step, read by its rollback */
                $snapshot = null;
                $steps[] = new AddStep(
                    'composer',
                    sprintf('composer require laravel/framework:%s --no-scripts', $constraint),
                    ['packages' => ['laravel/framework:' . $constraint]],
                    static function () use ($composer, $project, $constraint, &$snapshot): void {
                        $taken = ComposerSnapshot::take($project);
                        $snapshot = $taken;
                        try {
                            $composer->run($project, ['require', 'laravel/framework:' . $constraint, '--no-scripts']);
                        } catch (\Throwable $e) {
                            $taken->restore($composer);
                            throw $e;
                        }
                    },
                    static function () use ($composer, &$snapshot): void {
                        ($nullsafeVariable1 = $snapshot) ? $nullsafeVariable1->restore($composer) : null;
                    },
                );
            }
            $existed = is_dir($app);
            $steps[] = new AddStep(
                'app',
                sprintf('create the Laravel application skeleton in %s', $app),
                ['dir' => $app, 'exists' => $existed],
                static function () use ($fs, $app, $existed): void {
                    if ($existed) {
                        return;
                    }
                    $fs->dumpFile($app . '/bootstrap/app.php', Skeleton::bootstrap());
                    $fs->dumpFile($app . '/routes/web.php', Skeleton::routes());
                    foreach (['storage/framework/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/logs', 'bootstrap/cache', 'config'] as $dir) {
                        $fs->mkdir($app . '/' . $dir);
                    }
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
        } else {
            $existed = is_dir($app);
            $steps[] = new AddStep(
                'project',
                sprintf('composer create-project laravel/laravel:%s %s --no-scripts (its own vendor/)', $constraint, $app),
                ['dir' => $app, 'exists' => $existed],
                static function () use ($composer, $project, $app, $constraint, $existed): void {
                    if (!$existed) {
                        $composer->run($project, ['create-project', 'laravel/laravel:' . $constraint, $app, '--no-scripts']);
                    }
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
            $site = $context->site;
            $socket = FpmPoolGenerator::socketPath($site, $name);
            $user = (string) ($context->option('pool-user') ?? 'www-data');
            $keysFile = $secrets . '/' . $name . '-keys.json';
            $poolFile = $context->systemDir() . '/php-fpm-pool.conf';
            $pool = (new FpmPoolGenerator())->generate(
                FpmPoolGenerator::poolName($site, $name),
                $socket,
                $user,
                $user,
                (string) ($context->option('pool-listen-owner') ?? $user),
                [$app, $secrets, sys_get_temp_dir()],
                ['EXP_MKB_INSTANCE' => $name, 'EXP_MKB_KEYS_FILE' => $keysFile, 'EXP_MKB_USERS' => 'platform-master'],
            );
            $context->instance['options'] += array_filter(['pool_user' => $user, 'pool_php' => $context->option('pool-php')]);
            $context->instance['transport'] = ['type' => 'fastcgi', 'address' => 'unix://' . $socket, 'script_filename' => $app . '/public/index.php', 'script_name' => '/index.php'];
            $context->instance['identity'] = ['mode' => 'assertion', 'keys' => '%env(json:file:' . $env . '_KEYS_FILE)%'];
            $companion = \dirname(__DIR__, 2) . '/companion';
            $publicUrl = (string) ($context->instance['public_base_url'] ?? '/' . $name);
            $steps[] = new AddStep(
                'proxy',
                sprintf('write %s, the companion middleware into %s/app/Http/Middleware and the signing key file', $poolFile, $app),
                ['pool' => $poolFile, 'socket' => $socket, 'pool_user' => $user, 'keys_file' => $keysFile, 'env' => [$env . '_KEYS_FILE' => $keysFile],
                    'register' => 'bootstrap/app.php: $middleware->prepend(\\App\\Http\\Middleware\\VerifyExponentialIdentity::class)', 'env_file' => $app . '/.env (APP_KEY, file session and cache, 0640)'],
                static function () use ($fs, $poolFile, $pool, $app, $companion, $keysFile, $appKeyFile, $user, $publicUrl): void {
                    $fs->dumpFile($poolFile, $pool);
                    foreach (['VerifyExponentialIdentity', 'AssertionCheck'] as $class) {
                        $code = (string) file_get_contents($companion . '/' . $class . '.php');
                        $fs->dumpFile($app . '/app/Http/Middleware/' . $class . '.php', str_replace('namespace Exponential\\MultiKernel\\Laravel\\Companion;', 'namespace App\\Http\\Middleware;', $code));
                    }
                    if (!is_file($keysFile)) {
                        $fs->dumpFile($keysFile, (string) json_encode(['k' . date('Ymd') => base64_encode(random_bytes(32))]));
                        $fs->chmod($keysFile, 0640);
                    }
                    if (is_file($app . '/bootstrap/app.php')) {
                        ProxyApp::registerMiddleware($app . '/bootstrap/app.php');
                    }
                    if (!is_file($appKeyFile)) {
                        $fs->dumpFile($appKeyFile, 'base64:' . base64_encode(random_bytes(32)));
                        $fs->chmod($appKeyFile, 0640);
                    }
                    ProxyApp::writeEnv($app, trim((string) file_get_contents($appKeyFile)), $publicUrl);
                    ProxyApp::giveStorageTo($app, $user);
                    if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
                        // The pool reads the signing keys: owned by root, readable by the pool's group.
                        @chgrp($keysFile, $user);
                    }
                },
                static function () use ($fs, $poolFile): void {
                    $fs->remove($poolFile);
                },
            );
        }

        $steps[] = new AddStep(
            'app-key',
            sprintf('write a new APP_KEY to %s (0640)', $appKeyFile),
            ['file' => $appKeyFile, 'env' => [$env . '_APP_KEY_FILE' => $appKeyFile]],
            static function () use ($fs, $appKeyFile): void {
                if (!is_file($appKeyFile)) {
                    $fs->dumpFile($appKeyFile, 'base64:' . base64_encode(random_bytes(32)));
                    $fs->chmod($appKeyFile, 0640);
                }
            },
        );

        return $steps;
    }
}
